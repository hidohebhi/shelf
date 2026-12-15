import csv
import io
import math
from datetime import date
from pathlib import Path
from urllib.parse import quote, urlencode

from fastapi import Depends, FastAPI, Form, HTTPException, Request
from fastapi.responses import HTMLResponse, RedirectResponse, Response
from fastapi.staticfiles import StaticFiles
from fastapi.templating import Jinja2Templates
from sqlalchemy import func, or_, select
from sqlalchemy.orm import Session

from . import importer
from .db import Base, engine, get_db, migrate_schema
from .models import Compat, Copy, Item

BASE_DIR = Path(__file__).parent
PAGE_SIZE = 60
CONDITIONS = ["sealed", "boxed", "loose"]

Base.metadata.create_all(engine)
migrate_schema(engine)

app = FastAPI(title="Shelf")
app.mount("/static", StaticFiles(directory=BASE_DIR / "static"), name="static")
templates = Jinja2Templates(directory=BASE_DIR / "templates")


def _float(value: str) -> float | None:
    try:
        return float(value) if value.strip() else None
    except ValueError:
        return None


def _estimated_price(value: str) -> float | None:
    if not value.strip():
        return None
    try:
        price = float(value)
    except ValueError as exc:
        raise HTTPException(400, "Estimated price must be a non-negative number") from exc
    if not math.isfinite(price) or price < 0:
        raise HTTPException(400, "Estimated price must be a non-negative number")
    return price


def _ebay_search_url(item: Item) -> str:
    return "https://www.ebay.com/sch/i.html?" + urlencode({"_nkw": item.name})


def _date(value: str) -> date | None:
    try:
        return date.fromisoformat(value) if value.strip() else None
    except ValueError:
        return None


def _redirect(url: str) -> RedirectResponse:
    return RedirectResponse(url, status_code=303)


