"""Value objects returned by job page crawlers."""

from __future__ import annotations

from dataclasses import dataclass


@dataclass(frozen=True)
class JobPage:
    title: str | None
    company_name: str | None
    location: str | None
    work_mode: str
    description_text: str
