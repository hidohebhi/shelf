# Shelf

Self-hosted tracker for amiibo and game collections. FastAPI + SQLite, one container.

## Run

```bash
mkdir -p data
docker compose up -d --build
```

Open http://your-server:8000, then choose **Import amiibo catalog** in the menu (one-time, takes a minute).
That pulls every amiibo plus the games that support each one, so compatibility views work right away.

If the container can't write to `./data`, set `PUID` and `PGID` to your NAS user (`id` shows them):

```bash
PUID=1026 PGID=100 docker compose up -d
```

## What it does

- Owned and wishlist entries, with condition (sealed, boxed, loose), price paid, purchase date and notes
- Wishlist entries include an eBay search link and a manually maintained estimated price (add, update, or clear it on the item page); Shelf does not scrape eBay or require API credentials
- Several copies of the same item
- Amiibo page lists supported games and marks the ones you own; game page lists its amiibo
- Search, filters, CSV export
- Add games (or anything missing) by hand from **Add item**

## Backup

Everything lives in `data/collection.db`. Copy that file.
On startup, Shelf safely adds the nullable wishlist estimate column to existing SQLite databases without replacing collection data.

## Notes

- There is no login. Keep it on your LAN, or put it behind a reverse proxy with auth before exposing it.
- The catalog source is set by `AMIIBO_API_URL` in `docker-compose.yml`.
- Run the tests with `pip install -r requirements.txt pytest && pytest`.

## Next steps

Game metadata import (IGDB or TheGamesDB), barcode scanning, manual game-to-amiibo links, editing a copy in place.
