<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\Marketing;

use App\Application\Marketing\CheckoutTouchpoints;
use App\Application\Marketing\Event\CreditOrderToMarketing;
use App\Application\Marketing\Event\TakeRefundOffMarketing;
use App\Domain\Marketing\CheckoutConversion;
use App\Domain\Ordering\Amount;
use App\Domain\Ordering\CustomerId;
use App\Domain\Ordering\Event\OrderPlaced;
use App\Domain\Ordering\Event\OrderStatusChanged;
use App\Domain\Ordering\OrderId;
use App\Domain\Ordering\OrderTransition;
use Psr\EventDispatcher\EventDispatcherInterface;
use Rasuvaeff\AbTesting\AbTesting;
use Rasuvaeff\AbTesting\ConfigExperimentProvider;
use Rasuvaeff\AbTesting\Event\AssignmentReceipt;
use Rasuvaeff\AbTesting\Event\EventType;
use Rasuvaeff\AbTesting\Event\ExposureEvent;
use Rasuvaeff\AbTesting\Outbox\OutboxTracker;
use Rasuvaeff\Outbox\InMemoryStorage;
use Rasuvaeff\Outbox\Outbox;
use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\Property;
use Rasuvaeff\Understudy\Understudy;
use Rasuvaeff\Yii3Utm\ChannelResolver;
use Rasuvaeff\Yii3Utm\UtmAttributionRepository;
use Rasuvaeff\Yii3Utm\UtmAttributionService;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;
use Yiisoft\Test\Support\Clock\StaticClock;

/**
 * An order and its refund as the A/B report reads them: messages of the
 * outbox, tied by one key.
 */
#[Test]
#[Covers(CreditOrderToMarketing::class)]
#[Covers(TakeRefundOffMarketing::class)]
#[Covers(CheckoutConversion::class)]
#[Covers(CheckoutTouchpoints::class)]
final class OrderInTheAbTestTest
{
    private InMemoryStorage $storage;

    private AbTesting $abTesting;

    #[BeforeTest]
    public function setUp(): void
    {
        $clock = new StaticClock(now: new \DateTimeImmutable(datetime: '2026-12-30T12:00:00+00:00'));
        $this->storage = new InMemoryStorage();
        $this->abTesting = new AbTesting(
            experiments: new ConfigExperimentProvider([
                CheckoutConversion::EXPERIMENT => ['variants' => ['control' => 0, 'green' => 100], 'fallbackVariant' => 'control'],
            ]),
            tracker: new OutboxTracker(new Outbox(storage: $this->storage, clock: $clock)),
            clock: $clock,
        );
    }

    /**
     * An order id is any 64 characters, more bytes than a key of an event may
     * have: the order must still be placed, credited and refunded.
     */
    #[Property(runs: 100)]
    public function anOrderAndItsRefundShareAKey(string $orderId, int $cents): void
    {
        $this->setUp();
        $id = new OrderId(value: $orderId);
        $amount = new Amount(cents: $cents);

        $this->place(id: $id, amount: $amount, receipt: $this->receipt());
        new TakeRefundOffMarketing(abTesting: $this->abTesting)($this->changed(id: $id, amount: $amount, transition: OrderTransition::Refund));

        [$order, $refund] = [$this->payloads(type: EventType::Conversion), $this->payloads(type: EventType::Refund)];
        Assert::same(count($order), expected: 1);
        Assert::same(count($refund), expected: 1);
        Assert::same([$order[0]['variant'], $order[0]['goal'], $order[0]['value_minor'], $order[0]['currency']], ['green', 'checkout', $cents, 'USD']);
        Assert::same([$refund[0]['conversion_key'], $refund[0]['value_minor'], $refund[0]['currency']], [$order[0]['conversion_key'], $cents, 'USD']);
    }

    /** @return array<string, ArbitraryInterface> */
    public static function anOrderAndItsRefundShareAKeyGenerators(): array
    {
        return [
            'orderId' => Gen::stringOf(minLength: 1, maxLength: OrderId::MAX_LENGTH),
            'cents' => Gen::intBetween(Amount::MIN_CENTS, Amount::MAX_CENTS),
        ];
    }

    public static function anOrderAndItsRefundShareAKeyExamples(): iterable
    {
        yield '64 characters of 4 bytes' => [str_repeat(string: '🛒', times: OrderId::MAX_LENGTH), 1999];
    }

    public function anOrderWithoutAReceiptIsNobodysConversion(): void
    {
        $this->place(id: new OrderId(value: 'order-1'), amount: new Amount(cents: 1999), receipt: null);

        Assert::same($this->payloads(type: EventType::Conversion), []);
    }

    public function onlyARefundIsTakenOff(): void
    {
        $listener = new TakeRefundOffMarketing(abTesting: $this->abTesting);
        foreach (OrderTransition::cases() as $transition) {
            if ($transition !== OrderTransition::Refund) {
                $listener($this->changed(id: new OrderId(value: 'order-1'), amount: new Amount(cents: 1999), transition: $transition));
            }
        }

        Assert::same($this->payloads(type: EventType::Refund), []);
    }

    private function place(OrderId $id, Amount $amount, ?AssignmentReceipt $receipt): void
    {
        $touchpoints = new CheckoutTouchpoints();
        $touchpoints->remember(touchpoint: null, receipt: $receipt);
        new CreditOrderToMarketing(
            touchpoints: $touchpoints,
            attribution: new UtmAttributionService(repository: Understudy::for(UtmAttributionRepository::class)),
            abTesting: $this->abTesting,
            channels: Understudy::for(ChannelResolver::class),
            events: Understudy::for(EventDispatcherInterface::class),
        )(new OrderPlaced(orderId: $id, customerId: new CustomerId(value: 'c-1'), amount: $amount));
    }

    private function receipt(): AssignmentReceipt
    {
        $exposure = $this->abTesting->expose($this->abTesting->assign(CheckoutConversion::EXPERIMENT, subjectId: 'visitor-1'));
        \assert($exposure instanceof ExposureEvent);

        return $exposure->receipt();
    }

    private function changed(OrderId $id, Amount $amount, OrderTransition $transition): OrderStatusChanged
    {
        return new OrderStatusChanged(orderId: $id, amount: $amount, transition: $transition, from: $transition->source(), to: $transition->target());
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function payloads(EventType $type): array
    {
        $payloads = [];
        foreach ($this->storage->findPending() as $message) {
            if ($message->getType() === $type->value) {
                $payloads[] = (array) json_decode($message->getPayload(), associative: true, flags: JSON_THROW_ON_ERROR);
            }
        }

        return $payloads;
    }
}
