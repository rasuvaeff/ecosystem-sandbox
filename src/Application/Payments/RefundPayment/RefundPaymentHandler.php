<?php

declare(strict_types=1);

namespace App\Application\Payments\RefundPayment;

use App\Application\Ordering\GetOrder\OrderView;
use App\Application\Ordering\OrderingApi;
use App\Domain\Ordering\Exception\OrderNotFoundException;
use App\Domain\Ordering\OrderId;
use App\Domain\Ordering\PaymentIdempotencyKey;
use App\Domain\Payments\Charge;
use App\Domain\Payments\Event\PaymentRefunded;
use App\Domain\Payments\Exception\GatewayUnavailableException;
use App\Domain\Payments\Exception\RefundRefusedException;
use App\Domain\Payments\PaymentGateway;
use App\Domain\Shared\Refusal\Refusal;
use Psr\EventDispatcher\EventDispatcherInterface;
use Rasuvaeff\Result\Result;

/**
 * A paid order came back: the bank returns the money, then the order becomes
 * refunded. The refund has one key per order, so an operator who repeats it
 * after a lost answer returns the money once and moves the order once.
 * Whether an order may be refunded is Ordering's to say: asked again about a
 * refunded order, it refuses.
 */
final readonly class RefundPaymentHandler
{
    public function __construct(
        private OrderingApi $ordering,
        private PaymentGateway $gateway,
        private EventDispatcherInterface $events,
    ) {}

    /**
     * @throws OrderNotFoundException
     * @throws RefundRefusedException
     * @throws GatewayUnavailableException
     *
     * @return Result<OrderId, Refusal> the order whose money went back, or why it has nothing to return
     */
    #[\NoDiscard('A refused refund is a value; ignoring it loses the refusal')]
    public function handle(RefundPaymentCommand $command): Result
    {
        return $this->ordering->refundable(orderId: $command->orderId)->map(function (OrderView $order): OrderId {
            $chargeKey = PaymentIdempotencyKey::forOrder(orderId: $order->orderId);
            $refundKey = 'refund-' . $chargeKey;
            // The bank call runs outside any transaction, as every other one.
            $this->gateway->refund(
                charge: new Charge(orderId: $order->orderId, amount: $order->amount, idempotencyKey: $chargeKey),
                refundKey: $refundKey,
            );
            $this->events->dispatch(event: new PaymentRefunded(orderId: $order->orderId, refundKey: $refundKey));

            return $order->orderId;
        });
    }
}
