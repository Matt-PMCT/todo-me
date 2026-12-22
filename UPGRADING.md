# Upgrading

What you may need to do when updating an existing installation. Newest first. For the full list of changes, see [CHANGELOG.md](CHANGELOG.md).

To upgrade, run `./scripts/deploy/update-web.sh` on the server. It backs up the database, pulls the latest code, rebuilds what changed and runs migrations.

## December 2026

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
