-- Remote actors can carry their avatar (AS "icon") and header (AS "image");
-- store them so clients can display real avatars instead of placeholders.

ALTER TABLE accounts
    ADD COLUMN avatar_url text,
    ADD COLUMN header_url  text;
