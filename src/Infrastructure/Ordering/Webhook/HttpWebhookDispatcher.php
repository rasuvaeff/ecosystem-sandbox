<?php

declare(strict_types=1);

namespace App\Infrastructure\Ordering\Webhook;

use GuzzleHttp\Psr7\HttpFactory;
use Psr\Clock\ClockInterface;
use Psr\Http\Client\ClientInterface;
use Rasuvaeff\Webhooks\WebhookDelivery;
use Rasuvaeff\Webhooks\WebhookDeliveryStatus;
use Rasuvaeff\Webhooks\WebhookDispatcher;
use Rasuvaeff\Webhooks\WebhookEndpoint;
use Rasuvaeff\Webhooks\WebhookEvent;
use Rasuvaeff\Webhooks\WebhookSigner;

/**
 * Sends one signed webhook over PSR-18. A non-2xx answer or a transport error
 * becomes a Failed delivery, which the outbox bridge turns into a retry.
 */
final readonly class HttpWebhookDispatcher implements WebhookDispatcher
{
    public function __construct(
        private ClientInterface $client,
        private HttpFactory $factory,
        private WebhookSigner $signer,
        private ClockInterface $clock,
    ) {}

    public function dispatch(WebhookEvent $event, WebhookEndpoint $endpoint, WebhookDelivery $delivery): WebhookDelivery
    {
        $now = $this->clock->now();
        $request = $this->factory
            ->createRequest(method: 'POST', uri: $endpoint->getUrl())
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('X-Webhook-Event', $event->getType())
            ->withBody($this->factory->createStream($event->getPayload()));

        // the signer knows the header names and the format; the id travels in
        // one of the headers it returns
        foreach ($this->signer->sign(event: $event, endpoint: $endpoint, at: $now) as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        try {
            $response = $this->client->sendRequest($request);
            $status = $response->getStatusCode();

            return $status >= 200 && $status < 300
                ? $delivery->withAttempt(at: $now)->withStatus(WebhookDeliveryStatus::Delivered)
                : $delivery->withAttempt(at: $now, error: 'HTTP ' . $status)
                    ->withStatus(WebhookDeliveryStatus::Failed);
        } catch (\Throwable $exception) {
            return $delivery->withAttempt(at: $now, error: $exception->getMessage())
                ->withStatus(WebhookDeliveryStatus::Failed);
        }
    }
}
