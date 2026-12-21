<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\ApiToken;

/**
 * Maps API requests to the named-token scope they require.
 *
 * Limited scopes only reach todo data. Everything else (account, password, tokens, sessions,
 * export, ...) needs full access, so a limited token cannot be used to take over the account.
 */
final class ApiTokenScopeMap
{
    private const TODO_DATA = '#^/api/v1/(tasks|projects|tags|saved-filters|search|autocomplete|parse|undo)(/|$)#';
    private const TOKEN_CHECK_PATH = '/api/v1/auth/me';
    private const BATCH_PATH = '/api/v1/tasks/batch';

    public static function isAllowed(ApiToken $token, string $method, string $path): bool
    {
        // The router matches decoded paths, so check the same thing (e.g. /tasks/%62atch)
        $path = rawurldecode($path);

        if ($method === 'GET' && $path === self::TOKEN_CHECK_PATH) {
            return true;
        }

        return $token->hasScope(self::requiredScope($method, $path));
    }

    private static function requiredScope(string $method, string $path): string
    {
        if (preg_match(self::TODO_DATA, $path) !== 1) {
            return ApiToken::SCOPE_ALL;
        }

        // A batch can contain delete operations
        if ($method === 'DELETE' || $path === self::BATCH_PATH) {
            return ApiToken::SCOPE_DELETE;
        }

        return in_array($method, ['GET', 'HEAD'], true) ? ApiToken::SCOPE_READ : ApiToken::SCOPE_WRITE;
    }
}
