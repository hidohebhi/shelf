import os
import tempfile

os.environ["DATA_DIR"] = tempfile.mkdtemp()

from fastapi.testclient import TestClient  # noqa: E402
from sqlalchemy import create_engine, inspect  # noqa: E402

from app import importer  # noqa: E402
from app.db import SessionLocal, migrate_schema  # noqa: E402
from app.main import app  # noqa: E402
from app.models import Copy, Item  # noqa: E402

SAMPLE = [
    {
        "head": "00000000", "tail": "00000002", "name": "Mario", "amiiboSeries": "Super Mario",
        "image": "https://example.invalid/mario.png",
        "gamesSwitch": [{"gameName": "Super Mario Odyssey",
                         "amiiboUsage": [{"Usage": "Unlocks a costume", "write": False}]}],
        "games3DS": [], "gamesWiiU": [],
    },
    {
        "head": "01000000", "tail": "00000e00", "name": "Link", "amiiboSeries": "Legend Of Zelda",
        "image": "https://example.invalid/link.png",
        "gamesSwitch": [{"gameName": "Super Mario Odyssey", "amiiboUsage": []}],
        "games3DS": [], "gamesWiiU": [],
    },
]


def test_flow():
    client = TestClient(app)
    with SessionLocal() as db:
        first = importer.import_amiibo(db, SAMPLE)
        again = importer.import_amiibo(db, SAMPLE)
    assert first == {"amiibo": 2, "games": 1, "links": 2}
    assert again == {"amiibo": 0, "games": 0, "links": 0}  # idempotent

    r = client.get("/")
    assert r.status_code == 200 and "Mario" in r.text and "Link" in r.text
    assert "<html" not in client.get("/?partial=1").text

    r = client.get("/?q=zelda")
    assert "Link" in r.text and ">Mario<" not in r.text

    # item 1 is Mario; own it, then check the game page sees the owned amiibo
    r = client.post("/items/1/copies", data={"status": "owned", "condition": "boxed",
                    "price": "24.99", "purchase_date": "2026-01-05"}, follow_redirects=True)
    assert "Boxed" in r.text and "$24.99" in r.text
    game_id = 2  # ids follow import order: Mario, Odyssey, Link
    r = client.get(f"/items/{game_id}")
    assert "You own 1 of 2" in r.text

    client.post("/items/3/copies", data={"status": "wishlist", "estimated_price": "9.50"})
    assert "Wishlist" in client.get("/?status=wishlist").text
    wishlist_page = client.get("/items/3")
    assert 'href="https://www.ebay.com/sch/i.html?_nkw=Link"' in wishlist_page.text
    assert 'value="9.50"' in wishlist_page.text
    client.post("/copies/2/estimate", data={"estimate": "12.25"})
    assert 'value="12.25"' in client.get("/items/3").text
    assert client.post("/copies/2/estimate", data={"estimate": "-1"}).status_code == 400
    assert client.post("/copies/2/estimate", data={"estimate": "NaN"}).status_code == 400
    client.post("/copies/2/estimate", data={"clear": "true"})
    assert 'value=""' in client.get("/items/3").text
    assert client.post("/copies/1/estimate", data={"estimate": "10"}).status_code == 400
    client.post("/copies/2/own")
    assert "$24.99" in client.get("/").text

    r = client.post("/items", data={"kind": "game", "name": "Metroid Dread", "platform": "Switch"},
                    follow_redirects=True)
    assert "Metroid Dread" in r.text
    assert client.post("/items/1/delete").status_code == 400  # imported = protected

    csv_text = client.get("/export.csv").text
    assert csv_text.startswith("kind,name") and "estimated_price" in csv_text and "Mario" in csv_text
    assert client.get("/items/999").status_code == 404


def test_ebay_search_url_encodes_item_text_and_owned_conversion_clears_estimate():
    client = TestClient(app)
    with SessionLocal() as db:
        item = Item(kind="game", name="Metroid & Samus")
        db.add(item)
        db.flush()
        copy = Copy(item_id=item.id, status="wishlist", estimated_price=25.0)
        db.add(copy)
        db.commit()
        item_id, copy_id = item.id, copy.id

    page = client.get(f"/items/{item_id}")
    assert 'href="https://www.ebay.com/sch/i.html?_nkw=Metroid+%26+Samus"' in page.text
    client.post(f"/copies/{copy_id}/own")
    with SessionLocal() as db:
        assert db.get(Copy, copy_id).estimated_price is None


def test_adds_estimated_price_to_existing_copies_without_losing_data():
    engine = create_engine("sqlite://")
    with engine.begin() as connection:
        connection.exec_driver_sql(
            "CREATE TABLE copies (id INTEGER PRIMARY KEY, item_id INTEGER NOT NULL)"
        )
        connection.exec_driver_sql("INSERT INTO copies (id, item_id) VALUES (1, 42)")

    migrate_schema(engine)
    migrate_schema(engine)

    with engine.connect() as connection:
        assert "estimated_price" in {
            column["name"] for column in inspect(connection).get_columns("copies")
        }
        assert connection.exec_driver_sql(
            "SELECT id, item_id, estimated_price FROM copies"
        ).one() == (1, 42, None)
    engine.dispose()
