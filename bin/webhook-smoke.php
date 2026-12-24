<?php

declare(strict_types=1);

use Psr\Clock\ClockInterface;
use Rasuvaeff\Outbox\OutboxMessage;
use Rasuvaeff\OutboxWebhooksBridge\ConfigWebhookEndpointProvider;
use Rasuvaeff\OutboxWebhooksBridge\OutboxWebhookPublisher;
use Rasuvaeff\Webhooks\HmacSha256Signer;
use Rasuvaeff\Webhooks\HmacSha256Verifier;
use Rasuvaeff\Webhooks\InMemoryDeliveryStorage;
use Rasuvaeff\Webhooks\WebhookDelivery;
use Rasuvaeff\Webhooks\WebhookDeliveryStatus;
use Rasuvaeff\Webhooks\WebhookDispatcher;
use Rasuvaeff\Webhooks\WebhookEndpoint;
use Rasuvaeff\Webhooks\WebhookEvent;

require dirname(__DIR__) . '/vendor/autoload.php';

final readonly class VerifyingWebhookDispatcher implements WebhookDispatcher
{
    public function __construct(private HmacSha256Signer $signer) {}

    public function dispatch(WebhookEvent $event, WebhookEndpoint $endpoint, WebhookDelivery $delivery): WebhookDelivery
    {
        $headers = $this->signer->sign(event: $event, endpoint: $endpoint, at: $event->getOccurredAt());
        $verified = new HmacSha256Verifier(
            clock: new class implements ClockInterface {
                public function now(): \DateTimeImmutable
                {
                    return new \DateTimeImmutable('@1750000000');
                }
            },
            toleranceSeconds: 0,
        )->verify(payload: $event->getPayload(), headers: $headers, secrets: $endpoint->getSecrets());

        if ($verified?->eventId !== $event->getId()) {
            throw new \RuntimeException('Webhook signature verification failed');
        }

        return $delivery
            ->withAttempt(at: $event->getOccurredAt())
            ->withStatus(WebhookDeliveryStatus::Delivered);
    }
}

$occurredAt = new \DateTimeImmutable('@1750000000');
$message = OutboxMessage::create(
    type: 'order.paid',
    payload: json_encode(['orderId' => 'webhook-order-1', 'status' => 'paid'], JSON_THROW_ON_ERROR),
    aggregateId: 'webhook-order-1',
    createdAt: $occurredAt,
    id: 'webhook-event-1',
);
$endpoint = new WebhookEndpoint(
    url: 'https://partner.example.com/orders',
    secret: 'sandbox-webhook-secret',
);
$storage = new InMemoryDeliveryStorage();
$publisher = new OutboxWebhookPublisher(
    dispatcher: new VerifyingWebhookDispatcher(new HmacSha256Signer()),
    endpointProvider: new ConfigWebhookEndpointProvider(['order.paid' => [$endpoint]]),
    deliveryStorage: $storage,
);
$publisher->publish($message);
$deliveries = iterator_to_array($storage);
$delivery = reset($deliveries);

if (!$delivery instanceof WebhookDelivery) {
    throw new \RuntimeException('Webhook delivery was not stored');
}

printf(
    "WEBHOOK PASS: event=%s status=%s attempts=%d signature=verified\n",
    $delivery->getEventType(),
    $delivery->getStatus()->value,
    $delivery->getAttempts(),
);
