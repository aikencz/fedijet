-- Remote attachments: store the origin URL; binary data is fetched
-- lazily on first view and cached in the same row.

ALTER TABLE media ADD COLUMN remote_url text;
