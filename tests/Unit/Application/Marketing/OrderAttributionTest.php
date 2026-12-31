<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\Marketing;

use App\Application\Marketing\CheckoutTouchpoints;
use App\Application\Marketing\Event\CreditOrderToMarketing;
use App\Application\Marketing\GetAttribution\GetAttributionHandler;
use App\Application\Marketing\GetAttribution\GetAttributionQuery;
use App\Domain\Marketing\CheckoutConversion;
use App\Domain\Marketing\Event\CheckoutAttributed;
use App\Domain\Ordering\Amount;
use App\Domain\Ordering\CustomerId;
use App\Domain\Ordering\Event\OrderPlaced;
use App\Domain\Ordering\OrderId;
use Psr\EventDispatcher\EventDispatcherInterface;
use Rasuvaeff\AbTesting\AbTesting;
use Rasuvaeff\AbTesting\ConfigExperimentProvider;
use Rasuvaeff\AbTesting\Outbox\OutboxTracker;
use Rasuvaeff\Outbox\InMemoryStorage;
use Rasuvaeff\Outbox\Outbox;
use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\Property;
use Rasuvaeff\Yii3Utm\ClickIds;
use Rasuvaeff\Yii3Utm\DefaultChannelResolver;
use Rasuvaeff\Yii3Utm\InMemoryUtmAttributionRepository;
use Rasuvaeff\Yii3Utm\Referrer;
use Rasuvaeff\Yii3Utm\UtmAttributionService;
use Rasuvaeff\Yii3Utm\UtmParameters;
use Rasuvaeff\Yii3Utm\UtmTouchpoint;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;
use Yiisoft\Test\Support\Clock\StaticClock;

#[Test]
#[Covers(CreditOrderToMarketing::class)]
#[Covers(GetAttributionHandler::class)]
#[Covers(CheckoutConversion::class)]
final class OrderAttributionTest
{
    /**
     * An id the journal cannot hold must not refuse the order: a campaign
     * link would turn a sale into a 400.
     */
    #[Property(runs: 100)]
    public function anOrderWithAnyIdIsCreditedToItsCampaign(string $orderId): void
    {
        $journal = new InMemoryUtmAttributionRepository(clock: $this->clock());
        $id = new OrderId(value: $orderId);

        $this->place(id: $id, journal: $journal, utm: new UtmParameters(source: 'newsletter', medium: 'email'));

        $rows = $this->rows(id: $id, journal: $journal);
        Assert::same(array_column($rows, column_key: 'source'), ['newsletter']);
        Assert::same(array_column($rows, column_key: 'channel'), ['email']);
    }

    /** @return array<string, ArbitraryInterface> */
    public static function anOrderWithAnyIdIsCreditedToItsCampaignGenerators(): array
    {
        return ['orderId' => Gen::stringOf(minLength: 1, maxLength: OrderId::MAX_LENGTH)];
    }

    public static function anOrderWithAnyIdIsCreditedToItsCampaignExamples(): iterable
    {
        yield 'blank' => [' '];
        yield 'a line break' => ["\n"];
        yield '64 characters of 4 bytes' => [str_repeat(string: '🛒', times: OrderId::MAX_LENGTH)];
    }

    public function theOrderShowsEveryTouchInFull(): void
    {
        $journal = new InMemoryUtmAttributionRepository(clock: $this->clock());
        $id = new OrderId(value: 'order-1');
        $this->place(
            id: $id,
            journal: $journal,
            utm: new UtmParameters(source: 'google', medium: 'cpc', campaign: 'spring'),
            clickIds: ClickIds::fromArray(['gclid' => 'click-1']),
            referrer: Referrer::of(sanitizedUrl: 'https://www.google.com/search'),
            landingPage: '/checkout',
        );
        $this->place(id: $id, journal: $journal, utm: new UtmParameters(source: 'newsletter'));

        $rows = $this->rows(id: $id, journal: $journal);

        Assert::same(array_map(static fn (array $row): array => [...$row, 'clickIds' => json_encode($row['clickIds'], flags: JSON_THROW_ON_ERROR)], $rows), [
            ['channel' => 'paid', 'source' => 'google', 'medium' => 'cpc', 'campaign' => 'spring', 'clickIds' => '{"gclid":"click-1"}', 'referrerHost' => 'www.google.com', 'landingPage' => '/checkout'],
            ['channel' => 'other', 'source' => 'newsletter', 'medium' => null, 'campaign' => null, 'clickIds' => '{}', 'referrerHost' => null, 'landingPage' => null],
        ]);
    }

    public function theCreditIsAnnouncedAndKeyedByTheOrder(): void
    {
        $journal = new InMemoryUtmAttributionRepository(clock: $this->clock());
        $id = new OrderId(value: 'order-1');

        $events = $this->place(id: $id, journal: $journal, utm: new UtmParameters(source: 'newsletter', medium: 'email', campaign: 'spring'));

        Assert::equals($events, [new CheckoutAttributed(orderId: $id, channel: 'email', source: 'newsletter', medium: 'email', campaign: 'spring')]);
        Assert::same($journal->findLast(CheckoutConversion::keyOf(orderId: $id))?->attribution()->eventId, 'checkout:' . CheckoutConversion::keyOf(orderId: $id));
    }

    /** @return list<object> the events the credit dispatched */
    private function place(OrderId $id, InMemoryUtmAttributionRepository $journal, UtmParameters $utm, ?ClickIds $clickIds = null, ?Referrer $referrer = null, ?string $landingPage = null): array
    {
        $touchpoints = new CheckoutTouchpoints();
        $touchpoints->remember(touchpoint: UtmTouchpoint::of(utm: $utm, occurredAt: $this->clock()->now(), clickIds: $clickIds, referrer: $referrer, landingPage: $landingPage), receipt: null);
        $events = new class implements EventDispatcherInterface {
            /** @var list<object> */
            public array $dispatched = [];

            #[\Override]
            public function dispatch(object $event): object
            {
                $this->dispatched[] = $event;

                return $event;
            }
        };
        new CreditOrderToMarketing(
            touchpoints: $touchpoints,
            attribution: new UtmAttributionService(repository: $journal),
            abTesting: new AbTesting(
                experiments: new ConfigExperimentProvider([]),
                tracker: new OutboxTracker(new Outbox(storage: new InMemoryStorage(), clock: $this->clock())),
                clock: $this->clock(),
            ),
            channels: new DefaultChannelResolver(),
            events: $events,
        )(new OrderPlaced(orderId: $id, customerId: new CustomerId(value: 'c-1'), amount: new Amount(cents: 1999)));

        return $events->dispatched;
    }

    /** @return list<array<string, mixed>> */
    private function rows(OrderId $id, InMemoryUtmAttributionRepository $journal): array
    {
        // A touch without a referrer must not read a property of null.
        set_error_handler(static fn (int $level, string $message): never => throw new \ErrorException(message: $message, severity: $level));

        try {
            return new GetAttributionHandler(attributions: $journal, channels: new DefaultChannelResolver())->handle(new GetAttributionQuery(orderId: $id));
        } finally {
            restore_error_handler();
        }
    }

    private function clock(): StaticClock
    {
        return new StaticClock(now: new \DateTimeImmutable(datetime: '2026-12-31T12:00:00+00:00'));
    }
}
