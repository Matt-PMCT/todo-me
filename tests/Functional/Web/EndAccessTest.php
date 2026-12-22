<?php

declare(strict_types=1);

namespace App\Tests\Functional\Web;

use App\Entity\User;
use App\Service\ApiTokenService;
use App\Tests\Functional\ApiTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * Password changes, resets and "sign out" must end access that someone else may already have.
 */
final class EndAccessTest extends ApiTestCase
{
    private const PASSWORD = 'ValidPass123!';
    private const NEW_PASSWORD = 'BrandNewSecret456';

    public function testApiPasswordChangeEndsWebSessionsAndTheLoginToken(): void
    {
        $user = $this->createUser('api-change@example.com', self::PASSWORD);
        $namedToken = $this->createNamedToken($user);
        $browser = $this->openBrowser($user);

        $response = $this->apiRequest('PATCH', '/api/v1/auth/me/password', [
            'current_password' => self::PASSWORD,
            'new_password' => self::NEW_PASSWORD,
        ], ['Authorization' => 'Bearer '.$namedToken]);
        $this->assertResponseStatusCode(Response::HTTP_OK, $response);

        $this->assertBrowserIsSignedOut($browser);
        $this->assertTokenStatus(Response::HTTP_UNAUTHORIZED, (string) $this->getUserApiToken($user));
        $this->assertTokenStatus(Response::HTTP_OK, $namedToken);
    }

    public function testSettingsPasswordChangeKeepsOnlyThisBrowser(): void
    {
        $user = $this->createUser('web-change@example.com', self::PASSWORD);
        $namedToken = $this->createNamedToken($user);
        $otherBrowser = $this->openBrowser($user);
        $this->openBrowser($user);

        $crawler = $this->client->request('GET', '/settings/security');
        $this->client->submit($crawler->selectButton('Change password')->form([
            'current_password' => self::PASSWORD,
            'new_password' => self::NEW_PASSWORD,
            'new_password_confirm' => self::NEW_PASSWORD,
        ]));
        $this->assertResponseRedirects('/settings/security');

        $this->assertThisBrowserIsSignedIn();
        $this->assertBrowserIsSignedOut($otherBrowser);
        $this->assertTokenStatus(Response::HTTP_OK, $namedToken);
    }

    public function testSettingsPasswordChangeNeedsTheCurrentPassword(): void
    {
        $user = $this->createUser('web-wrong@example.com', self::PASSWORD);
        $hash = $user->getPasswordHash();
        $this->openBrowser($user);

        $crawler = $this->client->request('GET', '/settings/security');
        $this->client->submit($crawler->selectButton('Change password')->form([
            'current_password' => 'WrongPassword123!',
            'new_password' => self::NEW_PASSWORD,
            'new_password_confirm' => self::NEW_PASSWORD,
        ]));

        $this->entityManager->clear();
        $this->assertSame($hash, $this->entityManager->find(User::class, $user->getId())->getPasswordHash());
    }

    public function testSignOutOtherDevicesKeepsOnlyThisBrowser(): void
    {
        $user = $this->createUser('sign-out@example.com', self::PASSWORD);
        $namedToken = $this->createNamedToken($user);
        $otherBrowser = $this->openBrowser($user);
        $this->openBrowser($user);

        $crawler = $this->client->request('GET', '/settings/security');
        $this->client->submit($crawler->selectButton('Sign out all other devices')->form());

        $this->assertThisBrowserIsSignedIn();
        $this->assertBrowserIsSignedOut($otherBrowser);
        $this->assertTokenStatus(Response::HTTP_UNAUTHORIZED, (string) $this->getUserApiToken($user));
        $this->assertTokenStatus(Response::HTTP_OK, $namedToken);
    }

