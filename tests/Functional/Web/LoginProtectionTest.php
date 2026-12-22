<?php

declare(strict_types=1);

namespace App\Tests\Functional\Web;

use App\Entity\User;
use App\Tests\Functional\ApiTestCase;
use Symfony\Component\HttpFoundation\RateLimiter\RequestRateLimiterInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\SecurityRequestAttributes;

/**
 * Password guessing limits on the web login form.
 */
final class LoginProtectionTest extends ApiTestCase
{
    private const PASSWORD = 'ValidPass123!';

    public function testWrongWebPasswordsLockTheAccount(): void
    {
        $user = $this->createUser('weblock@example.com', self::PASSWORD);

        for ($i = 0; $i < 20; $i++) {
            $this->submitLogin($user, 'WrongPassword123!');
        }

        $this->assertTrue($this->reload($user)->isLocked());

        $this->submitLogin($user, self::PASSWORD);
        $this->assertStringEndsWith('/login', (string) $this->client->getResponse()->headers->get('Location'));

        $this->client->followRedirect();
        $this->assertSelectorTextContains('.text-red-800', 'temporarily locked');
    }

    public function testSuccessfulWebLoginResetsFailedAttempts(): void
    {
        $user = $this->createUser('webreset@example.com', self::PASSWORD);

        $this->submitLogin($user, 'WrongPassword123!');
        $this->assertSame(1, $this->reload($user)->getFailedLoginAttempts());

        $this->submitLogin($user, self::PASSWORD);
        $this->assertSame(0, $this->reload($user)->getFailedLoginAttempts());
    }

    public function testInvalidCsrfTokenIsNotCountedAsWrongPassword(): void
    {
        $user = $this->createUser('webcsrf@example.com', self::PASSWORD);

        $this->client->request('POST', '/login', [
            '_username' => $user->getEmail(),
            '_password' => 'WrongPassword123!',
            '_csrf_token' => 'invalid',
        ]);

        $this->assertSame(0, $this->reload($user)->getFailedLoginAttempts());
    }

    public function testApiRequestsDoNotResetFailedAttempts(): void
    {
        $user = $this->createUser('apireset@example.com', self::PASSWORD);
        $this->submitLogin($user, 'WrongPassword123!');

        $this->client->request('GET', '/api/v1/auth/me', [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->getUserApiToken($user),
        ]);

        $this->assertResponseStatusCode(Response::HTTP_OK, $this->client->getResponse());
        $this->assertSame(1, $this->reload($user)->getFailedLoginAttempts());
    }

    public function testWebAndApiLoginsShareTheAttemptLimit(): void
    {
        $user = $this->createUser('throttled@example.com', self::PASSWORD);
        // Its own address, so the exhausted limit doesn't affect other tests
        $server = ['REMOTE_ADDR' => '203.0.113.7'];

        $request = Request::create('/login', 'POST', server: $server);
        $request->attributes->set(SecurityRequestAttributes::LAST_USERNAME, $user->getEmail());
        $limiter = static::getContainer()->get('app.login_rate_limiter');
        $this->assertInstanceOf(RequestRateLimiterInterface::class, $limiter);
        for ($i = 0; $i < 100; $i++) {
            $limiter->consume($request);
        }

        $this->client->setServerParameters($server);
        $this->submitLogin($user, self::PASSWORD);
        $this->assertStringEndsWith('/login', (string) $this->client->getResponse()->headers->get('Location'));

        $this->client->jsonRequest('POST', '/api/v1/auth/token', [
            'email' => $user->getEmail(),
            'password' => self::PASSWORD,
        ]);
        $this->assertResponseStatusCode(Response::HTTP_TOO_MANY_REQUESTS, $this->client->getResponse());
        $this->assertSame(0, $this->reload($user)->getFailedLoginAttempts());
    }

    private function submitLogin(User $user, string $password): void
    {
        $crawler = $this->client->request('GET', '/login');
        $this->client->submit($crawler->selectButton('Sign in')->form([
            '_username' => $user->getEmail(),
            '_password' => $password,
        ]));
    }

    private function reload(User $user): User
    {
        $this->entityManager->clear();

        return $this->entityManager->find(User::class, $user->getId());
    }
}
