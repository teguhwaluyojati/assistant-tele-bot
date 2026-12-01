# Assistant Tele Bot: Ubuntu and Docker Compose deployment plan

This is a preparation document. It does not mean the image was built, a container was started, a database was migrated, or the Cloudflare Tunnel was changed.

Security release blocker for public exposure: Laravel 10 supports PHP 8.3, but its upstream security-fix window ended on 2025-02-04. Before publishing the app on the public hostname, plan and review an upgrade to a maintained Laravel release. No framework or dependency upgrade is included in this preparation.

## Deployment shape

- app: Laravel 10 on the pinned php:8.3.37-fpm-bookworm image. PHP-FPM listens on a Unix socket shared only with Nginx.
- web: the app's compiled Vue/Vite assets plus Nginx. Nginx serves static assets and sends Laravel requests through the shared PHP-FPM socket.
- db: PostgreSQL on a required image tag that must match the Railway source major. No host port is published.
- edge is the Nginx/application network with a fixed Nginx address. data is an internal-only network shared by the app and PostgreSQL. The database container has neither the PHP-FPM socket volume nor a TCP FPM listener to connect to.
- No Redis, queue worker, scheduler, or extra proxy service is included. Current Laravel queue/cache/session defaults are file/sync based and app/Console/Kernel.php has no scheduled tasks.

The Vue code is built from package-lock.json in the Dockerfile. The inspected frontend sources do not use import.meta.env or VITE_*, so no Vite build-time secret is currently required. The build stage uses Node 24 LTS. The lockfile engine ranges were inspected; none require Node 20 specifically or exclude Node 24.

Runtime outbound dependencies include the Telegram Bot API and Google Translate integration. Telegram commands also call Coffee API, Open-Meteo, Advice Slip, CatFact, Yahoo Finance, and a project-hosted data endpoint. Trading/stock scanning and StockSeeder are manual commands, not scheduled automatically. QuickChart is used by the scalping scan command. Gemini and an OpenAI-compatible auto-category endpoint are optional. StockSeeder downloads from GitHub only when explicitly run. These calls require outbound internet from app, but do not require separate local service containers.

## Dell host preflight

Run these read-only checks on the Dell before choosing paths, addresses, or starting Compose:

    findmnt -T /home/teguhwaluyojati/projects/assistant-tele-bot
    df -h /home/teguhwaluyojati/projects
    ip -brief address show
    sudo ss -ltnp '( sport = :8082 )'
    docker network ls
    docker network inspect $(docker network ls -q)
    docker info --format '{{.DockerRootDir}}'

Confirm that /home/teguhwaluyojati/projects/assistant-tele-bot resolves to the NVMe filesystem and is not under /mnt/cloud-storage. Confirm that 192.168.100.35 is assigned to the server and that port 8082 is unused on both 127.0.0.1 and 192.168.100.35. The two Compose mappings use the same port on distinct host IPs and different container ports, so they do not collide with each other. A wildcard listener already using 8082 could still conflict and must be resolved first.
Also check the Docker data root reported by docker info. If image layers and Docker logs are not on the NVMe, that remains a storage-location issue; changing the daemon-wide Docker root could disrupt existing services and needs a separate maintenance plan.

The Assistant Tele Bot edge network is fixed at 172.24.0.0/16 and Nginx at 172.24.0.10. Before deployment, inspect existing Docker networks and LAN/VPN routes on the Dell and confirm this range does not overlap any active Docker, LAN, or Tailscale subnet. If it overlaps, stop and choose a new dedicated range before deployment; do not alter the networks of existing services. DATA_DOCKER_SUBNET remains a separate value that must also be chosen after inspection.

Nginx passes a fixed set of FastCGI parameters and does not forward arbitrary incoming request headers. REMOTE_ADDR and SERVER_ADDR are set to Nginx's accepted local address ($server_addr), which must equal 172.24.0.10 on the single-address edge network. Compose sets Laravel's sole TRUSTED_PROXIES entry to 172.24.0.10; do not set a wildcard proxy. Nginx constructs X-Forwarded-For from CF-Connecting-IP on its loopback-only Tunnel listener and from the TCP peer address on the LAN listener; it constructs host, scheme, and port from the corresponding fixed listener configuration. Keep the Tunnel listener bound to 127.0.0.1 on the host so remote clients cannot supply a forged CF-Connecting-IP value directly. At runtime, confirm Laravel sees the expected proxy and client addresses on both paths.

Docker-published ports can bypass some UFW rules. Check the host's Docker firewall backend and restrict LAN access to port 8082 with a Docker-aware rule if needed. Do not publish ports 80, 443, 8080, 8081, 3000, 9000, or 5432 for this stack. PHP-FPM uses a named Unix-socket volume shared only by app and web; it is runtime IPC, not application data.

## PostgreSQL version blocker

