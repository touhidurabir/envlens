---
name: envlens
description: "Read, check and change a Laravel app's .env files through EnvLens commands, without seeing secret values. Use when a task touches env vars, .env or .env.example, env() in config, a config value that is wrong or missing, adding a config option, or a pre-deploy check."
license: MIT
metadata:
  author: touhidurabir
---
# EnvLens

EnvLens reads env files for you, masks secrets in everything it prints, and writes changes losslessly with a backup.
Work through its commands: they answer every question you would open `.env` to answer.

## Rules

- Never read or print `.env` or `.env.*` yourself: no `cat`, `grep`, file reads, or `env()` in tinker. Ask EnvLens.
  The same goes for EnvLens's backups (`storage/envlens/backups`): they are full copies.
- Leave `--reveal` off. Masked output is the answer you need.
- A secret's value never goes on the command line. The user types it (see "Secret values").
- In production, only read. When a change is needed there, give the user the exact command to run.
- Add `--json` to every command and act on the JSON.

## Recipes

| Task | Command |
|---|---|
| What a key is, where it is read, whether it is set | `php artisan env:explain KEY --json` |
| Every key with its status (missing, unused, sensitive) | `php artisan env:keys --json` |
| Health check before a commit or deploy | `php artisan env:audit --json`, then `php artisan env:validate --json` |
| Differences between two files | `php artisan env:compare .env .env.example --json` |
| Add keys the example is missing | `php artisan env:sync --dry-run --json`, then without `--dry-run` |
| Remove keys nothing reads | `php artisan env:cleanup --dry-run --json`, ask, then `php artisan env:cleanup --force --json` |

### Change a value

1. Preview: `php artisan env:set KEY value --dry-run --json`.
2. Show the user the change (`KEY`: old → new) and wait for a yes.
3. Apply: `php artisan env:set KEY value --json`.

### Add a config option

1. Read it in a config file: `'bucket' => env('REPORTS_BUCKET')`.
2. Set it: `php artisan env:set REPORTS_BUCKET value --new --json`. `--new` says the key is meant to be new; without
   it EnvLens refuses an unknown key and suggests close names, which catches typos.
3. Add it to the example: `php artisan env:sync --json`.

### Secret values

You cannot type into a hidden prompt, and a value you pass would land in shell history and in this conversation.
Ask the user to run this in a separate terminal (the `!` prefix gives no terminal to type in):

```
php artisan env:set STRIPE_SECRET
```

Then confirm it is set: `php artisan env:explain STRIPE_SECRET --json` shows the value masked. A value already in a
secret manager can be piped instead: `op read "op://vault/stripe/secret" | php artisan env:set STRIPE_SECRET --stdin --json`.
Empty input is refused (`no-value`): the command before the pipe failed, so report that instead of retrying.

## Reading results

- Success: `{"schema": 1, "command": "...", "data": {...}}`. A refusal: `{"schema": 1, "command": "...", "error":
  {"code": "...", "message": "..."}}`; the message says what to do next.
- Exit codes: `0` done, unchanged or dry run; `1` refused or a check failed; `2` usage error.
- `env:set` refusal codes: `secret-argument` and `no-value` (the user types the value), `unknown-key` (fix the
  name, or add `--new`), `production` and `force-required` (hand the user the command), `rule-failed` (the value
  breaks `env.rules.php`), `duplicate`, `unparseable`, `not-env-file`, `outside-project`, `secret-in-example`, `cancelled`.
- Writes keep a backup. `--no-backup` is for a person at a terminal (`no-backup` when you try it). If the backup
  directory is refused (`write-failed`), tell the user what the message says and let them choose the fix.
- `env:set` lists files still missing a new key in `missing_in`.
- A `config:clear` warning means config is cached: tell the user to run `php artisan config:clear`.

## Limits

These rules are instructions, not a sandbox: a shell can still read files. Suggest the user adds Claude Code deny
rules (`php artisan env:skill` offers them) so a slip is blocked.
