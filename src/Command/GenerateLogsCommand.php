<?php

declare(strict_types=1);

namespace App\Command;

use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand(name: 'app:generate-logs', description: 'Append demo records through the Symfony logger.')]
final readonly class GenerateLogsCommand
{
    public function __construct(
        private LoggerInterface $logger,
        #[Autowire('%kernel.logs_dir%/%kernel.environment%.log')]
        private string $logPath,
    ) {
    }

    public function __invoke(
        OutputInterface $output,
        #[Option(description: 'Number of demo records to append.')]
        int $count = 600,
    ): int {
        if ($count < 1) {
            $output->writeln('The count must be at least 1.');

            return Command::INVALID;
        }

        for ($record = 1; $record <= $count; ++$record) {
            $type = $record % 12;
            match ($type) {
                11 => $this->logger->warning('Payment service responded slowly.', ['duration_ms' => 850, 'service' => 'payments']),
                0 => $this->logger->error('Payment failed.', ['order_id' => $record - 1, 'exception' => new \RuntimeException('Payment service unavailable.')]),
                default => $this->logger->info('Order processed.', ['order_id' => $record, 'duration_ms' => 20 + $type]),
            };
        }
        $output->writeln(\sprintf('Appended %d demo records to %s', $count, $this->logPath), OutputInterface::OUTPUT_RAW);

        return Command::SUCCESS;
    }
}
