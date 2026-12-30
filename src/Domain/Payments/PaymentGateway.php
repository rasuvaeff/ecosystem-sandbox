<?php

declare(strict_types=1);

namespace App\Domain\Payments;

use App\Domain\Ordering\OrderId;
use App\Domain\Payments\Exception\ChargeRejectedException;
use App\Domain\Payments\Exception\GatewayUnavailableException;
use App\Domain\Payments\Exception\RefundRefusedException;

interface PaymentGateway
{
    /**
     * @throws ChargeRejectedException the gateway refused the request itself; repeating it cannot help
     * @throws GatewayUnavailableException no answer within the budget; a later attempt may succeed
     */
    public function charge(Charge $charge): ChargeResult;

    /**
     * Asks the bank what became of the charge made under the key.
     *
     * @param non-empty-string $gatewayKey
     *
     * @throws GatewayUnavailableException
     */
    public function find(OrderId $orderId, string $gatewayKey): ChargeFinding;

    /**
     * Returns the whole charge. Repeating it under the same refund key
     * returns the money once.
     *
     * @param non-empty-string $refundKey
     *
     * @throws RefundRefusedException the bank will not return it; repeating cannot help
     * @throws GatewayUnavailableException no answer; asking again is safe
     */
    public function refund(Charge $charge, string $refundKey): void;
}
