"""Tests for publication URL identity and platform IDs."""

from __future__ import annotations

import unittest

from python.job_extraction.urls import external_job_id, normalize_job_url


class ExternalJobIdTests(unittest.TestCase):
    """Use each platform's stable listing ID instead of tracking data."""

    def test_extracts_ids_from_each_platform_url_shape(self) -> None:
        cases = {
            "https://www.linkedin.com/comm/jobs/view/4204754597/?trackingId=track&refId=ref": "4204754597",
            "https://www.arbeitsagentur.de/jobsuche/jobdetail/12265-484894_JB5314321-S": "12265-484894_JB5314321-S",
            "https://de.indeed.com/viewjob?jk=abc123&from=email": "abc123",
            "https://www.kimeta.de/job?id=996461135&coe=campaign": "996461135",
            "https://www.workwise.io/jobsuche?eTT=token&id=107125&lT=token": "107125",
            "https://www.xing.com/m/TuH8vDnYk4_cTFyxq3u5AK?tracking=campaign": "TuH8vDnYk4_cTFyxq3u5AK",
        }
        for url, expected_id in cases.items():
            with self.subTest(url=url):
                self.assertEqual(external_job_id(url), expected_id)

    def test_does_not_call_indeed_click_tracking_token_an_external_id(self) -> None:
        self.assertIsNone(external_job_id("https://de.indeed.com/uie/clk/dl?e=opaque-token"))

    def test_stepstone_composed_listing_path_is_not_stored_as_an_external_id(self) -> None:
        url = (
            "https://www.stepstone.de/stellenangebote--Softwareentwickler-m-w-d-"
            "Darmstadt-Muenchen-Berlin--14345310-inline.html?rltr=ma_rj_0"
        )
        self.assertIsNone(external_job_id(url))


class NormalizedJobUrlTests(unittest.TestCase):
    """Keep the stable ID and discard platform tracking parameters."""

    def test_linkedin_job_url_drops_tracking_query_and_trailing_slash(self) -> None:
        self.assertEqual(
            normalize_job_url("https://www.linkedin.com/comm/jobs/view/4204754597/?trackingId=x&refId=y"),
            "https://www.linkedin.com/comm/jobs/view/4204754597",
        )

    def test_query_id_platforms_keep_only_the_id(self) -> None:
        self.assertEqual(
            normalize_job_url("https://www.workwise.io/jobsuche?eTT=token&id=107125&lT=token"),
            "https://www.workwise.io/jobsuche?id=107125",
        )
        self.assertEqual(
            normalize_job_url("https://www.kimeta.de/job?id=996461135&coe=campaign"),
            "https://www.kimeta.de/job?id=996461135",
        )

    def test_indeed_retains_jk_and_discards_other_query_parameters(self) -> None:
        self.assertEqual(
            normalize_job_url("https://de.indeed.com/viewjob?from=email&jk=abc123&vjs=3"),
            "https://de.indeed.com/viewjob?jk=abc123",
        )

    def test_stepstone_keeps_composed_path_but_drops_tracking_query(self) -> None:
        self.assertEqual(
            normalize_job_url(
                "https://www.stepstone.de/stellenangebote--Developer--14345310-inline.html?rltr=mail"
            ),
            "https://www.stepstone.de/stellenangebote--Developer--14345310-inline.html",
        )
