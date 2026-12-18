-- Remove query/fragment tracking data from already stored LinkedIn job links.
UPDATE job_publications
SET url = REGEXP_REPLACE(
    REGEXP_REPLACE(url, '[?#].*$', ''),
    '/$', ''
)
WHERE url REGEXP '^https?://([[:alnum:]-]+[.])*linkedin[.]com/(comm/)?jobs/view/[^/?#]+/?([?#].*)?$';
