# Shelf

Self-hosted tracker for amiibo and game collections. Shelf is a plain PHP application using PDO SQLite and is intended to run directly on a host's Apache web server.

## Features

- Owned and wishlist entries, with condition (sealed, boxed, loose), price paid, purchase date and notes
- Wishlist entries include an eBay search link and a manually maintained estimated price; Shelf does not scrape eBay or require API credentials
- Several copies of the same item
- Amiibo page lists supported games and marks the ones you own; game page lists its amiibo
- Search, filters, CSV export
- Add games (or anything missing) by hand from **Add item**

## Production deployment (Apache)

The following example targets Debian/Ubuntu, PHP 8.3, and Apache. Install PHP with the Apache integration and SQLite/PDO support:

```bash
sudo apt update
sudo apt install apache2 php8.3 libapache2-mod-php8.3 php8.3-sqlite3
sudo a2enmod rewrite
```

Confirm PDO SQLite is enabled for the Apache PHP runtime (the `php8.3-sqlite3` package provides both `pdo_sqlite` and `sqlite3`):

```bash
php -m | grep -E 'PDO|pdo_sqlite|sqlite3'
```

Place the project somewhere Apache can read, for example `/var/www/shelf`, and create a persistent data directory outside the web root. Only the data directory needs to be writable by Apache; the application files should be readable but not writable by the web-server user.

```bash
sudo install -d -o www-data -g www-data -m 0750 /var/lib/shelf
```

For a root-mounted site, create `/etc/apache2/sites-available/shelf.conf` (replace the `ServerName` and paths as appropriate):

```apache
<VirtualHost *:80>
    ServerName shelf.example
    DocumentRoot /var/www/shelf/public
    SetEnv DATA_DIR /var/lib/shelf
    SetEnv THEGAMESDB_API_KEY "replace-with-your-TheGamesDB-key"

    <Directory /var/www/shelf/public>
        Options FollowSymLinks
        AllowOverride All
        Require all granted
    </Directory>
</VirtualHost>
```

`AllowOverride All` lets Apache apply the included `public/.htaccess` rewrite rules. Enable the site, check the configuration, and reload Apache:

```bash
sudo a2ensite shelf
sudo apachectl configtest
sudo systemctl reload apache2
```

### Host under `/shelf/`

To serve Shelf at `http://192.168.1.76/shelf/`, point an Apache `Alias` at the app's `public/` directory and set the matching base path. For example, with the project at `/var/www/shelf`:

```apache
<VirtualHost *:80>
    ServerName 192.168.1.76
    RedirectMatch 301 ^/shelf$ /shelf/
    Alias /shelf/ /var/www/shelf/public/

    <Location /shelf>
        SetEnv APP_BASE_PATH /shelf
        SetEnv DATA_DIR /var/lib/shelf
    </Location>

    <Directory /var/www/shelf/public>
        Options FollowSymLinks
        AllowOverride All
        Require all granted
    </Directory>
</VirtualHost>
```

The Alias makes `/var/www/shelf/public` the document root for requests under `/shelf/`; the included rewrite rules work from that aliased directory without a hard-coded `RewriteBase`. Keep `APP_BASE_PATH` exactly `/shelf` (no trailing slash). Leave it unset or empty for a root-mounted deployment. The `public/` directory is the only web-accessible part of the project.

## Game cover artwork

