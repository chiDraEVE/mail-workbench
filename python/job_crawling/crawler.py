"""Fetch public listing pages and retain their distinct content snapshots."""

from __future__ import annotations

import hashlib
import json
import logging
import re
import unicodedata
from html import unescape
from urllib.error import HTTPError, URLError
from urllib.parse import urlsplit
from urllib.request import HTTPRedirectHandler, Request, build_opener

from bs4 import BeautifulSoup

from .models import JobPage

LOGGER = logging.getLogger(__name__)
MAX_PAGE_BYTES = 3_000_000
MIN_DESCRIPTION_WORDS = 20

PLATFORM_DOMAINS = {
    "arbeitsagentur": ("arbeitsagentur.de",),
    "indeed": ("indeed.com",),
    "linkedin": ("linkedin.com",),
    "xing": ("xing.com",),
    "stepstone": ("stepstone.de", "stepstone.com"),
    "instaffo": ("instaffo.com",),
    "stellenanzeigen.de": ("stellenanzeigen.de",),
    "workwise": ("workwise.io",),
}


def _supported_url(url: str) -> bool:
    parts = urlsplit(url)
    if parts.scheme not in {"http", "https"} or not parts.hostname:
        return False
    host = parts.hostname.lower()
    return any(
        host == domain or host.endswith("." + domain)
        for domains in PLATFORM_DOMAINS.values()
        for domain in domains
    )


class _PlatformRedirectHandler(HTTPRedirectHandler):
    """Keep redirects within supported job platform hosts."""

    def redirect_request(self, request, response, code, message, headers, new_url):
        if not _supported_url(new_url):
            return None
        return super().redirect_request(request, response, code, message, headers, new_url)


def _plain_text(value: str | None) -> str:
    if not value:
        return ""
    return " ".join(BeautifulSoup(unescape(value), "html.parser").get_text(" ").split())


def _walk_json(value):
    if isinstance(value, dict):
        yield value
        for child in value.values():
            yield from _walk_json(child)
    elif isinstance(value, list):
        for child in value:
            yield from _walk_json(child)


def _first_text(value) -> str | None:
    if isinstance(value, str):
        return _plain_text(value) or None
    if isinstance(value, list):
        return next((text for child in value if (text := _first_text(child))), None)
    if isinstance(value, dict):
        for key in ("name", "addressLocality", "streetAddress", "address", "addressRegion", "addressCountry"):
            text = _first_text(value.get(key))
            if text:
                return text
    return None


def _jsonld_job_postings(soup: BeautifulSoup) -> list[dict]:
    postings: list[dict] = []
    for script in soup.select('script[type="application/ld+json"]'):
        try:
            payload = json.loads(script.string or script.get_text())
        except (json.JSONDecodeError, TypeError):
            continue
        for node in _walk_json(payload):
            types = node.get("@type", [])
            if isinstance(types, str):
                types = [types]
            if any(str(kind).casefold().endswith("jobposting") for kind in types):
                postings.append(node)
    return postings


def _mode(value: str | None) -> str | None:
    if not value:
        return None
    folded = value.casefold().replace("_", "-")
    if any(term in folded for term in ("telecommute", "remote", "homeoffice", "home-office", "100% home")):
        return "remote"
    if any(term in folded for term in ("hybrid", "hybride", "teilweise vor ort")):
        return "hybrid"
    if any(term in folded for term in ("onsite", "on-site", "on site", "vor ort", "vorort", "office-based")) or folded.strip() == "office":
        return "on_site"
    return None


def _comparison_text(value: str | None) -> str:
    if not value:
        return ""
    folded = unicodedata.normalize("NFKD", value.casefold().replace("ß", "ss"))
    folded = "".join(char for char in folded if not unicodedata.combining(char))
    return " ".join(re.findall(r"[a-z0-9]+", folded))


def _description_similarity(left: str, right: str) -> tuple[float, int, int]:
    """Compare unique meaningful words, independent of word order."""
    ignored = {
        "und", "oder", "der", "die", "das", "mit", "fur", "von", "the", "and", "with",
        "ein", "eine", "einer", "eines", "einem", "einen", "im", "in", "am", "an", "zu",
        "als", "bei", "auf", "for", "of", "to", "is", "are", "we", "you", "your",
    }
    a = set(_comparison_text(left).split()) - ignored
    b = set(_comparison_text(right).split()) - ignored
    if not a or not b:
        return 0.0, len(a), len(b)
    return len(a & b) / max(len(a), len(b)), len(a), len(b)


