<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\AccountLockoutService;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * Applies the account lockout to the web login form.
 *
 * Only password logins count. API tokens, web sessions on API requests and remember-me cookies raise the
 * same events, and must neither reset the count nor be blocked by a stranger's wrong guesses.
 */
final class LoginAuthenticationHandler implements EventSubscriberInterface
{
    public function __construct(
        private readonly AccountLockoutService $accountLockoutService,
        private readonly UserRepository $userRepository,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // Before the password check (priority 0), so a lock doesn't reveal whether a guess was right
            CheckPassportEvent::class => ['onCheckPassport', 256],
            LoginSuccessEvent::class => 'onLoginSuccess',
            LoginFailureEvent::class => 'onLoginFailure',
        ];
    }

    public function onCheckPassport(CheckPassportEvent $event): void
    {
        $passport = $event->getPassport();
        if (!$passport->hasBadge(PasswordCredentials::class)) {
            return;
        }

        $user = $passport->getUser();
        if ($user instanceof User && $user->isLocked()) {
            throw new CustomUserMessageAccountStatusException('This account is temporarily locked after too many failed sign-ins. Try again later, or reset your password.');
        }
    }

    public function onLoginSuccess(LoginSuccessEvent $event): void
    {
        $user = $event->getUser();
        if ($user instanceof User && $event->getPassport()->hasBadge(PasswordCredentials::class)) {
            $this->accountLockoutService->recordSuccessfulLogin($user);
        }
    }

    public function onLoginFailure(LoginFailureEvent $event): void
    {
        $passport = $event->getPassport();
        // Throttled, locked and invalid CSRF attempts fail before the password is checked
        if ($passport === null || !$passport->hasBadge(PasswordCredentials::class)
            || !$event->getException() instanceof BadCredentialsException) {
            return;
        }

        $email = $passport->getBadge(UserBadge::class)?->getUserIdentifier();
        $user = $email !== null ? $this->userRepository->findByEmail($email) : null;

        if ($user !== null) {
            $this->accountLockoutService->recordFailedAttempt($user);
        }
    }
}
