# Electrical Panel Builder API

Backend of the electrical panel builder. **Symfony 7.4 LTS** + **API Platform 5**, **Doctrine ORM 3**, **PostgreSQL 18**,
**PHP 8.4**. Runs in **MicroK8s** via Helm; the code is mounted into the pod from the host (`hostPath`), so edits are live.

* API root: <https://api.electrical.local/api/v1>
* Docs (Swagger / OpenAPI): <https://api.electrical.local/api/v1/docs>
* No authentication yet. CORS (nelmio) is enabled for `^/api/`, allowed origins come from `CORS_ALLOW_ORIGIN` (regex; set from `corsAllowOrigin` in `values.yaml`, currently only the frontend origin `https://app.electrical.local`).

## Local TLS

The ingress serves HTTPS with a mkcert wildcard certificate for `*.electrical.local`, stored as the Kubernetes
TLS Secret `electrical-local-tls` (name from `tlsSecretName` in `values.yaml`; the chart omits `tls:` when it is empty).
The mkcert root CA is installed once per machine (`mkcert -install`). Certificate files are created outside the
repository and must never be committed.
```shell
mkcert -cert-file ~/certs/electrical-local.pem -key-file ~/certs/electrical-local-key.pem "*.electrical.local" electrical.local
kubectl create secret tls electrical-local-tls --cert ~/certs/electrical-local.pem --key ~/certs/electrical-local-key.pem
```
To rotate the certificate, delete the secret (`kubectl delete secret electrical-local-tls`) and create it again.

## First-time setup

### 1. Build the image and push it to the MicroK8s registry
```shell
# with Xdebug (default, `xdebug: true` in values.yaml):
docker build -f kube/Dockerfile --target dev --build-arg INSTALL_XDEBUG=1 -t localhost:32000/electrical-api:latest .
# without Xdebug (set `xdebug: false` in values.yaml):
docker build -f kube/Dockerfile --target dev -t localhost:32000/electrical-api:latest .
docker push localhost:32000/electrical-api:latest
```
Build context is the `backend/` root. Push to `localhost:32000` (it is in Docker's `insecure-registries`;
`127.0.0.1:32000` is rejected as HTTPS-only on this machine).
The `prod` and `nginx` Dockerfile targets (code and vendor baked in) are not used locally. The `prod` target takes the
short commit of the build, which `GET /api/v1/version` returns (`commit` is `null` when the arg is omitted, as in dev):
```shell
docker build -f kube/Dockerfile --target prod --build-arg APP_COMMIT=$(git rev-parse --short HEAD) -t electrical-api:prod .
```
Run from the `backend/` root (the `git` repository of the backend).

### 2. Prepare values
```shell
cp values.yaml.dist values.yaml
# adjust hostPath / postgres.hostPath if the repo lives elsewhere
```
Dev-only DB credentials live in `values.yaml`; the chart passes them to the php container as `DATABASE_URL`
(`electrical-api-db:5432`, `serverVersion=18`) and the pod environment overrides `.env`.

### 3. Install the chart
```shell
helm install electrical-api ./kube/chart -f values.yaml
echo "127.0.0.1 api.electrical.local" | sudo tee -a /etc/hosts > /dev/null
```

### 4. Install dependencies and migrate (inside the pod)
```shell
kubectl exec -it deployment/electrical-api -c php -- php -d xdebug.mode=off /usr/bin/composer install
kubectl exec -it deployment/electrical-api -c php -- php -d xdebug.mode=off bin/console doctrine:migrations:migrate -n
```
While there are no migrations yet, `migrations:migrate` reports "no registered migrations" and exits 1 - that is expected.

## Daily commands (inside the pod)

| Task | Command |
|---|---|
| Shell | `kubectl exec -it deployment/electrical-api -c php -- bash` |
| Tests | `kubectl exec -it deployment/electrical-api -c php -- php -d xdebug.mode=off bin/phpunit` |
| PHPStan | `kubectl exec -it deployment/electrical-api -c php -- php -d xdebug.mode=off bin/phpstan analyse` |
| CS check | `kubectl exec -it deployment/electrical-api -c php -- php -d xdebug.mode=off bin/php-cs-fixer check --diff` |
| CS fix | `kubectl exec -it deployment/electrical-api -c php -- php -d xdebug.mode=off bin/php-cs-fixer fix` |
| Check (CS + PHPStan) | `kubectl exec -it deployment/electrical-api -c php -- env XDEBUG_MODE=off make check` |
| Migrations | `kubectl exec -it deployment/electrical-api -c php -- php -d xdebug.mode=off bin/console doctrine:migrations:migrate -n` |
| Make migration | `kubectl exec -it deployment/electrical-api -c php -- php -d xdebug.mode=off bin/console make:migration` |
| Clear cache | `kubectl exec -it deployment/electrical-api -c php -- php -d xdebug.mode=off bin/console c:c` |

Inside the pod `sf` is an alias for `bin/console`, and `make check`, `make fix`, `make test` are available.
`-d xdebug.mode=off` (or `XDEBUG_MODE=off`) silences Xdebug's "could not connect to debugging client" notice.

## Ports

| What | Where |
|---|---|
| API (via Traefik ingress, TLS) | `https://api.electrical.local` (port 443) |
| PostgreSQL (NodePort) | `127.0.0.1:32004` - `postgresql://electrical_user:electrical_password@127.0.0.1:32004/electrical_db` |
| Xdebug | client port `9013`, IDE key `PHPSTORM`, `PHP_IDE_CONFIG=serverName=electrical-api`, `xdebugClientHost` in values (default `172.17.0.1`) |

