<?php

declare(strict_types=1);

namespace App\Application\Analytics\GetAnalyticsReport;

/**
 * @psalm-type VariantRow = array{variant: string, assigned: int, participants: int, converted: int, grossCents: int, refundsCents: int, netCents: int}
 * @psalm-type Verdict = array{metric: string, variant: string, outcome: string, reason: ?string, lower: ?float, upper: ?float}
 */
interface ExperimentResults
{
    /**
     * What every variant brought, and whether one of them is better than the
     * control. A visitor is counted once the time to order (and to return the
     * order) has passed. No verdicts once a variant has no weight: there is
     * nothing left to compare.
     *
     * @return array{variants: list<VariantRow>, verdicts: list<Verdict>}
     */
    public function results(string $experiment): array;

    /**
     * How long a visitor has to order, how long an order may come back, and
     * up to what sum one visitor counts.
     *
     * @return array{attributionSeconds: int, refundSeconds: int, capCents: int}
     */
    public function terms(): array;

    /** A/B events still waiting in the outbox for the exporter. */
    public function pendingEvents(): int;
}
