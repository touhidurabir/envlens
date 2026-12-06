## EnvLens

- Never read or print `.env` or `.env.*` files directly; they hold secrets. Use EnvLens, which masks them.
- Check env keys with `php artisan env:explain KEY --json`, `php artisan env:keys --json` and `php artisan env:audit --json`.
- Change a value with `php artisan env:set KEY value --dry-run --json` first, and show the user the change.
- A secret's value is typed by the user in their own terminal: `php artisan env:set KEY`. The `envlens` skill has the details.
