<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\ReminderSchedulerService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'app:reminders:process',
    description: 'Send daily summaries and due-soon alerts that are due now (run every 10 minutes)',
)]
final class ProcessRemindersCommand extends Command
{
    public function __construct(
        private readonly ReminderSchedulerService $reminderSchedulerService,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $stats = $this->reminderSchedulerService->processReminders();

        // Say nothing when there was nothing to do, so a cron log stays readable
        if (array_sum($stats) > 0) {
            $output->writeln(sprintf(
                '%s Reminders: %d daily summaries, %d due soon, %d failed',
                date(\DATE_ATOM),
                $stats['summaries'],
                $stats['dueSoon'],
                $stats['failed']
            ));
        }

        return $stats['failed'] > 0 ? Command::FAILURE : Command::SUCCESS;
    }
}
