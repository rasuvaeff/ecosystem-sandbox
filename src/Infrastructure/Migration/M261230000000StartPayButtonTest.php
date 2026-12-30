<?php

declare(strict_types=1);

namespace App\Infrastructure\Migration;

use App\Domain\Marketing\CheckoutConversion;
use Rasuvaeff\AbTesting\Experiment;
use Rasuvaeff\Yii3AbTestingDb\DbExperimentRepository;
use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Db\Migration\MigrationInterface;

/**
 * The pay-button test starts with the shop: half of the visitors see the
 * regular button, half the green one. From then on the ab-testing:* commands
 * change it.
 */
final readonly class M261230000000StartPayButtonTest implements MigrationInterface
{
    public function __construct(private DbExperimentRepository $experiments) {}

    public function up(MigrationBuilder $b): void
    {
        $this->experiments->create(experiment: new Experiment(
            name: CheckoutConversion::EXPERIMENT,
            variants: ['control' => 50, 'green' => 50],
            fallbackVariant: 'control',
        ));
    }
}
