-- Hiding a conversation removes it from that account's DM list without
-- deleting the messages themselves (Mastodon DELETE /conversations/:id).

CREATE TABLE conversation_hides (
    account_id  bigint NOT NULL REFERENCES accounts(id) ON DELETE CASCADE,
    conv_key    text NOT NULL,
    created_at  timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (account_id, conv_key)
);
