<?php

declare(strict_types=1);

// The second service of `make budget-smoke`. It takes whatever budget is left
// from the caller's header and hands it to PostgreSQL, which stops the query
// itself. Every attempt is written to Redis under the correlation id: that
// journal is the evidence the smoke reads.
//
// ?fail=N refuses the first N attempts, ?query_ms=N makes the query that long.

use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use Predis\Client;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Rasuvaeff\Context\Context;
use Rasuvaeff\Context\Db\StatementTimeout;
use Rasuvaeff\Context\Http\ContextMiddleware;
use Rasuvaeff\Context\Http\CorrelationId;

require dirname(__DIR__) . '/vendor/autoload.php';

$path = parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/health') {
    exit('ok');
}

$handler = new class implements RequestHandlerInterface {
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var Context $context */
        $context = $request->getAttribute(Context::class);
        $remainingMs = $context->remainingMs();
        $journal = 'budget-smoke:' . $context->value(CorrelationId::class)?->value;
        $redis = new Client((string) getenv('REDIS_URL'));
        parse_str($request->getUri()->getQuery(), $query);

        if ($redis->llen($journal) < (int) ($query['fail'] ?? 0)) {
            $this->write($redis, $journal, ['outcome' => 'refused', 'remainingMs' => $remainingMs]);

            return new Response(503);
        }

        $pdo = new PDO((string) getenv('STOCK_DSN'), 'sandbox', 'sandbox', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $timeout = StatementTimeout::for($pdo);
        $started = hrtime(as_number: true);

        try {
            $quantity = $timeout->transaction($context, static function () use ($pdo, $query): int {
                $statement = $pdo->prepare('SELECT 42 AS quantity, pg_sleep(CAST(? AS double precision) / 1000)');
                $statement->execute([(int) ($query['query_ms'] ?? 0)]);

                return (int) $statement->fetchColumn();
            });
        } catch (PDOException $error) {
            $this->write($redis, $journal, [
                'outcome' => 'stopped',
                'remainingMs' => $remainingMs,
                'queryMs' => intdiv(hrtime(as_number: true) - $started, 1_000_000),
                'sqlState' => $error->getCode(),
            ]);

            // ContextExpiredException when it was the budget: the middleware answers 504.
            throw $timeout->translate($error, $context);
        }

        $this->write($redis, $journal, ['outcome' => 'answered', 'remainingMs' => $remainingMs]);

        return new Response(200, [], json_encode(['quantity' => $quantity], JSON_THROW_ON_ERROR));
    }

    /** @param array<string, mixed> $attempt */
    private function write(Client $redis, string $journal, array $attempt): void
    {
        $redis->rpush($journal, [json_encode($attempt, JSON_THROW_ON_ERROR)]);
        $redis->expire($journal, 600);
    }
};

$response = new ContextMiddleware(
    timeout: 30.0,
    deadlineHeader: 'X-Request-Timeout-Ms',
    responseFactory: new HttpFactory(),
)->process(new ServerRequest('GET', (string) $_SERVER['REQUEST_URI'], getallheaders()), $handler);

http_response_code($response->getStatusCode());
echo $response->getBody();
