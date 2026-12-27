<?php

declare(strict_types=1);

// One request budget across two services and a database: a repeated attempt
// spends it, the second service sees what is left, PostgreSQL stops the query
// when it ends. The evidence is the second service's own journal, found under
// the correlation id this script sent to the first one.

use GuzzleHttp\Client;
use Predis\Client as Redis;

require dirname(__DIR__) . '/vendor/autoload.php';

$http = new Client(['base_uri' => (string) getenv('SHOP_URL'), 'http_errors' => false, 'timeout' => 20]);
$redis = new Redis((string) (getenv('REDIS_URL') ?: 'redis://redis:6379'));
$pdo = new PDO('pgsql:host=postgres;dbname=sandbox', 'sandbox', 'sandbox', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

$check = static function (bool $ok, string $claim, mixed $seen): void {
    if (!$ok) {
        throw new RuntimeException($claim . ', got ' . json_encode($seen));
    }
    echo '    ok: ', $claim, PHP_EOL;
};
/** @return array{int, array<string, mixed>, list<array<string, mixed>>, int} status, body, journal, elapsed ms */
$ask = static function (string $query, array $headers = []) use ($http, $redis): array {
    $id = 'budget-' . bin2hex(random_bytes(6));
    $started = hrtime(as_number: true);
    $response = $http->get('/product?' . $query, ['headers' => ['X-Correlation-ID' => $id] + $headers]);
    $elapsedMs = intdiv(hrtime(as_number: true) - $started, 1_000_000);
    usleep(300_000); // the stock may write its last line just after the shop gave up

    return [
        $response->getStatusCode(),
        (array) json_decode((string) $response->getBody(), associative: true),
        array_map(static fn (string $line): array => json_decode($line, associative: true, flags: JSON_THROW_ON_ERROR), $redis->lrange('budget-smoke:' . $id, 0, -1)),
        $elapsedMs,
    ];
};

echo '==> the first attempt is refused, the second answers', PHP_EOL;
[$status, $body, $journal] = $ask('fail=1');
$check($status === 200 && ($body['quantity'] ?? null) === 42, 'the shop answers with the quantity', [$status, $body]);
$check(array_column($journal, 'outcome') === ['refused', 'answered'], 'the stock saw both attempts under the correlation id', $journal);
$check($journal[0]['remainingMs'] <= 1500, 'the stock got the 2000 ms budget minus the 500 ms the shop kept', $journal);
$check($journal[0]['remainingMs'] - $journal[1]['remainingMs'] >= 200, 'the repeat cost the budget at least its 200 ms pause', $journal);

echo '==> the query would take 10 s', PHP_EOL;
[$status, $body, $journal, $elapsedMs] = $ask('fail=1&query_ms=10000');
$last = $journal[1] ?? [];
$check(array_column($journal, 'outcome') === ['refused', 'stopped'] && ($last['sqlState'] ?? null) === '57014', 'PostgreSQL itself stopped the query (57014)', $journal);
$check($last['queryMs'] <= $last['remainingMs'] + 250, 'it stopped at the budget the stock was given', $last);
$running = (int) $pdo->query("SELECT count(*) FROM pg_stat_activity WHERE application_name = 'budget-stock' AND state = 'active'")->fetchColumn();
$check($running === 0, 'no query of the stock is left running', $running);
$check($status === 200 && array_key_exists('quantity', $body) && $body['quantity'] === null, 'the shop still answers, without the quantity', [$status, $body]);
$check($elapsedMs < 2000, 'and inside its own budget', $elapsedMs);
$stoppedMs = $last['queryMs'];

echo '==> the caller gives less than the shop keeps for its answer', PHP_EOL;
[$status, $body, $journal] = $ask('', ['X-Request-Timeout-Ms' => '400']);
$check($journal === [], 'the stock is not called at all', $journal);
$check($status === 200 && array_key_exists('quantity', $body) && $body['quantity'] === null, 'the shop answers without it', [$status, $body]);

printf("BUDGET PASS: query stopped after %d ms, shop answered in %d of 2000 ms\n", $stoppedMs, $elapsedMs);
