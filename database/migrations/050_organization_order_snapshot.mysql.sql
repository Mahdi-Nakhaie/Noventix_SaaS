-- Task 05 — organization checkout price snapshot (MySQL).
-- Mirrors 050_organization_order_snapshot.sqlite.sql.
--
-- An organization order already stored the plan, capacities, final amount,
-- currency and status. Checkout also needs the commercial breakdown the price
-- was quoted from, so a later catalogue change cannot rewrite what the buyer
-- agreed to pay. The columns mirror b2b_pricing_quote() (all figures Toman).
--
-- Existing rows keep their amount and get NULL breakdown values; no backfill
-- is possible and none is needed. A duplicate column on rerun is tolerated.
ALTER TABLE organization_orders ADD COLUMN billing_period VARCHAR(16) NULL;
ALTER TABLE organization_orders ADD COLUMN billing_months INT UNSIGNED NULL;
ALTER TABLE organization_orders ADD COLUMN base_amount_toman BIGINT NULL;
ALTER TABLE organization_orders ADD COLUMN extra_capacity_toman BIGINT NULL;
ALTER TABLE organization_orders ADD COLUMN storage_toman BIGINT NULL;
ALTER TABLE organization_orders ADD COLUMN discount_toman BIGINT NULL;
