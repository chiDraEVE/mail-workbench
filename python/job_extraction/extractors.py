"""Portal-specific HTML extractors for job listings in email messages."""

from __future__ import annotations

import re
from abc import ABC, abstractmethod
from email.utils import parseaddr
from typing import Iterable
from urllib.parse import parse_qs, unquote, urlsplit

from bs4 import BeautifulSoup, Tag

from python.email_import.models import EmailRecord
from .models import JobCandidate


_GENERIC_LINK_LABELS = {
    "stelle ansehen", "jetzt bewerben", "ich bin interessiert", "mehr erfahren",
    "mehr dazu", "job ansehen", "alle jobs anzeigen", "alle vorschläge ansehen",
    "apply now", "view job", "view job posting", "read more",
}
_TRACKING_OR_FOOTER_TEXT = {
    "im browser ansehen", "im browser öffnen", "datenschutz", "impressum",
    "kontakt", "abbestellen", "abmelden", "einstellungen", "häufige fragen",
}
_INSTAFFO_CHAT_TITLE = re.compile(
    r"(?:es geht um den folgenden job|es geht um folgenden job)\s*:\s*(.+?)(?:[.!\n]|$)",
    re.IGNORECASE,
)


def _clean_text(value: str | None) -> str | None:
    if not value:
        return None
    value = " ".join(value.replace("\xa0", " ").split()).strip(" \t\r\n-–—|•")
    if not value:
        return None
    return value


def _valid_anchor(anchor: Tag, allow_generic: bool = False) -> tuple[str, str] | None:
    """Return a usable absolute URL and label for an HTML anchor."""
    href = _clean_text(str(anchor.get("href", "")))
    label = _clean_text(anchor.get_text(" ", strip=True))
    if not href or not label:
        return None
    parsed = urlsplit(href)
    if parsed.scheme.lower() not in {"http", "https"} or not parsed.netloc:
        return None
    normalized_label = label.casefold().rstrip(" ➔→›")
    if not allow_generic and (
        normalized_label in _GENERIC_LINK_LABELS
        or normalized_label in _TRACKING_OR_FOOTER_TEXT
    ):
        return None
    if len(label) < 4:
        return None
    label = re.sub(r"^\s*\d+[.)]\s*", "", label)
    return (href, label) if label else None


def _candidate(
    anchor: Tag,
    platform: str,
    *,
    title: str | None = None,
    company: str | None = None,
    location: str | None = None,
    employment_type: str | None = None,
    work_mode: str | None = None,
    description: str | None = None,
) -> JobCandidate | None:
    valid = _valid_anchor(anchor, allow_generic=title is not None)
    if not valid:
        return None
    url, label = valid
    title = _clean_text(title) or label
    title = re.sub(r"^\s*\d+[.)]\s*", "", title)
    if len(title) < 4 or title.casefold() in _GENERIC_LINK_LABELS:
        return None
    return JobCandidate(
        title=title[:500],
        url=url,
        platform=platform,
        company=_clean_text(company),
        location=_clean_text(location),
        employment_type=_clean_text(employment_type),
        work_mode=_clean_text(work_mode),
        description=_clean_text(description),
    )


class JobExtractor(ABC):
    """Common interface implemented by each email-template extractor."""

    platform: str

    def extract(self, email: EmailRecord) -> list[JobCandidate]:
        html = email.html_body or ""
        if not html and email.text_body:
            # Some alert templates are plain text or their HTML part was
            # stripped by the mail client. Turn bare URLs into links so the
            # same portal rules can inspect them.
            soup = BeautifulSoup("<html><body></body></html>", "html.parser")
            body = soup.body
            for line in email.text_body.splitlines():
                for match in re.finditer(r"https?://[^\s<>]+", line):
                    raw_url = match.group(0).rstrip(".,);]>")
                    anchor = soup.new_tag("a", href=raw_url)
                    anchor.string = _clean_text(line) or raw_url
                    body.append(anchor)
        elif html:
            soup = BeautifulSoup(html, "html.parser")
        else:
            return []
        candidates = list(self.extract_from_soup(soup, email))
        if not candidates and not isinstance(self, GenericPortalExtractor):
            # Portal templates change frequently. Preserve the specialized
            # parser when it succeeds, then try conservative job-link rules.
            candidates = list(GenericPortalExtractor().extract_from_soup(soup, email))
        return _unique_candidates(candidates)

    @abstractmethod
    def extract_from_soup(
        self, soup: BeautifulSoup, email: EmailRecord,
    ) -> Iterable[JobCandidate | None]:
        """Extract candidates from a parsed email body."""


