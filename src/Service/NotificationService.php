<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Notification;
use App\Entity\Task;
use App\Entity\User;
use App\Message\SendEmailNotification;
use App\Message\SendPushNotification;
use App\Repository\NotificationRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

final class NotificationService
{
    private const SUMMARY_LIST_LIMIT = 10;

    public function __construct(
        private readonly NotificationRepository $notificationRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly MessageBusInterface $messageBus,
    ) {
    }

    /**
     * Create a notification for a task that is due soon.
     */
    public function notifyTaskDueSoon(Task $task): ?Notification
    {
        $owner = $task->getOwner();
        if ($owner === null) {
            return null;
        }

        $title = 'Task due soon';
        $message = sprintf('"%s" is due %s.', $task->getTitle(), trim($task->getDueDate()?->format('M j').' '.$task->getDueTime()?->format('g:i A')));

        return $this->createNotification(
            owner: $owner,
            type: Notification::TYPE_TASK_DUE_SOON,
            settingKey: 'taskDueSoon',
            title: $title,
            message: $message,
            data: ['taskId' => $task->getId(), 'taskTitle' => $task->getTitle()]
        );
    }

    /**
     * Create the daily summary of tasks due today and overdue tasks.
     *
     * It ignores quiet hours, because the user chose the time it is sent.
     *
     * @param list<Task> $dueToday
     * @param list<Task> $overdue
     */
    public function notifyDailySummary(User $owner, array $dueToday, array $overdue): Notification
    {
        $title = implode(', ', array_filter([
            $dueToday !== [] ? count($dueToday).' due today' : null,
            $overdue !== [] ? count($overdue).' overdue' : null,
        ]));

        $describe = static fn (Task $task) => [
            'title' => $task->getTitle(),
            'dueDate' => $task->getDueDate()?->format('Y-m-d'),
            'dueTime' => $task->getDueTime()?->format('H:i'),
            'project' => $task->getProject()?->getName(),
        ];

        return $this->createNotification(
            owner: $owner,
            type: Notification::TYPE_TASK_DUE_TODAY,
            settingKey: $dueToday !== [] ? 'taskDueToday' : 'taskOverdue',
            title: $title,
            data: [
                'dueToday' => array_map($describe, array_slice($dueToday, 0, self::SUMMARY_LIST_LIMIT)),
                'dueTodayCount' => count($dueToday),
                'overdue' => array_map($describe, array_slice($overdue, 0, self::SUMMARY_LIST_LIMIT)),
                'overdueCount' => count($overdue),
            ],
            ignoreQuietHours: true
        );
    }

    /**
     * Create a notification when a recurring task instance is created.
     */
    public function notifyRecurringTaskCreated(Task $task, Task $originalTask): ?Notification
    {
        $owner = $task->getOwner();
        if ($owner === null) {
            return null;
        }

        $title = 'Recurring task created';
        $message = sprintf('A new instance of "%s" has been created.', $originalTask->getTitle());

        return $this->createNotification(
            owner: $owner,
            type: Notification::TYPE_RECURRING_CREATED,
            settingKey: 'recurringCreated',
            title: $title,
            message: $message,
            data: [
                'taskId' => $task->getId(),
                'originalTaskId' => $originalTask->getId(),
                'taskTitle' => $task->getTitle(),
            ]
        );
    }

    /**
     * Create a system notification.
     */
    public function notifySystem(User $owner, string $title, ?string $message = null, array $data = []): Notification
    {
        return $this->createNotification(
            owner: $owner,
            type: Notification::TYPE_SYSTEM,
            settingKey: 'taskDueSoon',
            title: $title,
            message: $message,
            data: $data
        );
    }

    /**
     * Create a notification and dispatch messages for email/push delivery.
     *
     * @param array<string, mixed> $data
     */
    private function createNotification(
        User $owner,
        string $type,
        string $settingKey,
        string $title,
        ?string $message = null,
        array $data = [],
        bool $ignoreQuietHours = false
    ): Notification {
        // Always create in-app notification
        $notification = new Notification();
        $notification->setOwner($owner)
            ->setType($type)
            ->setTitle($title)
            ->setMessage($message)
            ->setData($data);

        $this->notificationRepository->save($notification, true);

        if ($ignoreQuietHours || !$owner->isInQuietHours()) {
            try {
                $this->dispatchChannelMessages($notification, $settingKey);
            } catch (\Throwable $e) {
                // The caller retries, which creates the notification again
                $this->notificationRepository->remove($notification, true);

                throw $e;
            }
        }

        return $notification;
    }

    /**
     * Dispatch messages to email and push channels based on user preferences.
     */
    private function dispatchChannelMessages(Notification $notification, string $settingKey): void
    {
        $owner = $notification->getOwner();
        if ($owner === null) {
            return;
        }

        // Unverified addresses may belong to someone else, so they get no notifications
        if ($owner->isEmailVerified() && $owner->isNotificationEnabled($settingKey, 'email')) {
            $this->messageBus->dispatch(new SendEmailNotification(
                userId: $owner->getId(),
                notificationId: $notification->getId(),
                type: $notification->getType(),
                title: $notification->getTitle(),
                message: $notification->getMessage(),
                data: $notification->getData()
            ));
        }

        // Dispatch push notification if enabled
        if ($owner->isNotificationEnabled($settingKey, 'push')) {
            $this->messageBus->dispatch(new SendPushNotification(
                userId: $owner->getId(),
                notificationId: $notification->getId(),
                type: $notification->getType(),
                title: $notification->getTitle(),
                message: $notification->getMessage(),
                data: $notification->getData()
            ));
        }
    }

    /**
     * Get notifications for a user.
     *
     * @return Notification[]
     */
    public function getNotifications(User $owner, int $limit = 50, int $offset = 0): array
    {
        return $this->notificationRepository->findByOwner($owner, $limit, $offset);
    }

    /**
     * Get unread notifications for a user.
     *
     * @return Notification[]
     */
    public function getUnreadNotifications(User $owner, int $limit = 50, int $offset = 0): array
    {
        return $this->notificationRepository->findUnreadByOwner($owner, $limit, $offset);
    }

    /**
     * Get unread notification count for a user.
     */
    public function getUnreadCount(User $owner): int
    {
        return $this->notificationRepository->countUnreadByOwner($owner);
    }

    /**
     * Mark a notification as read.
     */
    public function markAsRead(Notification $notification): void
    {
        $notification->markAsRead();
        $this->entityManager->flush();
    }

    /**
     * Mark all notifications as read for a user.
     *
     * @return int Number of notifications marked as read
     */
    public function markAllAsRead(User $owner): int
    {
        return $this->notificationRepository->markAllAsReadByOwner($owner);
    }
}
