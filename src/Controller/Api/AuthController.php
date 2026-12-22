<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\DTO\ChangePasswordRequest;
use App\DTO\ForgotPasswordRequest;
use App\DTO\LoginRequest;
use App\DTO\RegisterRequest;
use App\DTO\ResetPasswordRequest;
use App\DTO\TokenResponse;
use App\DTO\TwoFactorChallengeRequest;
use App\DTO\UserResponse;
use App\Entity\User;
use App\Service\AccountLockoutService;
use App\Service\ApiLogger;
use App\Service\EmailService;
use App\Service\EmailVerificationService;
use App\Service\PasswordPolicyValidator;
use App\Service\PasswordResetService;
use App\Service\RegistrationService;
use App\Service\ResponseFormatter;
use App\Service\SessionService;
use App\Service\TokenHelper;
use App\Service\TwoFactorLoginService;
use App\Service\UserService;
use App\Service\ValidationHelper;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RateLimiter\RequestRateLimiterInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\SecurityRequestAttributes;
use Symfony\Component\Validator\Validator\ValidatorInterface;

#[OA\Tag(name: 'Authentication', description: 'User authentication and token management')]
#[Route('/api/v1/auth', name: 'api_auth_')]
final class AuthController extends AbstractController
{
    public function __construct(
        private readonly UserService $userService,
        private readonly ResponseFormatter $responseFormatter,
        private readonly ValidatorInterface $validator,
        private readonly ApiLogger $apiLogger,
        private readonly RequestRateLimiterInterface $loginLimiter,
        private readonly RateLimiterFactory $registrationLimiter,
        private readonly RateLimiterFactory $passwordResetLimiter,
        private readonly RegistrationService $registrationService,
        private readonly ValidationHelper $validationHelper,
        private readonly PasswordResetService $passwordResetService,
        private readonly PasswordPolicyValidator $passwordPolicyValidator,
        private readonly EmailVerificationService $emailVerificationService,
        private readonly EmailService $emailService,
        private readonly AccountLockoutService $accountLockoutService,
        private readonly TwoFactorLoginService $twoFactorLoginService,
        private readonly SessionService $sessionService,
        private readonly RequestStack $requestStack,
        private readonly TokenHelper $tokenHelper,
    ) {
    }

