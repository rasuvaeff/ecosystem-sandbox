<?php

declare(strict_types=1);

namespace App\Endpoint\Rest\Marketing\ShowExperiment;

use App\Domain\Marketing\CheckoutConversion;
use App\Domain\Shared\Transaction\TransactionManager;
use App\Endpoint\Rest\Marketing\ShowExperiment\Data\ExposureResult;
use App\Endpoint\Rest\Shared\ResponseFactory\ResponseFactory;
use OpenApi\Attributes as OA;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Rasuvaeff\AbTesting\AssignmentSource;
use Rasuvaeff\AbTesting\Event\ExposureEvent;
use Rasuvaeff\AbTesting\Web\Experiments;
use Rasuvaeff\AbTesting\Web\ReceiptCodec;

/**
 * The shop page's A/B test: which pay button this visitor sees. Showing the
 * button is the exposure; its signed receipt comes back with the checkout,
 * which records the order against the variant actually seen.
 */
final readonly class Action
{
    public function __construct(
        private TransactionManager $transactions,
        private ReceiptCodec $receipts,
        private ResponseFactory $responseFactory,
    ) {}

    #[OA\Get(path: '/api/v1/experiments/checkout-button', operationId: 'experiment.checkoutButton', description: 'Sets the signed ab_id visitor cookie and the signed ab_variants sticky cookie. Every call records an exposure in the outbox.', summary: 'The pay-button variant for this visitor, with the exposure recorded', responses: [
        new OA\Response(
            response: 200,
            description: 'The assigned variant and a signed exposure receipt',
            content: [
                new OA\MediaType(
                    mediaType: 'application/json',
                    schema: new OA\Schema(
                        required: ['experiment', 'variant', 'reason', 'sticky', 'receipt'],
                        properties: [
                            new OA\Property(
                                property: 'experiment',
                                type: 'string',
                            ),
                            new OA\Property(
                                property: 'variant',
                                type: 'string',
                                enum: ['control', 'green'],
                            ),
                            new OA\Property(
                                property: 'reason',
                                type: 'string',
                                enum: ['assigned', 'forced', 'fallback_disabled', 'fallback_targeting_mismatch', 'fallback_no_subject'],
                            ),
                            new OA\Property(
                                property: 'sticky',
                                type: 'boolean',
                            ),
                            new OA\Property(
                                property: 'receipt',
                                type: ['string', 'null'],
                            ),
                        ],
                        type: 'object',
                        additionalProperties: false,
                    ),
                ),
            ],
        ),
    ])]
    public function __invoke(ServerRequestInterface $request): ResponseInterface
    {
        $experiments = Experiments::of($request);
        $assignment = $experiments->assign(experiment: CheckoutConversion::EXPERIMENT);
        // The outbox refuses a write outside a transaction.
        $exposure = $this->transactions->execute(
            operation: static fn (): ?ExposureEvent => $experiments->expose(assignment: $assignment),
        );

        return $this->responseFactory->success(
            data: new ExposureResult(
                experiment: $assignment->experiment,
                variant: $assignment->variant,
                reason: $assignment->reason->value,
                sticky: $assignment->source !== AssignmentSource::Computed,
                receipt: $exposure instanceof ExposureEvent ? $this->receipts->encode($exposure->receipt()) : null,
            ),
            headers: ['Cache-Control' => 'no-store'],
        );
    }
}
