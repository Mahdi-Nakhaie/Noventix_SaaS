-- Task 03-B — align the Free plan catalogue row with the approved commercial
-- configuration (MySQL). Data only: no table, column or index changes.
-- Mirrors 049_b2b_plan_catalogue_alignment.sqlite.sql.
--
-- Migration 048 seeded Free with a zero storage placeholder. Free is a fixed
-- plan and includes 200 MB of storage (src/b2b_pricing.php), so a subscription
-- copied from the catalogue would otherwise start with a 0-byte allowance.
-- The guard replaces only the untouched placeholder: an administrator's later
-- edit survives a rerun and the statement is idempotent.
UPDATE organization_plans
SET storage_bytes=209715200, updated_at=CURRENT_TIMESTAMP
WHERE plan_key='free' AND storage_bytes=0;
