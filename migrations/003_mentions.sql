-- @mentions: which accounts a status addresses. Used for direct messages
-- (visibility = 'direct') and rendered in the status payload.

CREATE TABLE mentions (
    status_id   bigint NOT NULL REFERENCES statuses(id) ON DELETE CASCADE,
    account_id  bigint NOT NULL REFERENCES accounts(id) ON DELETE CASCADE,
    created_at  timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (status_id, account_id)
);
CREATE INDEX mentions_account ON mentions (account_id);
