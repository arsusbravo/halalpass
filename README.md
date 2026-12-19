# HalalPass (HalalShield)

Laravel 13 + Inertia v2 + Vue 3 + Tailwind 4. PHP 8.3, Node 22 (`.nvmrc`), MySQL 8.4.

## Development

### With Laravel Herd (unchanged)

```bash
composer install
npm ci
npm run dev            # Vite with hot reload; the site is https://halalshield.test
php artisan test --compact
```

### With Docker (optional)

Runs under its own project name (`halalshield-dev`) and reuses your `.env`. The containers override only
the database and URL settings, so Herd keeps working with its own settings.

```bash
composer install                                   # vendor/ is shared with the container
docker compose -f compose.dev.yaml up -d --build   # app + Vite + MySQL 8.4
docker compose -f compose.dev.yaml logs -f
docker compose -f compose.dev.yaml exec app php artisan migrate:status
docker compose -f compose.dev.yaml down            # add -v to also delete the dev database
```

- App: http://localhost:8088
- Vite (hot reload): http://localhost:5174
- MySQL: `127.0.0.1:33061`, database/user `halalshield`, password `secret`

While the Docker Vite server runs, `public/hot` points Herd at it too. It is removed when the container
stops. If Herd ever shows a blank page afterwards, delete `public/hot`.

## Production

The server runs Traefik v3 (network `proxy`) and a shared MySQL 8.4 (network `db`, host `mysql`) separately.
The repo is cloned to `/srv/apps/<SITE>`; `.env` sits next to `compose.yml` (start from `.env.production.example`).

```bash
cd /srv/apps/<SITE>
docker compose up -d --build        # build and (re)start; runs "migrate --force" only
docker compose ps                   # health should become "healthy"
docker compose logs -f app
docker compose exec app php artisan migrate:status
docker compose exec app php artisan about
```

On startup the container runs `storage:link`, `migrate --force` (only new migrations) and caches config,
routes, views and events. It never seeds and never runs `migrate:fresh`/`refresh`/`reset`/`rollback`
or `db:wipe`. In production these commands are refused by the app itself (`AppServiceProvider`).

User files (certificates, signatures, audit exports) live in the named volume `<SITE>_storage`, mounted at
`storage/app`. Rebuilding the image does not touch it. Sessions and cache are stored in the database, so
deploys don't log anyone out.

There is no queue worker or scheduler: the code has no queued jobs and no active scheduled tasks.
If you enable the schedule in `routes/console.php` later, add a `scheduler` service
(`php artisan schedule:work`, same image, `pull_policy: never`).

## Moving the existing data to the new server

Keep the dump out of Git (`*.sql` is in `.gitignore`) and out of the image (`.dockerignore`).
Don't store it inside the repo folder on the server; use e.g. `/root/` and delete it when you're done.

1. **Old site: maintenance mode**

   ```bash
   php artisan down
   ```

2. **Old server: dump the database**

   ```bash
   mysqldump --single-transaction --routines --events --default-character-set=utf8mb4 \
     -u <OLD_USER> -p <OLD_DB_NAME> > dump.sql
   grep -c 'DROP TABLE IF EXISTS' dump.sql   # should be > 0 (see note below)
   ```

   If the old server runs **MariaDB**: newer MariaDB `mysqldump` writes `/*M!999999\- enable the sandbox mode */`
   as the first line, which MySQL 8.4 rejects. Remove it with `sed -i '1{/sandbox mode/d}' dump.sql`. Also check
   collations with `grep -o 'COLLATE[= ][a-z0-9_]*' dump.sql | sort | uniq -c`. The app creates
   `utf8mb4_unicode_ci` tables; MariaDB-only collations such as `utf8mb4_uca1400_ai_ci` must be replaced
   with `utf8mb4_unicode_ci` before importing.

   Copy `dump.sql` to the new server (`scp dump.sql ario@84.244.137.24:~/`).

3. **New server: stop the app container** (the database and user were created by your script)

   ```bash
   cd /srv/apps/<SITE> && docker compose stop app
   ```

4. **Import**

   ```bash
   docker exec -i mysql sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -uroot <DB_NAME>' < ~/dump.sql
   ```

   > **If the dump has no `DROP TABLE IF EXISTS`** (made with `--skip-add-drop-table` or `--compact`), the
   > target database must be **empty** first. If the app already started once against it, its migrations
   > created the tables and the import fails with "table already exists". Drop and recreate the database
   > (or rerun your create script) before importing.

5. **Start the app.** Only migrations newer than the old server's run.

   ```bash
   docker compose up -d
   docker compose logs app | grep -iA20 'Running migrations'
   ```

6. **Copy the uploaded files into the `storage` volume**

   On the old server (exclude macOS `._*` files if the copy ever passed through a Mac):

   ```bash
   tar -C /path/to/old/site/storage/app --exclude='._*' -czf storage-app.tar.gz .
   scp storage-app.tar.gz ario@84.244.137.24:~/
   ```

   On the new server:

   ```bash
   docker run --rm -v <SITE>_storage:/data -v ~/:/backup alpine \
     sh -c 'tar -xzf /backup/storage-app.tar.gz -C /data && chown -R 33:33 /data'
   docker compose exec app ls storage/app/private storage/app/public
   ```

7. **Compare row counts** (run on both servers and compare):

   ```sql
   SELECT 'users', COUNT(*) FROM users UNION ALL
   SELECT 'companies', COUNT(*) FROM companies UNION ALL
   SELECT 'facilities', COUNT(*) FROM facilities UNION ALL
   SELECT 'suppliers', COUNT(*) FROM suppliers UNION ALL
   SELECT 'ingredients', COUNT(*) FROM ingredients UNION ALL
   SELECT 'halal_certificates', COUNT(*) FROM halal_certificates UNION ALL
   SELECT 'products', COUNT(*) FROM products UNION ALL
   SELECT 'product_ingredients', COUNT(*) FROM product_ingredients UNION ALL
   SELECT 'sjph_documents', COUNT(*) FROM sjph_documents UNION ALL
   SELECT 'supplier_access_tokens', COUNT(*) FROM supplier_access_tokens UNION ALL
   SELECT 'audit_logs', COUNT(*) FROM audit_logs;
   ```

   New server: `docker exec -i mysql sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -uroot <DB_NAME>' < counts.sql`

Then point DNS to the new server, check the site, and delete `dump.sql` and `storage-app.tar.gz`.

## Running a test copy safely

| What | Where | Switch off on a test copy |
| --- | --- | --- |
| Password-reset e-mails | Fortify (sent inline, not queued) | `MAIL_MAILER=log` |
| AI (OpenRouter): certificate reading, ingredient classification, SJPH text | `App\Services\OpenRouterService` | leave `OPENROUTER_API_KEY` empty |
| WhatsApp to suppliers | `SupplierNotificationService` | already a mock (only logs) |
| BPJPH SIHALAL API | `SihalalApiService` | already a mock (only logs) |
| Scheduled tasks | `routes/console.php` | none active (all commented out) |
| Queued jobs, payments, webhooks | — | none in the code |

Supplier-portal links in messages use `APP_URL`, so set it to the test copy's own address.
