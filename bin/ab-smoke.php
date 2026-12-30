<?php

declare(strict_types=1);

/**
 * The pay-button A/B test from the first view to the verdict, over plain HTTP
 * and with real ClickHouse. Run by `make ab-smoke`: the windows to order and
 * to return an order last seconds there.
 *
 * - a visitor keeps the variant, and an order sent twice converts once;
 * - a refund asked for twice returns the money once, at the bank and in the report;
 * - a forged receipt converts nobody;
 * - a handful of visitors gives numbers and no verdict;
 * - a row of the report is about one set of visitors: nobody is counted
 *   while an order may still come back;
 * - new weights apply to newcomers only, a device rule to one kind of device;
 * - the kill switch puts everyone on the usual button;
 * - two people who share a browser do not share a variant.
 */

use App\Domain\Marketing\CheckoutConversion;
use App\Domain\Ordering\OrderId;
use App\Domain\Ordering\PaymentIdempotencyKey;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use HttpSoft\Message\Response;
use HttpSoft\Message\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Rasuvaeff\AbTesting\Web\AbTestingMiddleware;
use Rasuvaeff\AbTesting\Web\Experiments;
use Rasuvaeff\AbTesting\Web\UserIdProvider;

require dirname(__DIR__) . '/vendor/autoload.php';

const PHONE = 'Mozilla/5.0 (Linux; Android 16) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0.0.0 Mobile Safari/537.36';
const DESKTOP = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0.0.0 Safari/537.36';

function check(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "AB SMOKE FAIL: {$message}\n");
        exit(1);
    }
}

function json(ResponseInterface $response): array
{
    return json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
}

/** @return array{int, string} */
function yii(string ...$arguments): array
{
    exec(dirname(__DIR__) . '/yii ' . implode(' ', array_map(escapeshellarg(...), $arguments)) . ' 2>&1', $output, $status);

    return [$status, implode("\n", $output)];
}

function run(string ...$arguments): void
{
    [$status, $output] = yii(...$arguments);
    check($status === 0, './yii ' . implode(' ', $arguments) . " exited with {$status}: {$output}");
}

function browser(string $userAgent = DESKTOP): Client
{
    return new Client([
        'base_uri' => getenv('BASE_URL') ?: 'http://127.0.0.1:8080',
        'http_errors' => false,
        'cookies' => new CookieJar(),
        'headers' => ['User-Agent' => $userAgent],
    ]);
}

function shown(Client $browser): array
{
    return json($browser->get('/api/v1/experiments/' . CheckoutConversion::EXPERIMENT));
}

/** @return array{Client, array<string, mixed>} a new visitor who got the variant */
function newcomer(string $variant): array
{
    for ($i = 0; $i < 50; ++$i) {
        $browser = browser();
        $view = shown($browser);
        if ($view['variant'] === $variant) {
            return [$browser, $view];
        }
    }
    check(false, "none of 50 visitors got {$variant}");
}

$run = 'ab-' . time();
$order = static function (Client $browser, string $id, int $cents, string $receipt): ResponseInterface {
    return $browser->post('/api/v1/checkout', ['headers' => ['X-Ab-Receipt' => $receipt], 'json' => ['orderId' => $id, 'customerId' => 'ab-smoke', 'amountCents' => $cents]]);
};
$status = static fn (string $id): string => json(browser()->get('/api/v1/orders/' . rawurlencode($id) . '/evidence'))['order']['status'];
$experiment = static fn (): array => json(browser()->get('/api/v1/analytics'))['experiment'];
$results = [];

// The variant is kept by a cookie the browser accepts over plain HTTP.
[$returning, $first] = newcomer(variant: 'green');
$again = shown($returning);
check($first['reason'] === 'assigned' && is_string($first['receipt']), 'a new visitor must join the test: ' . json_encode($first));
check($first['sticky'] === false && $again['sticky'] === true && $again['variant'] === 'green', 'the second view must find the kept variant: ' . json_encode($again));
$results[] = 'kept=green';

// One order sent twice, one with a forged receipt, one more by a control visitor.
[$buyer, $view] = newcomer(variant: 'control');
$paid = "{$run}-paid";
foreach ([$order($returning, $paid, 2700, $again['receipt']), $order($returning, $paid, 2700, $again['receipt'])] as $response) {
    check($response->getStatusCode() === 202, 'the order and its repeat must be accepted, got ' . $response->getStatusCode());
}
check($order($buyer, "{$run}-control", 3100, $view['receipt'])->getStatusCode() === 202, 'the control order must be accepted');
check($order($buyer, "{$run}-forged", 9900, 'forged.' . str_repeat('0', 64))->getStatusCode() === 202, 'a forged receipt must not cost the shop an order');

// The refund: refused before the payment, done once, refused when asked again.
[$exit, $output] = yii('sandbox:orders:refund', $paid);
check($exit === 1 && str_contains($output, 'Transition "refund" is not allowed'), "an unpaid order must not be refunded: {$output}");
run('sandbox:outbox:run');
check($status($paid) === 'paid', 'the order must be paid, got ' . $status($paid));
run('sandbox:orders:refund', $paid);
check($status($paid) === 'refunded', 'the order must be refunded, got ' . $status($paid));
[$exit, $output] = yii('sandbox:orders:refund', $paid);
check($exit === 1 && str_contains($output, 'not allowed from "refunded"'), "a refunded order has nothing more to return: {$output}");
$bank = json(new Client(['base_uri' => getenv('PAYMENT_GATEWAY_URL')])->get('/ledger/' . rawurlencode(PaymentIdempotencyKey::forOrder(orderId: new OrderId(value: $paid)))));
check([$bank['charges'], $bank['refunds']] === [1, 1], 'the bank must have charged and returned once: ' . json_encode($bank));
$results[] = 'refund=once';

