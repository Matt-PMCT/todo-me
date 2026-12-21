<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Task;
use App\Entity\User;
use App\Repository\TaskRepository;
use Psr\Log\LoggerInterface;

/**
 * Sends reminders that are due: a daily summary at each user's chosen time, and alerts shortly
 * before tasks that have a due time. Meant to run every few minutes (app:reminders:process).
 *
 * Issue #125: dates and times are always the task owner's, not the server's.
 */
final class ReminderSchedulerService
{
    private const MAX_DUE_SOON_HOURS = 48;

    public function __construct(
        private readonly TaskRepository $taskRepository,
        private readonly NotificationService $notificationService,
        private readonly ReminderTrackingService $reminderTrackingService,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return array{summaries: int, dueSoon: int, failed: int}
     */
    public function processReminders(): array
    {
        $stats = ['summaries' => 0, 'dueSoon' => 0, 'failed' => 0];

        foreach ($this->findOpenTasksByOwner() as ['owner' => $owner, 'tasks' => $tasks]) {
            $now = new \DateTimeImmutable('now', new \DateTimeZone($owner->getTimezone()));

            $this->sendDailySummary($owner, $tasks, $now, $stats);
            $this->sendDueSoonAlerts($owner, $tasks, $now, $stats);
        }

        return $stats;
    }

    /**
     * @param Task[]                                           $tasks
     * @param array{summaries: int, dueSoon: int, failed: int} $stats
     */
    private function sendDailySummary(User $owner, array $tasks, \DateTimeImmutable $now, array &$stats): void
    {
        if ($now->format('H:i') < $owner->getSummaryTime()) {
            return;
        }

        $today = $now->format('Y-m-d');
        $dueToday = $this->isWanted($owner, 'taskDueToday')
            ? array_filter($tasks, static fn (Task $task) => $task->getDueDate()?->format('Y-m-d') === $today)
            : [];
        $overdue = $this->isWanted($owner, 'taskOverdue')
            ? array_filter($tasks, static fn (Task $task) => $task->getDueDate()?->format('Y-m-d') < $today)
            : [];

        if ($dueToday === [] && $overdue === []) {
            return;
        }

        $this->sendOnce(
            $owner->getId().':summary:'.$today,
            fn () => $this->notificationService->notifyDailySummary($owner, array_values($dueToday), array_values($overdue)),
            'summaries',
            $stats
        );
    }

    /**
     * @param Task[]                                           $tasks
     * @param array{summaries: int, dueSoon: int, failed: int} $stats
     */
    private function sendDueSoonAlerts(User $owner, array $tasks, \DateTimeImmutable $now, array &$stats): void
    {
        // Alerts held back by quiet hours are sent by the first run after they end
        if (!$this->isWanted($owner, 'taskDueSoon') || $owner->isInQuietHours()) {
            return;
        }

        $latest = $now->modify("+{$owner->getDueSoonHours()} hours");

        foreach ($tasks as $task) {
            if ($task->getDueDate() === null || $task->getDueTime() === null) {
                continue;
            }

            $due = $task->getDueDate()->format('Y-m-d').' '.$task->getDueTime()->format('H:i');
            $dueAt = new \DateTimeImmutable($due, $now->getTimezone());

            if ($dueAt < $now || $dueAt > $latest) {
                continue;
            }

            // The due time is part of the key, so a rescheduled task gets a new alert
            $this->sendOnce(
                $task->getId().':due_soon:'.$due,
                fn () => $this->notificationService->notifyTaskDueSoon($task),
                'dueSoon',
                $stats
            );
        }
    }

    /**
     * @param array{summaries: int, dueSoon: int, failed: int} $stats
     * @param 'summaries'|'dueSoon'                            $type
     */
    private function sendOnce(string $reminder, callable $send, string $type, array &$stats): void
    {
        if (!$this->reminderTrackingService->claim($reminder)) {
            return;
        }

        try {
            $send();
            $stats[$type]++;
        } catch (\Throwable $e) {
            // One failed delivery must not stop the others; the next run retries it
            $this->reminderTrackingService->release($reminder);
            $this->logger->error('Failed to send reminder', ['reminder' => $reminder, 'error' => $e->getMessage()]);
            $stats['failed']++;
        }
    }

    private function isWanted(User $owner, string $type): bool
    {
        return $owner->isNotificationEnabled($type, 'email') || $owner->isNotificationEnabled($type, 'push');
    }

    /**
     * Open tasks that may need a reminder, by owner.
     *
     * "Today" differs per owner, so the date limit only narrows the search (the furthest timezone
     * is 14 hours ahead of UTC).
     *
     * @return array<string, array{owner: User, tasks: list<Task>}>
     */
    private function findOpenTasksByOwner(): array
    {
        /** @var Task[] $tasks */
        $tasks = $this->taskRepository->createQueryBuilder('t')
            ->addSelect('o')
            ->join('t.owner', 'o')
            ->where('t.dueDate <= :latest')
            ->andWhere('t.status != :completed')
            ->setParameter('latest', new \DateTimeImmutable('+'.(self::MAX_DUE_SOON_HOURS + 14).' hours'))
            ->setParameter('completed', Task::STATUS_COMPLETED)
            ->orderBy('t.dueDate', 'ASC')
            ->addOrderBy('t.dueTime', 'ASC')
            ->addOrderBy('t.priority', 'DESC')
            ->getQuery()
            ->getResult();

        $byOwner = [];
        foreach ($tasks as $task) {
            $owner = $task->getOwner();
            if ($owner !== null) {
                $byOwner[$owner->getId()]['owner'] = $owner;
                $byOwner[$owner->getId()]['tasks'][] = $task;
            }
        }

        return $byOwner;
    }
}