def _unique_candidates(candidates: Iterable[JobCandidate | None]) -> list[JobCandidate]:
    unique: list[JobCandidate] = []
    seen: set[str] = set()
    for item in candidates:
        if item is None or item.url in seen:
            continue
        seen.add(item.url)
        unique.append(item)
    return unique


class ArbeitsagenturExtractor(JobExtractor):
    platform = "arbeitsagentur"

    def extract_from_soup(self, soup: BeautifulSoup, email: EmailRecord):
        for heading in soup.find_all(["h2", "h3"]):
            anchor = heading.find("a", href=True)
            if anchor:
                title = heading.get_text(" ", strip=True)
                company, location = _company_and_location_after_title(anchor, title)
                yield _candidate(anchor, self.platform, title=title, company=company, location=location)


class IndeedExtractor(JobExtractor):
    platform = "indeed"

    def extract_from_soup(self, soup: BeautifulSoup, email: EmailRecord):
        anchors = list(soup.select("td.j-e a[href]"))
        if not anchors:
            for anchor in soup.find_all("a", href=True):
                url = str(anchor.get("href", ""))
                path = urlsplit(url).path.lower()
                label = _clean_text(anchor.get_text(" ", strip=True)) or ""
                if ("/clk/dl" in path or "/pagead/" in path) and len(label) >= 12:
                    anchors.append(anchor)

        for anchor in anchors:
            card = anchor.find_parent("table")
            company = location = description = None
            if card:
                company_node = card.select_one("td.j-i .j-j")
                location_node = card.select_one("td.j-i .j-m")
                description_node = card.select_one("td.j-n")
                company = company_node.get_text(" ", strip=True) if company_node else None
                location = location_node.get_text(" ", strip=True) if location_node else None
                description = description_node.get_text(" ", strip=True) if description_node else None
            yield _candidate(
                anchor, self.platform, company=company, location=location,
                description=description,
            )


class LinkedInExtractor(JobExtractor):
    platform = "linkedin"

    def extract_from_soup(self, soup: BeautifulSoup, email: EmailRecord):
        anchors = list(soup.select("a.font-bold[href]"))
        if not anchors:
            for anchor in soup.find_all("a", href=True):
                path = urlsplit(str(anchor.get("href", ""))).path.lower()
                if "/jobs/view/" in path or "/comm/jobs/view/" in path:
                    anchors.append(anchor)
        for anchor in anchors:
            company, location = _company_and_location_after_title(anchor)
            yield _candidate(
                anchor, self.platform, company=company, location=location,
            )


_LINKEDIN_DETAIL_LABELS = {
    "easy apply", "bewerben", "apply", "promoted", "gesponsert", "reposted",
    "actively recruiting", "hybrid", "remote", "on-site", "onsite", "vor ort",
    "full-time", "part-time", "contract", "temporary", "internship",
    "save", "follow", "view job", "job ansehen", "learn more", "mehr erfahren",
}


