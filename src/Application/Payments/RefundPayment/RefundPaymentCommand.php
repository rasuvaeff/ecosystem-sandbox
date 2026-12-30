<?php

declare(strict_types=1);

namespace App\Application\Payments\RefundPayment;

use App\Domain\Ordering\OrderId;

final readonly class RefundPaymentCommand
{
    public function __construct(public OrderId $orderId) {}
}
