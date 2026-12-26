-- Global config rows: PRIMARY KEY made domain_id implicitly NOT NULL, so
-- "global" settings (no domain) could never be stored. Use 0 as the global
-- scope sentinel instead of NULL.

ALTER TABLE config DROP CONSTRAINT IF EXISTS config_domain_id_fkey;
UPDATE config SET domain_id = 0 WHERE domain_id IS NULL;
ALTER TABLE config ALTER COLUMN domain_id SET NOT NULL;