Do not infer the Railway version from the Dell's other services. Confirm the source using Railway deployment/service metadata or, if source access is available, query:

    SHOW server_version;
    SHOW server_version_num;

For a custom-format backup, inspect its archive listing with pg_restore --list backup.dump. Its metadata distinguishes the source server version (Dumped from database version) from the client version (Dumped by pg_dump version); the latter is not the source major. A plain SQL dump may not provide the same archive metadata.

Fill POSTGRES_IMAGE_TAG only after confirming the source major. Keep the initial target on the same PostgreSQL major unless a separate, tested upgrade plan is approved. Set POSTGRES_DATA_PATH according to that image's documented layout: PostgreSQL 17 and earlier use /var/lib/postgresql/data; PostgreSQL 18 and later use /var/lib/postgresql. This is why both settings are required and intentionally blank in the example.

## Host paths and permissions

The checkout and persistent paths are on the NVMe under /home/teguhwaluyojati/projects/assistant-tele-bot:

| Host path | Purpose |
| --- | --- |
| postgres/ | PostgreSQL data directory |
| storage/ | Laravel uploads, avatars, sessions, and file cache |
| logs/ | Laravel daily logs |
| config/app.env | Production environment file, mode 0600 |
| backups/ | Temporary local backup staging only; copy backups off-host |

After confirming the mount location, place the reviewed checkout directly at /home/teguhwaluyojati/projects/assistant-tele-bot. Keep the existing Laravel storage/ scaffold and its tracked .gitignore files; do not replace or delete that directory. Prepare only the additional persistent directories on the Dell (not in Nextcloud):

    cd /home/teguhwaluyojati/projects/assistant-tele-bot
    install -d -m 0700 postgres backups
    sudo install -d -m 0750 -o 33 -g 33 logs
    sudo install -d -m 0750 -o 33 -g 33 storage/framework/cache/data storage/framework/sessions storage/framework/views

UID/GID 33 is Debian's www-data used by this PHP image. The Laravel storage and log bind mounts replace the directories from the image, so runtime directories must be writable by that account. storage/app/avatars and storage/app/public are retained with their tracked .gitignore files; grant UID/GID 33 write access with the host's shared-group or ACL policy while keeping the checkout owner able to update those tracked files. Do not recursively chown storage/ because it contains source placeholders and persistent uploads. bootstrap/cache is image-owned by www-data; it is not bind-mounted. The PostgreSQL image entrypoint initializes ownership in its data directory. config/ is Laravel source; do not chmod/chown that directory for the environment file.

Create config/app.env only if it does not already exist: `test ! -e config/app.env && cp .env.production.example config/app.env`. Set the file mode to 0600 and fill it using a secure editor. The config/ directory is part of Laravel's source tree; the app.env file itself is excluded from Git and Docker build context. Transfer environment values deliberately instead of copying Railway settings wholesale: remove DATABASE_URL and replace any Railway APP_URL, SESSION_DOMAIN, and webhook URL. Preserve the existing Railway APP_KEY; do not generate or rotate it as part of migration.

## Access, proxy headers, cookies, and TLS

- LAN test: http://192.168.100.35:8082 reaches Nginx's 8081 container listener.
- Local origin for a later Tunnel route: http://127.0.0.1:8082 reaches Nginx's 8080 container listener.
- The LAN listener discards client-supplied forwarding headers and supplies its own client IP and HTTP scheme to Laravel.
- The loopback-only listener supplies the fixed HTTPS origin and Cloudflare client-IP header for the planned Tunnel hostname. Laravel trusts forwarded headers only from the static Nginx container address.
- API mutations require a same-origin `Origin` or `Referer` before the auth-cookie bridge runs. Explicit Bearer requests on `auth:sanctum` routes remain available to non-browser clients; Telegram webhook authentication remains separate and is not subject to browser-origin checks.
- The host's 443 port remains owned by existing services. TLS is expected to terminate at Cloudflare after a separate, approved Tunnel change; no Cloudflare or portfolio configuration is changed by these files.
- For the initial plain-HTTP LAN test, keep SESSION_SECURE_COOKIE=false, SESSION_DOMAIN empty, and use the LAN APP_URL. Before public HTTPS use, set SESSION_SECURE_COOKIE=true and APP_URL=https://assistant.teguhwaluyojati.my.id. Keep the domain cookie unset unless a specific cross-subdomain requirement is established.
- TRUSTED_HOSTS should contain only assistant.teguhwaluyojati.my.id and 192.168.100.35. Compose sets Laravel's sole TRUSTED_PROXIES entry to 172.24.0.10.
- Nginx passes only the headers required by the application and replaces forwarding headers per listener. The Laravel root route now obtains the client IP through $request->ip() after proxy validation.
- GET /healthz returns only a generic ok status or generic 503 status. It performs a read-only database probe and skips web session middleware.

