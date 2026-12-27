"""Conservative canonicalization for job publication URLs."""

from __future__ import annotations

import re
from urllib.parse import parse_qsl, unquote, urlencode, urlsplit, urlunsplit


_TRACKING_PARAMETERS = {
    "gclid", "dclid", "fbclid", "msclkid", "twclid", "yclid",
    "mc_cid", "mc_eid", "ref", "referrer", "rltr",
}
_PERCENT_ESCAPE = re.compile(r"%([0-9a-fA-F]{2})")
_EXTERNAL_ID_KEYS = {
    "jk", "jobid", "job_id", "job-id", "postingid", "posting_id",
    "vacancyid", "vacancy_id", "id",
}
_UNRESERVED = frozenset(
    "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-._~"
)


def _host_is(host: str, domain: str) -> bool:
    """Match a domain itself or one of its real subdomains."""
    return host == domain or host.endswith("." + domain)


def _normalize_percent_escapes(value: str) -> str:
    """Decode escaped unreserved characters and uppercase other escapes."""
    def replace(match: re.Match[str]) -> str:
        character = chr(int(match.group(1), 16))
        return character if character in _UNRESERVED else "%" + match.group(1).upper()

    return _PERCENT_ESCAPE.sub(replace, value)


def normalize_job_url(url: str) -> str:
    """Normalize equivalent URL spellings while preserving job identifiers.

    Host casing, default ports, fragments, common tracking parameters, query
    ordering, and percent-escape casing do not distinguish publications. The
    scheme, path, non-tracking query parameters, and ``www`` host prefix are
    retained because they can identify different resources.
    """
    parts = urlsplit(url.strip())
    scheme = parts.scheme.lower()
    try:
        hostname = (parts.hostname or "").encode("idna").decode("ascii").lower()
        port = parts.port
    except (UnicodeError, ValueError):
        # Keep malformed legacy values usable for exact matching and review.
        return url.strip()
    if ":" in hostname and not hostname.startswith("["):
        hostname = f"[{hostname}]"
    if port is not None and not (
        (scheme == "http" and port == 80)
        or (scheme == "https" and port == 443)
    ):
        hostname = f"{hostname}:{port}"

    path = _normalize_percent_escapes(parts.path)
    host = hostname.rsplit(":", 1)[0].removeprefix("www.")
    query_items = [
        (key, value)
        for key, value in parse_qsl(parts.query, keep_blank_values=True)
        if not key.lower().startswith("utm_")
        and key.lower() not in _TRACKING_PARAMETERS
    ]
    linkedin_job = (
        re.fullmatch(r"/(?:comm/)?jobs/view/([^/]+)/?", path)
        if _host_is(host, "linkedin.com")
        else None
    )
    if linkedin_job:
        path = f"/jobs/view/{linkedin_job.group(1)}"
        query_items = []
    elif _host_is(host, "arbeitsagentur.de") and re.search(r"/jobsuche/jobdetail/[^/]+/?$", path):
        path = path.rstrip("/")
        query_items = []
    elif _host_is(host, "xing.com") and re.search(r"/m/[^/]+/?$", path):
        path = path.rstrip("/")
        query_items = []
    elif _host_is(host, "indeed.com"):
        jk = [(key, value) for key, value in parse_qsl(parts.query, keep_blank_values=True)
              if key.casefold() == "jk" and value]
        if jk:
            query_items = jk
    elif _host_is(host, "kimeta.de") or _host_is(host, "workwise.io"):
        listing_id = [(key, value) for key, value in parse_qsl(parts.query, keep_blank_values=True)
                      if key.casefold() == "id" and value]
        if listing_id:
            query_items = listing_id
    query_items.sort(key=lambda item: (item[0].casefold(), item[1]))
    query = urlencode(query_items, doseq=True)
    return urlunsplit((scheme, hostname, path, query, ""))


def canonical_job_url(url: str) -> str:
    """Return a clean public URL for platforms whose query is only tracking.

    LinkedIn job links carry per-recipient tracking parameters. Their stable
    job path is sufficient to open the listing and identify the publication.
    Other platforms keep the original URL because query values may be needed.
    """
    try:
        parts = urlsplit(url.strip())
        host = (parts.hostname or "").lower().removeprefix("www.")
    except ValueError:
        return url.strip()
    if _host_is(host, "linkedin.com") and re.search(r"/(?:comm/)?jobs/view/[^/]+/?$", parts.path):
        normalized = urlsplit(normalize_job_url(url))
        canonical_path = normalized.path.rstrip("/") + "/"
        return urlunsplit((normalized.scheme, normalized.netloc, canonical_path, normalized.query, ""))
    return url.strip()


def external_job_id(url: str) -> str | None:
    """Extract a platform listing ID from its stable URL component."""
    try:
        parts = urlsplit(url.strip())
        host = (parts.hostname or "").lower().removeprefix("www.")
        path = unquote(parts.path)

        if _host_is(host, "linkedin.com"):
            match = re.search(r"/(?:comm/)?jobs/view/([^/]+)/?$", path)
            if match:
                return match.group(1)[:255]
        elif _host_is(host, "arbeitsagentur.de"):
            match = re.search(r"/jobsuche/jobdetail/([^/]+)/?$", path)
            if match:
                return match.group(1)[:255]
        elif _host_is(host, "xing.com"):
            match = re.search(r"/m/([^/]+)/?$", path)
            if match:
                return match.group(1)[:255]
        elif _host_is(host, "indeed.com"):
            for key, value in parse_qsl(parts.query, keep_blank_values=True):
                if key.casefold() == "jk" and value.strip():
                    return unquote(value).strip()[:255]
            return None
        elif _host_is(host, "kimeta.de") or _host_is(host, "workwise.io"):
            for key, value in parse_qsl(parts.query, keep_blank_values=True):
                if key.casefold() == "id" and value.strip():
                    return unquote(value).strip()[:255]
            return None
        elif _host_is(host, "stepstone.de"):
            # The numeric ID is embedded in a composed path and cannot
            # reconstruct the usable listing URL on its own.
            return None

        for key, value in parse_qsl(parts.query, keep_blank_values=True):
            if key.casefold() in _EXTERNAL_ID_KEYS and value.strip():
                return unquote(value).strip()[:255]
        segments = [segment for segment in parts.path.split("/") if segment]
        if segments:
            return unquote(segments[-1]).strip()[:255] or None
    except (ValueError, UnicodeError):
        return None
    return None