def _posting_mode(posting: dict) -> str | None:
    for key in ("jobLocationType", "workplaceType", "workplaceTypes", "workMode"):
        result = _mode(_first_text(posting.get(key)))
        if result:
            return result
    return None


def _linkedin_mode(soup: BeautifulSoup) -> str | None:
    """Read LinkedIn workplace type properties where present in page JSON."""
    for script in soup.find_all("script"):
        text = script.string or script.get_text()
        if not text or not any(key in text for key in ("workplaceTypes", "workplaceType", "workplaceTypeId")):
            continue
        try:
            payload = json.loads(text)
        except (json.JSONDecodeError, TypeError):
            continue
        for node in _walk_json(payload):
            for key in ("workplaceTypes", "workplaceType", "workplaceTypeId"):
                result = _mode(_first_text(node.get(key)))
                if result:
                    return result
    return None


def _fallback_mode(soup: BeautifulSoup) -> str:
    # Prefer explicit page fields before scanning descriptive text.
    for node in soup.select('[data-workplace-type], [class*="workplace"], [class*="remote"], [class*="hybrid"]'):
        value = " ".join((node.get("data-workplace-type") or "", node.get_text(" ", strip=True)))
        result = _mode(value)
        if result:
            return result
    page_text = soup.get_text(" ", strip=True)
    for pattern, result in (
        (r"\b(remote|fully remote|100\s*%\s*homeoffice)\b", "remote"),
        (r"\b(hybrid|hybrid work|hybrid-modell)\b", "hybrid"),
        (r"\b(on.site|vor ort|büro vor ort)\b", "on_site"),
    ):
        if re.search(pattern, page_text, re.IGNORECASE):
            return result
    return "unknown"


def _description_from_page(soup: BeautifulSoup, postings: list[dict]) -> str:
    for posting in postings:
        description = _plain_text(_first_text(posting.get("description")))
        if len(description) >= 80:
            return description
    selectors = (
        '[itemprop="description"]',
        ".show-more-less-html__markup",  # LinkedIn
        ".jobs-description__content",  # LinkedIn
        '[class*="job-description"]',
        '[class*="jobDescription"]',
        "article",
        "main",
    )
    for selector in selectors:
        node = soup.select_one(selector)
        if node:
            content = " ".join(node.get_text(" ", strip=True).split())
            if len(content) >= 80:
                return content
    return ""


def parse_job_page(html: str, platform: str) -> JobPage | None:
    """Parse schema.org job data and common platform page structures."""
    soup = BeautifulSoup(html, "html.parser")
    postings = _jsonld_job_postings(soup)
    posting = postings[0] if postings else {}
    title = _first_text(posting.get("title")) or None
    if not title:
        title_node = soup.select_one("h1")
        title = " ".join(title_node.get_text(" ", strip=True).split()) if title_node else None
    organization = posting.get("hiringOrganization")
    company = _first_text(organization) if organization else None
    if not company:
        company_node = soup.select_one(
            '[itemprop="hiringOrganization"] [itemprop="name"], '
            ".job-details-jobs-unified-top-card__company-name a"
        )
        company = " ".join(company_node.get_text(" ", strip=True).split()) if company_node else None

    location = _first_text(posting.get("jobLocation"))
    if not location:
        location_node = soup.select_one('[itemprop="jobLocation"]')
        location = " ".join(location_node.get_text(" ", strip=True).split()) if location_node else None

    work_mode = _posting_mode(posting)
    if platform == "linkedin" and not work_mode:
        work_mode = _linkedin_mode(soup)
    if not work_mode:
        work_mode = _fallback_mode(soup)

    description = _description_from_page(soup, postings)
    if len(description) < 80:
        return None
    if not title:
        title = soup.title.get_text(" ", strip=True) if soup.title else None
    return JobPage(
        title=title[:500] if title else None,
        company_name=company[:255] if company else None,
        location=location[:500] if location else None,
        work_mode=work_mode,
        description_text=description,
    )


