import os
import tempfile

os.environ["DATA_DIR"] = tempfile.mkdtemp()

from fastapi.testclient import TestClient  # noqa: E402

from app import importer  # noqa: E402
from app.db import SessionLocal  # noqa: E402
from app.main import app  # noqa: E402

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

    client.post("/items/3/copies", data={"status": "wishlist"})
    assert "Wishlist" in client.get("/?status=wishlist").text
    client.post("/copies/2/own")
    assert "$24.99" in client.get("/").text

    r = client.post("/items", data={"kind": "game", "name": "Metroid Dread", "platform": "Switch"},
                    follow_redirects=True)
    assert "Metroid Dread" in r.text
    assert client.post("/items/1/delete").status_code == 400  # imported = protected

    csv_text = client.get("/export.csv").text
    assert csv_text.startswith("kind,name") and "Mario" in csv_text
    assert client.get("/items/999").status_code == 404
