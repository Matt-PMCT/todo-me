# Security Documentation

This document describes the security measures implemented in the todo-me application.

## Authentication

### API Token Authentication

The API uses token-based authentication with two supported methods:

1. **Bearer Token** (recommended)
   ```
   Authorization: Bearer <token>
   ```

2. **X-API-Key Header**
   ```
   X-API-Key: <token>
   ```

### Token Properties

| Property | Value |
|----------|-------|
| Format | 64-character hex string (256 bits) |
| Generation | Cryptographically secure random bytes |
| Default TTL | 48 hours |
| Refresh window | Up to 7 days after expiration |

### Token Lifecycle

1. **Generation**: Tokens are generated using `random_bytes(32)` converted to hex
2. **Storage**: Tokens are hashed with SHA256 before storage (never stored in plaintext)
3. **Expiration**: Tokens expire after 48 hours (configurable via `API_TOKEN_TTL_HOURS`)
4. **Refresh**: Expired tokens can be refreshed within 7 days
5. **Revocation**: Tokens can be explicitly revoked via `/api/v1/auth/revoke`

### Named API Tokens and Scopes

Named tokens (`tm_` prefix, created in Settings > API Tokens) are for integrations such as the MCP server. They last until their expiration date, if one is set, or until revoked. Scopes limit what they can do:

| Scope | Allows |
|-------|--------|
| `read` | Read todo data (tasks, projects, tags, saved filters, search) |
| `write` | Create and update todo data, including undo |
| `delete` | Delete todo data, and batch operations |
| `*` | Everything, including account settings, password, tokens and export |

A request outside the token's scopes gets a 403 with code `PERMISSION_DENIED`. Anything that is not todo data needs `*`. The mapping is in `src/Security/ApiTokenScopeMap.php`.

API requests never create a login session, so a revoked token stops working immediately.

### Web UI Authentication (Session-Based)

For requests originating from the web browser interface, the application uses session-based authentication instead of API tokens:

1. **Session Cookie**: HttpOnly, Secure, SameSite=Strict
2. **CSRF Protection**: X-CSRF-Token header required for state-changing operations (POST, PUT, PATCH, DELETE)
3. **No Token Exposure**: API tokens are never exposed to frontend JavaScript

This dual-auth system prevents token theft via:
- Malicious browser extensions
- XSS vulnerabilities
- Page source inspection
- Browser developer tools

External API clients (mobile apps, integrations, scripts) continue using token-based authentication via `Authorization: Bearer` or `X-API-Key` headers.

### CSRF Protection

Web UI AJAX requests must include a CSRF token for state-changing operations:

```javascript
// CSRF token is embedded in meta tag
const csrfToken = document.querySelector('meta[name="csrf-token"]').content;

// Include in request headers
fetch('/api/v1/tasks', {
    method: 'POST',
    headers: {
        'Content-Type': 'application/json',
        'X-CSRF-Token': csrfToken
    },
    credentials: 'same-origin',
    body: JSON.stringify(data)
});
```

The CSRF token is validated by `SessionApiAuthenticator` for all mutation requests.

### Ending Access

| Action | Web sessions and remember-me | API login token | Named tokens |
|--------|------------------------------|-----------------|--------------|
| Change password | Ended, except the browser used in Settings | Ended | Kept |
| Reset password by email | Ended | Ended | **Deleted** |
| Recover two-factor authentication by email | Ended | Ended | Kept |
| "Sign out all other devices" in Settings | Ended, except this browser | Ended | Kept |
| `DELETE /api/v1/sessions/{id}` | Kept | Ended | Kept |
| `POST /api/v1/sessions/revoke-others` | Ended | Ended, unless used for the request | Kept |

Each user has a session version. Raising it ends every web session and remember-me cookie at once, on pages and the API. A single browser can't be signed out from another one. Creating a named token requires the account's password.

## Registration and Email Verification

- Registration is off by default (`REGISTRATION_ENABLED=0`). Only the first account on a new installation can register.
- New accounts get a verification email. Until the address is verified, the account works but gets no notification emails. Settings has a button to send the email again.

## Password Security

### Hashing

Passwords are hashed using Symfony's automatic algorithm selection:

```yaml
# config/packages/security.yaml
security:
    password_hashers:
        Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface: 'auto'
```

