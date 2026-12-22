<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

/**
 * The password was right, but the account also needs a two-factor code.
 */
final class TwoFactorRequiredException extends AuthenticationException
{
    public function __construct(public readonly User $user)
    {
        parent::__construct('Two-factor code required.');
    }
}
