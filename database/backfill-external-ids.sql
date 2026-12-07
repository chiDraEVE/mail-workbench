-- Backfill missing platform listing IDs from the URLs already stored in
-- job_publications. This does not reparse emails or change job records.
--
-- First run the preview query and verify the selected database. Then run the
-- transaction section. Only NULL/empty external_id values are updated.
-- Stepstone is intentionally omitted: its listing URL must keep the composed
-- title/locations/ID path, so the embedded ID is not a replacement URL.

SELECT DATABASE() AS target_database;

SELECT platform, COUNT(*) AS missing_external_ids
FROM job_publications
WHERE external_id IS NULL OR external_id = ''
GROUP BY platform
ORDER BY platform;

-- Run this section only after confirming target_database above.
START TRANSACTION;

UPDATE job_publications
SET external_id = SUBSTRING_INDEX(
    SUBSTRING_INDEX(SUBSTRING_INDEX(url, '/jobs/view/', -1), '/', 1), '?', 1
)
WHERE platform = 'linkedin'
  AND (external_id IS NULL OR external_id = '')
  AND url LIKE '%/jobs/view/%'
  AND SUBSTRING_INDEX(SUBSTRING_INDEX(SUBSTRING_INDEX(url, '/jobs/view/', -1), '/', 1), '?', 1) <> '';
SELECT ROW_COUNT() AS linkedin_ids_filled;

UPDATE job_publications
SET external_id = SUBSTRING_INDEX(
    SUBSTRING_INDEX(SUBSTRING_INDEX(url, '/jobsuche/jobdetail/', -1), '/', 1), '?', 1
)
WHERE platform = 'arbeitsagentur'
  AND (external_id IS NULL OR external_id = '')
  AND url LIKE '%/jobsuche/jobdetail/%'
  AND SUBSTRING_INDEX(SUBSTRING_INDEX(SUBSTRING_INDEX(url, '/jobsuche/jobdetail/', -1), '/', 1), '?', 1) <> '';
SELECT ROW_COUNT() AS arbeitsagentur_ids_filled;

UPDATE job_publications
SET external_id = SUBSTRING_INDEX(
    SUBSTRING_INDEX(SUBSTRING_INDEX(url, '/m/', -1), '/', 1), '?', 1
)
WHERE platform = 'xing'
  AND (external_id IS NULL OR external_id = '')
  AND url LIKE '%/m/%'
  AND SUBSTRING_INDEX(SUBSTRING_INDEX(SUBSTRING_INDEX(url, '/m/', -1), '/', 1), '?', 1) <> '';
SELECT ROW_COUNT() AS xing_ids_filled;

UPDATE job_publications
SET external_id = SUBSTRING_INDEX(
    SUBSTRING_INDEX(SUBSTRING_INDEX(CONCAT(url, '&'), 'jk=', -1), '&', 1), '#', 1
)
WHERE platform = 'indeed'
  AND (external_id IS NULL OR external_id = '')
  AND url REGEXP '[?&]jk=[^&#]+';
SELECT ROW_COUNT() AS indeed_ids_filled;

UPDATE job_publications
SET external_id = SUBSTRING_INDEX(
    SUBSTRING_INDEX(SUBSTRING_INDEX(CONCAT(url, '&'), 'id=', -1), '&', 1), '#', 1
)
WHERE platform = 'kimeta'
  AND (external_id IS NULL OR external_id = '')
  AND url REGEXP '[?&]id=[^&#]+';
SELECT ROW_COUNT() AS kimeta_ids_filled;

UPDATE job_publications
SET external_id = SUBSTRING_INDEX(
    SUBSTRING_INDEX(SUBSTRING_INDEX(CONCAT(url, '&'), 'id=', -1), '&', 1), '#', 1
)
WHERE platform = 'workwise'
  AND (external_id IS NULL OR external_id = '')
  AND url REGEXP '[?&]id=[^&#]+';
SELECT ROW_COUNT() AS workwise_ids_filled;

COMMIT;