    /**
     * Register a new user.
     */
    #[Route('/register', name: 'register', methods: ['POST'])]
    #[OA\Post(
        summary: 'Register a new user',
        description: 'Creates a new user account and returns an API token',
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['email', 'password'],
                properties: [
                    new OA\Property(property: 'email', type: 'string', format: 'email', example: 'user@example.com'),
                    new OA\Property(property: 'password', type: 'string', minLength: 12, example: 'SecurePass123'),
                ]
            )
        ),
        responses: [
            new OA\Response(
                response: 201,
                description: 'User created successfully',
                content: new OA\JsonContent(ref: '#/components/schemas/ApiResponse')
            ),
            new OA\Response(response: 400, description: 'User already exists'),
            new OA\Response(response: 403, description: 'Registration is turned off'),
            new OA\Response(response: 422, description: 'Validation error'),
            new OA\Response(response: 429, description: 'Rate limit exceeded'),
        ]
    )]
    public function register(Request $request): JsonResponse
    {
        if (!$this->registrationService->isOpen()) {
            return $this->responseFormatter->error(
                'Registration is turned off on this server',
                'REGISTRATION_CLOSED',
                Response::HTTP_FORBIDDEN
            );
        }

        // Rate limiting: 10 attempts per hour per IP
        $limiter = $this->registrationLimiter->create($request->getClientIp() ?? 'unknown');
        $limit = $limiter->consume(1);

        if (!$limit->isAccepted()) {
            $retryAfter = $limit->getRetryAfter();

            $this->apiLogger->logWarning('Registration rate limit exceeded', [
                'ip' => $request->getClientIp(),
                'retry_after' => $retryAfter->getTimestamp(),
            ]);

            $response = $this->responseFormatter->error(
                'Too many registration attempts. Please try again later.',
                'RATE_LIMIT_EXCEEDED',
                Response::HTTP_TOO_MANY_REQUESTS
            );

            $response->headers->set('Retry-After', (string) max(0, $retryAfter->getTimestamp() - time()));
            $response->headers->set('X-RateLimit-Remaining', '0');
            $response->headers->set('X-RateLimit-Reset', (string) $retryAfter->getTimestamp());

            return $response;
        }

        $data = $this->validationHelper->decodeJsonBody($request);

        $registerRequest = RegisterRequest::fromArray($data);

        // Validate the request
        $validationErrors = [];
        foreach ($this->validator->validate($registerRequest) as $error) {
            $validationErrors[$error->getPropertyPath()][] = $error->getMessage();
        }

        if ($registerRequest->password !== '') {
            $policyErrors = $this->passwordPolicyValidator->validate($registerRequest->password, $registerRequest->email);
            if ($policyErrors !== []) {
                $validationErrors['password'] = $policyErrors;
            }
        }

        if ($validationErrors !== []) {
            $this->apiLogger->logWarning('Registration validation failed', [
                'email_hash' => ApiLogger::hashEmail($registerRequest->email),
                'errors' => $validationErrors,
            ]);

            return $this->responseFormatter->error(
                'Validation failed',
                'VALIDATION_ERROR',
                Response::HTTP_UNPROCESSABLE_ENTITY,
                ['fields' => $validationErrors]
            );
        }

        // Check if user already exists
        $existingUser = $this->userService->findByEmail($registerRequest->email);
        if ($existingUser !== null) {
            $this->apiLogger->logWarning('Registration attempt for existing email', [
                'email_hash' => ApiLogger::hashEmail($registerRequest->email),
            ]);

            return $this->responseFormatter->error(
                'User with this email already exists',
                'USER_EXISTS',
                Response::HTTP_BAD_REQUEST
            );
        }

        // Create the user
        try {
            $result = $this->registrationService->register(
                $registerRequest->email,
                $registerRequest->password
            );

            $user = $result['user'];
            $plainToken = $result['token'];

            $this->apiLogger->logInfo('User registered successfully', [
                'user_id' => $user->getId(),
                'email_hash' => ApiLogger::hashEmail($user->getEmail()),
            ]);

            $userResponse = UserResponse::fromUser($user);
            $tokenResponse = new TokenResponse(
                $plainToken,
                $this->userService->getTokenExpiresAt($user)
            );

            return $this->responseFormatter->created([
                'user' => $userResponse->toArray(),
                'token' => $tokenResponse->token,
                'expiresAt' => $tokenResponse->expiresAt?->format(\DateTimeInterface::RFC3339),
            ]);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            throw $e;
        } catch (\Exception $e) {
            $this->apiLogger->logError($e, [
                'email_hash' => ApiLogger::hashEmail($registerRequest->email),
            ]);

            return $this->responseFormatter->error(
                'Failed to register user',
                'REGISTRATION_FAILED',
                Response::HTTP_INTERNAL_SERVER_ERROR
            );
        }
    }

    /**
     * Generate a new token (login).
     */
    #[Route('/token', name: 'token', methods: ['POST'])]
    #[OA\Post(
        summary: 'Login and get API token',
        description: 'Authenticates user credentials and returns an API token',
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['email', 'password'],
                properties: [
                    new OA\Property(property: 'email', type: 'string', format: 'email', example: 'user@example.com'),
                    new OA\Property(property: 'password', type: 'string', example: 'SecurePass123'),
                ]
            )
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Login successful',
                content: new OA\JsonContent(ref: '#/components/schemas/ApiResponse')
            ),
            new OA\Response(response: 401, description: 'Invalid credentials'),
            new OA\Response(response: 422, description: 'Validation error'),
            new OA\Response(response: 429, description: 'Rate limit exceeded'),
        ]
    )]
    public function token(Request $request): JsonResponse
    {
        $data = $this->validationHelper->decodeJsonBody($request);

        // Check if this is a 2FA challenge verification
        $challengeToken = $data['challengeToken'] ?? null;
        if ($challengeToken !== null) {
            return $this->verify2faChallenge($data, $request);
        }

        $loginRequest = LoginRequest::fromArray($data);

        // Validate the request
        $errors = $this->validator->validate($loginRequest);
        if (count($errors) > 0) {
            $validationErrors = [];
            foreach ($errors as $error) {
                $field = $error->getPropertyPath();
                $validationErrors[$field][] = $error->getMessage();
            }

            return $this->responseFormatter->error(
                'Validation failed',
                'VALIDATION_ERROR',
                Response::HTTP_UNPROCESSABLE_ENTITY,
                ['fields' => $validationErrors]
            );
        }

        // Shared with the web login form; the limiter reads the email from this attribute
        $request->attributes->set(SecurityRequestAttributes::LAST_USERNAME, $loginRequest->email);
        $limit = $this->loginLimiter->consume($request);

        if (!$limit->isAccepted()) {
            $retryAfter = $limit->getRetryAfter();

            $this->apiLogger->logWarning('Login rate limit exceeded', [
                'email_hash' => ApiLogger::hashEmail($loginRequest->email),
                'ip' => $request->getClientIp(),
                'retry_after' => $retryAfter->getTimestamp(),
            ]);

            $response = $this->responseFormatter->error(
                'Too many login attempts. Please try again later.',
                'RATE_LIMIT_EXCEEDED',
                Response::HTTP_TOO_MANY_REQUESTS
            );

            $response->headers->set('Retry-After', (string) max(0, $retryAfter->getTimestamp() - time()));
            $response->headers->set('X-RateLimit-Remaining', '0');
            $response->headers->set('X-RateLimit-Reset', (string) $retryAfter->getTimestamp());

            return $response;
        }

        // Find the user
        $user = $this->userService->findByEmail($loginRequest->email);
        if ($user === null) {
            $this->apiLogger->logWarning('Login attempt for non-existent user', [
                'email_hash' => ApiLogger::hashEmail($loginRequest->email),
                'ip' => $request->getClientIp(),
            ]);

            return $this->responseFormatter->error(
                'Invalid credentials',
                'INVALID_CREDENTIALS',
                Response::HTTP_UNAUTHORIZED
            );
        }

        // Check account lockout
        $this->accountLockoutService->checkLockout($user);

        // Validate password
        if (!$this->userService->validatePassword($user, $loginRequest->password)) {
            $this->accountLockoutService->recordFailedAttempt($user);

            $this->apiLogger->logWarning('Login attempt with invalid password', [
                'email_hash' => ApiLogger::hashEmail($loginRequest->email),
                'ip' => $request->getClientIp(),
            ]);

            return $this->responseFormatter->error(
                'Invalid credentials',
                'INVALID_CREDENTIALS',
                Response::HTTP_UNAUTHORIZED
            );
        }

        // Check if 2FA is required
        if ($this->twoFactorLoginService->requires2fa($user)) {
            $challengeData = $this->twoFactorLoginService->createChallenge($user);

            $this->apiLogger->logInfo('2FA challenge created for login', [
                'user_id' => $user->getId(),
                'email_hash' => ApiLogger::hashEmail($user->getEmail()),
            ]);

            return $this->responseFormatter->success([
                'twoFactorRequired' => true,
                'challengeToken' => $challengeData['challengeToken'],
                'expiresIn' => $challengeData['expiresIn'],
            ]);
        }

        return $this->completeLogin($user);
    }

    /**
     * Verify 2FA challenge and complete login.
     *
     * @param array<string, mixed> $data
     */
    private function verify2faChallenge(array $data, Request $request): JsonResponse
    {
        $dto = TwoFactorChallengeRequest::fromArray($data);

        $errors = $this->validator->validate($dto);
        if (count($errors) > 0) {
            $validationErrors = [];
            foreach ($errors as $error) {
                $field = $error->getPropertyPath();
                $validationErrors[$field][] = $error->getMessage();
            }

            return $this->responseFormatter->error(
                'Validation failed',
                'VALIDATION_ERROR',
                Response::HTTP_UNPROCESSABLE_ENTITY,
                ['fields' => $validationErrors]
            );
        }

        $user = $this->twoFactorLoginService->verifyChallenge($dto->challengeToken, $dto->code);
        if ($user === null) {
            $this->apiLogger->logWarning('2FA challenge verification failed', [
                'ip' => $request->getClientIp(),
            ]);

            return $this->responseFormatter->error(
                'Invalid or expired challenge token, or incorrect code',
                '2FA_VERIFICATION_FAILED',
                Response::HTTP_UNAUTHORIZED
            );
        }

        return $this->completeLogin($user);
    }

    /**
     * Complete login by generating token and recording success.
     */
    private function completeLogin(User $user): JsonResponse
    {
        $apiToken = $this->userService->generateNewApiToken($user);

        // Create session record
        $request = $this->requestStack->getCurrentRequest();
        if ($request !== null) {
            $this->sessionService->createSession($user, $apiToken, $request);

            $request->attributes->set(SecurityRequestAttributes::LAST_USERNAME, $user->getEmail());
            $this->loginLimiter->reset($request);
        }

        $this->accountLockoutService->recordSuccessfulLogin($user);

        $this->apiLogger->logInfo('User logged in successfully', [
            'user_id' => $user->getId(),
            'email_hash' => ApiLogger::hashEmail($user->getEmail()),
        ]);

        $tokenResponse = new TokenResponse(
            $apiToken,
            $this->userService->getTokenExpiresAt($user)
        );

        return $this->responseFormatter->success($tokenResponse->toArray());
    }

    /**
     * Revoke the current token (logout).
     */
    #[Route('/revoke', name: 'revoke_token', methods: ['POST'])]
    #[OA\Post(
        summary: 'Revoke API token (logout)',
        description: 'Invalidates the current API token',
        responses: [
            new OA\Response(response: 204, description: 'Token revoked successfully'),
            new OA\Response(response: 401, description: 'Not authenticated'),
        ]
    )]
    public function revokeToken(Request $request): JsonResponse
    {
        /** @var User|null $user */
        $user = $this->getUser();

        if ($user === null) {
            return $this->responseFormatter->error(
                'Not authenticated',
                'AUTHENTICATION_REQUIRED',
                Response::HTTP_UNAUTHORIZED
            );
        }

        // Delete the session before revoking the token
        $currentToken = $this->tokenHelper->extractFromRequest($request);
        if ($currentToken !== null) {
            $this->sessionService->deleteSessionByToken($currentToken);
        }

        $this->userService->revokeApiToken($user);

        $this->apiLogger->logInfo('User logged out (token revoked)', [
            'user_id' => $user->getId(),
            'email_hash' => ApiLogger::hashEmail($user->getEmail()),
        ]);

        return $this->responseFormatter->noContent();
    }

    /**
     * Refresh the current token.
     */
    #[Route('/refresh', name: 'refresh_token', methods: ['POST'])]
    #[OA\Post(
        summary: 'Refresh API token',
        description: 'Generates a new API token. Requires a valid (but possibly expired within 7 days) token.',
        responses: [
            new OA\Response(
                response: 200,
                description: 'Token refreshed successfully',
                content: new OA\JsonContent(ref: '#/components/schemas/ApiResponse')
            ),
            new OA\Response(response: 401, description: 'Invalid or expired token'),
        ]
    )]
    public function refreshToken(Request $request): JsonResponse
    {
        // Extract token from request (works even if expired)
        $token = $this->tokenHelper->extractFromRequest($request);

        if ($token === null) {
            return $this->responseFormatter->error(
                'API token not provided',
                'TOKEN_REQUIRED',
                Response::HTTP_UNAUTHORIZED
            );
        }

        // Find user by token without expiration check
        $user = $this->userService->findByApiTokenIgnoreExpiration($token);

        if ($user === null) {
            return $this->responseFormatter->error(
                'Invalid API token',
                'INVALID_TOKEN',
                Response::HTTP_UNAUTHORIZED
            );
        }

        // Check if token is too old (expired more than 7 days ago)
        $expiresAt = $user->getApiTokenExpiresAt();
        if ($expiresAt !== null) {
            $maxRefreshWindow = $expiresAt->modify('+7 days');
            if (new \DateTimeImmutable() > $maxRefreshWindow) {
                $this->apiLogger->logWarning('Token refresh attempt outside window', [
                    'user_id' => $user->getId(),
                    'expired_at' => $expiresAt->format(\DateTimeInterface::RFC3339),
                ]);

                return $this->responseFormatter->error(
                    'Token expired too long ago. Please login again.',
                    'TOKEN_REFRESH_EXPIRED',
                    Response::HTTP_UNAUTHORIZED
                );
            }
        }

        // Generate new token
        $apiToken = $this->userService->generateNewApiToken($user);
        $this->sessionService->replaceToken($token, $apiToken);

        $this->apiLogger->logInfo('Token refreshed successfully', [
            'user_id' => $user->getId(),
            'email_hash' => ApiLogger::hashEmail($user->getEmail()),
        ]);

        $tokenResponse = new TokenResponse(
            $apiToken,
            $this->userService->getTokenExpiresAt($user)
        );

        return $this->responseFormatter->success($tokenResponse->toArray());
    }

    /**
     * Get the current user's information.
     */
    #[Route('/me', name: 'me', methods: ['GET'])]
    #[OA\Get(
        summary: 'Get current user',
        description: 'Returns information about the authenticated user',
        responses: [
            new OA\Response(
                response: 200,
                description: 'User information',
                content: new OA\JsonContent(ref: '#/components/schemas/ApiResponse')
            ),
            new OA\Response(response: 401, description: 'Not authenticated'),
        ]
    )]
    public function me(): JsonResponse
    {
        /** @var User|null $user */
        $user = $this->getUser();

        if ($user === null) {
            return $this->responseFormatter->error(
                'Not authenticated',
                'AUTHENTICATION_REQUIRED',
                Response::HTTP_UNAUTHORIZED
            );
        }

        $userResponse = UserResponse::fromUser($user);

        return $this->responseFormatter->success($userResponse->toArray());
    }

    #[Route('/forgot-password', name: 'forgot_password', methods: ['POST'])]
    public function forgotPassword(Request $request): JsonResponse
    {
        $data = $this->validationHelper->decodeJsonBody($request);
        $dto = ForgotPasswordRequest::fromArray($data);

        $errors = $this->validator->validate($dto);
        if (count($errors) > 0) {
            $validationErrors = [];
            foreach ($errors as $error) {
                $field = $error->getPropertyPath();
                $validationErrors[$field][] = $error->getMessage();
            }

            return $this->responseFormatter->error(
                'Validation failed',
                'VALIDATION_ERROR',
                Response::HTTP_UNPROCESSABLE_ENTITY,
                ['fields' => $validationErrors]
            );
        }

        // Shared with the web form
        $limit = $this->passwordResetLimiter->create($request->getClientIp() ?? 'unknown')->consume();
        if (!$limit->isAccepted()) {
            $response = $this->responseFormatter->error(
                'Too many password reset attempts. Please try again later.',
                'RATE_LIMIT_EXCEEDED',
                Response::HTTP_TOO_MANY_REQUESTS
            );
            $response->headers->set('Retry-After', (string) max(0, $limit->getRetryAfter()->getTimestamp() - time()));

            return $response;
        }

        $this->passwordResetService->requestReset($dto->email);

        return $this->responseFormatter->success([
            'message' => 'If an account exists with this email, a reset link has been sent.',
        ]);
    }

    #[Route('/reset-password', name: 'reset_password', methods: ['POST'])]
    public function resetPassword(Request $request): JsonResponse
    {
        $data = $this->validationHelper->decodeJsonBody($request);
        $dto = ResetPasswordRequest::fromArray($data);

        $errors = $this->validator->validate($dto);
        if (count($errors) > 0) {
            $validationErrors = [];
            foreach ($errors as $error) {
                $field = $error->getPropertyPath();
                $validationErrors[$field][] = $error->getMessage();
            }

            return $this->responseFormatter->error(
                'Validation failed',
                'VALIDATION_ERROR',
                Response::HTTP_UNPROCESSABLE_ENTITY,
                ['fields' => $validationErrors]
            );
        }

        $this->passwordResetService->resetPassword($dto->token, $dto->password);

        return $this->responseFormatter->success([
            'message' => 'Password has been reset successfully.',
        ]);
    }

    #[Route('/reset-password/validate', name: 'validate_reset_token', methods: ['POST'])]
    public function validateResetToken(Request $request): JsonResponse
    {
        $data = $this->validationHelper->decodeJsonBody($request);
        $token = (string) ($data['token'] ?? '');

        $isValid = $this->passwordResetService->validateToken($token);

        return $this->responseFormatter->success(['valid' => $isValid]);
    }

    #[Route('/password-requirements', name: 'password_requirements', methods: ['GET'])]
    public function passwordRequirements(): JsonResponse
    {
        return $this->responseFormatter->success(
            $this->passwordPolicyValidator->getRequirements()
        );
    }

    #[Route('/me/password', name: 'change_password', methods: ['PATCH'])]
    public function changePassword(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();

        $data = $this->validationHelper->decodeJsonBody($request);
        $dto = ChangePasswordRequest::fromArray($data);

        $errors = $this->validator->validate($dto);
        if (count($errors) > 0) {
            $validationErrors = [];
            foreach ($errors as $error) {
                $field = $error->getPropertyPath();
                $validationErrors[$field][] = $error->getMessage();
            }

            return $this->responseFormatter->error(
                'Validation failed',
                'VALIDATION_ERROR',
                Response::HTTP_UNPROCESSABLE_ENTITY,
                ['fields' => $validationErrors]
            );
        }

        // Verify current password
        if (!$this->userService->validatePassword($user, $dto->currentPassword)) {
            return $this->responseFormatter->error(
                'Current password is incorrect',
                'INVALID_PASSWORD',
                Response::HTTP_BAD_REQUEST
            );
        }

        // Validate new password policy
        $policyErrors = $this->passwordPolicyValidator->validate(
            $dto->newPassword,
            $user->getEmail(),
            $user->getUsername()
        );

        if (!empty($policyErrors)) {
            return $this->responseFormatter->error(
                'Password does not meet requirements',
                'WEAK_PASSWORD',
                Response::HTTP_UNPROCESSABLE_ENTITY,
                ['errors' => $policyErrors]
            );
        }

        $this->userService->changePassword($user, $dto->newPassword);
        $this->emailService->sendPasswordChangedNotification($user);

        return $this->responseFormatter->success([
            'message' => 'Password changed successfully',
        ]);
    }

    #[Route('/verify-email/{token}', name: 'verify_email', methods: ['POST'])]
    public function verifyEmail(string $token): JsonResponse
    {
        $this->emailVerificationService->verifyEmail($token);

        return $this->responseFormatter->success([
            'message' => 'Email verified successfully',
        ]);
    }

    #[Route('/resend-verification', name: 'resend_verification', methods: ['POST'])]
    public function resendVerification(): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();

        $this->emailVerificationService->sendVerificationEmail($user);

        return $this->responseFormatter->success([
            'message' => 'Verification email sent',
        ]);
    }
}
