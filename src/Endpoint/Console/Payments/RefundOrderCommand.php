<?php

declare(strict_types=1);

namespace App\Endpoint\Console\Payments;

use App\Application\Payments\RefundPayment\RefundPaymentCommand;
use App\Application\Payments\RefundPayment\RefundPaymentHandler;
use App\Domain\Ordering\OrderId;
use App\Domain\Shared\Exception\DomainException;
use App\Domain\Shared\Refusal\Refusal;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'sandbox:orders:refund', description: 'Return the money of a paid order')]
final class RefundOrderCommand extends Command
{
    public function __construct(private readonly RefundPaymentHandler $refund)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument(name: 'order', mode: InputArgument::REQUIRED, description: 'Id of the order');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        /** @var string $orderId a required argument is always a string */
        $orderId = $input->getArgument('order');

        try {
            $refunded = $this->refund->handle(command: new RefundPaymentCommand(orderId: new OrderId(value: $orderId)));
        } catch (DomainException|\InvalidArgumentException $exception) {
            $output->writeln('<error>' . $exception->getMessage() . '</error>');

            return Command::FAILURE;
        }

        return $refunded->match(
            ok: static function (OrderId $refunded) use ($output): int {
                $output->writeln('refunded ' . $refunded->value);

                return Command::SUCCESS;
            },
            err: static function (Refusal $refusal) use ($output): int {
                $output->writeln('<error>' . $refusal->reason() . '</error>');

                return Command::FAILURE;
            },
        );
    }
}
