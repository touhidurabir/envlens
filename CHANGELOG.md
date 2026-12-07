# Changelog

All notable changes to `touhidurabir/envlens` are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project follows [Semantic Versioning](https://semver.org/).
`--json` output carries a top-level `"schema"` number; removing or renaming a field bumps it and is listed here.

## [Unreleased]

## [1.2.0] - 2026-12-05

### Added
- `env:set`: set one key losslessly with a backup. Secret values are typed in a hidden prompt or piped with
  `--stdin`, never passed as an argument; unknown keys need `--new`; production writes need `--force` and a person at
  a terminal.
- `--json` on `env:sync`, `env:generate` and `env:cleanup`.
- `--no-backup` on `env:set`, `env:sync`, `env:generate` and `env:cleanup`: write without a backup for one run, after a
  person at a terminal confirms it.
- An agent skill and a Laravel Boost guideline (`resources/boost/`).
- `env:skill`: installs the skill for the coding agents a project uses, without Boost, and offers deny rules for env
  files where the agent supports them.
- `env-tracked` and `env-not-ignored`: `env:audit` and `env:audit --ci` fail when git tracks the env file or doesn't
  ignore it. A file that is listed in `.gitignore` but was committed anyway counts as tracked. Skipped without git or a
  repository.
- `example-secret` also checks other env files git tracks (`.env.production`, `.env.backup`, `docker/app.env`), as they
  are committed rather than as they are on disk.
- `env:audit --git-history`: reports every sensitive key that had a real-looking value in any version of any env file in
  git history (all refs, the reflog and merge commits) as `history-secret`, and says whether that value is still the one
  in `.env`. Warnings only, accepted by the baseline. A shallow clone adds `history-incomplete`; without a repository it
  exits 2.
- `example-matches-env` (warning, not with `--ci`): a sensitive key with the same value in `.env` and the example.
- `secret-in-frontend` (error): a `VITE_*` or `MIX_*` key that is sensitive by name or value, or references a key that
  is. Copying a key of the same name (`VITE_PUSHER_APP_KEY="${PUSHER_APP_KEY}"`) is allowed unless its value is plainly a
  secret. **A frontend key that copies a differently named key, such as `VITE_PUSHER_KEY="${PUSHER_APP_KEY}"` or
  `VITE_STRIPE_PUBLISHABLE_KEY="${STRIPE_KEY}"`, is reported**: add the public key to `sensitive.except`. The globs are in
  the new `sensitive.frontend` config key.
- `env-permissions` (warning, not with `--ci`, not on Windows): an env file other users can read or change, or its group
  can change. `600` and `640` pass.
- Known secret formats are recognised by value under any key name: PEM private keys, Stripe, GitHub, AWS, Slack, Google,
  OpenAI, Anthropic, SendGrid, JWTs, and connection strings with `Password=` or `AccountKey=`. Such values are masked,
  never copied by `env:sync` or `env:generate --with-values`, and reported by `example-secret`. Turn it off with the new
  `sensitive.detect_values` config key.
- `ci.allow_files` (default `.env.testing`, `.env.dusk*`, `.env.ci`): committed env files whose values are intended, left
  out of the tracked-file check and `--git-history`. It applies even when a published config lacks it.
- `illuminate/process` as a dependency (Laravel apps already have it).

### Changed
- **Only the newest 10 backups of each file are kept**; older ones are deleted after a write, also with a config
  published before 1.2. Set the new `write.keep_backups` to `0` to keep them all.
- With `--json`, a missing env file or `--path`, a production refusal or a failed write is reported as a JSON `error`
  object (`missing-file`, `missing-path`, `production`, `write-failed`) instead of a text line.
- A name in `sensitive.keys` is now sensitive even when `sensitive.except` matches it.
- The default secret names are wider: `*PASSWORD*`, `*PASSWD*` and `*SECRET*` replace their underscore forms, so glued
  names such as `DBPASSWORD` and `OAUTH_CLIENTSECRET` match. Also new: `APP_PREVIOUS_KEYS`, `*_CONNECTION_STRING`, `*_PAT`
  and `*_PW`, the exception `*_TOKEN_PREFIX`, and the always-sensitive `VITE_*SECRET*`, `VITE_*PRIVATE*`, `MIX_*SECRET*` and
  `MIX_*PRIVATE*`. **If you published the config, it keeps its old lists**: add these
  yourself. `sensitive.detect_values` and `sensitive.frontend` default to on even when a published config lacks them.
- A value in a known secret format is no longer treated as filler because it contains a word such as `abcdef`. Only
  `example`, `your`, `placeholder`, `replace` and `change` still mark one as filler (AWS's `AKIA...EXAMPLE`).
- A connection string is judged by its password: `postgres://postgres:postgres@db` and `Password=password` are filler,
  a literal password next to a `${DB_HOST}` reference is not. Values of up to 6 digits are filler.
- New `--ci` errors: `env-tracked`, `env-not-ignored`, `secret-in-frontend`, and `example-secret` in tracked env files.
  None of them can be accepted by the baseline.

### Fixed
- The production guard can no longer be avoided with `--env`, with a `--path` beside, above or below the app, or with a
  target path in another project.
- The backup directory is set back to `0700` when its mode was loosened, and a symlinked one is refused.
- Nothing is written when the backup directory can be reached from the web, for example because all of `storage/` is
  linked into `public/`.

## [1.1.0] - 2026-11-08

### Added
- `env:audit --ci`: the gate for pull requests. It checks config and code against the example file alone, with no `.env`
  or secrets, and a stock Laravel 12 or 13 app passes with no setup. New findings: `undeclared-key` (config reads a key
  with no default that the example doesn't list) and `example-secret`. A file that can't be scanned is an error, and
  finding no `env()` reads in config exits 2 whatever `--fail-on` says.
- `env:audit --ci --update-baseline`: accepts current findings in `envlens-baseline.json`, so an existing app can adopt
  the gate and only new findings block. Secrets, syntax errors and scan failures are never accepted. Adds `stale-baseline`.
- GitHub annotations from `env:audit` and `env:validate` inside GitHub Actions, errors first.
- `env:validate`: checks values against rules in `env.rules.php`, and works with no rules file by inferring checks from
  config defaults. Inferred checks warn unless `--strict`; rules in the file fail. Sensitive keys show only the rule's name.
- `env:validate --init`: generates `env.rules.php`, showing the assumption behind each rule first. Each key gets its own
  array of rules, with the assumption above it.
- `env:validate` lists the rules it checks before the result, with where each came from. `--show-rules-only` shows that
  list without checking any values.
- `optional` and `ci.allow_values` config keys. `validator()` and `inferrer()` on the facade, and `EnvAnalyzer::contract()`.
- `illuminate/validation` as a dependency (Laravel apps already have it).
- `data.baselined` in `env:audit --json`.

### Changed
These affect `env:audit` without `--ci`:
- It reports `example-secret` as a warning when a sensitive key has a real-looking value in the example file.
- A key matching `optional` is no longer required, even when the example lists it. By default that covers
  `POSTMARK_API_KEY` and `RESEND_API_KEY`. This also applies to `env:keys` and `env:compare`.
- Inside GitHub Actions it prints annotation lines.

Other changes:
- The default secret names are wider: `PASSWORD`, `SECRET`, `TOKEN`, `BEARER`, `*_PASSWD`, `*APIKEY`, `*_PASSWORD_*`,
  `*_TOKEN_*`, `*_KEY_*`, `*_BEARER`, `*AUTH_HEADER*`, with exceptions such as `AUTH_PASSWORD_*`. More keys are masked and
  never copied, including `AWS_ACCESS_KEY_ID`. **If you published the config, it keeps its old lists**: add these yourself.
- `env:cleanup` refuses to write when a file couldn't be scanned, and mirror mode refuses an empty scan as `--unused` does.
- `env:cleanup` keeps a comment that starts a block and heads several keys until the last of them goes.
- With no terminal, every command is non-interactive, as `-n` would make it.
- A named `--example` that doesn't exist is exit 2 on `env:audit`.
- The header of `env:audit` says how many files read `env()`, which is what it always counted.

### Fixed
- **Secrets:** `env:generate` copied commented-out secrets behind `##`, `#;` or `#-`, or inside a comment's words, and it and
  `env:sync` wrote a config default holding credentials. The default of a runtime-built `env()` key was shown unmasked in JSON.
- **Production guard:** `./.env` and `app/../.env` when the file didn't exist yet, and `.ENV`, got past the guard on the app's
  env file. It also read `APP_ENV` only from `.env` rather than `files.source`, and an empty `production_environments`
  counted everything as production.
- **Scanner:** in Blade, `env()` in a comment or in plain text was reported, and `\env('X')`, `env ('X')` and runtime-built keys
  were missed. `env('X') ?? 'y'` and `env('X') ?: 'y'` now count as having a default. A float default such as `1.0` stays a float.
  Keys read through `getenv()`, `$_ENV` or `$_SERVER` count as used, so cleanup no longer removes them.
- **Parsing:** a byte order mark, keys starting with a digit and a key with no equals sign are accepted, as in phpdotenv.
- `env:generate` lists every line an unterminated quote swallows, not just the first.
- `--json` printed a blank line when a value wasn't valid UTF-8.
- The 1.0.0 links in this file pointed at a `v1.0.0` tag; the tag is `1.0.0`.
- The README's CI recipe couldn't catch a forgotten key or a secret in the example. It now uses `--ci`.

## [1.0.0] - 2026-10-28

### Added
- Seven commands: `env:keys`, `env:compare`, `env:audit`, `env:explain`, `env:generate`, `env:sync` and
  `env:cleanup`. They share one look: a header line, a table, a legend where codes need explaining and a summary,
  using Termwind badges (`nunomaduro/termwind`, which Laravel already ships).
- `env:keys` lists the keys defined in the file, with ✔/✘ for Value and Sensitive, the config paths that read each
  key (Used by Config), who reads it (Used In: `app`, `app (code)`, `app (pattern)`, `vendor`) and a coloured status,
  plus a status legend, a summary (total, with a value, need a value, sensitive / not sensitive) and a footer naming
  required keys the default view leaves out. `--missing`, `--vendor` and `--only=vendor|missing|unused|sensitive`.
- `env:compare` shows one row per differing key (✔/✘/– per file, Sensitive, Difference) with a legend and a
  summary; differences against the example file are muted. `--all`, `--only=source|target|different|empty|missing`,
  `--strict`, `--fail-on-empty`.
- `env:audit` shows a `FAIL` / `WARN` / `PASS` verdict, a prioritised "Fix first" list, a legend of the codes it
  reports and the findings grouped by severity (info findings listed with `-v`). Findings: `syntax`,
  `missing-required`, `empty-value`, `env-outside-config`, `duplicate-key`, `no-example`, `example-drift` (both
  directions), `dynamic-key`, `scan-warning`, `unused-key`, `missing-optional`, `missing-with-default`. `--fail-on`.
- `env:explain` shows one key's status, what the app gets (value, `''`, config default or `null`), its usages
  (framework usages your config overrides folded away; `-v` lists them), its state in every `.env*` file and its
  findings with fixes. An unknown key suggests similar keys and exits 1. `--reveal`.
- `env:generate` builds an example file from a real one, printing the value written for each key and why, a summary
  (including commented-out values blanked and dropped line numbers) and what overwriting an existing file loses.
  `--with-values`, `--no-defaults`, `--dry-run`, `--force`.
- `env:sync` adds missing keys in either direction, with the same plan table, a value picker that shows each value,
  and hints for keys only in the target. `--with-values`, `--no-defaults`, `--dry-run`, `--force`.
- `env:cleanup` removes keys absent from a source (mirror mode) or that nothing reads (`--unused`). Keys config or
  code reads, keys matched by a runtime-built `env()` key and `cleanup.keep` keys are always kept and listed with
  the reason; the table marks keys whose removal loses a value. `--dry-run`, `--force`.
- `--vendor` (on `keys`, `compare`, `audit`, `explain`, `cleanup`) scans every vendor package's config. Laravel's
  own config is always scanned so framework keys count as used, but it is only reported in full with `--vendor`.
- Static config and code scanning (nikic/php-parser), including Blade and runtime-built keys (`"{$p}_TOKEN"` →
  `*_TOKEN`).
- Required keys: read by config with no default **and** declared in the example file or `envlens.required`.
- Sensitive-key detection by name (`sensitive.keys`, `sensitive.patterns` including `*_WEBHOOK*`,
  `sensitive.except`) and by value (connection strings with credentials); values are masked by default and secrets
  are never printed or copied.
- Lossless env file reading and writing (comments, quoting, `export`, multi-line values, CRLF, file mode, symlinks),
  with backups in `storage/envlens/backups/<file>.<YmdHis>` (a git-ignored directory).
- Production guard: `--reveal` and `--with-values` refused; writes need `--force`; the app's own env file is never
  written in production, and `env:generate` never overwrites it at all.
- JSON output (`"schema": 1`) on the read-only commands, including summaries, finding `detail` / `hint`, key
  `status` / `resolves` and suggestions.
- `EnvLens` facade for using the scanning, analysis and mutation services programmatically.

[Unreleased]: https://github.com/touhidurabir/envlens/compare/1.2.0...HEAD
[1.2.0]: https://github.com/touhidurabir/envlens/compare/1.1.0...1.2.0
[1.1.0]: https://github.com/touhidurabir/envlens/compare/1.0.0...1.1.0
[1.0.0]: https://github.com/touhidurabir/envlens/releases/tag/1.0.0
