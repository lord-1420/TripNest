# Putting TripNest on a real website

Choose one: **A. shared hosting** (cPanel and similar) or **B. Docker** on your own server. Then do the [checks](#checks-before-you-tell-anyone) at the end.

> Not tested yet: the Docker files. They were only checked by reading them and with `docker compose config`. Do a trial run first. `.htaccess` was tested with Apache 2.4 on Windows, in a subfolder and at the root. The API tests passed on MySQL 8.0 and MariaDB 10.4.

## Before you start

- Use `database/seed-production.sql`, **never** `database/seed.sql`: the demo passwords in `seed.sql` are public.
- The stays in the live data are **samples** with `.example` email addresses, and the budget rates (food, transport, activities) are examples too. Replace them before a real launch: hide or delete the sample stays under *Stay approvals*, and correct the rates in the database.
- The website needs PHP 8.1 or newer with `pdo_mysql` and `mbstring`, MySQL 8 (or MariaDB 10.4 or newer), and HTTPS.

## A. Shared hosting

1. Create a MySQL database and a database user with a strong password. Give the user rights on that database only.
2. In phpMyAdmin, select the database and import `database/schema.sql`, then `database/seed-production.sql`.
3. On your computer, copy `config/config.example.php` to `config/config.php` and put in the host, name, user and password that your hosting gives you. For example: `'db_pass' => 'your password',`
4. Upload to `public_html` (or a subfolder): all `.html` files, `.htaccess`, and the folders `api assets config css database includes js`. Do not upload `.git`, `tests`, `docs` or `.env`. Hidden files such as `.htaccess` are easy to miss.
5. Create the [first administrator](#first-administrator).
6. Turn on [HTTPS](#https).

`.htaccess` must be active (`AllowOverride All`). If the server uses nginx, `.htaccess` does nothing: block `config`, `database`, `includes`, `tests`, `docs` and dotfiles in the nginx settings yourself.

## B. Docker

You need Docker with Compose on the server.

1. Copy the project to the server, then:

   ```bash
   cp .env.example .env
   ```

2. Fill in `TRIPNEST_DB_PASS` and `MYSQL_ROOT_PASSWORD` in `.env`, with two different long random passwords. There are no default passwords: Compose stops when one is missing.
3. Start it:

   ```bash
   docker compose up -d --build
   docker compose ps
   ```

   The first start imports the tables and the live data, so give it a minute. Both services should become `healthy`. The website is at port 8080 (`TRIPNEST_WEB_PORT`).
4. Create the [first administrator](#first-administrator).
5. Put a reverse proxy with [HTTPS](#https) in front of it, such as Caddy or nginx, and set `TRIPNEST_TRUST_PROXY=1` in `.env`. Then close port 8080 to the outside.

To update later: get the new files, then `docker compose up -d --build`. The database and the sign-in sessions are on volumes and stay. `docker compose down -v` **deletes** them.

On a hosting service that runs the image alone, set the `TRIPNEST_DB_*` settings there and keep `/var/lib/php/sessions` on a disk. Without that disk, every new version signs everyone out.

## First administrator

With a command line on the server:

```bash
php database/create-admin.php "Full Name" name@your-domain.com
# with Docker:
docker compose exec web php database/create-admin.php "Full Name" name@your-domain.com
```

It asks for a password of 12 or more characters. If it cannot ask, put the password in `TRIPNEST_ADMIN_PASSWORD` for that one command only.

Without a command line: create a normal account on the website, then run this in phpMyAdmin with your own email address:

```sql
UPDATE users SET role = 'ADMIN' WHERE email = 'name@your-domain.com';
```

Later administrators are made in the dashboard, under *Users*.

## HTTPS

1. Get a certificate. Most hosting has a free Let's Encrypt button; Caddy does it by itself.
2. Check that `https://your-domain.com` works.
3. On shared hosting, remove the `#` from the redirect lines in `.htaccess`. There is another version for a server behind a proxy. With Docker, let the proxy redirect instead, because the container checks its own health over HTTP.
4. When everything works on HTTPS, also turn on the `Strict-Transport-Security` line. Browsers then refuse plain HTTP for a year, so do this last.

If the host puts a proxy in front of PHP, set `TRIPNEST_TRUST_PROXY` to the number of proxies (usually `1`). On shared hosting, add the line `SetEnv TRIPNEST_TRUST_PROXY 1` to `.htaccess`. The session cookie is then only sent over HTTPS, and the sign-in limit sees each visitor's own address. Leave it empty without a proxy, because visitors could fake that information.

## If demo accounts are already on the live site

First create your own administrator. Then make a backup and run this with that administrator's email. It gives the demo provider's listings to you, and deletes the demo accounts with their trips and saved places.

```sql
UPDATE accommodations
SET provider_id = (SELECT id FROM users WHERE email = 'name@your-domain.com')
WHERE provider_id IN (SELECT id FROM users WHERE email LIKE '%@tripnest.gh');

DELETE FROM users WHERE email LIKE '%@tripnest.gh';
```

## Backups

Back up the database every day, and before every update. Keep copies somewhere other than the server.

- phpMyAdmin: select the database, *Export*, *Quick*, SQL.
- Command line: `mysqldump --single-transaction -u USER -p DATABASE > tripnest-backup.sql`
- Docker:

  ```bash
  docker compose exec -T db sh -c 'mysqldump --single-transaction -uroot -p"$MYSQL_ROOT_PASSWORD" "$MYSQL_DATABASE"' > tripnest-backup.sql
  ```

To restore, import that file into an empty database. Try a restore once, so you know that it works. The backup contains personal data: keep it private. Keep a copy of `config.php` or `.env` too.

## Checks before you tell anyone

- [ ] The home page, a destination, a stay and the map open without errors in the browser's console.
- [ ] A wrong address, such as `/nothing-here`, shows the TripNest 404 page.
- [ ] `/config/config.php`, `/database/schema.sql`, `/.git/config` and `/.env` give 403 or 404.
- [ ] `traveller@tripnest.gh` with `tripnest123` can **not** sign in.
- [ ] You can sign in as administrator, and the browser shows the session cookie as `Secure`.
- [ ] A test listing from a provider account is not public until you approve it.
- [ ] The sample stays and example budget rates are replaced.
- [ ] A backup was made and restored once.

If something fails, look in the PHP error log of the hosting, or `docker compose logs web`. The message "Something went wrong on the server" usually means that `config/config.php` is missing or has the wrong details.