## Environment checklist

Required before Compose configuration can resolve:

- APP_KEY (copy the existing value from Railway), APP_URL, APP_ENV=production, APP_DEBUG=false, APP_TIMEZONE=Asia/Jakarta
- DB_CONNECTION=pgsql, DB_HOST=db, DB_PORT=5432, DB_DATABASE, DB_USERNAME, DB_PASSWORD. DATABASE_URL must be empty/absent so a copied Railway URL cannot override the local DB settings.
- TRUSTED_HOSTS
- TELEGRAM_WEBHOOK_SECRET, DAILY_EXPENSES_TOKEN
- DATA_DOCKER_SUBNET
- POSTGRES_IMAGE_TAG, POSTGRES_DATA_PATH after the source major is confirmed

Required for Telegram features: TELEGRAM_BOT_TOKEN, TELEGRAM_ADMIN_ID, and a public TELEGRAM_WEBHOOK_URL once the Tunnel route is approved. Configure Telegram's webhook with the same TELEGRAM_WEBHOOK_SECRET using Telegram's secret_token option. Do not send the secret to logs or clients.

Set explicitly for runtime: LOG_CHANNEL=daily, LOG_LEVEL, FILESYSTEM_DISK=local, SESSION_DRIVER=file, SESSION_LIFETIME, SESSION_DOMAIN, SESSION_SECURE_COOKIE, CACHE_DRIVER=file, and QUEUE_CONNECTION=sync.

Optional integrations: GEMINI_API_KEY, AUTOCATEGORY_LLM_ENABLED, AUTOCATEGORY_LLM_API_KEY, AUTOCATEGORY_LLM_ENDPOINT, AUTOCATEGORY_LLM_MODEL, AUTOCATEGORY_LLM_TIMEOUT_SECONDS, AUTOCATEGORY_LLM_CACHE_TTL_SECONDS, AUTOCATEGORY_LLM_ROLLOUT_PERCENTAGE, AUTOCATEGORY_LLM_MAX_REQUESTS_PER_MINUTE, and AUTOCATEGORY_LLM_MIN_CONFIDENCE. Keep the LLM feature disabled if no provider key is configured. Mail, Redis, S3, Pusher, and other Laravel drivers are not required by the current Compose design.

Run Compose commands from /home/teguhwaluyojati/projects/assistant-tele-bot; its env_file and bind sources are relative to compose.yaml. Use docker compose --env-file ./config/app.env config --quiet for a future Compose interpolation check. Do not display rendered Compose configuration because it can contain credentials. The check should fail while the PostgreSQL tag/path, data subnet, or required secrets remain blank.

## Backup, restore, and rollback

1. Preserve every available Railway database export and uploaded-file backup. Record the source major, backup format, timestamp, and checksum without printing secret connection strings.
2. Before importing anything, take a second copy of the source dump and storage archive. Keep at least one encrypted copy off the Dell; the local NVMe alone is not a backup. Do not use /mnt/cloud-storage.
3. Make a custom-format PostgreSQL dump when source access permits. Before any restore, stop application writes and take a fresh target database and storage backup on the Dell. Run this block in Bash from the app checkout; it uses a unique timestamp and refuses to overwrite files:

       cd /home/teguhwaluyojati/projects/assistant-tele-bot
       set -euo pipefail
       umask 077
       if ! docker compose --env-file ./config/app.env ps --status running --services | grep -qx app; then
           echo 'The app service must be running before this online backup procedure.' >&2
           exit 1
       fi
       restart_app() {
           docker compose --env-file ./config/app.env start app >/dev/null \
               || echo 'Could not restart app automatically; inspect its service status.' >&2
       }
       trap restart_app EXIT
       docker compose --env-file ./config/app.env stop app
       backup_stamp="$(date -u +%Y%m%dT%H%M%SZ)"
       dump_path="/home/teguhwaluyojati/projects/assistant-tele-bot/backups/assistant-tele-bot-${backup_stamp}.dump"
       storage_path="/home/teguhwaluyojati/projects/assistant-tele-bot/backups/assistant-storage-${backup_stamp}.tar.gz"
       test ! -e "$dump_path"
       test ! -e "$storage_path"
       set -o noclobber
       docker compose --env-file ./config/app.env exec -T db sh -lc 'pg_dump -U "$POSTGRES_USER" -d "$POSTGRES_DB" --format=custom --no-owner --no-acl' > "$dump_path"
       sudo tar --numeric-owner -czf - -C /home/teguhwaluyojati/projects/assistant-tele-bot storage logs > "$storage_path"
       printf 'Backup paths:\n%s\n%s\n' "$dump_path" "$storage_path"
       sha256sum "$dump_path" "$storage_path"
       docker compose --env-file ./config/app.env start app >/dev/null
       trap - EXIT

