<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\User;
use App\Exception\AccountLockedException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

final class AccountLockoutService
{
    // Higher than one address can reach within the window (see the login limiter), so one
    // stranger can't lock the owner out
    private const MAX_FAILED_ATTEMPTS = 20;
    private const LOCKOUT_DURATION_MINUTES = 15;
    private const ATTEMPT_WINDOW_MINUTES = 30;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly EmailService $emailService,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Checks if user is locked out.
     *
     * @throws AccountLockedException If account is locked
     */
    public function checkLockout(User $user): void
    {
        if ($user->isLocked()) {
            throw AccountLockedException::locked($user->getLockoutRemainingSeconds());
        }
    }

    /**
     * Records a failed login attempt.
     */
    public function recordFailedAttempt(User $user): void
    {
        // Start a new count after the window ends or a lock expires
        if ($this->isOutsideAttemptWindow($user) || $user->getLockedUntil() !== null) {
            $user->resetFailedLoginAttempts();
        }

        $user->incrementFailedLoginAttempts();

        if ($user->getFailedLoginAttempts() >= self::MAX_FAILED_ATTEMPTS) {
            $user->setLockedUntil(new \DateTimeImmutable('+'.self::LOCKOUT_DURATION_MINUTES.' minutes'));
        }

        $this->entityManager->flush();

        if ($user->isLocked()) {
            try {
                $this->emailService->sendAccountLockedNotification($user, self::LOCKOUT_DURATION_MINUTES);
            } catch (TransportExceptionInterface $e) {
                $this->logger->error('Failed to send account locked email', ['userId' => $user->getId(), 'error' => $e->getMessage()]);
            }
        }
    }

    /**
     * Records a successful login.
     */
    public function recordSuccessfulLogin(User $user): void
    {
        if ($user->getFailedLoginAttempts() > 0) {
            $user->resetFailedLoginAttempts();
            $this->entityManager->flush();
        }
    }

    private function isOutsideAttemptWindow(User $user): bool
    {
        $firstFailed = $user->getFirstFailedLoginAt();
        if ($firstFailed === null) {
            return true;
        }

        $windowEnd = $firstFailed->modify('+'.self::ATTEMPT_WINDOW_MINUTES.' minutes');

        return new \DateTimeImmutable() > $windowEnd;
    }
}
