# Secrets vault

Sensitive settings can be stored encrypted in [Symfony's secrets vault](https://symfony.com/doc/current/configuration/secrets.html) instead of as plain text in `.env.local`. It is optional: existing `.env.local` files keep working.

| Setting | What it is |
|---|---|
| `APP_SECRET` | Signs login cookies and encrypts two-factor secrets |
| `DATABASE_URL` | Contains the database password |
| `REDIS_URL` | Contains the Redis password |
| `MAILER_DSN` | Contains the mail account's password |
| `VAPID_PRIVATE_KEY` | Signs push notifications |

Everything else (`APP_ENV`, `APP_URL`, mail sender and so on) stays in `.env.local`.

**What it protects against:** secrets being pasted, copied, backed up or committed in readable form. The key is on the same server, so it doesn't protect against someone who can already read the app's files.

**Don't commit the vault.** This repository is public and other people deploy from it, so each installation has its own vault. `config/secrets/` is gitignored.

## Which value is used

1. Environment variables and `.env` files, including `.env.local`
2. The vault
3. The development defaults in `config/services.yaml`

So **a setting left in `.env.local` overrides the vault**. An empty value doesn't.

## Set it up

Run these on the server, from the project folder. `-u www` is required, because the container's root user can't write project files.

```bash
console() { docker compose -f docker/docker-compose.yml exec -u www php php bin/console "$@"; }

console secrets:generate-keys --env=prod
chmod 600 config/secrets/prod/prod.decrypt.private.php   # Symfony leaves the key readable by every user
```

Add each secret. The command asks for the value and hides what you type, so it stays out of your shell history:

```bash
console secrets:set APP_SECRET --env=prod
console secrets:set DATABASE_URL --env=prod
console secrets:set REDIS_URL --env=prod
console secrets:set MAILER_DSN --env=prod
```

> **Existing installations: enter your current `APP_SECRET`, and do it before removing it from `.env.local`.** With a different one, everyone's two-factor setup stops working. If it is missing from both places, Symfony silently makes one from the vault key.

New installations can create one with `console secrets:set APP_SECRET --random=32 --env=prod`.

Then:

1. Check that every setting is listed: `console secrets:list --env=prod`. Add `--reveal` to see the values.
2. Remove those lines from `.env.local`.
3. Check that the site works: `curl -s http://localhost:8083/api/v1/health` and, if you use email, `console mailer:test you@example.com`.

## Keep a copy of the key

Without `config/secrets/prod/prod.decrypt.private.php`, the vault can't be read. `scripts/backup.sh` saves only the database, so store a copy of this file somewhere safe, such as a password manager, and keep it apart from any copy of the rest of the vault.

## Change a secret

Run `secrets:set` again. For `MAILER_DSN`, change the password at the provider first. The database and Redis passwords are also in `docker/.env`, which Docker Compose reads and the vault can't replace, so change both places.
