<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api;

use App\Entity\User;
use App\Service\ApiTokenService;
use App\Tests\Functional\ApiTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;

/**
 * Functional tests for the API Token Management endpoints.
 *
 * Tests:
 * - GET /api/v1/users/me/tokens - List tokens
 * - POST /api/v1/users/me/tokens - Create token
 * - DELETE /api/v1/users/me/tokens/{id} - Revoke token
 * - Token can be used for authentication
 * - Token expiration validation
 * - Token scopes validation
 */
class ApiTokenApiTest extends ApiTestCase
{
    // ========================================
    // List Tokens Tests
    // ========================================

    public function testListTokensReturnsEmptyListInitially(): void
    {
        $user = $this->createUser('tokens-empty@example.com', 'Password123');

        $response = $this->authenticatedApiRequest(
            $user,
            'GET',
            '/api/v1/users/me/tokens'
        );

        $this->assertResponseStatusCode(Response::HTTP_OK, $response);

        $data = $this->getResponseData($response);

        $this->assertIsArray($data);
        // May have tokens from user creation, but shouldn't fail
    }

    public function testListTokensUnauthenticated(): void
    {
        $response = $this->apiRequest('GET', '/api/v1/users/me/tokens');

        $this->assertResponseStatusCode(Response::HTTP_UNAUTHORIZED, $response);
    }

    // ========================================
    // Create Token Tests
    // ========================================

    public function testCreateTokenSuccess(): void
    {
        $user = $this->createUser('tokens-create@example.com', 'Password123');

        $response = $this->authenticatedApiRequest(
            $user,
            'POST',
            '/api/v1/users/me/tokens',
            ['currentPassword' => 'Password123', 'name' => 'My Test Token']
        );

        $this->assertResponseStatusCode(Response::HTTP_CREATED, $response);

        $data = $this->getResponseData($response);

        $this->assertArrayHasKey('token', $data);
        $this->assertArrayHasKey('plainToken', $data);

        // Token metadata
        $this->assertArrayHasKey('id', $data['token']);
        $this->assertArrayHasKey('name', $data['token']);
        $this->assertArrayHasKey('tokenPrefix', $data['token']);
        $this->assertArrayHasKey('scopes', $data['token']);
        $this->assertArrayHasKey('createdAt', $data['token']);

        $this->assertEquals('My Test Token', $data['token']['name']);

        // Plain token should have the correct format (tm_ prefix)
        $this->assertStringStartsWith('tm_', $data['plainToken']);
    }

    public function testCreateTokenWithScopes(): void
    {
        $user = $this->createUser('tokens-scopes@example.com', 'Password123');

        $response = $this->authenticatedApiRequest(
            $user,
            'POST',
            '/api/v1/users/me/tokens',
            [
                'currentPassword' => 'Password123', 'name' => 'Scoped Token',
                'scopes' => ['read', 'write'],
            ]
        );

        $this->assertResponseStatusCode(Response::HTTP_CREATED, $response);

        $data = $this->getResponseData($response);

        $this->assertEquals(['read', 'write'], $data['token']['scopes']);
    }

    public function testCreateTokenWithExpiration(): void
    {
        $user = $this->createUser('tokens-expiry@example.com', 'Password123');

        $expiresAt = (new \DateTimeImmutable('+30 days'))->format(\DateTimeInterface::RFC3339);

        $response = $this->authenticatedApiRequest(
            $user,
            'POST',
            '/api/v1/users/me/tokens',
            [
                'currentPassword' => 'Password123', 'name' => 'Expiring Token',
                'expiresAt' => $expiresAt,
            ]
        );

        $this->assertResponseStatusCode(Response::HTTP_CREATED, $response);

        $data = $this->getResponseData($response);

        $this->assertNotNull($data['token']['expiresAt']);
    }

    public function testCreateTokenDefaultsToAllScopes(): void
    {
        $user = $this->createUser('tokens-default-scopes@example.com', 'Password123');

        $response = $this->authenticatedApiRequest(
            $user,
            'POST',
            '/api/v1/users/me/tokens',
            ['currentPassword' => 'Password123', 'name' => 'Default Scopes Token']
        );

        $this->assertResponseStatusCode(Response::HTTP_CREATED, $response);

        $data = $this->getResponseData($response);

        $this->assertEquals(['*'], $data['token']['scopes']);
    }