    public function testPasswordResetEndsEverythingIncludingNamedTokens(): void
    {
        $user = $this->createUser('reset-all@example.com', self::PASSWORD);
        $namedToken = $this->createNamedToken($user);
        $user->setPasswordResetToken(hash('sha256', 'reset-token'));
        $user->setPasswordResetExpiresAt(new \DateTimeImmutable('+1 hour'));
        $this->entityManager->flush();
        $browser = $this->openBrowser($user);

        $this->apiRequest('POST', '/api/v1/auth/reset-password', ['token' => 'reset-token', 'password' => self::NEW_PASSWORD]);

        $this->assertBrowserIsSignedOut($browser);
        $this->assertTokenStatus(Response::HTTP_UNAUTHORIZED, $namedToken);
    }

    public function testRevokingAnApiSessionEndsItsToken(): void
    {
        $user = $this->createUser('revoke@example.com', self::PASSWORD);
        $namedToken = $this->createNamedToken($user);
        $login = $this->getResponseData($this->apiRequest('POST', '/api/v1/auth/token', ['email' => $user->getEmail(), 'password' => self::PASSWORD]));

        // A refresh must not hide the session from the list
        $refreshed = $this->getResponseData($this->apiRequest('POST', '/api/v1/auth/refresh', null, ['Authorization' => 'Bearer '.$login['token']]));
        $auth = ['Authorization' => 'Bearer '.$namedToken];
        $sessions = $this->getResponseData($this->apiRequest('GET', '/api/v1/sessions', null, $auth))['sessions'];
        $this->assertCount(1, $sessions);

        $this->apiRequest('DELETE', '/api/v1/sessions/'.$sessions[0]['id'], null, $auth);

        $this->assertTokenStatus(Response::HTTP_UNAUTHORIZED, $refreshed['token']);
    }

    public function testCreatingATokenNeedsThePassword(): void
    {
        $user = $this->createUser('token-password@example.com', self::PASSWORD);

        foreach ([[], ['currentPassword' => 'WrongPassword123!']] as $extra) {
            $response = $this->authenticatedApiRequest($user, 'POST', '/api/v1/users/me/tokens', ['name' => 'Test'] + $extra);
            $this->assertResponseStatusCode(Response::HTTP_BAD_REQUEST, $response);
            $this->assertErrorCode($response, 'INVALID_PASSWORD');
        }
    }

    private function createNamedToken(User $user): string
    {
        return static::getContainer()->get(ApiTokenService::class)->createToken($user, 'Test')['plainToken'];
    }

    /**
     * Signs in as in a new browser and returns its cookies.
     *
     * @return Cookie[]
     */
    private function openBrowser(User $user): array
    {
        $this->client->getCookieJar()->clear();
        $crawler = $this->client->request('GET', '/login');
        $this->client->submit($crawler->selectButton('Sign in')->form(['_username' => $user->getEmail(), '_password' => self::PASSWORD]));
        $this->assertThisBrowserIsSignedIn();

        return $this->client->getCookieJar()->all();
    }

    private function assertThisBrowserIsSignedIn(): void
    {
        $this->client->request('GET', '/tasks');
        $this->assertResponseIsSuccessful();
        $this->client->request('GET', '/api/v1/tasks');
        $this->assertResponseIsSuccessful();
    }

    /**
     * @param Cookie[] $cookies
     */
    private function assertBrowserIsSignedOut(array $cookies): void
    {
        // The API first: a page visit would already end the session
        foreach (['/api/v1/tasks' => Response::HTTP_UNAUTHORIZED, '/tasks' => Response::HTTP_FOUND] as $path => $status) {
            $this->client->getCookieJar()->clear();
            foreach ($cookies as $cookie) {
                $this->client->getCookieJar()->set($cookie);
            }
            $this->client->request('GET', $path);
            $this->assertResponseStatusCodeSame($status, $path);
        }
    }

    private function assertTokenStatus(int $status, string $token): void
    {
        $this->client->getCookieJar()->clear();
        $this->assertResponseStatusCode($status, $this->apiRequest('GET', '/api/v1/auth/me', null, ['Authorization' => 'Bearer '.$token]));
    }
}