def _company_and_location_after_title(anchor: Tag, title: str | None = None) -> tuple[str | None, str | None]:
    """Read the company and location from lines following a job title.

    LinkedIn alert templates often put title, company and location on separate
    text lines without class names. Walk outward from the link and use the
    smallest ancestor that contains all three lines.
    """
    title_tokens = re.findall(r"[\w]+", (title or anchor.get_text(" ", strip=True)).casefold())
    if not title_tokens:
        return None, None

    company_only = None
    for container in anchor.parents:
        if container.name in {"body", "html", "[document]"}:
            break
        lines = [
            " ".join(line.split())
            for line in container.get_text("\n", strip=True).splitlines()
            if line.strip()
        ]
        title_end = None
        for start in range(len(lines)):
            collected: list[str] = []
            for end in range(start, min(start + 8, len(lines))):
                collected.extend(re.findall(r"[\w]+", lines[end].casefold()))
                if collected == title_tokens:
                    title_end = end
                    break
                if len(collected) >= len(title_tokens) or collected != title_tokens[:len(collected)]:
                    break
            if title_end is not None:
                break
        if title_end is None:
            continue

        details: list[str] = []
        for line in lines[title_end + 1:]:
            normalized = line.casefold().strip(" ·|•")
            if normalized in _LINKEDIN_DETAIL_LABELS | _GENERIC_LINK_LABELS:
                continue
            if normalized.startswith(("posted ", "vor ")):
                continue
            # Don't let a neighboring recommendation become a company or city.
            if re.search(r"\b(engineer|developer|entwickler|entwicklerin|architect|architekt|manager|analyst|designer)\b", normalized):
                continue
            details.append(line)
            if len(details) == 2:
                return details[0][:255], details[1][:255]
        if details and company_only is None:
            company_only = details[0][:255]
    return company_only, None


class XingExtractor(JobExtractor):
    platform = "xing"

    def extract_from_soup(self, soup: BeautifulSoup, email: EmailRecord):
        anchors: list[Tag] = []
        for title in soup.select("span.DarkmodePetrolLink"):
            anchor = title.find_parent("a", href=True)
            if anchor:
                anchors.append(anchor)
        if not anchors:
            for anchor in soup.find_all("a", href=True):
                path = urlsplit(str(anchor.get("href", ""))).path.lower()
                label = _clean_text(anchor.get_text(" ", strip=True)) or ""
                if path.startswith("/m/") and len(label) >= 12:
                    anchors.append(anchor)
        for anchor in anchors:
            title_node = anchor.select_one("span.DarkmodePetrolLink")
            title = title_node.get_text(" ", strip=True) if title_node else None
            company, location = _company_and_location_after_title(anchor, title)
            yield _candidate(anchor, self.platform, title=title, company=company, location=location)


class StepstoneExtractor(JobExtractor):
    platform = "stepstone"

    def extract_from_soup(self, soup: BeautifulSoup, email: EmailRecord):
        title = _clean_text(email.subject)
        if not title or title.casefold() in {"stepstone", "job alert", "job recommendation"}:
            title = None
        if not title:
            for heading in soup.find_all(["h1", "h2", "h3"]):
                candidate_title = _clean_text(heading.get_text(" ", strip=True))
                if candidate_title and candidate_title.casefold() not in {"stepstone", "jobbenachrichtigung"}:
                    title = candidate_title
                    break
        if not title:
            body_text = soup.get_text(" ", strip=True)
            before_greeting = re.split(r"\bHallo\b", body_text, maxsplit=1, flags=re.IGNORECASE)[0]
            title = _clean_text(before_greeting)
            if title:
                title = re.sub(r"^(?:stepstone|jobplattform)\s+", "", title, flags=re.IGNORECASE)
            if title and len(title) > 200:
                title = None

        cta = next(
            (anchor for anchor in soup.find_all("a", href=True)
             if (_clean_text(anchor.get_text(" ", strip=True)) or "").casefold() == "ich bin interessiert"),
            None,
        )
        if cta and title:
            company, location = _company_and_location_after_title(cta, title)
            yield _candidate(cta, self.platform, title=title, company=company, location=location)


class InstaffoExtractor(JobExtractor):
    """Extract public job links, while ignoring candidate chat links."""

    platform = "instaffo"

    def extract_from_soup(self, soup: BeautifulSoup, email: EmailRecord):
        for anchor in soup.find_all("a", href=True):
            decoded = unquote(str(anchor.get("href", ""))).lower()
            path = urlsplit(str(anchor.get("href", ""))).path.lower()
            if "/candidate/job/" in decoded or "candidate%2fjob" in decoded:
                continue
            if re.search(r"/(?:jobs?|stellenangebote?)/", path):
                company, location = _company_and_location_after_title(anchor)
                yield _candidate(anchor, self.platform, company=company, location=location)


