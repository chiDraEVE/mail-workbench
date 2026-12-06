"""Command line interface for fetching job description snapshots."""

from __future__ import annotations

import argparse

from python.database import connect
from .crawler import JobPageCrawler


def main() -> int:
    parser = argparse.ArgumentParser(description="Fetch public job page details")
    parser.add_argument("--limit", type=int, default=100, help="maximum pages to fetch")
    parser.add_argument(
        "--refresh", action="store_true",
        help="re-fetch publications that already have a saved snapshot",
    )
    arguments = parser.parse_args()
    if arguments.limit < 1:
        parser.error("--limit must be at least 1")

    connection = connect()
    try:
        summary = JobPageCrawler(connection).crawl_pending(
            refresh=arguments.refresh, limit=arguments.limit
        )
    finally:
        connection.close()
    print(
        "Selected {selected}; stored {stored}; unchanged {unchanged}; "
        "duplicate jobs merged {duplicates_merged}; unavailable {unavailable}; "
        "errors {errors}".format(**summary)
    )
    if summary["failure_reasons"]:
        details = ", ".join(
            f"{reason}: {count}"
            for reason, count in sorted(summary["failure_reasons"].items())
        )
        print(f"Failure details: {details}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
