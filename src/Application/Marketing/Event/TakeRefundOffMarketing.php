<?php

declare(strict_types=1);

namespace App\Application\Marketing\Event;

use App\Domain\Marketing\CheckoutConversion;
use App\Domain\Ordering\Amount;
use App\Domain\Ordering\Event\OrderStatusChanged;
use App\Domain\Ordering\OrderStatus;
use Rasuvaeff\AbTesting\AbTesting;
use Rasuvaeff\AbTesting\Event\ConversionValue;

/**
 * Marketing's reaction to a refunded order, in the transaction that refunded
 * it: the A/B report takes the money off. Whether the order was part of a
 * test is not asked: the report finds the order by its key, or does not.
 */
final readonly class TakeRefundOffMarketing
{
    public function __construct(private AbTesting $abTesting) {}

    public function __invoke(OrderStatusChanged $event): void
    {
        if ($event->to !== OrderStatus::Refunded) {
            return;
        }
        $key = CheckoutConversion::keyOf(orderId: $event->orderId);
        // An order is refunded once and in full: its key is the refund's too.
        $this->abTesting->refund(
            conversionKey: $key,
            refundKey: $key,
            value: new ConversionValue(minor: $event->amount->cents, currency: Amount::CURRENCY),
        );
    }
}
