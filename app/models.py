from datetime import date

from sqlalchemy import Date, Float, ForeignKey, String, Text, UniqueConstraint
from sqlalchemy.orm import Mapped, mapped_column, relationship

from .db import Base


class Item(Base):
    """A catalog entry: one amiibo figure/card or one game."""

    __tablename__ = "items"

    id: Mapped[int] = mapped_column(primary_key=True)
    kind: Mapped[str] = mapped_column(String(10), index=True)  # "amiibo" | "game"
    name: Mapped[str] = mapped_column(String(255), index=True)
    platform: Mapped[str | None] = mapped_column(String(50))
    series: Mapped[str | None] = mapped_column(String(255))
    image_url: Mapped[str | None] = mapped_column(String(500))
    # Set for imported rows so re-importing updates instead of duplicating.
    external_id: Mapped[str | None] = mapped_column(String(255), unique=True)

    copies: Mapped[list["Copy"]] = relationship(
        back_populates="item", cascade="all, delete-orphan"
    )


class Copy(Base):
    """One physical copy you own, or one wishlist entry."""

    __tablename__ = "copies"

    id: Mapped[int] = mapped_column(primary_key=True)
    item_id: Mapped[int] = mapped_column(ForeignKey("items.id", ondelete="CASCADE"), index=True)
    status: Mapped[str] = mapped_column(String(10), index=True)  # "owned" | "wishlist"
    condition: Mapped[str | None] = mapped_column(String(10))  # "sealed" | "boxed" | "loose"
    price: Mapped[float | None] = mapped_column(Float)
    estimated_price: Mapped[float | None] = mapped_column(Float)
    purchase_date: Mapped[date | None] = mapped_column(Date)
    notes: Mapped[str | None] = mapped_column(Text)

    item: Mapped[Item] = relationship(back_populates="copies")


class Compat(Base):
    """Which amiibo work with which game, and what they do there."""

    __tablename__ = "compat"
    __table_args__ = (UniqueConstraint("amiibo_id", "game_id"),)

    id: Mapped[int] = mapped_column(primary_key=True)
    amiibo_id: Mapped[int] = mapped_column(ForeignKey("items.id", ondelete="CASCADE"), index=True)
    game_id: Mapped[int] = mapped_column(ForeignKey("items.id", ondelete="CASCADE"), index=True)
    usage: Mapped[str | None] = mapped_column(Text)
