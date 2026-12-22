<?php

declare(strict_types=1);

namespace App\Tests\Functional\Web;

use App\Entity\User;
use App\Tests\Functional\ApiTestCase;
use Symfony\Component\HttpFoundation\Response;

final class RegistrationTest extends ApiTestCase
{
    private const PASSWORD = 'SecurePassword123';

    protected function setUp(): void
    {
        $this->setRegistrationEnabled('0');
        parent::setUp();
    }

    protected function tearDown(): void
    {
        $this->setRegistrationEnabled('1');
        parent::tearDown();
    }

    public function testRegistrationIsClosedOnceAnAccountExists(): void
    {
        $this->createUser('existing@example.com');

        $this->client->request('GET', '/login');
        $this->assertSelectorNotExists('a[href$="/register"]');

        $this->client->request('GET', '/register');
        $this->assertResponseRedirects('/login');

        $this->client->request('POST', '/register', [
            'email' => 'new@example.com',
            'password' => self::PASSWORD,
            'password_confirm' => self::PASSWORD,
        ]);
        $this->assertResponseRedirects('/login');

        $this->client->jsonRequest('POST', '/api/v1/auth/register', [
            'email' => 'new@example.com',
            'password' => self::PASSWORD,
        ]);
        $this->assertResponseStatusCode(Response::HTTP_FORBIDDEN, $this->client->getResponse());
        $this->assertErrorCode($this->client->getResponse(), 'REGISTRATION_CLOSED');

        $this->assertNull($this->findUser('new@example.com'));
    }

    public function testFirstAccountCanRegisterAndGetsAVerificationEmail(): void
    {
        $this->entityManager->createQuery('DELETE FROM '.User::class)->execute();

        $this->client->jsonRequest('POST', '/api/v1/auth/register', [
            'email' => 'first@example.com',
            'password' => self::PASSWORD,
        ]);

        $this->assertResponseStatusCode(Response::HTTP_CREATED, $this->client->getResponse());
        $this->assertEmailCount(1);
        $this->assertFalse($this->findUser('first@example.com')->isEmailVerified());
    }

    private function findUser(string $email): ?User
    {
        return $this->entityManager->getRepository(User::class)->findOneBy(['email' => $email]);
    }

    private function setRegistrationEnabled(string $value): void
    {
        $_ENV['REGISTRATION_ENABLED'] = $_SERVER['REGISTRATION_ENABLED'] = $value;
    }
}
