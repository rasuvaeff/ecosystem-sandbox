<?php

declare(strict_types=1);

// The first service of `make budget-smoke`: one budget for the whole request.
// It asks the stock service, repeats a refused attempt, and answers in time
// even when the stock never does.

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Rasuvaeff\Context\Context;
use Rasuvaeff\Context\Http\ContextClient;
use Rasuvaeff\Context\Http\ContextMiddleware;
use Rasuvaeff\Resilience\Pipeline;
use Rasuvaeff\Retry\Retry;

require dirname(__DIR__) . '/vendor/autoload.php';

$path = parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/health') {
    exit('ok');
}

$handler = new class implements RequestHandlerInterface {
    /** Kept back for this service's own answer: the calls end that much earlier. */
    private const float RESERVE_SECONDS = 0.5;

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var Context $context */
        $context = $request->getAttribute(Context::class);
        [$calls, $controller] = $context->withReserve(self::RESERVE_SECONDS);

        $stock = new ContextClient(
            client: new Client(),
            deadlineHeader: 'X-Request-Timeout-Ms',
            correlationHeader: 'X-Correlation-ID',
        );
        $url = getenv('STOCK_URL') . '/stock?' . $request->getUri()->getQuery();

        try {
            $answer = Pipeline::for('stock')
                ->retry(Retry::new()->maxAttempts(maxAttempts: 3)->withFixed(delayMs: 200))
                ->build()
                ->call(
                    callback: static function (Context $context) use ($stock, $url): array {
                        $response = $stock->send(new Request('GET', $url), $context);
                        if ($response->getStatusCode() !== 200) {
                            throw new RuntimeException('Stock answered ' . $response->getStatusCode());
                        }

                        return json_decode((string) $response->getBody(), associative: true, flags: JSON_THROW_ON_ERROR);
                    },
                    fallback: static fn (Throwable $e): array => ['quantity' => null, 'reason' => $e::class],
                    context: $calls,
                );
        } finally {
            $controller->cancel();
        }

        return new Response(200, ['Content-Type' => 'application/json'], json_encode($answer, JSON_THROW_ON_ERROR));
    }
};

$response = new ContextMiddleware(
    timeout: 2.0,
    deadlineHeader: 'X-Request-Timeout-Ms',
    responseFactory: new HttpFactory(),
)->process(new ServerRequest('GET', (string) $_SERVER['REQUEST_URI'], getallheaders()), $handler);

http_response_code($response->getStatusCode());
echo $response->getBody();
