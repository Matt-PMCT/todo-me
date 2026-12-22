<?php

declare(strict_types=1);

namespace App\Tests\Functional\Service;

use App\Entity\Task;
use App\Entity\User;
use App\Service\ReminderSchedulerService;
use App\Tests\Functional\ApiTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mime\Email;

/**
 * Pago Pago (UTC-11) and Kiritimati (UTC+14) never share a calendar date, so at any time of day
 * at least one of them is on a different date than UTC (Issue #125).
 */
class ReminderSchedulerServiceTest extends ApiTestCase
{
    /**
     * @return iterable<array{string}>
     */
    public static function timezoneProvider(): iterable
    {
        yield ['Pacific/Pago_Pago'];
        yield ['Pacific/Kiritimati'];
    }

    #[DataProvider('timezoneProvider')]
    public function testDailySummaryFollowsTheOwnersDateAndIsSentOnce(string $timezone): void
    {
        $user = $this->createUserIn($timezone, ['summaryTime' => '00:00']);
        $this->createTaskDue($user, 'yesterday');
        $this->createTaskDue($user, 'today');
        $this->createTaskDue($user, 'tomorrow');

        $this->process();
        $this->process();

        $this->assertSame(['1 due today, 1 overdue'], $this->subjects());
        $html = $this->html();
        $this->assertStringContainsString('Task yesterday', $html);
        $this->assertStringContainsString('Task today', $html);
        $this->assertStringNotContainsString('Task tomorrow', $html);
    }

    public function testDailySummaryWaitsForTheChosenTime(): void
    {
        // The chosen time is one minute from now where the user is (skip the last minute of the day)
        $now = new \DateTimeImmutable('now', new \DateTimeZone('Pacific/Pago_Pago'));
        if ($now->format('H:i') === '23:59') {
            $this->markTestSkipped('No later time today');
        }
        $user = $this->createUserIn('Pacific/Pago_Pago', ['summaryTime' => $now->modify('+1 minute')->format('H:i')]);
        $this->createTaskDue($user, 'today');

        $this->process();

        $this->assertSame([], $this->subjects());
    }

    public function testDailySummaryListsTenTasksPerSectionAndIgnoresQuietHours(): void
    {
        $user = $this->createUserIn('UTC', ['summaryTime' => '00:00'] + self::QUIET_ALL_DAY);
        for ($i = 0; $i < 12; $i++) {
            $this->createTaskDue($user, '-3 days');
        }

        $this->process();

        $this->assertSame(['12 overdue'], $this->subjects());
        $this->assertStringContainsString('and 2 more', $this->html());
    }

    public function testDailySummaryIsNotSentWithNothingToReport(): void
    {
        $user = $this->createUserIn('UTC', ['summaryTime' => '00:00', 'taskOverdue' => false]);
        $this->createTaskDue($user, '-3 days');

        $this->process();

        $this->assertSame([], $this->subjects());
    }

    #[DataProvider('timezoneProvider')]
    public function testDueSoonAlertUsesTheDueTimeInTheOwnersTimezone(string $timezone): void
    {
        $user = $this->createUserIn($timezone, self::NO_SUMMARY + ['dueSoonHours' => 4]);
        $this->createTaskDue($user, '+2 hours', withTime: true);
        $this->createTaskDue($user, '+6 hours', withTime: true);
        $this->createTaskDue($user, 'tomorrow');

        $this->process();
        $this->process();

        $this->assertSame(['Task due soon'], $this->subjects());
        $this->assertStringContainsString('Task +2 hours', $this->html());
    }

    public function testRescheduledTaskGetsANewAlert(): void
    {
        $user = $this->createUserIn('UTC', self::NO_SUMMARY + ['dueSoonHours' => 4]);
        $task = $this->createTaskDue($user, '+1 hour', withTime: true);
        $this->process();

        $this->setDue($task, new \DateTimeImmutable('+3 hours'), true);
        $this->process();

        $this->assertCount(2, $this->subjects());
    }

    public function testDueSoonAlertIsHeldUntilQuietHoursEnd(): void
    {
        $user = $this->createUserIn('UTC', self::NO_SUMMARY + self::QUIET_ALL_DAY);
        $this->createTaskDue($user, '+2 hours', withTime: true);

        $this->process();
        $this->assertSame([], $this->subjects());

        $user->updateNotificationSettings(['quietHoursEnabled' => false]);
        $this->entityManager?->flush();
        $this->process();
        $this->assertSame(['Task due soon'], $this->subjects());
    }

    private const NO_SUMMARY = ['taskDueToday' => false, 'taskOverdue' => false];
    private const QUIET_ALL_DAY = ['quietHoursEnabled' => true, 'quietHoursStart' => '00:00', 'quietHoursEnd' => '24:00'];

    private function process(): void
    {
        $stats = static::getContainer()->get(ReminderSchedulerService::class)->processReminders();
        $this->assertSame(0, $stats['failed']);
    }

    /**
     * @param array<string, mixed> $notifications
     */
    private function createUserIn(string $timezone, array $notifications): User
    {
        $user = $this->createUser('reminders@example.com', 'Password123');
        $user->setEmailVerified(true);
        $user->setSettings(['timezone' => $timezone]);
        $user->updateNotificationSettings($notifications);
        $this->entityManager?->flush();

        return $user;
    }

    private function createTaskDue(User $user, string $when, bool $withTime = false): Task
    {
        $task = $this->createTask($user, "Task {$when}");
        $this->setDue($task, new \DateTimeImmutable($when, new \DateTimeZone($user->getTimezone())), $withTime);

        return $task;
    }

    private function setDue(Task $task, \DateTimeImmutable $due, bool $withTime): void
    {
        $task->setDueDate(new \DateTimeImmutable($due->format('Y-m-d')));
        $task->setDueTime($withTime ? new \DateTimeImmutable($due->format('H:i')) : null);
        $this->entityManager?->flush();
    }

    /**
     * @return array<string|null>
     */
    private function subjects(): array
    {
        return array_map(static fn (Email $email) => $email->getSubject(), $this->emails());
    }

    private function html(): string
    {
        return (string) $this->emails()[0]->getHtmlBody();
    }

    /**
     * @return list<Email>
     */
    private function emails(): array
    {
        return array_values(array_filter(self::getMailerMessages(), static fn ($message) => $message instanceof Email));
    }
}
