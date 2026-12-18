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


def _compact_line(value: str) -> str:
    """Repair doubled spacing left by wrapped plain-text email lines."""
    value = re.sub(r"(?<=\w) {2,}(?=\w)", "", value)
    return _clean_text(value) or ""


def _compact_url(value: str) -> str:
    """Remove visual whitespace inserted inside wrapped URLs."""
    return re.sub(r"\s+", "", value)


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
    """Extract job cards from Bundesagentur für Arbeit alerts."""

    platform = "arbeitsagentur"

    def extract(self, email: EmailRecord) -> list[JobCandidate]:
        """Use structured HTML first, then recover cards from alert text."""
        candidates = _unique_candidates(self._extract_from_text(email)) if email.text_body else []
        return candidates or super().extract(email)

    def _extract_from_text(self, email: EmailRecord) -> Iterable[JobCandidate | None]:
        text = email.text_body or ""
        soup = BeautifulSoup("<html><body></body></html>", "html.parser")
        previous_end = 0
        for match in re.finditer(r"https?://www\.arbeitsagentur\.de/jobsuche/jobdetail/[^\s<>]+", text):
            lines = [_compact_line(line) for line in text[previous_end:match.start()].splitlines()]
            previous_end = match.end()
            lines = [line for line in lines if line]
            location_index = next(
                (index for index in range(len(lines) - 1, -1, -1)
                 if re.search(r"\(\d+\s*km\)", lines[index], re.IGNORECASE)),
                None,
            )
            if location_index is None or location_index < 2:
                continue
            title, company = lines[location_index - 2:location_index]
            location = re.sub(r"\s*\(\d+\s*km\).*", "", lines[location_index]).strip()
            following = lines[location_index + 1:]
            employment_type = next(
                (line for line in following if re.search(r"\b(vollzeit|teilzeit)\b", line, re.IGNORECASE)),
                None,
            )
            work_mode = "Remote" if any("homeoffice" in line.casefold() for line in following) else None
            anchor = soup.new_tag("a", href=_compact_url(match.group(0)))
            anchor.string = title
            yield _candidate(
                anchor, self.platform, title=title, company=company,
                location=location, employment_type=employment_type, work_mode=work_mode,
            )

    def extract_from_soup(self, soup: BeautifulSoup, email: EmailRecord):
        """Read job titles and nearby company/location lines."""
        for heading in soup.find_all(["h2", "h3"]):
            anchor = heading.find("a", href=True)
            if anchor:
                title = heading.get_text(" ", strip=True)
                company, location = _company_and_location_after_title(anchor, title)
                yield _candidate(anchor, self.platform, title=title, company=company, location=location)


