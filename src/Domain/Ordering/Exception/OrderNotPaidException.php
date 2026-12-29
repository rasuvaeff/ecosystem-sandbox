<?php

declare(strict_types=1);

namespace App\Domain\Ordering\Exception;

use App\Domain\Ordering\OrderId;
use App\Domain\Ordering\OrderStatus;
use App\Domain\Shared\Exception\DomainException;

final class OrderNotPaidException extends DomainException
{
    public function __construct(
        public readonly OrderId $orderId,
        public readonly OrderStatus $status,
    ) {
        parent::__construct(message: 'Only a paid order can be refunded, this one is ' . $status->value);
    }
}