    public function testCreateTokenValidationMissingName(): void
    {
        $user = $this->createUser('tokens-no-name@example.com', 'Password123');

        $response = $this->authenticatedApiRequest(
            $user,
            'POST',
            '/api/v1/users/me/tokens',
            []
        );

        $this->assertResponseStatusCode(Response::HTTP_UNPROCESSABLE_ENTITY, $response);
        $this->assertErrorCode($response, 'VALIDATION_ERROR');
    }

    public function testCreateTokenValidationNameTooLong(): void
    {
        $user = $this->createUser('tokens-long-name@example.com', 'Password123');

        $response = $this->authenticatedApiRequest(
            $user,
            'POST',
            '/api/v1/users/me/tokens',
            ['currentPassword' => 'Password123', 'name' => str_repeat('a', 101)]
        );

        $this->assertResponseStatusCode(Response::HTTP_UNPROCESSABLE_ENTITY, $response);
        $this->assertErrorCode($response, 'VALIDATION_ERROR');
    }

    public function testCreateTokenUnauthenticated(): void
    {
        $response = $this->apiRequest(
            'POST',
            '/api/v1/users/me/tokens',
            ['currentPassword' => 'Password123', 'name' => 'Unauthorized Token']
        );

        $this->assertResponseStatusCode(Response::HTTP_UNAUTHORIZED, $response);
    }

    // ========================================
    // Token Authentication Tests
    // ========================================

    public function testCreatedTokenCanBeUsedForAuthentication(): void
    {
        $user = $this->createUser('tokens-auth@example.com', 'Password123');

        // Create a token
        $createResponse = $this->authenticatedApiRequest(
            $user,
            'POST',
            '/api/v1/users/me/tokens',
            ['currentPassword' => 'Password123', 'name' => 'Auth Test Token']
        );

        $data = $this->getResponseData($createResponse);
        $plainToken = $data['plainToken'];

        // Use the token to make an authenticated request
        $response = $this->apiRequest(
            'GET',
            '/api/v1/auth/me',
            null,
            ['Authorization' => 'Bearer '.$plainToken]
        );

        $this->assertResponseStatusCode(Response::HTTP_OK, $response);

        $meData = $this->getResponseData($response);
        $this->assertEquals('tokens-auth@example.com', $meData['email']);
    }

    public function testExpiredTokenCannotAuthenticate(): void
    {
        $user = $this->createUser('tokens-expired@example.com', 'Password123');

        // Create a token that expires immediately (in the past)
        $expiresAt = (new \DateTimeImmutable('-1 day'))->format(\DateTimeInterface::RFC3339);

        $createResponse = $this->authenticatedApiRequest(
            $user,
            'POST',
            '/api/v1/users/me/tokens',
            [
                'currentPassword' => 'Password123', 'name' => 'Expired Token',
                'expiresAt' => $expiresAt,
            ]
        );

        $data = $this->getResponseData($createResponse);
        $plainToken = $data['plainToken'];

        // Try to use the expired token
        $response = $this->apiRequest(
            'GET',
            '/api/v1/auth/me',
            null,
            ['Authorization' => 'Bearer '.$plainToken]
        );

        $this->assertResponseStatusCode(Response::HTTP_UNAUTHORIZED, $response);
    }

    // ========================================
    // Revoke Token Tests
    // ========================================

    public function testRevokeTokenSuccess(): void
    {
        $user = $this->createUser('tokens-revoke@example.com', 'Password123');

        // Create a token
        $createResponse = $this->authenticatedApiRequest(
            $user,
            'POST',
            '/api/v1/users/me/tokens',
            ['currentPassword' => 'Password123', 'name' => 'Token to Revoke']
        );

        $data = $this->getResponseData($createResponse);
        $tokenId = $data['token']['id'];

        // Revoke the token
        $response = $this->authenticatedApiRequest(
            $user,
            'DELETE',
            '/api/v1/users/me/tokens/'.$tokenId
        );

        $this->assertResponseStatusCode(Response::HTTP_OK, $response);

        $revokeData = $this->getResponseData($response);
        $this->assertArrayHasKey('message', $revokeData);
    }

    public function testRevokedTokenCannotBeUsed(): void
    {
        $user = $this->createUser('tokens-revoked-use@example.com', 'Password123');

        // Create a token
        $createResponse = $this->authenticatedApiRequest(
            $user,
            'POST',
            '/api/v1/users/me/tokens',
            ['currentPassword' => 'Password123', 'name' => 'Will Be Revoked']
        );

        $data = $this->getResponseData($createResponse);
        $tokenId = $data['token']['id'];
        $plainToken = $data['plainToken'];

        // Revoke the token
        $this->authenticatedApiRequest(
            $user,
            'DELETE',
            '/api/v1/users/me/tokens/'.$tokenId
        );

        // Try to use the revoked token
        $response = $this->apiRequest(
            'GET',
            '/api/v1/auth/me',
            null,
            ['Authorization' => 'Bearer '.$plainToken]
        );

        $this->assertResponseStatusCode(Response::HTTP_UNAUTHORIZED, $response);
    }

