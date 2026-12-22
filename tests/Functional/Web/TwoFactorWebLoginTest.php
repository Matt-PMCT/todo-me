<?php

declare(strict_types=1);

namespace App\Tests\Functional\Web;

use App\Entity\User;
use App\Interface\EncryptionServiceInterface;
use App\Service\RedisService;
use App\Service\TotpService;
use App\Tests\Functional\ApiTestCase;
use Symfony\Component\HttpFoundation\Response;

final class TwoFactorWebLoginTest extends ApiTestCase
{
    private const PASSWORD = 'ValidPass123!';

    private string $secret = '';

    public function testPasswordAloneDoesNotSignIn(): void
    {
        $this->submitPassword($this->createTwoFactorUser());

        $this->assertResponseRedirects('/login/2fa');
        $this->assertNull($this->client->getCookieJar()->get('REMEMBERME'));

        $this->client->request('GET', '/tasks');
        $this->assertStringEndsWith('/login', (string) $this->client->getResponse()->headers->get('Location'));

        $this->client->request('GET', '/api/v1/tasks');
        $this->assertResponseStatusCode(Response::HTTP_UNAUTHORIZED, $this->client->getResponse());
    }

    public function testCorrectCodeSignsIn(): void
    {
        $user = $this->createTwoFactorUser();
        $user->setFailedLoginAttempts(3);
        $this->entityManager->flush();

        $this->submitPassword($user);
        $this->submitCode((new TotpService())->getCurrentCode($this->secret));

        $this->assertStringEndsWith('/tasks', (string) $this->client->getResponse()->headers->get('Location'));
        $this->assertNotNull($this->client->getCookieJar()->get('REMEMBERME'));
        $this->client->request('GET', '/tasks');
        $this->assertResponseIsSuccessful();

        $this->entityManager->clear();
        $this->assertSame(0, $this->entityManager->find(User::class, $user->getId())->getFailedLoginAttempts());
    }

    public function testWrongCodeCanBeRetriedButNotForever(): void
    {
        $this->submitPassword($this->createTwoFactorUser());

        for ($i = 0; $i < 10; $i++) {
            $this->submitCode('000000');
            $this->assertStringEndsWith('/login/2fa', (string) $this->client->getResponse()->headers->get('Location'));
        }

        $this->client->followRedirect();
        $this->assertSelectorTextContains('[role="alert"]', 'incorrect');

        // Even the right code is refused once the limit is reached
        $this->submitCode((new TotpService())->getCurrentCode($this->secret));
        $this->assertStringEndsWith('/login/2fa', (string) $this->client->getResponse()->headers->get('Location'));
        $this->client->followRedirect();
        $this->assertSelectorTextContains('[role="alert"]', 'Too many incorrect codes');
    }

    public function testWrongPasswordDoesNotRevealTwoFactor(): void
    {
        $this->submitPassword($this->createTwoFactorUser(), 'WrongPassword123!');

        $this->assertStringEndsWith('/login', (string) $this->client->getResponse()->headers->get('Location'));
    }

    public function testCodePageNeedsAPendingSignIn(): void
    {
        $this->client->request('GET', '/login/2fa');

        $this->assertResponseRedirects('/login');
    }

    public function testRecoveryLinkOnlyWorksAfterConfirming(): void
    {
        $user = $this->createTwoFactorUser();
        static::getContainer()->get(RedisService::class)->setJson('2fa_recovery:test-token', ['userId' => $user->getId()], 60);

        $crawler = $this->client->request('GET', '/2fa-recovery?token=test-token');
        $this->assertTrue($this->reload($user)->isTwoFactorEnabled(), 'Opening the link must not turn 2FA off');

        $this->client->submit($crawler->selectButton('Turn off two-factor authentication')->form());

        $this->assertResponseRedirects('/login');
        $this->assertFalse($this->reload($user)->isTwoFactorEnabled());
    }

    public function testRecoveryEmailCanBeRequested(): void
    {
        $user = $this->createTwoFactorUser();

        $crawler = $this->client->request('GET', '/2fa-recovery');
        $this->client->submit($crawler->selectButton('Send recovery link')->form(['email' => $user->getEmail()]));

        $this->assertResponseIsSuccessful();
        $this->assertEmailCount(1);
    }

    private function createTwoFactorUser(): User
    {
        $user = $this->createUser('web2fa'.uniqid().'@example.com', self::PASSWORD);
        $this->secret = (new TotpService())->generateSecret();
        $user->setTwoFactorEnabled(true);
        $user->setTotpSecret(static::getContainer()->get(EncryptionServiceInterface::class)->encrypt($this->secret));
        $user->setBackupCodes([]);
        $this->entityManager->flush();

        return $user;
    }

    private function submitPassword(User $user, string $password = self::PASSWORD): void
    {
        $crawler = $this->client->request('GET', '/login');
        $this->client->submit($crawler->selectButton('Sign in')->form(['_username' => $user->getEmail(), '_password' => $password]));
    }

    private function submitCode(string $code): void
    {
        $crawler = $this->client->request('GET', '/login/2fa');
        $this->client->submit($crawler->selectButton('Verify')->form(['code' => $code]));
    }

    private function reload(User $user): User
    {
        $this->entityManager->clear();

        return $this->entityManager->find(User::class, $user->getId());
    }
}
