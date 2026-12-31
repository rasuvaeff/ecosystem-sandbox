<?php

declare(strict_types=1);

namespace App\Domain\Marketing;

use App\Domain\Ordering\OrderId;

/**
 * The pay-button A/B test: the button is shown, a placed order is the goal.
 * The checkout credits it, a refund takes the money off, the analytics
 * report judges it.
 */
final class CheckoutConversion
{
    public const string EXPERIMENT = 'checkout-button';
    public const string GOAL = 'checkout';

    /**
     * What names the order in the events and in the attribution journal, and
     * ties it to its refund. Hashed, because an order id may hold any
     * character, be blank, and be longer than a key can.
     *
     * @return non-empty-string
     */
    public static function keyOf(OrderId $orderId): string
    {
        return hash(algo: 'sha256', data: $orderId->value);
    }
}