class StellenanzeigenExtractor(JobExtractor):
    platform = "stellenanzeigen.de"

    def extract_from_soup(self, soup: BeautifulSoup, email: EmailRecord):
        for anchor in soup.find_all("a", href=True):
            path = urlsplit(str(anchor.get("href", ""))).path.lower()
            if re.search(r"/(?:job|jobs|stellenangebot|stellenangebote)/", path):
                company, location = _company_and_location_after_title(anchor)
                yield _candidate(anchor, self.platform, company=company, location=location)


class WorkwiseExtractor(JobExtractor):
    platform = "workwise"

    def extract_from_soup(self, soup: BeautifulSoup, email: EmailRecord):
        for anchor in soup.find_all("a", href=True):
            path = urlsplit(str(anchor.get("href", ""))).path.lower()
            if re.search(r"/(?:jobs?|stellenangebote?)/", path):
                company, location = _company_and_location_after_title(anchor)
                yield _candidate(anchor, self.platform, company=company, location=location)


class GenericPortalExtractor(JobExtractor):
    """Conservative fallback for allowlisted senders without a custom parser.

    It only accepts links whose path looks like a job detail page. This keeps
    account, unsubscribe, and general navigation links out of the result while
    allowing newly encountered portals to appear without a new sender class.
    """

    platform = "unknown"
    _JOB_PATH = re.compile(
        r"(?:^|/)(?:job|jobs|stellenangebot|stellenangebote|stellen|position|vacancy|vacancies|career|careers)(?:/|$|[-_])|(?:^|/)clk/dl(?:/|$)|(?:^|/)pagead/",
        re.IGNORECASE,
    )

    def extract_from_soup(self, soup: BeautifulSoup, email: EmailRecord):
        for anchor in soup.find_all("a", href=True):
            href = str(anchor.get("href", ""))
            parsed = urlsplit(href)
            path = unquote(parsed.path)
            target = href
            if not self._JOB_PATH.search(path):
                # Common redirect links carry the destination in a query
                # parameter; inspect only explicit URL-valued parameters.
                query = parse_qs(parsed.query)
                destination = next(
                    (value[0] for key, value in query.items()
                     if key.lower() in {"url", "u", "redirect", "redirect_url", "dest", "destination"} and value),
                    None,
                )
                if not destination or not self._JOB_PATH.search(unquote(urlsplit(destination).path)):
                    continue
                target = destination
                parsed = urlsplit(target)
                if parsed.scheme.lower() not in {"http", "https"} or not parsed.hostname:
                    continue
            host = (parsed.hostname or "").lower()
            if host.startswith("www."):
                host = host[4:]
            if not host:
                continue
            company, location = _company_and_location_after_title(anchor)
            target_anchor = soup.new_tag("a", href=target)
            target_anchor.string = anchor.get_text(" ", strip=True)
            yield _candidate(target_anchor, host, company=company, location=location)


_EXTRACTORS: tuple[tuple[str, JobExtractor], ...] = (
    ("arbeitsagentur.de", ArbeitsagenturExtractor()),
    ("indeed.com", IndeedExtractor()),
    ("linkedin.com", LinkedInExtractor()),
    ("xing.com", XingExtractor()),
    ("stepstone.de", StepstoneExtractor()),
    ("instaffo.com", InstaffoExtractor()),
    ("stellenanzeigen.de", StellenanzeigenExtractor()),
    ("workwise.io", WorkwiseExtractor()),
)


def extractor_for_sender(sender: str | None) -> JobExtractor | None:
    """Select a portal parser, with a generic fallback for allowlisted senders."""
    address = parseaddr(sender or "")[1].lower()
    if "@" not in address:
        return None
    domain = address.rsplit("@", 1)[1]
    for supported_domain, extractor in _EXTRACTORS:
        if domain == supported_domain or domain.endswith("." + supported_domain):
            return extractor
    # Import filtering is controlled separately by JOB_SENDER_ALLOWLIST. Once
    # a sender has been allowlisted, let job-shaped links surface even if this
    # portal has not received a dedicated parser yet.
    return GenericPortalExtractor()
