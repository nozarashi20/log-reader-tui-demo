<?php

declare(strict_types=1);

namespace App\Command;

use App\Log\LogReader;
use App\Log\LogReadPage;
use App\Tui\LogBrowser;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Output\StreamOutput;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Tui\Tui;

#[AsCommand(name: 'app:read-log', description: 'Browse Symfony development logs in the terminal.')]
final readonly class ReadLogCommand
{
    public function __construct(
        private LogReader $reader,
        #[Autowire('%kernel.logs_dir%/%kernel.environment%.log')]
        private string $defaultPath,
    ) {
    }

    public function __invoke(
        OutputInterface $output,
        #[Argument(description: 'Log file to read. Defaults to the current environment log.')]
        ?string $file = null,
    ): int {
        $path = $file ?? $this->defaultPath;
        if (!is_file($path) || !is_readable($path)) {
            $output->writeln('Cannot read log file: ' . $path, OutputInterface::OUTPUT_RAW);

            return Command::FAILURE;
        }

        $interactive = $output instanceof StreamOutput
            && stream_isatty($output->getStream())
            && stream_isatty(\STDIN)
            && stream_isatty(\STDOUT);
        if (!$interactive) {
            try {
                $page = $this->reader->readPage($path);
            } catch (\RuntimeException $exception) {
                $output->writeln($exception->getMessage(), OutputInterface::OUTPUT_RAW);

                return Command::FAILURE;
            }
            if ($page->entries === []) {
                $output->writeln('No log entries found.');

                return Command::SUCCESS;
            }
            $output->writeln('Run this command in an interactive terminal.');

            return Command::FAILURE;
        }

        $tui = new Tui();
        $this->configureTui($tui, $path);
        $tui->run();

        return Command::SUCCESS;
    }

    public function configureTui(Tui $tui, string $path, ?LogReadPage $page = null): void
    {
        new LogBrowser($this->reader, $path, $tui)->mount($page);
    }
}
