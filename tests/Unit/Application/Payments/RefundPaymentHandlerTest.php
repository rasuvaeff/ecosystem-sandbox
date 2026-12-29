<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\Payments;

use App\Application\Payments\RefundPayment\RefundPaymentCommand;
use App\Application\Payments\RefundPayment\RefundPaymentHandler;
use App\Domain\Ordering\Amount;
use App\Domain\Ordering\CustomerId;
use App\Domain\Ordering\Exception\OrderNotPaidException;
use App\Domain\Ordering\Order;
use App\Domain\Ordering\OrderId;
use App\Domain\Ordering\OrderStatus;
use App\Domain\Ordering\PaymentIdempotencyKey;
use App\Domain\Payments\Charge;
use App\Domain\Payments\Event\PaymentRefunded;
use App\Domain\Payments\Exception\GatewayUnavailableException;
use App\Domain\Payments\PaymentGateway;
use App\Tests\Support\OrderingApis;
use Psr\EventDispatcher\EventDispatcherInterface;
use Rasuvaeff\Understudy\Arg;
use Rasuvaeff\Understudy\Understudy;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;

use function Rasuvaeff\Understudy\verify;
use function Rasuvaeff\Understudy\when;

/**
 * The bank first, the order after: an order is never refunded over money the
 * bank has kept, and the money of one order goes back once.
 */
#[Test]
#[Covers(RefundPaymentHandler::class)]
#[Covers(OrderNotPaidException::class)]
final class RefundPaymentHandlerTest
{
    public function thePaidSumGoesBackUnderTheChargesKey(): void
    {
        $gateway = Understudy::for(PaymentGateway::class);
        $events = Understudy::for(EventDispatcherInterface::class);

        $this->refund(status: OrderStatus::Paid, gateway: $gateway, events: $events);

        $chargeKey = PaymentIdempotencyKey::forOrder(orderId: new OrderId(value: 'order-1'));
        verify(static fn () => $gateway->refund(
            Arg::satisfies(static fn (Charge $charge): bool => $charge->orderId->value === 'order-1' && $charge->amount->cents === 1999 && $charge->idempotencyKey === $chargeKey),
            'refund-' . $chargeKey,
        ), times: 1);
        verify(static fn () => $events->dispatch(Arg::satisfies(
            static fn (mixed $event): bool => $event instanceof PaymentRefunded && $event->orderId->value === 'order-1' && $event->refundKey === 'refund-' . $chargeKey,
        )), times: 1);
    }

    public function aRefundedOrderIsLeftAlone(): void
    {
        $gateway = Understudy::for(PaymentGateway::class);
        $events = Understudy::for(EventDispatcherInterface::class);

        $this->refund(status: OrderStatus::Refunded, gateway: $gateway, events: $events);

        verify(static fn () => $gateway->refund(Arg::any(), Arg::any()), never: true);
        verify(static fn () => $events->dispatch(Arg::any()), never: true);
    }

    #[DataProvider('unpaidProvider')]
    public function onlyAPaidOrderIsRefunded(OrderStatus $status): void
    {
        $gateway = Understudy::for(PaymentGateway::class);

        try {
            $this->refund(status: $status, gateway: $gateway, events: Understudy::for(EventDispatcherInterface::class));
            Assert::fail(message: 'An order nobody paid for has nothing to return');
        } catch (OrderNotPaidException $exception) {
            Assert::same($exception->orderId->value, expected: 'order-1');
            Assert::same($exception->status, $status);
            Assert::same($exception->getMessage(), 'Only a paid order can be refunded, this one is ' . $status->value);
        }
        verify(static fn () => $gateway->refund(Arg::any(), Arg::any()), never: true);
    }

    public static function unpaidProvider(): iterable
    {
        yield 'just placed' => [OrderStatus::Pending];
        yield 'with the bank' => [OrderStatus::Processing];
        yield 'not paid' => [OrderStatus::PaymentFailed];
    }

    public function anUnansweredRefundLeavesTheOrderPaid(): void
    {
        $gateway = Understudy::for(PaymentGateway::class);
        when(static fn () => $gateway->refund(Arg::any(), Arg::any()))->throws(new GatewayUnavailableException(message: 'down'));
        $events = Understudy::for(EventDispatcherInterface::class);

        try {
            $this->refund(status: OrderStatus::Paid, gateway: $gateway, events: $events);
            Assert::fail(message: 'The operator must learn that the bank did not answer');
        } catch (GatewayUnavailableException) {
        }
        verify(static fn () => $events->dispatch(Arg::any()), never: true);
    }

    private function refund(OrderStatus $status, PaymentGateway $gateway, EventDispatcherInterface $events): void
    {
        $order = Order::restore(id: new OrderId(value: 'order-1'), customerId: new CustomerId(value: 'c-1'), amount: new Amount(cents: 1999), status: $status);
        new RefundPaymentHandler(ordering: OrderingApis::over($order), gateway: $gateway, events: $events)
            ->handle(command: new RefundPaymentCommand(orderId: new OrderId(value: 'order-1')));
    }
}
