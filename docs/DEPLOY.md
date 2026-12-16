# Deploying to Forge (`ss-2-mira-test`)

Deploys are manual: push the branch, then press **Deploy** in Forge. Only `ss-2-mira-test` is used.

## Deploy script (Forge → Site → Deployments)

```bash
cd $FORGE_SITE_PATH
git pull origin $FORGE_SITE_BRANCH

$FORGE_COMPOSER install --no-dev --no-interaction --prefer-dist --optimize-autoloader

npm ci
npm run build

( flock -w 10 9 || exit 1
    echo 'Restarting FPM...'; sudo -S service $FORGE_PHP_FPM reload ) 9>/tmp/fpmlock

$FORGE_PHP artisan migrate --force
$FORGE_PHP artisan optimize
$FORGE_PHP artisan queue:restart
```

`queue:restart` makes the worker pick up the new code. `migrate --force` is safe: every migration only adds.

## Once per server

- **Scheduler:** Forge → Server → Scheduler: `php8.3 /home/forge/<site>/artisan schedule:run`, every minute,
  as `forge`. All job times are Dubai time (see `routes/console.php`).
- **Queue worker:** Forge → Site → Queue: connection `redis`, queue `default`, 1 process.
- **.env** (Forge → Site → Environment): `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL`, MySQL, Redis
  (`QUEUE_CONNECTION`, `CACHE_STORE`, `SESSION_DRIVER`), mail (`MAIL_*`, used by invitations, reminders and
  the daily digest), Hostaway (`HOSTAWAY_*`), optional `ANTHROPIC_API_KEY`.
- **First Owner:** `php artisan gala:create-admin --name="…" --email=… --link` prints a one-time link to set
  the password; 2FA is optional (turn it on under Security, or set `GALA_REQUIRE_2FA=true` to require it).

## Going live, in order

1. Fill the company profile, landlords, properties, fee agreements (confirm each one), and map the Hostaway
   listings. The completeness report shows what is missing.
2. Set each channel's OTA commission VAT treatment (Masterdata → Channels).
3. `php artisan hostaway:sync --from=2026-10-01`.
4. Add the bank accounts with their opening balance at 2026-10-01.
5. System → Backfill: dry run, read the report, then commit. (Or `php artisan gala:backfill --commit`.)
6. Upload October to December bank statements cycle by cycle and confirm the matches.
7. From then on the nightly jobs run by themselves, and the digest arrives at 07:00.

## AI assistant (MCP)

System → API tokens (Owner). Server URL `https://<site>/mcp`, header `Authorization: Bearer gga_…`.
