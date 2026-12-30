-- Image dimensions for media attachments (Mastodon-shaped meta object).

ALTER TABLE media ADD COLUMN meta jsonb NOT NULL DEFAULT '{}';