class IndeedExtractor(JobExtractor):
    """Extract listing cards from Indeed job alert messages."""

    platform = "indeed"

    def extract(self, email: EmailRecord) -> list[JobCandidate]:
        """Use Indeed's HTML cards or recover title/company pairs from text."""
        candidates = super().extract(email)
        if candidates and not candidates[0].title.startswith(("http://", "https://")):
            return candidates
        if not email.text_body:
            return candidates
        text_candidates = _unique_candidates(self._extract_from_text(email)) if email.text_body else []
        return text_candidates or super().extract(email)

    def _extract_from_text(self, email: EmailRecord) -> Iterable[JobCandidate | None]:
        text = email.text_body or ""
        soup = BeautifulSoup("<html><body></body></html>", "html.parser")
        previous_end = 0
        for match in re.finditer(r"https?://[^\s<>]*indeed\.com/uie/clk/dl[^\s<>]*", text):
            lines = [_compact_line(line) for line in text[previous_end:match.start()].splitlines()]
            previous_end = match.end()
            lines = [line for line in lines if line]
            company_index = next(
                (index for index in range(len(lines) - 1, -1, -1)
                 if re.search(r"\s+-\s+", lines[index])),
                None,
            )
            if company_index is None or company_index == 0:
                continue
            title = lines[company_index - 1]
            company, location = re.split(r"\s+-\s+", lines[company_index], maxsplit=1)
            anchor = soup.new_tag("a", href=_compact_url(match.group(0)))
            anchor.string = title
            yield _candidate(
                anchor, self.platform, title=title, company=company,
                location=location,
            )

    def extract_from_soup(self, soup: BeautifulSoup, email: EmailRecord):
        """Read Indeed card links and their company and location fields."""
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
    """Extract LinkedIn job alerts, including text-only card fallbacks."""

    platform = "linkedin"

    def extract(self, email: EmailRecord) -> list[JobCandidate]:
        """Prefer the HTML template and recover cards from plain text if needed."""
        candidates = super().extract(email)
        if candidates or not email.text_body:
            return candidates
        return _unique_candidates(self._extract_from_text(email))

    def _extract_from_text(self, email: EmailRecord) -> Iterable[JobCandidate | None]:
        """Recover LinkedIn alert cards when their HTML layout is unreadable."""
        text = email.text_body or ""
        urls = list(re.finditer(r"https?://www\.linkedin\.com/(?:comm/)?jobs/view/[^\s<>]+", text))
        soup = BeautifulSoup("<html><body></body></html>", "html.parser")
        html_details = re.sub(r"(?<=\w)\s{2,}(?=\w)", "", email.html_body or "")
        html_details = re.sub(r"\s+", " ", html_details)
        previous_url_end = 0
        for match in urls:
            lines = [
                _clean_text(line) for line in text[previous_url_end:match.start()].splitlines()
            ]
            previous_url_end = match.end()
            details = [
                line for line in lines if line
                and not re.search(
                    r"(?:aktiv auf personalsuche|jobangebot ansehen|gehalt von|deine jobbenachrichtigung|"
                    r"mit lebenslauf und profil bewerben|einfach bewerben|\d+ kontakte)",
                    line, re.IGNORECASE,
                )
            ]
            if len(details) < 2:
                continue
            # LinkedIn text alerts put the title immediately before the
            # company/location pair. Prefer the explicit German job-title
            # suffix when present; this avoids shifting onto neighboring
            # metadata lines when the template adds another label.
            title_index = next((
                index for index in range(len(details) - 1, -1, -1)
                if re.search(r"\((?:m\s*/\s*w\s*/\s*d|m\s*/\s*f\s*/\s*d|all genders)\)\s*$", details[index], re.IGNORECASE)
            ), None)
            if title_index is not None and len(details) >= title_index + 2:
                title = details[title_index]
                company_line = details[title_index + 1]
                location_line = details[title_index + 2] if len(details) > title_index + 2 else None
                company, location = _split_linkedin_company_location(
                    company_line, location_line,
                )
                work_mode = _linkedin_work_mode(" ".join(part for part in (company_line, location_line or "") if part))
                if not company:
                    title, company, location = details[-3:]
                    work_mode = None
            else:
                if len(details) < 3:
                    continue
                title, company, location = details[-3:]
                work_mode = _linkedin_work_mode(location)
            if work_mode is None and company and location:
                mode_match = re.search(
                    rf"{re.escape(company)}\s*[·|•]\s*{re.escape(location)}\s*\((hybrid|remote|on-site|onsite|vor ort)\)",
                    html_details, re.IGNORECASE,
                )
                if mode_match:
                    work_mode = _linkedin_work_mode(mode_match.group(1))
            anchor = soup.new_tag("a", href=match.group(0).rstrip(".,);"))
            anchor.string = title
            yield _candidate(
                anchor, self.platform, title=title, company=company,
                location=location, work_mode=work_mode,
            )

    def extract_from_soup(self, soup: BeautifulSoup, email: EmailRecord):
        """Read job links and company, location, and work-mode details."""
        anchors = list(soup.select("a.font-bold[href]"))
        if not anchors:
            for anchor in soup.find_all("a", href=True):
                path = urlsplit(str(anchor.get("href", ""))).path.lower()
                if "/jobs/view/" in path or "/comm/jobs/view/" in path:
                    anchors.append(anchor)
        for anchor in anchors:
            company, location, work_mode = _linkedin_company_location_mode(anchor)
            yield _candidate(
                anchor, self.platform, company=company, location=location,
                work_mode=work_mode,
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


def _linkedin_company_location_mode(anchor: Tag) -> tuple[str | None, str | None, str | None]:
    """Read LinkedIn's title, company, location and work mode detail lines."""
    title_tokens = re.findall(r"[\w]+", anchor.get_text(" ", strip=True).casefold())
    if not title_tokens:
        return None, None, None
    for container in anchor.parents:
        if container.name in {"body", "html", "[document]"}:
            break
        lines = [" ".join(line.split()) for line in container.get_text("\n", strip=True).splitlines() if line.strip()]
        for start in range(len(lines)):
            collected: list[str] = []
            end_match = None
            for end in range(start, min(start + 8, len(lines))):
                collected.extend(re.findall(r"[\w]+", lines[end].casefold()))
                if collected == title_tokens:
                    end_match = end
                    break
                if len(collected) >= len(title_tokens) or collected != title_tokens[:len(collected)]:
                    break
            if end_match is None:
                continue
            details = [line.strip(" ·|•") for line in lines[end_match + 1:]]
            details = [
                line for line in details
                if line
                and line.casefold() not in _LINKEDIN_DETAIL_LABELS | _GENERIC_LINK_LABELS
                and not re.search(r"\baktiv auf personalsuche\b", line, re.IGNORECASE)
            ]
            if not details:
                continue
            company, location = _split_linkedin_company_location(
                details[0], details[1] if len(details) > 1 else None,
            )
            work_mode = None
            for line in details:
                mode = _linkedin_work_mode(line)
                if mode:
                    work_mode = mode
                    parsed_location = re.sub(
                        r"\s*[·|•,]\s*(?:hybrid|remote|on-site|onsite|vor ort)\b.*$",
                        "", line, flags=re.IGNORECASE,
                    ).strip()
                    if not location and parsed_location:
                        location = parsed_location
            return company[:255], location[:255] if location else None, work_mode
    return None, None, None


def _split_linkedin_company_location(
    company_line: str, location_line: str | None = None,
) -> tuple[str, str | None]:
    """Split LinkedIn's company and location row at its visual separator."""
    parts = re.split(r"\s*[·•|]\s*", company_line, maxsplit=1)
    if len(parts) == 2:
        company, inline_location = parts
        inline_location = re.sub(
            r"\s*[,(]?\s*(?:hybrid|remote|on-site|onsite|vor ort)\s*\)?\s*$",
            "", inline_location, flags=re.IGNORECASE,
        ).strip()
        return company.strip()[:255], (inline_location or None)
    location = location_line.strip() if location_line else None
    if location:
        location = re.sub(
            r"\s*[·|•,]\s*(?:hybrid|remote|on-site|onsite|vor ort)\b.*$",
            "", location, flags=re.IGNORECASE,
        ).strip() or None
    return company_line.strip()[:255], location[:255] if location else None


def _linkedin_work_mode(value: str) -> str | None:
    """Normalize LinkedIn's remote, hybrid, and on-site labels."""
    normalized = value.casefold()
    for label, canonical in (("hybrid", "Hybrid"), ("remote", "Remote"), ("vor ort", "On-site"), ("on-site", "On-site"), ("onsite", "On-site")):
        if re.search(rf"\b{re.escape(label)}\b", normalized):
            return canonical
    return None


class XingExtractor(JobExtractor):
    """Extract job recommendations from XING alert emails."""

    platform = "xing"

    def extract_from_soup(self, soup: BeautifulSoup, email: EmailRecord):
        """Read XING job links and nearby company and location text."""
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
    """Extract job cards from Stepstone recommendation emails."""

    platform = "stepstone"

    def extract(self, email: EmailRecord) -> list[JobCandidate]:
        """Prefer the plain-text card sequence, then fall back to HTML."""
        if email.text_body:
            candidates = _unique_candidates(self._extract_from_text(email))
            if candidates:
                return candidates
        return super().extract(email)

    def _extract_from_text(self, email: EmailRecord) -> Iterable[JobCandidate | None]:
        """Read title, tracking URL, company, and location from each text card."""
        lines = (email.text_body or "").splitlines()
        soup = BeautifulSoup("<html><body></body></html>", "html.parser")
        for index, raw_line in enumerate(lines):
            url = raw_line.strip()
            if not url.startswith("https://click.stepstone.de/f/a/"):
                continue

            preceding = next((_compact_line(line) for line in reversed(lines[:index]) if _compact_line(line)), "")
            title = preceding
            if title.casefold().startswith("passt "):
                title = next(
                    (_compact_line(line) for line in reversed(lines[:index - 1]) if _compact_line(line)),
                    "",
                )
            if not title or title.casefold() in {
                "weitere passende jobs anzeigen", "e-mail-einstellungen verwalten",
                "diese e-mail abbestellen", "nutzungsbedingungen",
                "datenschutzerklärung", "kontakt", "impressum",
            }:
                continue

            following = []
            for line in lines[index + 1:]:
                clean_line = _compact_line(line)
                if clean_line:
                    following.append(clean_line)
                if len(following) >= 6:
                    break
            if len(following) < 2:
                continue
            company, location = following[:2]
            if (len(company) > 180 or len(location) > 180
                    or company.startswith("http") or location.startswith("http")):
                continue

            anchor = soup.new_tag("a", href=_compact_url(url))
            anchor.string = title
            detail_text = " ".join(following[2:6]).casefold()
            work_mode = "Remote" if "homeoffice" in detail_text else None
            yield _candidate(
                anchor, self.platform, title=title, company=company,
                location=location, work_mode=work_mode,
            )

    def extract_from_soup(self, soup: BeautifulSoup, email: EmailRecord):
        """Use the subject or heading as title and locate its application link."""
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

    def extract(self, email: EmailRecord) -> list[JobCandidate]:
        """Extract titled job suggestions without treating logo links as jobs."""
        if not email.text_body:
            return super().extract(email)
        return _unique_candidates(self._extract_from_text(email))

    def _extract_from_text(self, email: EmailRecord) -> Iterable[JobCandidate | None]:
        text = email.text_body or ""
        soup = BeautifulSoup("<html><body></body></html>", "html.parser")
        titles = [
            match for match in re.finditer(
                r"\[([^\]]+)\]\((https://app\.instaffo\.com/candidate/job/[^)]+)\)", text
            )
            if _clean_text(match.group(1))
            and _clean_text(match.group(1)).casefold() not in {"logo", "ort", "gehalt", "jetzt bewerben"}
        ]
        for index, match in enumerate(titles):
            title = _clean_text(match.group(1))
            end = titles[index + 1].start() if index + 1 < len(titles) else len(text)
            details = text[match.end():end]
            company_match = re.search(r"\[Logo\]\([^)]*\)\s*([^\[]+?)\s*\[Gehalt\]", details, re.IGNORECASE)
            location_match = re.search(r"\[Ort\]\([^)]*\)\s*([^\n\[]+)", details, re.IGNORECASE)
            company = _clean_text(company_match.group(1)) if company_match else None
            location = work_mode = None
            if location_match:
                location_text = _clean_text(location_match.group(1)) or ""
                location, _, mode_text = location_text.partition("|")
                location = _clean_text(location)
                if "hybrid" in mode_text.casefold():
                    work_mode = "Hybrid"
                elif "on-site" in mode_text.casefold() or "vor ort" in mode_text.casefold():
                    work_mode = "On-site"
                elif "remote" in mode_text.casefold():
                    work_mode = "Remote"
            anchor = soup.new_tag("a", href=_compact_url(match.group(2)))
            anchor.string = title
            yield _candidate(
                anchor, self.platform, title=title, company=company,
                location=location, work_mode=work_mode,
            )

    def extract_from_soup(self, soup: BeautifulSoup, email: EmailRecord):
        """Keep public job URLs and omit candidate-only conversation links."""
        for anchor in soup.find_all("a", href=True):
            decoded = unquote(str(anchor.get("href", ""))).lower()
            path = urlsplit(str(anchor.get("href", ""))).path.lower()
            if "/candidate/job/" in decoded or "candidate%2fjob" in decoded:
                continue
            if re.search(r"/(?:jobs?|stellenangebote?)/", path):
                company, location = _company_and_location_after_title(anchor)
                yield _candidate(anchor, self.platform, company=company, location=location)


class StellenanzeigenExtractor(JobExtractor):
    """Extract job links from Stellenanzeigen.de alert emails."""

    platform = "stellenanzeigen.de"

    def extract_from_soup(self, soup: BeautifulSoup, email: EmailRecord):
        """Select links whose paths identify job or vacancy pages."""
        for anchor in soup.find_all("a", href=True):
            path = urlsplit(str(anchor.get("href", ""))).path.lower()
            if re.search(r"/(?:job|jobs|stellenangebot|stellenangebote)/", path):
                company, location = _company_and_location_after_title(anchor)
                yield _candidate(anchor, self.platform, company=company, location=location)


class WorkwiseExtractor(JobExtractor):
    """Extract Workwise recommendation cards and their visible fields."""

    platform = "workwise"

    def extract_from_soup(self, soup: BeautifulSoup, email: EmailRecord):
        """Read card title, company, location, and remote-work label."""
        cards = soup.select("a.enquiry-card[href]")
        for anchor in cards:
            title_node = anchor.find(["h2", "h3"])
            title = title_node.get_text(" ", strip=True) if title_node else None
            company_node = anchor.select_one(".company-info")
            company = company_node.get_text(" ", strip=True) if company_node else None
            tags = [node.get_text(" ", strip=True) for node in anchor.select(".enquiry-chips .tag")]
            location = tags[0] if tags else None
            work_mode = next(
                ("Remote" if re.search(r"\bremote\b", tag, re.IGNORECASE) else "Hybrid"
                 if re.search(r"\bhybrid\b|homeoffice", tag, re.IGNORECASE) else "On-site"
                 for tag in tags[1:] if re.search(r"\bremote\b|\bhybrid\b|homeoffice|vor ort", tag, re.IGNORECASE)),
                None,
            )
            yield _candidate(
                anchor, self.platform, title=title, company=company,
                location=location, work_mode=work_mode,
            )
        if cards:
            return
        for anchor in soup.find_all("a", href=True):
            path = urlsplit(str(anchor.get("href", ""))).path.lower()
            if re.search(r"/(?:jobs?|stellenangebote?)/", path):
                company, location = _company_and_location_after_title(anchor)
                yield _candidate(anchor, self.platform, company=company, location=location)


class KimetaExtractor(JobExtractor):
    """Extract job listings from Kimeta alerts."""

    platform = "kimeta"

    def extract_from_soup(self, soup: BeautifulSoup, email: EmailRecord):
        """Read Kimeta job links and employer names from their result tables."""
        for anchor in soup.select('a[href*="/job?id="]'):
            card = anchor.find_parent("table", class_="mobileStellenanzeigenWidth")
            company_node = card.select_one("span.text[style*='font-weight: bold']") if card else None
            company = company_node.get_text(" ", strip=True) if company_node else None
            details = [node.get_text(" ", strip=True) for node in card.select("span.text")] if card else []
            location = next((value for value in details if value and value != "|" and value != company), None)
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
    ("kimeta.de", KimetaExtractor()),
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
