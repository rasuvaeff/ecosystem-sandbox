<?php

declare(strict_types=1);

namespace App\Endpoint\Rest\Analytics\ShowReport;

use App\Application\Analytics\GetAnalyticsReport\GetAnalyticsReportHandler;
use App\Domain\Marketing\CheckoutConversion;
use App\Endpoint\Rest\Analytics\ShowReport\Data\AnalyticsReportResult;
use App\Endpoint\Rest\Shared\ResponseFactory\ResponseFactory;
use OpenApi\Attributes as OA;
use Psr\Http\Message\ResponseInterface;

final readonly class Action
{
    public function __construct(
        private GetAnalyticsReportHandler $report,
        private ResponseFactory $responseFactory,
    ) {}

    #[OA\Get(
        path: '/api/v1/analytics',
        operationId: 'analytics.show',
        summary: 'Payment results as ClickHouse holds them; available is false without ClickHouse',
        responses: [
            new OA\Response(
                response: 200,
                description: 'Totals and the latest events',
                content: [
                    new OA\MediaType(
                        mediaType: 'application/json',
                        schema: new OA\Schema(
                            required: ['available', 'grafana', 'error', 'totals', 'recent', 'excluded', 'campaigns', 'experiment'],
                            properties: [
                                new OA\Property(
                                    property: 'available',
                                    type: 'boolean',
                                ),
                                new OA\Property(
                                    property: 'grafana',
                                    type: 'boolean',
                                ),
                                new OA\Property(
                                    property: 'error',
                                    type: ['string', 'null'],
                                ),
                                new OA\Property(
                                    property: 'totals',
                                    type: 'array',
                                    items: new OA\Items(
                                        type: 'object',
                                    ),
                                ),
                                new OA\Property(
                                    property: 'recent',
                                    type: 'array',
                                    items: new OA\Items(
                                        type: 'object',
                                    ),
                                ),
                                new OA\Property(
                                    property: 'excluded',
                                    description: 'Orders not placed from the shop page (generated or scripted), left out of totals and recent',
                                    required: ['orders', 'amountCents'],
                                    properties: [
                                        new OA\Property(
                                            property: 'orders',
                                            type: 'integer',
                                            minimum: 0,
                                        ),
                                        new OA\Property(
                                            property: 'amountCents',
                                            type: 'integer',
                                            minimum: 0,
                                        ),
                                    ],
                                    type: 'object',
                                    additionalProperties: false,
                                ),
                                new OA\Property(
                                    property: 'experiment',
                                    description: 'The pay-button A/B test: numbers and verdicts from ClickHouse, pending from the outbox',
                                    required: ['name', 'pending', 'attributionSeconds', 'refundSeconds', 'capCents', 'variants', 'verdicts'],
                                    properties: [
                                        new OA\Property(
                                            property: 'name',
                                            type: 'string',
                                        ),
                                        new OA\Property(
                                            property: 'pending',
                                            type: 'integer',
                                            minimum: 0,
                                        ),
                                        new OA\Property(
                                            property: 'attributionSeconds',
                                            type: 'integer',
                                            minimum: 1,
                                        ),
                                        new OA\Property(
                                            property: 'refundSeconds',
                                            type: 'integer',
                                            minimum: 0,
                                        ),
                                        new OA\Property(
                                            property: 'capCents',
                                            description: 'One visitor counts for the sums up to this much',
                                            type: 'integer',
                                            minimum: 1,
                                        ),
                                        new OA\Property(
                                            property: 'variants',
                                            description: 'participants, converted and the sums are about the same visitors: those whose time to order and to return an order is over; assigned is everybody',
                                            type: 'array',
                                            items: new OA\Items(
                                                required: ['variant', 'assigned', 'participants', 'converted', 'grossCents', 'refundsCents', 'netCents'],
                                                properties: [
                                                    new OA\Property(
                                                        property: 'variant',
                                                        type: 'string',
                                                    ),
                                                    new OA\Property(
                                                        property: 'assigned',
                                                        type: 'integer',
                                                        minimum: 0,
                                                    ),
                                                    new OA\Property(
                                                        property: 'participants',
                                                        type: 'integer',
                                                        minimum: 0,
                                                    ),
                                                    new OA\Property(
                                                        property: 'converted',
                                                        type: 'integer',
                                                        minimum: 0,
                                                    ),
                                                    new OA\Property(
                                                        property: 'grossCents',
                                                        type: 'integer',
                                                        minimum: 0,
                                                    ),
                                                    new OA\Property(
                                                        property: 'refundsCents',
                                                        type: 'integer',
                                                        minimum: 0,
                                                    ),
                                                    new OA\Property(
                                                        property: 'netCents',
                                                        type: 'integer',
                                                    ),
                                                ],
                                                type: 'object',
                                                additionalProperties: false,
                                            ),
                                        ),
                                        new OA\Property(
                                            property: 'verdicts',
                                            description: 'Every variant against the control, once per metric; empty when a variant has no weight',
                                            type: 'array',
                                            items: new OA\Items(
                                                required: ['metric', 'variant', 'outcome', 'reason', 'lower', 'upper'],
                                                properties: [
                                                    new OA\Property(
                                                        property: 'metric',
                                                        type: 'string',
                                                        enum: ['checkout', 'net_revenue'],
                                                    ),
                                                    new OA\Property(
                                                        property: 'variant',
                                                        type: 'string',
                                                    ),
                                                    new OA\Property(
                                                        property: 'outcome',
                                                        type: 'string',
                                                        enum: ['better_than_control', 'worse_than_control', 'no_decision_yet', 'sample_ratio_mismatch'],
                                                    ),
                                                    new OA\Property(
                                                        property: 'reason',
                                                        type: ['string', 'null'],
                                                        enum: ['not_enough_data', 'interval_covers_zero', 'data_problem', 'metric_does_not_decide', null],
                                                    ),
                                                    new OA\Property(
                                                        property: 'lower',
                                                        type: ['number', 'null'],
                                                    ),
                                                    new OA\Property(
                                                        property: 'upper',
                                                        type: ['number', 'null'],
                                                    ),
                                                ],
                                                type: 'object',
                                                additionalProperties: false,
                                            ),
                                        ),
                                    ],
                                    type: 'object',
                                    additionalProperties: false,
                                ),
                                new OA\Property(
                                    property: 'campaigns',
                                    description: 'Shop-page orders by the campaign yii3-utm attributed them to (PostgreSQL)',
                                    type: 'array',
                                    items: new OA\Items(
                                        required: ['channel', 'source', 'medium', 'campaign', 'orders', 'paidOrders', 'paidAmountCents'],
                                        properties: [
                                            new OA\Property(
                                                property: 'channel',
                                                ref: '#/components/schemas/UtmChannel',
                                            ),
                                            new OA\Property(
                                                property: 'source',
                                                type: ['string', 'null'],
                                            ),
                                            new OA\Property(
                                                property: 'medium',
                                                type: ['string', 'null'],
                                            ),
                                            new OA\Property(
                                                property: 'campaign',
                                                type: ['string', 'null'],
                                            ),
                                            new OA\Property(
                                                property: 'orders',
                                                type: 'integer',
                                                minimum: 0,
                                            ),
                                            new OA\Property(
                                                property: 'paidOrders',
                                                type: 'integer',
                                                minimum: 0,
                                            ),
                                            new OA\Property(
                                                property: 'paidAmountCents',
                                                type: 'integer',
                                                minimum: 0,
                                            ),
                                        ],
                                        type: 'object',
                                        additionalProperties: false,
                                    ),
                                ),
                            ],
                            type: 'object',
                            additionalProperties: false,
                        ),
                    ),
                ],
            ),
        ],
    )]
    public function __invoke(): ResponseInterface
    {
        return $this->responseFactory->success(data: new AnalyticsReportResult(report: $this->report->handle(experiment: CheckoutConversion::EXPERIMENT)));
    }
}