class JobPageCrawler:
    """Crawl not-yet-snapshotted public job pages and store changes."""

    def __init__(self, connection, timeout: int = 20) -> None:
        self.connection = connection
        self.timeout = timeout
        self.opener = build_opener(_PlatformRedirectHandler())

    def crawl_pending(self, *, refresh: bool = False, limit: int = 100) -> dict[str, int]:
        cursor = self.connection.cursor()
        try:
            query = """SELECT p.id, p.job_id, p.platform, p.url
                        FROM job_publications AS p"""
            if not refresh:
                query += """ WHERE p.availability_status NOT IN ('unavailable', 'blocked')
                    AND NOT EXISTS (
                    SELECT 1 FROM job_description_snapshots AS s
                    WHERE s.publication_id=p.id)"""
            query += " ORDER BY p.id LIMIT %s"
            cursor.execute(query, (limit,))
            publications = cursor.fetchall()
        finally:
            cursor.close()

        summary = {
            "selected": len(publications), "stored": 0, "unchanged": 0,
            "duplicates_merged": 0, "unavailable": 0, "errors": 0,
            "failure_reasons": {},
        }
        for publication_id, job_id, platform, url in publications:
            try:
                page, status = self._fetch(platform, url)
                if status in (404, 410):
                    self._set_availability(publication_id, "unavailable")
                    summary["unavailable"] += 1
                    continue
                if page is None:
                    summary["errors"] += 1
                    self._count_failure(summary, "page_without_readable_description")
                    continue
                content_hash = hashlib.sha256(
                    "\n".join((page.title or "", page.company_name or "", page.location or "",
                               page.work_mode, page.description_text)).encode("utf-8")
                ).hexdigest()
                cursor = self.connection.cursor()
                try:
                    cursor.execute(
                        """SELECT id FROM job_description_snapshots
                           WHERE publication_id=%s AND content_hash=%s LIMIT 1""",
                        (publication_id, content_hash),
                    )
                    existing_snapshot = cursor.fetchone()
                    if existing_snapshot:
                        cursor.execute(
                            """UPDATE job_description_snapshots
                               SET last_seen_at=CURRENT_TIMESTAMP WHERE id=%s""",
                            (existing_snapshot[0],),
                        )
                        changed = False
                    else:
                        cursor.execute(
                            """INSERT INTO job_description_snapshots
                               (publication_id, title, company_name, location, work_mode,
                                description_text, content_hash)
                               VALUES (%s, %s, %s, %s, %s, %s, %s)""",
                            (publication_id, page.title, page.company_name, page.location,
                             page.work_mode, page.description_text, content_hash),
                        )
                        changed = True
                    self._fill_job_gaps(cursor, job_id, page)
                    merged = self._merge_duplicate_job(cursor, job_id, page)
                    cursor.execute(
                        """UPDATE job_publications SET availability_status='available',
                           checked_at=CURRENT_TIMESTAMP WHERE id=%s""",
                        (publication_id,),
                    )
                    self.connection.commit()
                finally:
                    cursor.close()
                summary["stored" if changed else "unchanged"] += 1
                summary["duplicates_merged"] += merged
            except HTTPError as error:
                if error.code in (404, 410):
                    self._set_availability(publication_id, "unavailable")
                    summary["unavailable"] += 1
                elif error.code in (401, 403, 429, 999):
                    self._set_availability(publication_id, "blocked")
                    summary["errors"] += 1
                    self._count_failure(summary, f"HTTP {error.code}")
                else:
                    summary["errors"] += 1
                    self._count_failure(summary, f"HTTP {error.code}")
            except (URLError, TimeoutError, ValueError, OSError) as error:
                summary["errors"] += 1
                self._count_failure(summary, self._failure_reason(error))
            except Exception as error:
                self.connection.rollback()
                LOGGER.exception("Could not store crawled page %s", url)
                summary["errors"] += 1
                self._count_failure(summary, f"unexpected_{type(error).__name__}")
        return summary

    @staticmethod
    def _count_failure(summary: dict, reason: str) -> None:
        reasons = summary["failure_reasons"]
        reasons[reason] = reasons.get(reason, 0) + 1

    @staticmethod
    def _failure_reason(error: Exception) -> str:
        if isinstance(error, URLError):
            reason = error.reason
            if isinstance(reason, (TimeoutError,)):
                return "connection_timeout"
            return f"connection_{type(reason).__name__}"
        if isinstance(error, ValueError):
            message = str(error)
            if message.startswith("Unsupported platform URL"):
                return "unsupported_platform_url"
            if message.startswith("Unsupported page content type"):
                return "non_html_response"
            if message.startswith("Job page exceeded"):
                return "page_too_large"
        if isinstance(error, TimeoutError):
            return "connection_timeout"
        return type(error).__name__

    def _fetch(self, platform: str, url: str) -> tuple[JobPage | None, int]:
        if platform not in PLATFORM_DOMAINS or not _supported_url(url):
            raise ValueError(f"Unsupported platform URL: {url}")
        request = Request(url, headers={"User-Agent": "MailWorkbench/0.1 (job listing archive)"})
        with self.opener.open(request, timeout=self.timeout) as response:
            content_type = response.headers.get_content_type()
            if content_type != "text/html":
                raise ValueError(f"Unsupported page content type: {content_type}")
            body = response.read(MAX_PAGE_BYTES + 1)
            if len(body) > MAX_PAGE_BYTES:
                raise ValueError("Job page exceeded the configured size limit")
            encoding = response.headers.get_content_charset() or "utf-8"
            try:
                html = body.decode(encoding, errors="replace")
            except LookupError:
                html = body.decode("utf-8", errors="replace")
            return parse_job_page(html, platform), response.status

    def _set_availability(self, publication_id: int, status: str) -> None:
        cursor = self.connection.cursor()
        try:
            cursor.execute(
                """UPDATE job_publications SET availability_status=%s,
                   checked_at=CURRENT_TIMESTAMP WHERE id=%s""",
                (status, publication_id),
            )
            self.connection.commit()
        finally:
            cursor.close()

    @staticmethod
    def _fill_job_gaps(cursor, job_id: int, page: JobPage) -> None:
        company_id = None
        if page.company_name:
            normalized = " ".join(page.company_name.split()).casefold()[:255]
            cursor.execute(
                "SELECT id FROM companies WHERE normalized_name=%s ORDER BY id LIMIT 1",
                (normalized,),
            )
            row = cursor.fetchone()
            if row:
                company_id = row[0]
            else:
                cursor.execute(
                    "INSERT INTO companies (name, normalized_name) VALUES (%s, %s)",
                    (page.company_name[:255], normalized),
                )
                company_id = cursor.lastrowid
        cursor.execute(
            """UPDATE jobs SET employer_company_id=COALESCE(employer_company_id, %s),
               location=COALESCE(location, %s), description=COALESCE(description, %s)
               WHERE id=%s""",
            (company_id, page.location, page.description_text, job_id),
        )

    @staticmethod
    def _merge_duplicate_job(cursor, current_job_id: int, page: JobPage) -> bool:
        """Merge exact title/company matches, then 90% full-description matches."""
        cursor.execute(
            """SELECT j.id, j.title, c.name, s.title, s.company_name, s.description_text
               FROM jobs AS j
               LEFT JOIN companies AS c ON c.id=j.employer_company_id
               LEFT JOIN job_publications AS p ON p.job_id=j.id
               LEFT JOIN job_description_snapshots AS s ON s.publication_id=p.id
               WHERE j.id<>%s ORDER BY j.id""",
            (current_job_id,),
        )
        rows = cursor.fetchall()

        target_job_id = None
        current_title = _comparison_text(page.title)
        current_company = _comparison_text(page.company_name)
        if current_title and current_company:
            for other_id, job_title, company, snapshot_title, snapshot_company, _ in rows:
                other_title = _comparison_text(snapshot_title or job_title)
                other_company = _comparison_text(snapshot_company or company)
                if other_title == current_title and other_company == current_company:
                    target_job_id = other_id
                    break

        if target_job_id is None:
            for other_id, _, _, _, _, other_description in rows:
                if not other_description:
                    continue
                similarity, left_words, right_words = _description_similarity(
                    page.description_text, other_description
                )
                if min(left_words, right_words) >= MIN_DESCRIPTION_WORDS and similarity >= 0.9:
                    target_job_id = other_id
                    break

        if target_job_id is None:
            return False

        cursor.execute(
            """UPDATE jobs AS target
               JOIN jobs AS source ON source.id=%s
               SET target.employer_company_id=COALESCE(target.employer_company_id, source.employer_company_id),
                   target.recruiter_company_id=COALESCE(target.recruiter_company_id, source.recruiter_company_id),
                   target.location=COALESCE(target.location, source.location),
                   target.description=COALESCE(target.description, source.description),
                   target.employment_type=COALESCE(target.employment_type, source.employment_type),
                   target.work_mode=COALESCE(target.work_mode, source.work_mode)
               WHERE target.id=%s""",
            (current_job_id, target_job_id),
        )
        cursor.execute(
            "UPDATE job_publications SET job_id=%s WHERE job_id=%s",
            (target_job_id, current_job_id),
        )
        cursor.execute("DELETE FROM jobs WHERE id=%s", (current_job_id,))
        return True