4. Restore only into a fresh, version-matched, empty target database after the source archive and pre-restore Dell backup from step 3 are verified. This block assumes the Railway source is a PostgreSQL custom-format archive. If it is plain SQL or its source major cannot be confirmed, stop and prepare a separate reviewed restore command. Stop application writes first. Run this block in Bash from the app checkout; enter exact archive paths and never select by a broad wildcard:

       set -euo pipefail
       cd /home/teguhwaluyojati/projects/assistant-tele-bot
       read -r -p 'Verified Railway dump path: ' source_dump
       read -r -p 'Verified Railway storage archive path: ' source_storage
       test -s "$source_dump"
       test -s "$source_storage"
       docker compose --env-file ./config/app.env exec -T db pg_restore --list - < "$source_dump" | grep -E '^;[[:space:]]+Dumped (from database|by pg_dump) version:'
       docker compose --env-file ./config/app.env stop app
       target_table_count="$(docker compose --env-file ./config/app.env exec -T db sh -lc 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB" -At' <<'SQL'
       SELECT count(*)
       FROM pg_tables
       WHERE schemaname NOT IN ('pg_catalog', 'information_schema')
         AND schemaname NOT LIKE 'pg_toast%';
    SQL
       )"
       if [ "$target_table_count" != "0" ]; then echo 'Target database is not empty; aborting restore.' >&2; exit 1; fi
       docker compose --env-file ./config/app.env exec -T db sh -lc 'pg_restore -U "$POSTGRES_USER" -d "$POSTGRES_DB" --no-owner --no-acl --exit-on-error' < "$source_dump"
       restore_stamp="$(date -u +%Y%m%dT%H%M%SZ)"
       restore_dir="/home/teguhwaluyojati/projects/assistant-tele-bot/backups/restore-${restore_stamp}"
       test ! -e "$restore_dir"
       sudo install -d -m 0700 "$restore_dir"
       sudo tar --numeric-owner -xzf "$source_storage" -C "$restore_dir"
5. Restore the Laravel storage archive into the staging directory first. Compare file counts and checksums, then copy into live storage only after its pre-restore backup is confirmed and during the approved restore window. Preserve ownership and permissions. Do not extract the source archive directly over live storage.
6. Validate table counts, migration records, key user/transaction/Telegram rows, foreign-key relationships, avatar access, login, registration, Telegram webhook delivery, and a backup/restore rehearsal. Review php artisan migrate:status; only run a migration later if the restored schema is understood and separately approved.
7. Keep the source dump, storage archive, and pre-restore Dell backup unchanged until acceptance. Never remove the PostgreSQL data mount or volume as part of rollback. Because Railway is reported stopped, rollback availability depends on whether its source data/export remains recoverable; confirm that before any cutover.
8. Only after local validation, separately approve the Cloudflare Tunnel hostname route. If public validation fails, remove that new route and keep the Dell data untouched while investigating. Do not alter the existing portfolio route.

Schedule encrypted logical database dumps and storage backups after the service is accepted. Retain multiple generations and periodically restore a copy in an isolated location. Docker's JSON logs rotate at 10 MB x 3 per service; Laravel's daily log channel retains 14 days.

## Future deployment sequence

These commands are for a later deployment window and were not run during preparation:

1. Verify NVMe mount, host IP, port 8082 availability, firewall rules, and non-overlapping Docker subnets.
2. Confirm Railway PostgreSQL source major and backup artifacts. Select matching POSTGRES_IMAGE_TAG and data mount path.
3. Place the reviewed checkout directly at /home/teguhwaluyojati/projects/assistant-tele-bot, create the postgres/, logs/, and backups/ directories, and create config/app.env without changing permissions on Laravel's config/ source directory.
4. Fill required environment entries; preserve APP_KEY, set the LAN URL/cookie mode, and confirm Nginx uses 172.24.0.10 and Laravel's TRUSTED_PROXIES matches it.
5. From /home/teguhwaluyojati/projects/assistant-tele-bot, run docker compose --env-file ./config/app.env config --quiet and review the files and diff. Do not display rendered Compose configuration.
6. With a separate go-ahead, build images, start the stack, and check http://192.168.100.35:8082/healthz. Do not migrate until the database restore and data validation plan is approved.
7. Import the verified database and storage backup, validate application workflows and backups, then decide separately whether to add the assistant hostname to the existing Cloudflare Tunnel.
8. Before exposing the public HTTPS hostname, switch APP_URL and secure-cookie settings, confirm the Telegram webhook secret with Telegram, and validate host/proxy handling.

Resource ceilings in Compose are initial caps: PHP-FPM 768 MiB / 1.5 CPU with four workers, PostgreSQL 1 GiB / 1 CPU, and Nginx 128 MiB / 0.25 CPU. These leave headroom for the existing co-hosted services, but actual usage must be observed before tuning.
