"""Imports the amiibo catalog (and which games support each figure) from AmiiboAPI."""
import os

import httpx
from sqlalchemy import select
from sqlalchemy.orm import Session

from .models import Compat, Item

API_URL = os.environ.get("AMIIBO_API_URL", "https://www.amiiboapi.com/api").rstrip("/")
PLATFORM_KEYS = {"gamesSwitch": "Switch", "games3DS": "3DS", "gamesWiiU": "Wii U"}


def fetch_amiibo() -> list[dict]:
    resp = httpx.get(f"{API_URL}/amiibo/?showusage", timeout=90, follow_redirects=True)
    resp.raise_for_status()
    return resp.json()["amiibo"]


def _usage_text(game: dict) -> str | None:
    parts = []
    for u in game.get("amiiboUsage") or []:
        text = u.get("Usage") or u.get("usage")
        if text:
            parts.append(text.strip())
    return "; ".join(parts) or None


def import_amiibo(db: Session, records: list[dict] | None = None) -> dict:
    records = fetch_amiibo() if records is None else records
    items = {
        i.external_id: i
        for i in db.scalars(select(Item).where(Item.external_id.is_not(None)))
    }
    links = {(c.amiibo_id, c.game_id) for c in db.scalars(select(Compat))}
    stats = {"amiibo": 0, "games": 0, "links": 0}

    def upsert(ext_id: str, **fields) -> tuple[Item, bool]:
        item = items.get(ext_id)
        if item is None:
            item = Item(external_id=ext_id, **fields)
            db.add(item)
            items[ext_id] = item
            return item, True
        for key, value in fields.items():
            if value is not None:
                setattr(item, key, value)
        return item, False

    for rec in records:
        amiibo, created = upsert(
            f"amiibo:{rec['head']}{rec['tail']}",
            kind="amiibo",
            name=rec["name"],
            series=rec.get("amiiboSeries"),
            image_url=rec.get("image"),
        )
        stats["amiibo"] += created
        db.flush()  # assigns ids so links can be checked below

        for key, platform in PLATFORM_KEYS.items():
            for game in rec.get(key) or []:
                name = game["gameName"]
                game_item, created = upsert(
                    f"game:{platform}:{name.lower()}",
                    kind="game",
                    name=name,
                    platform=platform,
                )
                stats["games"] += created
                db.flush()
                if (amiibo.id, game_item.id) not in links:
                    db.add(
                        Compat(amiibo_id=amiibo.id, game_id=game_item.id, usage=_usage_text(game))
                    )
                    links.add((amiibo.id, game_item.id))
                    stats["links"] += 1

    db.commit()
    return stats
