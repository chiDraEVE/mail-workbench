"""Regression tests for portal-specific job alert extraction."""

from __future__ import annotations

import unittest
from pathlib import Path

from python.email_import.parser import parse_message
from python.job_extraction.extractors import extractor_for_sender


FIXTURES = Path(__file__).parent / "fixtures"


class SenderRoutingTests(unittest.TestCase):
    """Keep the real sender variants mapped to their intended portals."""

    def test_platform_fixture_senders_select_their_extractors(self) -> None:
        cases = {
            "linkedin.com_jobalerts-noreply.html": "linkedin",
            "linkedin.com_jobs-noreply.html": "linkedin",
            "mail.xing.com_jobs.html": "xing",
            "jobalert.indeed.com_donotreply.html": "indeed",
            "app.instaffo.com_notifications.html": "instaffo",
            "arbeitsagentur.de_jobsuche.html": "arbeitsagentur",
            "workwise.io_natascha.frey.html": "workwise",
            "kimeta.de_Job-Alert.html": "kimeta",
        }
        for filename, platform in cases.items():
            with self.subTest(fixture=filename):
                email = parse_message((FIXTURES / filename).read_bytes())
                self.assertIsNotNone(email.sender)
                self.assertEqual(extractor_for_sender(email.sender).platform, platform)


class LinkedInAlertExtractionTests(unittest.TestCase):
    """Assert the fields shown for a LinkedIn alert's Instaffo listing."""

    def test_shopware_alert_maps_company_location_and_hybrid_mode(self) -> None:
        email = parse_message((FIXTURES / "linkedin.com_jobalerts-noreply.html").read_bytes())
        candidates = extractor_for_sender(email.sender).extract(email)

        candidate = next(
            item for item in candidates
            if item.title == "Shopware Backend Entwickler*in (m/w/d)"
        )
        self.assertEqual(candidate.platform, "linkedin")
        self.assertEqual(candidate.company, "Instaffo")
        self.assertEqual(candidate.location, "Mannheim")
        self.assertEqual(candidate.work_mode, "Hybrid")


class OriginalPlatformFixtureTests(unittest.TestCase):
    """Exercise MIME parsing, sender routing, and fields for real platform emails."""

    def test_each_platform_fixture_extracts_its_first_job_fields(self) -> None:
        cases = {
            "linkedin.com_jobalerts-noreply.html": {
                "title": "Shopware Backend Entwickler*in (m/w/d)",
                "company": "Instaffo", "location": "Mannheim", "work_mode": "Hybrid",
            },
            "mail.xing.com_jobs.html": {
                "title": "IT-Systemadministrator (m/w/d)",
                "company": "KT Abrechnungsdienste e.K.", "location": "Heidelberg",
            },
            "jobalert.indeed.com_donotreply.html": {
                "title": "SEO und GEO Manager (m/w/d), Voll- oder Teilzeit",
                "company": "aktivComm GmbH", "location": "Weinheim",
            },
            "app.instaffo.com_notifications.html": {
                "title": "Fullstack-Developer (m/w/d) für C# & An…",
                "company": "OCCON GmbH", "location": "Mannheim", "work_mode": "Hybrid",
            },
            "arbeitsagentur.de_jobsuche.html": {
                "title": "Testingenieur (m/w/d) Embedded Systems",
                "company": "FERCHAU GmbH Niederlassung Mannheim",
                "location": "Mannheim", "employment_type": "Vollzeit",
            },
            "workwise.io_natascha.frey.html": {
                "title": "Senior Engineer Prozessautomatisierung (Consulting) - Remote (m/w/d)",
                "company": "Clients & Experts Consulting GmbH",
                "location": "Frankfurt am Main", "work_mode": "Remote",
            },
            "kimeta.de_Job-Alert.html": {
                "title": "Erfahrener Web und Cloud Entwickler (Fullstack) (m/w/d)",
                "company": "PHOENIX Pharmahandel GmbH & Co KG",
                "location": "71636 Ludwigsburg 90766 Fürth 68199 Mannheim 93053 Regensburg"
            },
        }
        for filename, expected in cases.items():
            with self.subTest(fixture=filename):
                email = parse_message((FIXTURES / filename).read_bytes())
                extractor = extractor_for_sender(email.sender)
                self.assertIsNotNone(extractor)
                candidates = extractor.extract(email)
                self.assertTrue(candidates, f"No job extracted from {filename}")
                job = candidates[0]
                for field, value in expected.items():
                    with self.subTest(field=field):
                        self.assertEqual(getattr(job, field), value)

    def test_kimeta_base64_body_is_decoded_by_the_mime_parser(self) -> None:
        email = parse_message((FIXTURES / "kimeta.de_Job-Alert.html").read_bytes())
        self.assertEqual(email.sender, "Job-Alert@kimeta.de")
        self.assertIn("Erfahrener Web und Cloud Entwickler", email.html_body or "")
