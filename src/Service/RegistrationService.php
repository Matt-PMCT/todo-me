<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\User;
use App\Repository\UserRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Twig\Attribute\AsTwigFunction;

final class RegistrationService
{
    public function __construct(
        private readonly UserService $userService,
        private readonly UserRepository $userRepository,
        private readonly EmailVerificationService $emailVerificationService,
        private readonly LoggerInterface $logger,
        private readonly bool $registrationEnabled,
    ) {
    }

    /**
     * The first account can always be created, so a new installation can be set up.
     */
    #[AsTwigFunction('registration_open')]
    public function isOpen(): bool
    {
        return $this->registrationEnabled || $this->userRepository->count([]) === 0;
    }

    /**
     * Creates the account and sends the verification email.
     *
     * @return array{user: User, token: string} The new user and their plaintext API token
     */
    public function register(string $email, string $plainPassword): array
    {
        $result = $this->userService->register($email, $plainPassword);

        try {
            $this->emailVerificationService->sendVerificationEmail($result['user']);
        } catch (TransportExceptionInterface $e) {
            // The account works without it, and Settings has a button to send it again
            $this->logger->error('Failed to send verification email', ['userId' => $result['user']->getId(), 'error' => $e->getMessage()]);
        }

        return $result;
    }
}