// The report counts a visitor once the time to order and to return is over.
// Exported twice: the second run has nothing left to send.
run('sandbox:ab:export');
run('sandbox:ab:export');
$early = $experiment();
check($early['pending'] === 0, 'the exporter must have sent every event: ' . json_encode($early));
// The time to order is over, the time to return is not: the row still counts
// nobody, rather than an order with no money next to it.
sleep($early['attributionSeconds'] + 2);
foreach ($experiment()['variants'] as $row) {
    check([$row['participants'], $row['converted'], $row['grossCents']] === [0, 0, 0], 'nobody is counted while an order may come back: ' . json_encode($row));
}
sleep($early['refundSeconds'] + 1);
$report = $experiment();
$variants = array_column($report['variants'], null, 'variant');
$money = static fn (array $row): array => [$row['converted'], $row['grossCents'], $row['refundsCents'], $row['netCents']];
check($money($variants['green']) === [1, 2700, 2700, 0], 'green must have one order of 27 dollars, all returned: ' . json_encode($report));
check($money($variants['control']) === [1, 3100, 0, 3100], 'control must have one order of 31 dollars, the forged one left out: ' . json_encode($report));
foreach ($variants as $row) {
    check($row['participants'] === $row['assigned'] && $row['participants'] >= 1, 'everyone\'s time is over: ' . json_encode($row));
}
$verdicts = array_map(static fn (array $row): array => [$row['metric'], $row['variant'], $row['outcome'], $row['reason']], $report['verdicts']);
check($verdicts === [['checkout', 'green', 'no_decision_yet', 'not_enough_data'], ['net_revenue', 'green', 'no_decision_yet', 'not_enough_data']], 'a handful of visitors must not decide the test: ' . json_encode($report['verdicts']));
$results[] = 'report=orders(2),refunds(1),verdict(not_enough_data)';

// New weights: the visitor of control stays there, newcomers go to green.
run('ab-testing:reweight', CheckoutConversion::EXPERIMENT, '{"control":1,"green":99}');
check(shown($buyer)['variant'] === 'control', 'new weights must not move a visitor who has a variant');
$greens = count(array_filter(array_map(static fn (): string => shown(browser())['variant'], range(1, 20)), static fn (string $variant): bool => $variant === 'green'));
check($greens >= 15, "of 20 newcomers at 99 % at least 15 must see green, got {$greens}");
run('ab-testing:reweight', CheckoutConversion::EXPERIMENT, '{"control":50,"green":50}');
$results[] = 'weights=newcomers-only';

// A device rule: a desktop sees the usual button outside the test.
run('ab-testing:target', CheckoutConversion::EXPERIMENT, '{"type":"attribute","attribute":"device","value":"phone"}');
$desktop = shown(browser());
check([$desktop['variant'], $desktop['reason']] === ['control', 'fallback_targeting_mismatch'], 'a desktop must stay out of the phone test: ' . json_encode($desktop));
check(shown(browser(PHONE))['reason'] === 'assigned', 'a phone must take part');
run('ab-testing:target', CheckoutConversion::EXPERIMENT, 'everyone');
check(shown(browser())['reason'] === 'assigned', 'without the rule a desktop must take part again');
$results[] = 'targeting=phone';

// The kill switch: the usual button for everyone, the visitor of green included.
run('ab-testing:disable', CheckoutConversion::EXPERIMENT);
foreach ([shown(browser()), shown($returning)] as $off) {
    check([$off['variant'], $off['reason']] === ['control', 'fallback_disabled'], 'a stopped test must show the usual button: ' . json_encode($off));
}
run('ab-testing:enable', CheckoutConversion::EXPERIMENT);
check(shown($returning)['variant'] === 'green', 'the visitor of green must get it back once the test runs again');
$results[] = 'kill-switch=usual-button';

// Two people, one browser. The shop has no sign-in, so the application's
// container gets the one service a shop with accounts would bind.
$definitions = [UserIdProvider::class => new class implements UserIdProvider {
    public function getUserId(ServerRequestInterface $request): ?string
    {
        return $request->getHeaderLine('X-User') ?: null;
    }
}];
$middleware = (require __DIR__ . '/support/container.php')->get(AbTestingMiddleware::class);
$variantOf = static function (string $user, array &$cookies) use ($middleware): string {
    $page = new class implements RequestHandlerInterface {
        public string $variant = '';

        public function handle(ServerRequestInterface $request): ResponseInterface
        {
            $this->variant = Experiments::of($request)->assign(experiment: CheckoutConversion::EXPERIMENT)->variant;

            return new Response();
        }
    };
    $response = $middleware->process(new ServerRequest(cookieParams: $cookies, method: 'GET', uri: '/', headers: ['X-User' => $user]), $page);
    foreach ($response->getHeader('Set-Cookie') as $header) {
        [$name, $value] = explode('=', explode(';', $header)[0], 2);
        $cookies[$name] = rawurldecode($value);
    }

    return $page->variant;
};
$people = [];
for ($i = 1; count($people) < 2; ++$i) {
    $clean = [];
    $people[$variantOf("user-{$i}", $clean)] ??= "user-{$i}";
}
$shared = [];
foreach ([1, 2] as $visit) {
    foreach ($people as $variant => $user) {
        check($variantOf($user, $shared) === $variant, "{$user} must see {$variant} in a shared browser too (visit {$visit})");
    }
}
$results[] = 'shared-browser=own-variants';

printf("AB PASS: %s\n", implode(' ', $results));
