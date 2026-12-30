<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Ordering;

use App\Application\Ordering\GetOrder\OrderView;
use App\Domain\Ordering\Amount;
use App\Domain\Ordering\CustomerId;
use App\Domain\Ordering\Order;
use App\Domain\Ordering\OrderId;
use App\Domain\Ordering\OrderStatus;
use App\Domain\Ordering\OrderTransition;
use App\Domain\Ordering\Policy\OrderPolicies;
use Rasuvaeff\Specification\SpecificationBuilder;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;

/**
 * Each policy against each status, for the aggregate and for the view the
 * other contexts get: the two must answer alike.
 */
#[Test]
#[Covers(OrderPolicies::class)]
#[Covers(OrderView::class)]
final class OrderPoliciesTest
{
    #[DataProvider('statusProvider')]
    public function aTransitionStartsFromItsSource(OrderStatus $status): void
    {
        foreach (OrderTransition::cases() as $transition) {
            foreach ([$this->order($status), OrderView::of($this->order($status))] as $order) {
                Assert::same($order->satisfies(policy: OrderPolicies::canTake(transition: $transition)), $status === $transition->source());
            }
        }
    }

    #[DataProvider('statusProvider')]
    public function settledOpenAndPayableSplitTheStatuses(OrderStatus $status): void
    {
        $settled = \in_array($status, [OrderStatus::Paid, OrderStatus::PaymentFailed, OrderStatus::Refunded], strict: true);

        foreach ([$this->order($status), OrderView::of($this->order($status))] as $order) {
            Assert::same($order->satisfies(policy: OrderPolicies::settled()), $settled);
            Assert::same($order->satisfies(policy: OrderPolicies::open()), !$settled);
            Assert::same($order->satisfies(policy: OrderPolicies::payable()), $status === OrderStatus::Pending);
        }
    }

    #[DataProvider('columnProvider')]
    public function theViewAnswersByTheColumnsOfTheAggregate(string $column, string|int $value): void
    {
        $order = $this->order(OrderStatus::Paid);
        $same = SpecificationBuilder::create()->whereEqual(column: $column, value: $value)->build();

        Assert::true($order->satisfies(policy: $same));
        Assert::true(OrderView::of($order)->satisfies(policy: $same));
    }

    public static function columnProvider(): iterable
    {
        yield 'id' => ['id', 'order-1'];
        yield 'customer' => ['customer_id', 'c-1'];
        yield 'amount' => ['amount_cents', 1999];
        yield 'status' => ['status', 'paid'];
    }

    public static function statusProvider(): iterable
    {
        foreach (OrderStatus::cases() as $status) {
            yield $status->value => [$status];
        }
    }

    private function order(OrderStatus $status): Order
    {
        return Order::restore(id: new OrderId(value: 'order-1'), customerId: new CustomerId(value: 'c-1'), amount: new Amount(cents: 1999), status: $status);
    }
}