PostgreSQL data lives in `data/postgres/` (gitignored). The PG18 image keeps data under `/var/lib/postgresql/18/docker`,
so the volume is mounted at `/var/lib/postgresql`.

## Request body limit

The request body limit is 6 MiB for JSON, with one exception: `POST /api/v1/panels/import` accepts a ZIP (`application/zip`) of up to 50 MiB (JSON body on the same path stays at 6 MiB). nginx enforces the limit for every method, including chunked bodies, and is the point that answers oversized requests with `413`:

- `client_max_body_size 6m;` at server level (`kube/chart/templates/configmap.yaml` and `kube/nginx/default.conf.template`);
- `location = /api/v1/panels/import` with `client_max_body_size 50m;` and `fastcgi_read_timeout 125s;` in the same two files (exact match, no other path is raised).

Timeouts are chained for the import: php-fpm `request_terminate_timeout 120s` (`kube/php/php-fpm-pool.conf`, pool-wide), nginx `fastcgi_read_timeout 125s` (import location only), Traefik `responseHeaderTimeout 130s` (`kube/chart/templates/traefik-limits.yaml`). Keep them in that order (PHP < nginx < Traefik).

PHP `post_max_size` is 52M and `upload_max_filesize` 6M (`kube/php/php-fpm.ini`). PHP applies `post_max_size` to a raw `application/zip` body too (with 6M it logs `POST Content-Length ... exceeds the limit` at request startup), so it must cover the 50 MiB ZIP; `php://input` still returns the full body. They do not guard PUT `/panels/{id}/content`; exceeding them yields an empty body, not a `413`.

`POST /panels/{id}/pdf` (6 MiB) and `POST /panels/import` (50 MiB for `application/zip`, 6 MiB otherwise) are additionally checked against `Content-Length` by `src/EventListener/Panel/PdfExportListener.php` (`413` `payload_too_large` before the body is read).

The Traefik ingress sets no body limit: its buffering middleware broke empty-body responses (CORS preflight → 500).

## PHP-FPM workers and exchange temp files

- php-fpm pool (`kube/php/php-fpm-pool.conf`): `pm.max_children = 5` (the base image default, now explicit). The `php` container has no memory limit in the chart, so `pm.max_children × memory_limit (512M)` is not enforced by the cluster.
- The panel import/export spools archives with `tempnam(sys_get_temp_dir(), …)`, i.e. under `/tmp`. The chart mounts an `emptyDir` with `sizeLimit: 1Gi` at `/tmp` in the `php` container (`kube/chart/templates/deployment.yaml`, volume `exchange-tmp`). Exceeding `sizeLimit` makes the kubelet evict the pod; it does not return a write error.

## One-time codes (`HASH_ONE_TIME_CODE`)

The 8-character one-time codes sent by email for 2FA are stored hashed (HMAC keyed by `OTP_HMAC_KEY`) by default.

* `HASH_ONE_TIME_CODE=true` (default; `.env.dist`, chart value `hashOneTimeCode: true`): codes are stored as HMAC hashes.
* `HASH_ONE_TIME_CODE=false`: codes are stored in plain text. Anyone with read access to the database (backups, DB
  admins, the NodePort) can then use the codes. Strongly discouraged in shared or production environments; using it
  there is an accepted risk. With `false`, pod logs or log shipping may contain codes if a DB error on `one_time_code`
  is logged.
* Only `true` / `false` are valid (also `1` / `0`, case-insensitive). Any other value makes every endpoint that issues or checks a code fail with 500 (a logged
  `InvalidArgumentException`); other endpoints keep working.
* Changing the value invalidates codes issued under the other mode: codes already issued are not accepted after the
  switch.

Where it is set: `.env` / `.env.local` for runs outside the cluster; in the pod from the chart value `hashOneTimeCode`
in `values.yaml` (the pod environment overrides `.env`). The test env pins it to `true` (`.env.test` and
`phpunit.dist.xml`), so tests do not depend on the local setting.

Apply a changed chart value with `helm upgrade` (see Chart lifecycle).

## Chart lifecycle
```shell
helm upgrade electrical-api ./kube/chart -f values.yaml   # apply chart changes
helm uninstall electrical-api                              # remove
```

## Code style and QA
`php-cs-fixer` with `@PER-CS` + `@PER-CS:risky` (`.php-cs-fixer.dist.php`), PHPStan level `max` over `src` and `tests`
(`phpstan.dist.neon`), PHPUnit 12 with `dama/doctrine-test-bundle` and `zenstruck/foundry`
(`phpunit.dist.xml`). Run `make check`, `make fix`, `make test` inside the pod.

## Known pinning
None. `doctrine/orm` 3.8 with `doctrine/dbal` 4.6 and `doctrine-bundle` 3.4 works on Symfony 7.4: `schema:update --dump-sql`
and `migrations:diff` were checked against a throw-away entity. (The CV project pins `doctrine/orm` 3.6.7 for a DBAL 4.4 /
doctrine-bridge 8.0 problem; it does not apply here.)

## License

Licensed under the [PolyForm Noncommercial License 1.0.0](LICENSE). Noncommercial use is allowed under that license. Commercial use requires the author's written permission (contact via the GitHub profile https://github.com/szelenko).