@app.get("/", response_class=HTMLResponse)
def index(
    request: Request,
    q: str = "",
    kind: str = "",
    status: str = "",
    page: int = 1,
    partial: int = 0,
    msg: str = "",
    db: Session = Depends(get_db),
):
    stmt = select(Item)
    if q:
        like = f"%{q}%"
        stmt = stmt.where(or_(Item.name.ilike(like), Item.series.ilike(like)))
    if kind in ("amiibo", "game"):
        stmt = stmt.where(Item.kind == kind)
    if status in ("owned", "wishlist"):
        stmt = stmt.where(
            Item.id.in_(select(Copy.item_id).where(Copy.status == status))
        )
    elif status == "missing":
        stmt = stmt.where(Item.id.not_in(select(Copy.item_id)))

    total = db.scalar(select(func.count()).select_from(stmt.subquery())) or 0
    pages = max((total + PAGE_SIZE - 1) // PAGE_SIZE, 1)
    page = min(max(page, 1), pages)
    items = db.scalars(
        stmt.order_by(Item.kind, Item.name).offset((page - 1) * PAGE_SIZE).limit(PAGE_SIZE)
    ).all()

    counts: dict[int, dict[str, int]] = {}
    if items:
        rows = db.execute(
            select(Copy.item_id, Copy.status, func.count())
            .where(Copy.item_id.in_([i.id for i in items]))
            .group_by(Copy.item_id, Copy.status)
        )
        for item_id, st, n in rows:
            counts.setdefault(item_id, {})[st] = n

    stats = {
        "catalog": db.scalar(select(func.count(Item.id))) or 0,
        "owned": db.scalar(
            select(func.count(func.distinct(Copy.item_id))).where(Copy.status == "owned")
        )
        or 0,
        "wishlist": db.scalar(
            select(func.count(func.distinct(Copy.item_id))).where(Copy.status == "wishlist")
        )
        or 0,
        "spent": db.scalar(
            select(func.coalesce(func.sum(Copy.price), 0)).where(Copy.status == "owned")
        )
        or 0,
    }

    ctx = {
        "items": items,
        "counts": counts,
        "stats": stats,
        "total": total,
        "page": page,
        "pages": pages,
        "q": q,
        "kind": kind,
        "status": status,
        "qs": urlencode({"q": q, "kind": kind, "status": status}),
        "msg": msg,
    }
    template = "_table.html" if partial else "index.html"
    return templates.TemplateResponse(request, template, ctx)


@app.get("/items/new", response_class=HTMLResponse)
def new_item_form(request: Request):
    return templates.TemplateResponse(request, "new_item.html", {})


@app.post("/items")
def create_item(
    kind: str = Form("game"),
    name: str = Form(...),
    platform: str = Form(""),
    series: str = Form(""),
    db: Session = Depends(get_db),
):
    item = Item(
        kind=kind if kind in ("amiibo", "game") else "game",
        name=name.strip(),
        platform=platform.strip() or None,
        series=series.strip() or None,
    )
    db.add(item)
    db.commit()
    return _redirect(f"/items/{item.id}")


@app.get("/items/{item_id}", response_class=HTMLResponse)
def item_detail(item_id: int, request: Request, db: Session = Depends(get_db)):
    item = db.get(Item, item_id)
    if not item:
        raise HTTPException(404, "Item not found")

    copies = db.scalars(
        select(Copy).where(Copy.item_id == item_id).order_by(Copy.status, Copy.purchase_date)
    ).all()

    if item.kind == "amiibo":
        mine, other = Compat.amiibo_id, Compat.game_id
    else:
        mine, other = Compat.game_id, Compat.amiibo_id
    rows = db.execute(
        select(Compat.usage, Item)
        .join(Item, Item.id == other)
        .where(mine == item_id)
        .order_by(Item.platform, Item.name)
    ).all()
    related_ids = [r[1].id for r in rows]
    owned_ids = (
        set(
            db.scalars(
                select(Copy.item_id).where(
                    Copy.status == "owned", Copy.item_id.in_(related_ids)
                )
            )
        )
        if related_ids
        else set()
    )
    links = [{"item": r[1], "usage": r[0], "owned": r[1].id in owned_ids} for r in rows]
    links.sort(key=lambda link: not link["owned"])  # stable: owned first

    return templates.TemplateResponse(
        request,
        "item.html",
        {"item": item, "copies": copies, "links": links, "conditions": CONDITIONS,
         "owned_links": sum(1 for link in links if link["owned"]),
         "ebay_search_url": _ebay_search_url(item)},
    )


@app.post("/items/{item_id}/copies")
def add_copy(
    item_id: int,
    status: str = Form("owned"),
    condition: str = Form(""),
    price: str = Form(""),
    estimated_price: str = Form(""),
    purchase_date: str = Form(""),
    notes: str = Form(""),
    db: Session = Depends(get_db),
):
    if not db.get(Item, item_id):
        raise HTTPException(404, "Item not found")
    copy_status = status if status in ("owned", "wishlist") else "owned"
    db.add(
        Copy(
            item_id=item_id,
            status=copy_status,
            condition=condition if condition in CONDITIONS else None,
            price=_float(price),
            estimated_price=_estimated_price(estimated_price)
            if copy_status == "wishlist"
            else None,
            purchase_date=_date(purchase_date),
            notes=notes.strip() or None,
        )
    )
    db.commit()
    return _redirect(f"/items/{item_id}")


@app.post("/copies/{copy_id}/estimate")
def update_wishlist_estimate(
    copy_id: int,
    estimate: str = Form(""),
    clear: bool = Form(False),
    db: Session = Depends(get_db),
):
    copy = db.get(Copy, copy_id)
    if not copy:
        raise HTTPException(404, "Copy not found")
    if copy.status != "wishlist":
        raise HTTPException(400, "Estimated prices are only available for wishlist entries")
    copy.estimated_price = None if clear else _estimated_price(estimate)
    db.commit()
    return _redirect(f"/items/{copy.item_id}")


@app.post("/copies/{copy_id}/own")
def mark_owned(copy_id: int, db: Session = Depends(get_db)):
    copy = db.get(Copy, copy_id)
    if not copy:
        raise HTTPException(404, "Copy not found")
    copy.status = "owned"
    copy.purchase_date = copy.purchase_date or date.today()
    copy.estimated_price = None
    db.commit()
    return _redirect(f"/items/{copy.item_id}")


@app.post("/copies/{copy_id}/delete")
def delete_copy(copy_id: int, db: Session = Depends(get_db)):
    copy = db.get(Copy, copy_id)
    if not copy:
        raise HTTPException(404, "Copy not found")
    item_id = copy.item_id
    db.delete(copy)
    db.commit()
    return _redirect(f"/items/{item_id}")


@app.post("/items/{item_id}/delete")
def delete_item(item_id: int, db: Session = Depends(get_db)):
    item = db.get(Item, item_id)
    if not item:
        raise HTTPException(404, "Item not found")
    if item.external_id:
        raise HTTPException(400, "Imported catalog entries can't be deleted")
    db.delete(item)
    db.commit()
    return _redirect("/")


@app.post("/import/amiibo")
def import_amiibo(db: Session = Depends(get_db)):
    try:
        s = importer.import_amiibo(db)
        msg = (
            f"Imported {s['amiibo']} new amiibo, {s['games']} new games "
            f"and {s['links']} compatibility links."
        )
    except Exception as exc:  # network down, API changed, etc.
        db.rollback()
        msg = f"Import failed: {exc}"
    return _redirect(f"/?msg={quote(msg)}")


@app.get("/export.csv")
def export_csv(db: Session = Depends(get_db)):
    buf = io.StringIO()
    out = csv.writer(buf)
    out.writerow(
        ["kind", "name", "platform", "series", "status", "condition", "price",
         "estimated_price", "purchase_date", "notes"]
    )
    rows = db.execute(
        select(Item, Copy).join(Copy, Copy.item_id == Item.id).order_by(Item.kind, Item.name)
    )
    for item, copy in rows:
        out.writerow(
            [item.kind, item.name, item.platform or "", item.series or "", copy.status,
             copy.condition or "", copy.price if copy.price is not None else "",
             copy.estimated_price if copy.estimated_price is not None else "",
             copy.purchase_date or "", copy.notes or ""]
        )
    return Response(
        buf.getvalue(),
        media_type="text/csv",
        headers={"Content-Disposition": 'attachment; filename="collection.csv"'},
    )
