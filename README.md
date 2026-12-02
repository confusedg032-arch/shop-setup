# Shop setup

A local, working copy of a Universal E-commerce shop: the application source, a seeded sample
catalogue, and the scripts that run it with portable PHP and MariaDB builds kept under `tools/`.
Nothing here is production configuration — it is a dev sandbox that starts from a database dump.

## What is in the repository

| Path | Contents |
| --- | --- |
| `universal-ecommerce/public_html/` | Web root: storefront assets, `index.php`, and the built admin app under `admin/` |
| `universal-ecommerce/private/` | Application code, templates, migrations, `vendor/phpmailer` |
| `db/shop-seed.sql` | Schema plus seeded data: 3 categories, 6 products with variants and stock, shop settings, homepage sections, the owner account |
| `tools/fetch-toolchains.sh` | Downloads the PHP and MariaDB builds the start scripts need |
| `tools/start-db.sh`, `tools/start-web.sh` | Start MariaDB on 3307 and the PHP dev server on 3001 |
| `tools/seed.php`, `tools/seed-images/` | Idempotent sample-content seeder and the photos it uploads |
| `tools/router.php` | Router for `php -S`, so clean URLs reach the front controller |

The toolchains themselves (`tools/php`, `tools/phpbulk/`, `tools/mariadb-*/`, about 1.5 GB) and the
local database directory (`dbdata/`) are not in the repository; the script below recreates the first
and the import below recreates the second.

## Requirements

Linux x86_64 with glibc, plus `curl`, `tar` and `sha256sum`. About 450 MB of downloads and 2.5 GB of
disk once unpacked.

## Restore the setup

1. Get the PHP and MariaDB binaries:

   ```bash
   ./tools/fetch-toolchains.sh
   ```

   It verifies each download's SHA-256 and unpacks `tools/php`, `tools/phpbulk/php` and
   `tools/mariadb-11.4.4-linux-systemd-x86_64/`. Re-running it skips whatever is already in place.

2. Create the database and load the dump:

   ```bash
   MD=tools/mariadb-11.4.4-linux-systemd-x86_64

   $MD/scripts/mariadb-install-db --no-defaults --basedir="$PWD/$MD" \
     --datadir="$PWD/dbdata" --auth-root-authentication-method=normal --skip-test-db

   ./tools/start-db.sh          # serves 127.0.0.1:3307, socket dbdata/mysqld.sock

   $MD/bin/mariadb --no-defaults --socket=dbdata/mysqld.sock -u root -e "
     CREATE DATABASE shop CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
     CREATE USER 'shop'@'127.0.0.1' IDENTIFIED BY 'shoppass';
     GRANT ALL PRIVILEGES ON shop.* TO 'shop'@'127.0.0.1';"

   $MD/bin/mariadb --no-defaults --socket=dbdata/mysqld.sock -u root shop < db/shop-seed.sql
   ```

3. Configure the app:

   ```bash
   cp universal-ecommerce/private/.env.example universal-ecommerce/private/.env
   ```

   Set at least:

   ```
   APP_ENV="development"
   APP_URL="http://127.0.0.1:3001"
   APP_KEY="<32 random bytes, base64>"
   DB_HOST="127.0.0.1"
   DB_PORT="3307"
   DB_NAME="shop"
   DB_USER="shop"
   DB_PASSWORD="shoppass"
   ```

   Generate a key with `tools/php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;'`.

4. Start the site:

   ```bash
   ./tools/start-web.sh          # 0.0.0.0:3001
   ```

   Storefront: <http://127.0.0.1:3001/> — Admin: <http://127.0.0.1:3001/admin/>

   The dump's owner login is `owner@example.com` / `Str0ng-Shop-Pass-2026`; change it after the first
   sign-in. If you would rather not use the stored account, delete its row and create a new one in the
   admin panel.

## Re-seeding

`tools/seed.php` rebuilds the sample content through the application's own services, so slugs,
variant images and stock movements stay consistent. It is safe to re-run: everything is looked up
before it is created.

```bash
tools/phpbulk/php tools/seed.php
```

Use `tools/phpbulk/php` rather than `tools/php` for anything that touches images — the smaller build
has no JPEG support.

## Notes

- Runtime state: `dbdata/` (database files), `web.log`, `web.pid`, `web-php-errors.log`; all ignored.
- The dump leaves out `login_attempts` and `audit_log`, which are per-machine history.
- `universal-ecommerce/private/.env` is ignored; it holds database credentials and the app key.
- Stop the servers with the PIDs in `dbdata/mysqld.pid` and `web.pid`.
