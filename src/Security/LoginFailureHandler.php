<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authentication\DefaultAuthenticationFailureHandler;

/**
 * Sends password logins that still need a two-factor code to the code page.
 */
final class LoginFailureHandler extends DefaultAuthenticationFailureHandler
{
    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        if ($exception instanceof TwoFactorRequiredException) {
            $request->getSession()->set(TwoFactorAuthenticator::PENDING_LOGIN, [
                'email' => $exception->user->getUserIdentifier(),
                'expiresAt' => time() + TwoFactorAuthenticator::PENDING_LOGIN_TTL,
            ]);

            return $this->httpUtils->createRedirectResponse($request, 'app_login_2fa');
        }

        return parent::onAuthenticationFailure($request, $exception);
    }
}
