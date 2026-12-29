<?php

declare(strict_types=1);

namespace App\Application\Payments\RefundPayment;

use App\Application\Ordering\OrderingApi;
use App\Domain\Ordering\Exception\OrderNotFoundException;
use App\Domain\Ordering\Exception\OrderNotPaidException;
use App\Domain\Ordering\OrderStatus;
use App\Domain\Ordering\PaymentIdempotencyKey;
use App\Domain\Payments\Charge;
use App\Domain\Payments\Event\PaymentRefunded;
use App\Domain\Payments\Exception\GatewayUnavailableException;
use App\Domain\Payments\Exception\RefundRefusedException;
use App\Domain\Payments\PaymentGateway;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * A paid order came back: the bank returns the money, then the order becomes
 * refunded. The refund has one key per order, so an operator who repeats it
 * after a lost answer returns the money once and moves the order once.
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
     * @throws OrderNotPaidException
     * @throws RefundRefusedException
     * @throws GatewayUnavailableException
     */
    public function handle(RefundPaymentCommand $command): void
    {
        $order = $this->ordering->order(orderId: $command->orderId);
        if ($order->status === OrderStatus::Refunded) {
            return;
        }
        if ($order->status !== OrderStatus::Paid) {
            throw new OrderNotPaidException(orderId: $order->orderId, status: $order->status);
        }

        $chargeKey = PaymentIdempotencyKey::forOrder(orderId: $order->orderId);
        $refundKey = 'refund-' . $chargeKey;
        // The bank call runs outside any transaction, as every other one.
        $this->gateway->refund(
            charge: new Charge(orderId: $order->orderId, amount: $order->amount, idempotencyKey: $chargeKey),
            refundKey: $refundKey,
        );
        $this->events->dispatch(event: new PaymentRefunded(orderId: $order->orderId, refundKey: $refundKey));
    }
}