The `'auto'` setting uses the best available algorithm for the current PHP version (bcrypt or argon2), with Symfony managing cost factors and algorithm upgrades automatically.

### Requirements

- Minimum 12 characters
- At least one uppercase letter
- At least one lowercase letter
- At least one number
- Cannot be a common password
- Cannot contain the user's email or username

## Two-Factor Authentication

### TOTP Implementation

Two-factor authentication uses Time-based One-Time Passwords (TOTP) per RFC 6238:

| Property | Value |
|----------|-------|
| Algorithm | SHA-1 |
| Digits | 6 |
| Period | 30 seconds |
| Drift tolerance | ±1 period |
| Issuer | TodoMe |

Users scan a QR code with an authenticator app (Google Authenticator, Authy, etc.) to register their device.

### Backup Codes

When 2FA is enabled, users receive 10 backup codes for account recovery:

- Each code is 8 alphanumeric characters (format: `XXXX-XXXX`)
- Codes are single-use and marked as consumed after verification
- Codes are hashed before storage using the same hasher as passwords
- Users can regenerate codes at any time (invalidates previous codes)

### Challenge Token Flow

When a user with 2FA enabled attempts to log in:

1. User submits email/password to `/auth/token`
2. Server validates credentials and returns a challenge token (valid 5 minutes)
3. User submits challenge token + TOTP code to `/auth/token`
4. Server validates TOTP (or backup code) and returns API token

This flow ensures the password is verified before requesting the second factor.

On the web, the sign-in page sends these users to a second page that asks for the code. They have 5 minutes, and are not signed in on the web or the API until the code is right.

Web and API share a limit of 10 code attempts per hour for each account.

### Recovery

Users who lose access to their authenticator can recover via email. Anyone who controls the mailbox can therefore turn off 2FA.

1. User requests recovery on the `/2fa-recovery` page (linked from the code page), or with the API at `/2fa/recovery/request`
2. Server sends recovery link to registered email (valid 24 hours)
3. User opens the link and confirms. Opening it alone changes nothing. The API equivalent is `/2fa/recovery/complete`
4. 2FA is disabled and API token is invalidated

Users must then log in again and can re-enable 2FA if desired.

## Rate Limiting

### Limits by Endpoint Type

| Endpoint | Limit | Window |
|----------|-------|--------|
| Login, web and `/auth/token` together | 5 attempts per email and IP address, 25 per IP address | 15 minutes |
| Two-factor codes | 10 attempts per account | 1 hour |
| Password reset email | 10 requests per IP address | 1 hour |
| Invalid API tokens | 100 per IP address | 1 hour |
| Registration | 10 attempts | 1 hour |
| Authenticated requests | 1000 requests | 1 hour |
| Anonymous requests | 1000 requests | 1 hour |

