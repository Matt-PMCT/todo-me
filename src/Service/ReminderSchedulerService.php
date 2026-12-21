<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Task;
use App\Entity\User;
use App\Repository\TaskRepository;
use Psr\Log\LoggerInterface;

/**
 * Service for processing scheduled reminders.
 * Checks for tasks that need notifications (due soon, overdue, due today)
 * and dispatches notifications while tracking what has been sent.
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
     * Process all reminders (due soon, overdue).
     *
     * @return array{dueSoon: int, overdue: int, dueToday: int}
     */
    public function processReminders(): array
    {
        $stats = [
            'dueSoon' => 0,
            'overdue' => 0,
            'dueToday' => 0,
        ];

        // Process due soon tasks
        $stats['dueSoon'] = $this->processDueSoonReminders();

        // Process overdue tasks
        $stats['overdue'] = $this->processOverdueReminders();

        return $stats;
    }

    /**
     * Process due-today notifications (typically run once in the morning).
     *
     * @return int Number of notifications sent
     */
    public function processDueTodayNotifications(): int
    {
        $count = 0;

        // Get all users with tasks due today
        $tasks = $this->findTasksDueToday();

        foreach ($tasks as $task) {
            if ($this->shouldNotifyDueToday($task)) {
                $this->notificationService->notifyTaskDueToday($task);
                $this->reminderTrackingService->markDueTodayReminderSent($task);
                $count++;

                $this->logger->info('Due today notification sent', [
                    'taskId' => $task->getId(),
                    'taskTitle' => $task->getTitle(),
                    'userId' => $task->getOwner()?->getId(),
                ]);
            }
        }

        return $count;
    }

    /**
     * Process due-soon reminders.
     *
     * @return int Number of notifications sent
     */
    private function processDueSoonReminders(): int
    {
        $count = 0;
        $tasks = $this->findTasksDueSoon();

        foreach ($tasks as $task) {
            if ($this->shouldNotifyDueSoon($task)) {
                $this->notificationService->notifyTaskDueSoon($task);
                $this->reminderTrackingService->markAsSent($task, 'due_soon');
                $count++;

                $this->logger->info('Due soon notification sent', [
                    'taskId' => $task->getId(),
                    'taskTitle' => $task->getTitle(),
                    'userId' => $task->getOwner()?->getId(),
                ]);
            }
        }

        return $count;
    }

    /**
     * Process overdue reminders.
     *
     * @return int Number of notifications sent
     */
    private function processOverdueReminders(): int
    {
        $count = 0;
        $tasks = $this->findOverdueTasks();

        foreach ($tasks as $task) {
            if ($this->shouldNotifyOverdue($task)) {
                $this->notificationService->notifyTaskOverdue($task);
                $this->reminderTrackingService->markOverdueReminderSent($task);
                $count++;

                $this->logger->info('Overdue notification sent', [
                    'taskId' => $task->getId(),
                    'taskTitle' => $task->getTitle(),
                    'userId' => $task->getOwner()?->getId(),
                    'daysOverdue' => $task->getOverdueDays(),
                ]);
            }
        }

        return $count;
    }

    /**
     * Find open tasks that may need a reminder.
     *
     * Issue #125: "today" differs per owner, so this only narrows the search. The furthest
     * timezone is 14 hours ahead of UTC; the exact check is done per task in the owner's timezone.
     *
     * @return Task[]
     */
    private function findOpenTasksDueBefore(string $latest): array
    {
        return $this->taskRepository->createQueryBuilder('t')
            ->addSelect('o')
            ->join('t.owner', 'o')
            ->where('t.dueDate <= :latest')
            ->andWhere('t.status != :completed')
            ->setParameter('latest', new \DateTimeImmutable($latest))
            ->setParameter('completed', Task::STATUS_COMPLETED)
            ->getQuery()
            ->getResult();
    }

    /**
     * @return Task[]
     */
    private function findTasksDueSoon(): array
    {
        return array_filter(
            $this->findOpenTasksDueBefore('+'.(self::MAX_DUE_SOON_HOURS + 14).' hours'),
            static fn (Task $task) => !$task->isOverdue()
        );
    }

    /**
     * @return Task[]
     */
    private function findTasksDueToday(): array
    {
        return array_filter(
            $this->findOpenTasksDueBefore('+14 hours'),
            fn (Task $task) => $task->getDueDate()?->format('Y-m-d') === $this->ownerNow($task)->format('Y-m-d')
        );
    }

    /**
     * @return Task[]
     */
    private function findOverdueTasks(): array
    {
        return array_filter($this->findOpenTasksDueBefore('+14 hours'), static fn (Task $task) => $task->isOverdue());
    }

    private function ownerNow(Task $task): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone($task->getOwner()?->getTimezone() ?? 'UTC'));
    }

    /**
     * Check if a due-soon notification should be sent for this task.
     */
    private function shouldNotifyDueSoon(Task $task): bool
    {
        $owner = $task->getOwner();
        if ($owner === null || $task->getDueDate() === null) {
            return false;
        }

        // Check if user has this notification type enabled
        if (!$owner->isNotificationEnabled('taskDueSoon', 'email')
            && !$owner->isNotificationEnabled('taskDueSoon', 'push')) {
            return false;
        }

        // Check if task is within the user's due-soon window (tasks without a time count from the start of the day)
        $now = $this->ownerNow($task);
        $dueAt = new \DateTimeImmutable(
            $task->getDueDate()->format('Y-m-d').' '.($task->getDueTime()?->format('H:i') ?? '00:00'),
            $now->getTimezone()
        );

        if ($dueAt > $now->modify("+{$owner->getDueSoonHours()} hours")) {
            return false;
        }

        // Check if reminder has already been sent
        return $this->reminderTrackingService->shouldSendDueSoonReminder($task);
    }

    /**
     * Check if an overdue notification should be sent for this task.
     */
    private function shouldNotifyOverdue(Task $task): bool
    {
        $owner = $task->getOwner();
        if ($owner === null) {
            return false;
        }

        // Check if user has this notification type enabled
        if (!$owner->isNotificationEnabled('taskOverdue', 'email')
            && !$owner->isNotificationEnabled('taskOverdue', 'push')) {
            return false;
        }

        // Check if reminder has already been sent today
        return $this->reminderTrackingService->shouldSendOverdueReminder($task);
    }

    /**
     * Check if a due-today notification should be sent for this task.
     */
    private function shouldNotifyDueToday(Task $task): bool
    {
        $owner = $task->getOwner();
        if ($owner === null) {
            return false;
        }

        // Check if user has this notification type enabled
        if (!$owner->isNotificationEnabled('taskDueToday', 'email')
            && !$owner->isNotificationEnabled('taskDueToday', 'push')) {
            return false;
        }

        // Check if reminder has already been sent today
        return $this->reminderTrackingService->shouldSendDueTodayReminder($task);
    }
}
