<?php

declare(strict_types=1);

namespace App\Application\Ordering;

use App\Application\Ordering\GetOrder\GetOrderHandler;
use App\Application\Ordering\GetOrder\GetOrderQuery;
use App\Application\Ordering\GetOrder\OrderView;
use App\Application\Ordering\GetOrderTimeline\GetOrderTimelineHandler;
use App\Application\Ordering\GetOrderTimeline\GetOrderTimelineQuery;
use App\Application\Ordering\ListOrders\ListOrdersHandler;
use App\Application\Ordering\ListOrders\ListOrdersQuery;
use App\Domain\Ordering\Exception\OrderNotFoundException;
use App\Domain\Ordering\OrderId;
use App\Domain\Ordering\OrderTransition;
use App\Domain\Ordering\Policy\OrderPolicies;
use App\Domain\Ordering\Refusal\TransitionRefused;
use App\Domain\Ordering\TransitionRecord;
use App\Domain\Shared\Refusal\Refusal;
use Rasuvaeff\Result\Result;

/**
 * What Ordering lets the other contexts ask: reads only, in the values
 * Ordering publishes (OrderView, TransitionRecord), never the aggregate. A
 * context that needs an order goes through here; deptrac-contexts.yaml
 * refuses any other way in. Ordering's own endpoints call the handlers.
 */
final readonly class OrderingApi
{
    public function __construct(
        private GetOrderHandler $order,
        private ListOrdersHandler $list,
        private GetOrderTimelineHandler $timeline,
    ) {}

    /**
     * @throws OrderNotFoundException
     */
    public function order(OrderId $orderId): OrderView
    {
        return $this->order->handle(query: new GetOrderQuery(orderId: $orderId));
    }

    /**
     * Whether the money of the order may go back: the order when it is paid,
     * the refusal otherwise — an order refunded before included. The rule is
     * Ordering's; who asks only reads the answer.
     *
     * @throws OrderNotFoundException
     *
     * @return Result<OrderView, Refusal>
     */
    #[\NoDiscard('A refused refund is a value; ignoring it loses the refusal')]
    public function refundable(OrderId $orderId): Result
    {
        $order = $this->order(orderId: $orderId);
        if (!$order->satisfies(policy: OrderPolicies::canTake(transition: OrderTransition::Refund))) {
            return Result::err($this->refundRefused(order: $order));
        }

        return Result::ok($order);
    }

    /** Other contexts get a refusal, not Ordering's own type of it. */
    private function refundRefused(OrderView $order): Refusal
    {
        return new TransitionRefused(orderId: $order->orderId, transition: OrderTransition::Refund, status: $order->status);
    }

    /**
     * @return list<OrderView>
     */
    public function orders(ListOrdersQuery $query): array
    {
        return $this->list->handle(query: $query);
    }

    /**
     * @throws OrderNotFoundException
     *
     * @return list<TransitionRecord>
     */
    public function timeline(OrderId $orderId): array
    {
        return $this->timeline->handle(query: new GetOrderTimelineQuery(orderId: $orderId));
    }
}
