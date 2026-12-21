<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Remembers which reminders have been sent, so that each one is only sent once.
 */
final class ReminderTrackingService
{
    private const KEY_PREFIX = 'reminder:';
    private const TTL_SECONDS = 604800; // 7 days

    public function __construct(
        private readonly RedisService $redisService,
    ) {
    }

    /**
     * Claim a reminder before sending it.
     *
     * @return bool False if it was already sent, or if that can't be recorded (sending it anyway
     *              would repeat it on every run)
     */
    public function claim(string $reminder): bool
    {
        $key = self::KEY_PREFIX.$reminder;

        return $this->redisService->get($key) === null
            && $this->redisService->set($key, (string) time(), self::TTL_SECONDS);
    }

    /**
     * Give up a claim after a failed delivery, so the next run tries again.
     */
    public function release(string $reminder): void
    {
        $this->redisService->delete(self::KEY_PREFIX.$reminder);
    }
}
