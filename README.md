# Shelf

Self-hosted tracker for amiibo and game collections. Plain PHP with PDO SQLite, served by Apache in one container.

## Run

```bash
docker compose up -d --build
```

Open http://your-server:8000, then choose **Import amiibo catalog** in the menu (one-time, takes a minute). That pulls every amiibo plus the games that support each one, so compatibility views work right away.

The SQLite database remains at `/data/collection.db` in the `shelf-data` volume. The catalog source is configurable with `AMIIBO_API_URL` in `docker-compose.yml`.

## What it does

- Owned and wishlist entries, with condition (sealed, boxed, loose), price paid, purchase date and notes
- Wishlist entries include an eBay search link and a manually maintained estimated price; Shelf does not scrape eBay or require API credentials
- Several copies of the same item
- Amiibo page lists supported games and marks the ones you own; game page lists its amiibo
- Search, filters, CSV export
- Add games (or anything missing) by hand from **Add item**

## Backup and existing data

Everything lives in the `shelf-data` Docker volume at `/data/collection.db`. Back up that SQLite file before moving or replacing the container.

On startup, Shelf creates missing tables and safely adds the nullable `estimated_price` column to an existing `copies` table when needed. It does not replace the database or rewrite existing rows.

## Development and tests

Run the app locally with PHP 8.3+ and PDO SQLite:

```bash
DATA_DIR=./data php -S 127.0.0.1:8000 -t public public/router.php
```

Run the dependency-free PHP tests (PHP 8.3+ with PDO SQLite required):

```bash
php tests/run.php
```

## Notes

- There is no login. Keep it on your LAN, or put it behind a reverse proxy with auth before exposing it.
- The container listens on port 80; Compose preserves the host port at 8000.
