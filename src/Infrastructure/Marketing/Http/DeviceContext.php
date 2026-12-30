<?php

declare(strict_types=1);

namespace App\Infrastructure\Marketing\Http;

use Psr\Http\Message\ServerRequestInterface;
use Rasuvaeff\AbTesting\AssignmentContext;
use Rasuvaeff\AbTesting\Web\ContextProvider;

/**
 * What an experiment can be targeted by, and an event split by: the device.
 * The operator writes the rule without a deployment:
 * ./yii ab-testing:target checkout-button '{"type":"attribute","attribute":"device","value":"phone"}'
 */
final readonly class DeviceContext implements ContextProvider
{
    public const string DEVICE = 'device';

    public function getContext(ServerRequestInterface $request): AssignmentContext
    {
        return new AssignmentContext(attributes: [
            // What the browser says of itself: Mobile stands for a phone.
            self::DEVICE => str_contains($request->getHeaderLine('User-Agent'), needle: 'Mobile') ? 'phone' : 'desktop',
        ]);
    }
}