IP limits depend on the app seeing real visitor addresses. Behind a reverse proxy or CDN, see [Visitor addresses](DOCKER-PRODUCTION.md#visitor-addresses).

### Account Lockout

20 wrong passwords within 30 minutes lock the account for 15 minutes, on the web and the API, and send the owner one email. A password reset unlocks it. Existing sessions and API tokens keep working during a lock.

### Rate Limit Headers

Responses include rate limit information:
- `X-RateLimit-Remaining`: Requests remaining in window
- `X-RateLimit-Reset`: Unix timestamp when limit resets
- `Retry-After`: Seconds until retry (when limited)

### Bypass for Testing

Test environment has 100x higher limits to allow integration testing.

## Multi-Tenant Data Isolation

### Ownership Model

All user-scoped entities implement `UserOwnedInterface`:

```php
interface UserOwnedInterface
{
    public function getOwner(): ?User;
    public function setOwner(?User $owner): static;
}
```

### Enforcement

The `OwnershipChecker` service validates ownership on all mutations:

```php
// Automatically validates ownership
$task = $this->taskService->findByIdOrFail($id, $user);
```

### Database Level

Repository queries always filter by owner:

```php
public function findByOwner(User $user): array
{
    return $this->createQueryBuilder('t')
        ->where('t.owner = :owner')
        ->setParameter('owner', $user)
        ->getQuery()
        ->getResult();
}
```

## Input Validation

### Request Validation

All API requests are validated using Symfony Validator:

```php
$errors = $this->validator->validate($dto);
if (count($errors) > 0) {
    throw ValidationException::fromConstraintViolationList($errors);
}
```

### Sanitization

- HTML entities are escaped in output
- SQL injection prevented by parameterized queries (Doctrine)
- XSS prevented by Twig auto-escaping

### UUID Validation

All entity IDs are validated as proper UUIDs:

```php
requirements: ['id' => '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}']
```

## CORS Configuration

### Development

```yaml
# Allows localhost development
CORS_ALLOW_ORIGIN='^https?://(localhost|127\.0\.0\.1)(:[0-9]+)?$'
```

### Production

Configure specific origins:

```yaml
CORS_ALLOW_ORIGIN='^https://your-domain\.com$'
```

### Headers

The application supports:
- `Access-Control-Allow-Origin`: Configured origins
- `Access-Control-Allow-Methods`: GET, POST, PUT, PATCH, DELETE, OPTIONS
- `Access-Control-Allow-Headers`: Content-Type, Authorization, X-API-Key

## HTTP Security Headers

The nginx configuration includes security headers:

```nginx
# Prevent clickjacking
add_header X-Frame-Options "DENY" always;

# Prevent MIME type sniffing
add_header X-Content-Type-Options "nosniff" always;

# Control referrer information
add_header Referrer-Policy "strict-origin-when-cross-origin" always;

# Content Security Policy
add_header Content-Security-Policy "default-src 'self'; script-src 'self' 'unsafe-inline' 'unsafe-eval' data:; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self';" always;
```

## Session Security (Web UI)

- Sessions are stored in Redis and end after 30 days without use
- A remember-me cookie lasts 30 days. It stops working when the password or the session version changes (see [Ending Access](#ending-access))
- Cookies are HttpOnly, SameSite=Strict (session) and Secure over HTTPS

The settings are in `config/packages/security.yaml` and `config/packages/framework.yaml`.

## Secrets Management

### Environment Variables

Sensitive values are stored in environment variables:
- `APP_SECRET` - Symfony secret for CSRF and cookies
- `DATABASE_URL` - Database credentials
- `REDIS_URL` - Redis credentials (if authenticated)
- `SENTRY_DSN` - Sentry project DSN

### Production Recommendations

1. Use Docker secrets or external secret managers
2. Never commit secrets to version control
3. Rotate secrets periodically
4. Use different secrets for each environment

## Logging Security

### Sensitive Data

The application avoids logging sensitive data:
- Passwords are never logged
- API tokens are masked or hashed in logs
- Email addresses are hashed for privacy

```php
$this->logger->info('Login attempt', [
    'email_hash' => ApiLogger::hashEmail($email),
]);
```

### Audit Trail

Important security events are logged:
- Successful/failed login attempts
- Token generation and revocation
- Account creation and deletion
- Permission denied errors

## Database Security

### Connection Security

- Use SSL/TLS connections in production
- Restrict database user permissions
- Use connection pooling with limits

### Data at Rest

PostgreSQL supports transparent data encryption (TDE) for data at rest. Enable at the database level if required.

## GDPR Compliance

### Data Export

Users can export all their data via `GET /api/v1/users/me/export`

### Account Deletion

Users can delete their account via `DELETE /api/v1/users/me` with password confirmation.

### Data Minimization

- Only collect necessary data
- No tracking or analytics by default
- User data isolated by ownership

## Vulnerability Reporting

To report a security vulnerability:

1. Do NOT open a public GitHub issue
2. Email security concerns to the maintainers
3. Include detailed reproduction steps
4. Allow reasonable time for patching before disclosure

## Security Checklist

### Development

- [ ] Use HTTPS in development (self-signed cert OK)
- [ ] Review code for OWASP Top 10 vulnerabilities
- [ ] Run static analysis tools
- [ ] Keep dependencies updated

### Deployment

- [ ] Enable HTTPS with valid certificate
- [ ] Set strong `APP_SECRET`
- [ ] Configure CORS for specific origins
- [ ] Enable rate limiting
- [ ] Configure firewall rules
- [ ] Set up monitoring and alerting
- [ ] Implement backup strategy
- [ ] Review and rotate secrets
