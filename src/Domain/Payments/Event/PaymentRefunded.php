<?php

declare(strict_types=1);

namespace App\Domain\Payments\Event;

use App\Domain\Ordering\OrderId;
use App\Domain\Shared\Event\DomainEvent;

/**
 * The bank has returned the money of a paid order.
 */
final readonly class PaymentRefunded implements DomainEvent
{
    /**
     * @param non-empty-string $refundKey identifies the refund, so asking for it twice moves the order once
     */
    public function __construct(
        public OrderId $orderId,
        public string $refundKey,
    ) {}
}
