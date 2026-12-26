-- Records the currency each order is charged in. Orders created before this
-- column are IRR (Rial), the only currency the ZarinPal gateway accepts.
ALTER TABLE payment_orders ADD COLUMN currency VARCHAR(3) NOT NULL DEFAULT 'IRR';
