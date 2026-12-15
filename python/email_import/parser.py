"""Parse RFC 5322/MIME bytes into the shared normalized email model."""

from __future__ import annotations

import hashlib
import quopri
import re
from datetime import timezone
from email import policy
from email.parser import BytesParser
from email.utils import getaddresses, parsedate_to_datetime

from .models import EmailRecord


def _body_parts(message) -> tuple[str | None, str | None]:
    """Extract text and HTML leaf parts while ignoring attachments."""
    text_parts: list[str] = []
    html_parts: list[str] = []
    for part in message.walk():
        if (
            part.is_multipart()
            or part.get_content_disposition() == "attachment"
            or part.get_filename()
        ):
            continue
        content_type = part.get_content_type()
        if content_type not in ("text/plain", "text/html"):
            continue
        try:
            content = part.get_content()
        except (LookupError, UnicodeError, ValueError):
            payload = part.get_payload(decode=True) or b""
            charset = part.get_content_charset() or "utf-8"
            content = payload.decode(charset, errors="replace")
        if isinstance(content, str):
            if "=3D" in content:
                # Some Thunderbird-exported parts claim 7bit while retaining
                # quoted-printable escapes in the HTML payload.
                content = quopri.decodestring(content.encode("utf-8")).decode(
                    part.get_content_charset() or "utf-8", errors="replace"
                )
            (text_parts if content_type == "text/plain" else html_parts).append(content)
    return "\n".join(text_parts) or None, "\n".join(html_parts) or None


def _repair_unfolded_header_lines(raw: bytes) -> bytes:
    """Fold malformed bare header continuations before MIME parsing."""
    repaired: list[bytes] = []
    in_headers = True
    for line in raw.splitlines(keepends=True):
        if in_headers and line.strip(b"\r\n") == b"":
            in_headers = False
        elif in_headers and not line[:1].isspace() and b":" not in line:
            line = b" " + line
        elif not in_headers and line.startswith(b"  "):
            # Thunderbird fixtures can indent every MIME body line by two
            # spaces, including nested part headers and boundary markers.
            line = line[2:]
        repaired.append(line)
    # A few exported multipart messages have indentation before MIME boundary
    # markers, which makes the stdlib parser treat the complete body as text.
    normalized = re.sub(rb"(?m)^boundary=", b" boundary=", b"".join(repaired))
    normalized = re.sub(rb"(?m)^[ \t]+(?=--)", b"", normalized)
    return normalized


def parse_message(raw: bytes) -> EmailRecord:
    """Parse raw RFC message bytes without rejecting recoverable defects.

    Dates are normalized to naive UTC for MySQL ``DATETIME``. Invalid or
    missing dates remain ``None`` and are reported as parser defects where
    applicable. Message-ID and content hash are both retained for deduplication.

    :param raw: Complete message bytes, excluding the MBOX envelope separator.
    :returns: A normalized :class:`EmailRecord`.
    """
    message = BytesParser(policy=policy.default).parsebytes(raw)
    sender_addresses = getaddresses(message.get_all("From", []))
    if not any(address for _, address in sender_addresses):
        # Thunderbird messages can contain malformed ARC wrapping before the
        # ordinary headers, and some subjects have bare continuation lines.
        # Retry from Date/From and fold bare header continuations first.
        from_match = re.search(rb"(?m)^From:\s*", raw)
        date_match = re.search(rb"(?m)^Date:\s*", raw)
        if from_match and date_match:
            to_match = re.search(rb"(?m)^To:\s*", raw)
            header_start = min(
                match.start() for match in (from_match, to_match) if match
            )
            recovered_raw = _repair_unfolded_header_lines(raw[header_start:])
            recovered = BytesParser(policy=policy.default).parsebytes(recovered_raw)
            recovered_senders = getaddresses(recovered.get_all("From", []))
            if any(address for _, address in recovered_senders):
                message = recovered

    # Some forwarded/exported messages indent MIME boundaries, causing the
    # parser to treat a multipart body as one plain-text block. Recover those
    # parts even when the From header was already parsed correctly.
    if not message.is_multipart() and message.get_content_type().lower().startswith("multipart/"):
        from_match = re.search(rb"(?m)^From:\s*", raw)
        date_match = re.search(rb"(?m)^Date:\s*", raw)
        if from_match and date_match:
            to_match = re.search(rb"(?m)^To:\s*", raw)
            header_start = min(
                match.start() for match in (from_match, to_match) if match
            )
            recovered_raw = _repair_unfolded_header_lines(raw[header_start:])
            recovered = BytesParser(policy=policy.default).parsebytes(recovered_raw)
            if recovered.is_multipart():
                message = recovered
    sender_addresses = getaddresses(message.get_all("From", []))
    sender = next((address for _, address in sender_addresses if address), None)
    recipient_headers = sum(
        (message.get_all(name, []) for name in ("To", "Cc", "Bcc")), []
    )
    recipients = tuple(
        address for _, address in getaddresses(recipient_headers) if address
    )

    received_at = None
    date_header = message.get("Date")
    if date_header:
        try:
            parsed_date = parsedate_to_datetime(str(date_header))
            if parsed_date.tzinfo is None:
                parsed_date = parsed_date.replace(tzinfo=timezone.utc)
            received_at = parsed_date.astimezone(timezone.utc).replace(tzinfo=None)
        except (TypeError, ValueError, OverflowError):
            pass

    message_id = str(message.get("Message-ID", "")).strip() or None
    defects = tuple(
        f"{part.__class__.__name__}: {part}" for part in message.walk()
        for part in part.defects
    )
    if not sender:
        defects += ("Missing or invalid From header",)
    if not date_header or received_at is None:
        defects += ("Missing or invalid Date header",)
    if not message_id:
        defects += ("Missing Message-ID; content hash will be used for deduplication",)

    text_body, html_body = _body_parts(message)
    return EmailRecord(
        message_id=message_id,
        sender=sender,
        recipients=recipients,
        subject=str(message.get("Subject")) if message.get("Subject") is not None else None,
        received_at=received_at,
        text_body=text_body,
        html_body=html_body,
        content_hash=hashlib.sha256(raw.replace(b"\r\n", b"\n")).hexdigest(),
        defects=defects,
    )
