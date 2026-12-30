-- Local accounts: default post language. Avatars and headers reuse the
-- existing avatar_url/header_url columns (they point at /media/{id}).

ALTER TABLE accounts ADD COLUMN default_language text NOT NULL DEFAULT '';
