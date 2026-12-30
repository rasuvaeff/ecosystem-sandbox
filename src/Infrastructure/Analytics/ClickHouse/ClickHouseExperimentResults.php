<?php

declare(strict_types=1);

namespace App\Infrastructure\Analytics\ClickHouse;

use App\Application\Analytics\GetAnalyticsReport\ExperimentResults;
use App\Domain\Marketing\CheckoutConversion;
use App\Domain\Ordering\Amount;
use App\Domain\Shared\TableNames;
use Psr\Clock\ClockInterface;
use Rasuvaeff\AbTesting\AbTesting;
use Rasuvaeff\AbTesting\ClickHouse\AnalyticsSchema;
use Rasuvaeff\AbTesting\ClickHouse\ResultsReader;
use Rasuvaeff\AbTesting\Stats\Report;
use Rasuvaeff\AbTesting\Stats\TestPlan;
use Rasuvaeff\Duration\Duration;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Query\Query;

/**
 * The pay-button A/B test: the numbers come from ab-testing-clickhouse, the
 * verdict from ab-testing-stats.
 *
 * @psalm-import-type Verdict from ExperimentResults
 */
final readonly class ClickHouseExperimentResults implements ExperimentResults
{
    private const string NET_REVENUE = 'net_revenue';

    /**
     * What one visitor brings counts up to this sum: a single wholesale order
     * must not decide the test.
     */
    private const int CAP_CENTS = 50_000;

    public function __construct(
        private ResultsReader $reader,
        private AbTesting $abTesting,
        private ConnectionInterface $db,
        private ClockInterface $clock,
        private Duration $attributionWindow,
        private Duration $refundWindow,
    ) {}

    public function results(string $experiment): array
    {
        $definition = $this->abTesting->experiments()->get($experiment);
        // One moment and one set of visitors for the whole row: those whose
        // time to order and to return the order is over. The orders are read
        // as they stood when the time to return began.
        $now = $this->clock->now();
        $orders = $this->reader->conversions(
            experiment: $definition,
            goal: CheckoutConversion::GOAL,
            attributionWindow: $this->attributionWindow,
            asOf: $now->modify(sprintf('-%d seconds', (int) $this->refundWindow->toSeconds())),
        );
        $revenue = $this->reader->revenue(
            experiment: $definition,
            goal: CheckoutConversion::GOAL,
            currency: Amount::CURRENCY,
            attributionWindow: $this->attributionWindow,
            refundWindow: $this->refundWindow,
            capPerParticipant: self::CAP_CENTS,
            asOf: $now,
        );

        $variants = [];
        foreach ($orders->variants as $name => $row) {
            $money = $revenue->variants[$name];
            $variants[] = [
                'variant' => $row->variant,
                // everybody up to now, those whose time is not over included
                'assigned' => $money->assigned,
                'participants' => $row->participants,
                'converted' => $row->converted,
                'grossCents' => $money->gross,
                'refundsCents' => $money->refunds,
                'netCents' => $money->net,
            ];
        }
        if (min($definition->variants) === 0) {
            return ['variants' => $variants, 'verdicts' => []];
        }

        // Written down before the start: three visitors of ten order today,
        // and a change by a tenth of that is worth finding.
        $plan = TestPlan::forConversion(
            control: $definition->fallbackVariant,
            weights: $definition->variants,
            decidingMetrics: [CheckoutConversion::GOAL, self::NET_REVENUE],
            baselineRate: 0.3,
            minimalLift: 0.1,
        );

        return ['variants' => $variants, 'verdicts' => [
            ...$this->verdicts(report: $orders->verdict(plan: $plan, metric: CheckoutConversion::GOAL)),
            ...$this->verdicts(report: $revenue->verdict(plan: $plan, metric: self::NET_REVENUE)),
        ]];
    }

    public function terms(): array
    {
        return [
            'attributionSeconds' => (int) $this->attributionWindow->toSeconds(),
            'refundSeconds' => (int) $this->refundWindow->toSeconds(),
            'capCents' => self::CAP_CENTS,
        ];
    }

    public function pendingEvents(): int
    {
        return (int) new Query(db: $this->db)
            ->from(tables: TableNames::OUTBOX)
            ->where(condition: ['type' => array_keys(new AnalyticsSchema()->routes()), 'status' => 'pending'])
            ->count();
    }

    /**
     * @return list<Verdict>
     */
    private function verdicts(Report $report): array
    {
        $verdicts = [];
        foreach ($report->comparisons as $comparison) {
            $verdicts[] = [
                'metric' => $report->metric,
                'variant' => $comparison->variant,
                'outcome' => $comparison->outcome->value,
                'reason' => $comparison->reason?->value,
                'lower' => $comparison->difference?->lower,
                'upper' => $comparison->difference?->upper,
            ];
        }

        return $verdicts;
    }
}
