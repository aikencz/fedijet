-- Proxy cache bookkeeping for remote attachments.

ALTER TABLE media ADD COLUMN cached_at timestamptz;