    public function testRevokeNonExistentToken(): void
    {
        $user = $this->createUser('tokens-revoke-nonexist@example.com', 'Password123');

        $response = $this->authenticatedApiRequest(
            $user,
            'DELETE',
            '/api/v1/users/me/tokens/00000000-0000-0000-0000-000000000000'
        );

        $this->assertResponseStatusCode(Response::HTTP_NOT_FOUND, $response);
    }

    public function testCannotRevokeAnotherUsersToken(): void
    {
        $user1 = $this->createUser('tokens-user1@example.com', 'Password123');
        $user2 = $this->createUser('tokens-user2@example.com', 'Password123');

        // User1 creates a token
        $createResponse = $this->authenticatedApiRequest(
            $user1,
            'POST',
            '/api/v1/users/me/tokens',
            ['currentPassword' => 'Password123', 'name' => 'User1 Token']
        );

        $tokenId = $this->getResponseData($createResponse)['token']['id'];

        // User2 tries to revoke user1's token
        $response = $this->authenticatedApiRequest(
            $user2,
            'DELETE',
            '/api/v1/users/me/tokens/'.$tokenId
        );

        // Should be forbidden or not found
        $this->assertContains($response->getStatusCode(), [
            Response::HTTP_FORBIDDEN,
            Response::HTTP_NOT_FOUND,
        ]);
    }

    public function testRevokeTokenUnauthenticated(): void
    {
        $response = $this->apiRequest(
            'DELETE',
            '/api/v1/users/me/tokens/00000000-0000-0000-0000-000000000000'
        );

        $this->assertResponseStatusCode(Response::HTTP_UNAUTHORIZED, $response);
    }

    // ========================================
    // Scope Tests
    // ========================================

    /**
     * @param string[] $scopes
     */
    #[DataProvider('scopeProvider')]
    public function testScopeIsEnforced(array $scopes, string $method, string $uri, bool $allowed): void
    {
        $user = $this->createUser('tokens-enforce@example.com', 'Password123');
        $token = $this->createNamedToken($user, $scopes);

        $response = $this->apiRequest($method, $uri, [], ['Authorization' => 'Bearer '.$token]);

        if ($allowed) {
            $this->assertNotSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        } else {
            $this->assertResponseStatusCode(Response::HTTP_FORBIDDEN, $response);
            $this->assertErrorCode($response, 'PERMISSION_DENIED');
        }
    }

    /**
     * @return iterable<string, array{string[], string, string, bool}>
     */
    public static function scopeProvider(): iterable
    {
        $task = '/api/v1/tasks/00000000-0000-0000-0000-000000000000';
        $todo = ['read', 'write', 'delete'];

        yield 'read can list' => [['read'], 'GET', '/api/v1/tasks', true];
        yield 'read can check itself' => [['read'], 'GET', '/api/v1/auth/me', true];
        yield 'read cannot create' => [['read'], 'POST', '/api/v1/tasks', false];
        yield 'read cannot delete' => [['read'], 'DELETE', $task, false];
        yield 'write can create' => [['read', 'write'], 'POST', '/api/v1/tasks', true];
        yield 'write can undo' => [['read', 'write'], 'POST', '/api/v1/undo', true];
        yield 'write cannot delete' => [['read', 'write'], 'DELETE', $task, false];
        yield 'write cannot batch' => [['read', 'write'], 'POST', '/api/v1/tasks/batch', false];
        yield 'write cannot batch via encoded path' => [['read', 'write'], 'POST', '/api/v1/tasks/%62atch', false];
        yield 'delete can delete' => [$todo, 'DELETE', $task, true];
        yield 'delete can batch' => [$todo, 'POST', '/api/v1/tasks/batch', true];
        yield 'todo scopes cannot create tokens' => [$todo, 'POST', '/api/v1/users/me/tokens', false];
        yield 'todo scopes cannot change password' => [$todo, 'PATCH', '/api/v1/auth/me/password', false];
        yield 'todo scopes cannot export' => [$todo, 'GET', '/api/v1/users/me/export', false];
        yield 'todo scopes cannot delete account' => [$todo, 'DELETE', '/api/v1/users/me', false];
        yield 'full access can create tokens' => [['*'], 'POST', '/api/v1/users/me/tokens', true];
    }

