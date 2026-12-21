<?php

declare(strict_types=1);

namespace App\Tests\Functional\Service;

use App\Entity\Notification;
use App\Entity\Task;
use App\Entity\User;
use App\Repository\NotificationRepository;
use App\Service\ReminderSchedulerService;
use App\Tests\Functional\ApiTestCase;

/**
 * Issue #125: reminders follow each owner's calendar, not the server's.
 *
 * Pago Pago (UTC-11) and Kiritimati (UTC+14) never share a calendar date, so at any time of day
 * at least one of them is on a different date than UTC.
 */
class ReminderSchedulerServiceTest extends ApiTestCase
{
    private const TIMEZONES = ['Pacific/Pago_Pago', 'Pacific/Kiritimati'];

    public function testDueTodayFollowsTheOwnersDate(): void
    {
        foreach (self::TIMEZONES as $timezone) {
            $user = $this->createUserInTimezone($timezone);
            $this->createTaskDue($user, 'yesterday');
            $today = $this->createTaskDue($user, 'today');
            $this->createTaskDue($user, 'tomorrow');

            $this->scheduler()->processDueTodayNotifications();

            $this->assertSame([$today->getId()], $this->notifiedTaskIds($user, Notification::TYPE_TASK_DUE_TODAY), $timezone);
        }
    }

    public function testOverdueFollowsTheOwnersDate(): void
    {
        foreach (self::TIMEZONES as $timezone) {
            $user = $this->createUserInTimezone($timezone);
            $yesterday = $this->createTaskDue($user, 'yesterday');
            $this->createTaskDue($user, 'today');

            $this->scheduler()->processReminders();

            $this->assertSame([$yesterday->getId()], $this->notifiedTaskIds($user, Notification::TYPE_TASK_OVERDUE), $timezone);
        }
    }

    public function testDueSoonUsesTheDueTimeInTheOwnersTimezone(): void
    {
        foreach (self::TIMEZONES as $timezone) {
            $user = $this->createUserInTimezone($timezone);
            $user->updateNotificationSettings(['dueSoonHours' => 3]);

            $soon = $this->createTaskDue($user, '+2 hours', withTime: true);
            $this->createTaskDue($user, '+5 hours', withTime: true);

            $this->scheduler()->processReminders();

            $this->assertSame([$soon->getId()], $this->notifiedTaskIds($user, Notification::TYPE_TASK_DUE_SOON), $timezone);
        }
    }

    private function scheduler(): ReminderSchedulerService
    {
        return static::getContainer()->get(ReminderSchedulerService::class);
    }

    private function createUserInTimezone(string $timezone): User
    {
        $user = $this->createUser(strtolower(basename($timezone)).'@example.com', 'Password123');
        $user->setSettings(['timezone' => $timezone]);
        // In-app notifications are created either way; only the delivery is left out here
        $user->updateNotificationSettings(['emailEnabled' => true]);
        $this->entityManager?->flush();

        return $user;
    }

    private function createTaskDue(User $user, string $when, bool $withTime = false): Task
    {
        $due = new \DateTimeImmutable($when, new \DateTimeZone($user->getTimezone()));

        $task = $this->createTask($user, $when);
        $task->setDueDate(new \DateTimeImmutable($due->format('Y-m-d')));
        if ($withTime) {
            $task->setDueTime(new \DateTimeImmutable($due->format('H:i')));
        }
        $this->entityManager?->flush();

        return $task;
    }

    /**
     * @return array<string|null>
     */
    private function notifiedTaskIds(User $user, string $type): array
    {
        $notifications = static::getContainer()->get(NotificationRepository::class)->findBy(['owner' => $user, 'type' => $type]);

        return array_map(static fn (Notification $n) => $n->getData()['taskId'], $notifications);
    }
}