Shelf can look up artwork from [TheGamesDB](https://thegamesdb.net/) on demand. On a game's detail page without an image, choose **Look up cover artwork**. Shelf uses TheGamesDB's [v1.1 API](https://api.thegamesdb.net/spec.yaml) and saves a front-cover URL only when it finds one exact title/platform match. The URL is cached in the existing item record; imports and ordinary page views do not make artwork API calls.

Create an API key with [TheGamesDB](https://thegamesdb.net/) and set it in the Apache virtual host configuration as shown above. Do not commit the key to your project, put it in a public file, or share it. If you deploy under `/shelf/`, set `THEGAMESDB_API_KEY` in the same `<Location /shelf>` block as `APP_BASE_PATH` and `DATA_DIR`. After changing Apache environment settings, run `sudo apachectl configtest` and reload or restart Apache (for example, `sudo systemctl reload apache2`) so PHP receives the new value.

Shelf stores the database at `$DATA_DIR/collection.db`; set `DATA_DIR` in Apache to a persistent path such as `/var/lib/shelf`. The Apache user (`www-data` in this example) must be able to write to that directory so SQLite can create/update the database and journal files. Keep `DATA_DIR` outside the web root (`public/`), including when using the Alias above. If you deploy under a different account or distribution, use that web-server user instead.

After completing admin setup, choose **Import amiibo catalog** in the menu (one-time, takes a minute). That pulls every amiibo plus the games that support each one, so compatibility views work right away.

## First-run admin setup and login

On the first request, Shelf redirects to a one-time setup form. Create the sole account there; its fixed username is `admin`, and you choose its password. Use at least 12 characters and no more than 72 UTF-8 bytes (the input limit of PHP's default bcrypt password hash). Shelf stores only PHP's `password_hash()` output in SQLite. Setup is disabled as soon as the first admin is created, including when setup requests arrive concurrently. Keep the host LAN-only until you have completed setup; there is no default password or general registration.

After setup, sign in at the login page. Use **Change password** in the navigation to update the password; the current password is required. **Log out** ends the authenticated session. Login, setup, password changes and every collection form use CSRF protection. Session cookies are HttpOnly, SameSite=Lax, and scoped to `/shelf` when `APP_BASE_PATH=/shelf` is configured. Cookies are marked Secure on HTTPS.

The example LAN URL uses plain HTTP: **HTTP does not encrypt passwords, session cookies, or any other traffic.** Authentication is not a substitute for transport security. Use Shelf only on a trusted, isolated LAN over HTTP; configure HTTPS before using it on a broader or untrusted network. For example, terminate TLS at Apache or a trusted reverse proxy and forward requests over a protected local connection.

## Existing data and backups

The application uses `/data/collection.db` when `DATA_DIR=/data`, or a database in the configured `DATA_DIR`. On startup, Shelf creates missing tables and safely adds the nullable `estimated_price` column to an existing `copies` table when needed; it does not replace the database or rewrite existing rows. Always back up an existing database before changing deployments.

### Moving from the former Docker named volume

Before switching to a host directory, stop the old Shelf container so the database is not being modified. Find the actual volume name with `docker volume ls` (Compose commonly names it `shelf_shelf-data`; the name depends on the Compose project). Do not remove the volume or use `docker compose down -v`.

From a host directory with enough free space, copy the database out of the stopped volume (replace the example volume name if yours differs):

```bash
docker stop shelf
docker run --rm -v shelf_shelf-data:/source:ro -v "$PWD":/backup alpine cp /source/collection.db /backup/collection.db
```

Keep that backup unchanged and verify it before proceeding. Copy it into the new, empty `DATA_DIR` without replacing any existing file, for example:

```bash
sudo cp -n ./collection.db /var/lib/shelf/collection.db
sudo chown www-data:www-data /var/lib/shelf/collection.db
```

If `/var/lib/shelf/collection.db` already exists, stop and back it up rather than overwriting it. Retain the original volume and backup until you have confirmed the host deployment has the expected collection data.

## Local development and tests

For local development only, run the PHP built-in server with PHP 8.3+ and PDO SQLite:

```bash
DATA_DIR=./data php -S 127.0.0.1:8000 -t public public/router.php
```

Run the dependency-free PHP tests (PHP 8.3+ with PDO SQLite required):

```bash
php tests/run.php
```

The tests exercise the legacy database migration and collection behavior as well as first-run setup, login/logout, CSRF, password changes, protected routes and the `/shelf/` base path.