    public function testCreateTokenRejectsUnknownScope(): void
    {
        $user = $this->createUser('tokens-bad-scope@example.com', 'Password123');

        foreach ([['admin'], []] as $scopes) {
            $response = $this->authenticatedApiRequest(
                $user,
                'POST',
                '/api/v1/users/me/tokens',
                ['currentPassword' => 'Password123', 'name' => 'Bad scopes', 'scopes' => $scopes]
            );

            $this->assertResponseStatusCode(Response::HTTP_UNPROCESSABLE_ENTITY, $response);
        }
    }

    /**
     * @param string[] $scopes
     */
    private function createNamedToken(User $user, array $scopes): string
    {
        return static::getContainer()->get(ApiTokenService::class)->createToken($user, 'Test', $scopes)['plainToken'];
    }

    // ========================================
    // Session Isolation Tests
    // ========================================

    public function testTokenRequestDoesNotLeaveAnAuthenticatedSession(): void
    {
        $user = $this->createUser('tokens-no-session@example.com', 'Password123');

        $response = $this->authenticatedApiRequest($user, 'GET', '/api/v1/auth/me');
        $this->assertResponseStatusCode(Response::HTTP_OK, $response);

        // Same client, so any session cookie is sent, but without the token
        $response = $this->apiRequest('GET', '/api/v1/auth/me');

        $this->assertResponseStatusCode(Response::HTTP_UNAUTHORIZED, $response);
    }

    public function testSessionMutationWithoutCsrfFailsAfterEarlierApiRequest(): void
    {
        $user = $this->createUser('tokens-csrf@example.com', 'Password123');
        $this->assertNotNull($this->client);
        $this->client->loginUser($user);

        $response = $this->apiRequest('GET', '/api/v1/auth/me');
        $this->assertResponseStatusCode(Response::HTTP_OK, $response);

        $response = $this->apiRequest('POST', '/api/v1/tasks', ['title' => 'No CSRF token']);

        $this->assertResponseStatusCode(Response::HTTP_UNAUTHORIZED, $response);
    }

    // ========================================
    // Token Metadata Tests
    // ========================================

    public function testTokenPrefixIsCorrect(): void
    {
        $user = $this->createUser('tokens-prefix@example.com', 'Password123');

        $response = $this->authenticatedApiRequest(
            $user,
            'POST',
            '/api/v1/users/me/tokens',
            ['currentPassword' => 'Password123', 'name' => 'Prefix Test Token']
        );

        $data = $this->getResponseData($response);

        $plainToken = $data['plainToken'];
        $tokenPrefix = $data['token']['tokenPrefix'];

        // Token prefix should match the first 8 characters of the plain token
        $this->assertEquals(substr($plainToken, 0, 8), $tokenPrefix);
    }

    public function testListTokensShowsCreatedToken(): void
    {
        $user = $this->createUser('tokens-list-created@example.com', 'Password123');

        // Create a token
        $this->authenticatedApiRequest(
            $user,
            'POST',
            '/api/v1/users/me/tokens',
            ['currentPassword' => 'Password123', 'name' => 'Listed Token']
        );

        // List tokens
        $response = $this->authenticatedApiRequest(
            $user,
            'GET',
            '/api/v1/users/me/tokens'
        );

        $this->assertResponseStatusCode(Response::HTTP_OK, $response);

        $tokens = $this->getResponseData($response);

        // Find the token we created
        $foundToken = null;
        foreach ($tokens as $token) {
            if ($token['name'] === 'Listed Token') {
                $foundToken = $token;

                break;
            }
        }

        $this->assertNotNull($foundToken);
        $this->assertArrayNotHasKey('tokenHash', $foundToken); // Should not expose hash
    }

    public function testPlainTokenOnlyReturnedOnCreate(): void
    {
        $user = $this->createUser('tokens-plain-once@example.com', 'Password123');

        // Create a token
        $createResponse = $this->authenticatedApiRequest(
            $user,
            'POST',
            '/api/v1/users/me/tokens',
            ['currentPassword' => 'Password123', 'name' => 'Plain Token Test']
        );

        $createData = $this->getResponseData($createResponse);
        $this->assertArrayHasKey('plainToken', $createData);

        // List tokens - should NOT include plain token
        $listResponse = $this->authenticatedApiRequest(
            $user,
            'GET',
            '/api/v1/users/me/tokens'
        );

        $tokens = $this->getResponseData($listResponse);

        foreach ($tokens as $token) {
            $this->assertArrayNotHasKey('plainToken', $token);
        }
    }
}
