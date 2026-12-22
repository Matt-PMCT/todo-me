# Upgrading

What you may need to do when updating an existing installation. Newest first. For the full list of changes, see [CHANGELOG.md](CHANGELOG.md).

To upgrade, run `./scripts/deploy/update-web.sh` on the server. It backs up the database, pulls the latest code, rebuilds what changed and runs migrations.

## December 2026

### The stylesheet is built during each deploy

`public/build/tailwind.css` is no longer in git. For this one update, pull before you run the deploy script; otherwise the old script runs and the site has no styling until you deploy again:

```bash
git checkout public/build/tailwind.css   # discards a copy you built by hand, which would block the pull
git pull
./scripts/deploy/update-web.sh
```

If you deploy without the script, run `composer tailwind:build` in the PHP container before `asset-map:compile`.

### Task dates must be real ISO dates

Creating or updating a task through the API now rejects an empty `dueDate`, impossible dates such as `2026-02-30`, and words such as `tomorrow`. Use `clearDueDate` to remove a date. The reschedule endpoint still accepts words.

### Password changes sign out other devices

- Changing a password ends every other login. An emailed password **reset also deletes all named API tokens**, so MCP clients and scripts need new ones afterwards.
- "Remember me" cookies from before the upgrade stop working, so you may have to sign in once more.
- `POST /api/v1/users/me/tokens` now requires `currentPassword`.

### Two-factor authentication applies to the web login

Accounts with two-factor authentication now need a code in the browser too, not just on the API. Anyone who lost their device can get a recovery link from the code page, which needs [working email](docs/DOCKER-PRODUCTION.md#email-and-reminders).

If you deploy without `scripts/deploy/update-web.sh`, run `php bin/console importmap:install` before `asset-map:compile`.

### Registration is off by default

Once an account exists, nobody else can register. To allow it, set `REGISTRATION_ENABLED=1` in `.env.local`.

New accounts must verify their email address before they get notification emails. The upgrade marks **every existing account as verified**, so remove accounts you don't recognize first.

### Set your proxy addresses if you use Cloudflare or another CDN

The app used to believe any `X-Forwarded-For` header. It now trusts only proxies on private networks, which covers a reverse proxy on the same machine or LAN. If a CDN is in front of it, add the CDN's addresses to `SYMFONY_TRUSTED_PROXIES` in `.env.local` **before upgrading**. Otherwise your visitors share one login limit. See [Visitor addresses](docs/DOCKER-PRODUCTION.md#visitor-addresses). `TRUSTED_PROXIES` was never used; remove it if you set it.

### Port 8083 is private by default

If `docker/.env` has no `WEB_BIND`, port 8083 is now reachable only from the server itself. To open it to your network, add `WEB_BIND=0.0.0.0`.

### Login limits changed

Web and API logins share a limit of 5 attempts per 15 minutes for each email and IP address. Scripts should reuse their token, or use a named one, instead of logging in each time.

### Optional: store passwords in an encrypted vault

`APP_SECRET`, `DATABASE_URL`, `REDIS_URL` and `MAILER_DSN` can now be kept in Symfony's secrets vault. See [Secrets vault](docs/SECRETS.md). Existing `.env.local` files keep working. These four are no longer in `.env`; their development defaults moved to `config/services.yaml`.

### Reminders now work, and need a cron job

Reminder emails were never sent before. To turn them on, set up a mail account and the cron job in [Email and Reminders](docs/DOCKER-PRODUCTION.md#email-and-reminders). Email notifications are on by default, so **every account with due or overdue tasks will get a daily summary**. Remove accounts you don't need first.

`MESSENGER_TRANSPORT_DSN` is no longer used. The `--due-today` and `--dry-run` options of `app:reminders:process` are gone.

### Remote MCP server: every client needs its own token

The HTTP MCP server used to accept anyone and use one key from `docker/.env.mcp`. It now refuses any request without a valid named API token (`tm_...`). **If port 8084 was reachable through your reverse proxy before this version, anyone who knew the address could read and change your tasks.**

1. Upgrade.
2. Create a token in **Settings > API Tokens** for each client, and send it as the header `Authorization: Bearer tm_...`. For claude.ai, see [Connect from claude.ai](mcp-server/README.md#connect-from-claudeai).
3. Revoke the token that was in `docker/.env.mcp`, then delete that file. Nothing reads it any more.

Local (stdio) use, with `TODO_API_KEY` in the client's config, works as before.

### API token scopes are now enforced

Scopes were stored but not checked. Tokens created in Settings had full access (`*`) and are unaffected. Tokens created through the API with `read`, `write` or `delete` are now limited to those, and get a 403 `PERMISSION_DENIED` for anything else. Creating a token with an unknown scope now returns a 422. See [the list of scopes](docs/SECURITY.md#named-api-tokens-and-scopes).

### API requests no longer create a login session

If a script logged in once with a token and then relied on the returned cookie, send the token with every request instead. The web UI is unaffected.

### Backups

- Backups are kept for 30 days instead of 7, and are worth [scheduling daily](docs/DOCKER-PRODUCTION.md#backups).
- `scripts/backup.sh` no longer backs up Redis, which only holds temporary data. Older `redis_*` and `manifest_*` files in `backups/` are no longer used or cleaned up, so you can delete them.
- The backup folder is now set with `BACKUP_DIR=/path ./scripts/backup.sh`, not as an argument.
