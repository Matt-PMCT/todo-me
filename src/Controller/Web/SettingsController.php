<?php

declare(strict_types=1);

namespace App\Controller\Web;

use App\DTO\UserSettingsRequest;
use App\Entity\User;
use App\Service\EmailService;
use App\Service\PasswordPolicyValidator;
use App\Service\UserService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\RememberMeBadge;

/**
 * Controller for user settings pages.
 */
#[Route('/settings', name: 'app_settings_')]
#[IsGranted('ROLE_USER')]
class SettingsController extends AbstractController
{
    #[Route('', name: 'index', methods: ['GET'])]
    public function index(): Response
    {
        return $this->redirectToRoute('app_settings_profile');
    }

    #[Route('/profile', name: 'profile', methods: ['GET'])]
    public function profile(): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        return $this->render('settings/profile.html.twig', [
            'settings' => $user->getSettingsWithDefaults(),
            'timezones' => \DateTimeZone::listIdentifiers(),
            'dateFormats' => UserSettingsRequest::VALID_DATE_FORMATS,
        ]);
    }

    #[Route('/security', name: 'security', methods: ['GET'])]
    public function security(): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        return $this->render('settings/security.html.twig', [
            'twoFactorEnabled' => $user->isTwoFactorEnabled(),
            'backupCodesRemaining' => $user->getBackupCodesRemaining(),
        ]);
    }

    #[Route('/security/password', name: 'change_password', methods: ['POST'])]
    public function changePassword(
        Request $request,
        UserService $userService,
        PasswordPolicyValidator $passwordPolicyValidator,
        EmailService $emailService,
        Security $security,
        LoggerInterface $logger,
    ): Response {
        /** @var User $user */
        $user = $this->getUser();
        $newPassword = $request->request->getString('new_password');

        $errors = match (true) {
            !$this->isCsrfTokenValid('change_password', $request->request->getString('_csrf_token')) => ['Invalid security token. Please try again.'],
            !$userService->validatePassword($user, $request->request->getString('current_password')) => ['Current password is incorrect.'],
            $newPassword !== $request->request->getString('new_password_confirm') => ['The new passwords do not match.'],
            default => $passwordPolicyValidator->validate($newPassword, $user->getEmail(), $user->getUsername()),
        };

        if ($errors !== []) {
            foreach ($errors as $error) {
                $this->addFlash('error', $error);
            }

            return $this->redirectToRoute('app_settings_security');
        }

        $userService->changePassword($user, $newPassword);
        $this->keepThisBrowserSignedIn($security, $user);

        try {
            $emailService->sendPasswordChangedNotification($user);
        } catch (TransportExceptionInterface $e) {
            $logger->error('Failed to send password changed email', ['userId' => $user->getId(), 'error' => $e->getMessage()]);
        }

        $this->addFlash('success', 'Password changed. Your other devices have been signed out.');

        return $this->redirectToRoute('app_settings_security');
    }

    #[Route('/security/sign-out-others', name: 'sign_out_others', methods: ['POST'])]
    public function signOutOthers(Request $request, EntityManagerInterface $entityManager, Security $security): Response
    {
        if (!$this->isCsrfTokenValid('sign_out_others', $request->request->getString('_csrf_token'))) {
            $this->addFlash('error', 'Invalid security token. Please try again.');

            return $this->redirectToRoute('app_settings_security');
        }

        /** @var User $user */
        $user = $this->getUser();
        $user->endAllLogins();
        $entityManager->flush();
        $this->keepThisBrowserSignedIn($security, $user);

        $this->addFlash('success', 'All other devices have been signed out.');

        return $this->redirectToRoute('app_settings_security');
    }

    #[Route('/api-tokens', name: 'api_tokens', methods: ['GET'])]
    public function apiTokens(): Response
    {
        return $this->render('settings/api-tokens.html.twig');
    }

    #[Route('/data', name: 'data', methods: ['GET'])]
    public function data(): Response
    {
        return $this->render('settings/data.html.twig');
    }

    /**
     * Replaces this browser's session and remember-me cookie, which ended with all the others.
     */
    private function keepThisBrowserSignedIn(Security $security, User $user): void
    {
        $security->login($user, 'form_login', 'main', [new RememberMeBadge()]);
    }
}
