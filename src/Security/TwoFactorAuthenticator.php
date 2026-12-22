<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use App\Service\TwoFactorLoginService;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Authenticator\AbstractLoginFormAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\CsrfTokenBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\RememberMeBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\CustomCredentials;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Util\TargetPathTrait;

/**
 * Second step of a web login with two-factor authentication.
 *
 * After the password step the session only remembers whose code to ask for. The user isn't signed in,
 * here or on the API, until the code is right.
 */
final class TwoFactorAuthenticator extends AbstractLoginFormAuthenticator
{
    use TargetPathTrait;

    public const PENDING_LOGIN = '_2fa_pending_login';
    public const PENDING_LOGIN_TTL = 300;

    public function __construct(
        private readonly TwoFactorLoginService $twoFactorLoginService,
        private readonly UrlGeneratorInterface $urlGenerator,
    ) {
    }

    /**
     * Returns the email of the user who entered the right password within the last few minutes.
     */
    public static function getPendingEmail(SessionInterface $session): ?string
    {
        $pending = $session->get(self::PENDING_LOGIN);

        return $pending !== null && $pending['expiresAt'] > time() ? $pending['email'] : null;
    }

    public function authenticate(Request $request): Passport
    {
        $email = self::getPendingEmail($request->getSession());
        if ($email === null) {
            throw new CustomUserMessageAuthenticationException('Your sign-in timed out. Please sign in again.');
        }

        return new Passport(
            new UserBadge($email),
            new CustomCredentials($this->checkCode(...), trim($request->request->getString('code'))),
            [
                new CsrfTokenBadge('two_factor', $request->request->getString('_csrf_token')),
                new RememberMeBadge(),
            ]
        );
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): Response
    {
        $session = $request->getSession();
        $session->remove(self::PENDING_LOGIN);

        return new RedirectResponse($this->getTargetPath($session, $firewallName) ?? $this->urlGenerator->generate('app_task_list'));
    }

    protected function getLoginUrl(Request $request): string
    {
        return $this->urlGenerator->generate('app_login_2fa');
    }

    private function checkCode(string $code, UserInterface $user): bool
    {
        \assert($user instanceof User);

        try {
            if ($this->twoFactorLoginService->verifyCode($user, $code)) {
                return true;
            }
        } catch (TooManyRequestsHttpException $e) {
            throw new CustomUserMessageAuthenticationException($e->getMessage());
        }

        throw new CustomUserMessageAuthenticationException('That code is incorrect or has expired. Please try again.');
    }
}
