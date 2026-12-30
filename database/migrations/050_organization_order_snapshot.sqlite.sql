-- Task 05 — organization checkout price snapshot.
--
-- An organization order already stored the plan, capacities, final amount,
-- currency and status. Checkout also needs the commercial breakdown the price
-- was quoted from, so a later catalogue change cannot rewrite what the buyer
-- agreed to pay. The columns mirror b2b_pricing_quote() (all figures Toman).
--
-- Existing rows keep their amount and get NULL/zero breakdown values; no
-- backfill is possible and none is needed. Running this file on a database
-- that already has the columns is a tolerated no-op.
ALTER TABLE organization_orders ADD COLUMN billing_period TEXT CHECK(billing_period IS NULL OR billing_period IN ('monthly','quarterly','annual'));
ALTER TABLE organization_orders ADD COLUMN billing_months INTEGER CHECK(billing_months IS NULL OR billing_months>0);
ALTER TABLE organization_orders ADD COLUMN base_amount_toman INTEGER CHECK(base_amount_toman IS NULL OR base_amount_toman>=0);
ALTER TABLE organization_orders ADD COLUMN extra_capacity_toman INTEGER CHECK(extra_capacity_toman IS NULL OR extra_capacity_toman>=0);
ALTER TABLE organization_orders ADD COLUMN storage_toman INTEGER CHECK(storage_toman IS NULL OR storage_toman>=0);
ALTER TABLE organization_orders ADD COLUMN discount_toman INTEGER CHECK(discount_toman IS NULL OR discount_toman>=0);
