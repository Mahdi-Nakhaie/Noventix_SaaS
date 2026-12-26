-- Account settings: an optional contact email on the member's own account.
-- It is never used to sign in (the phone number stays the login identifier);
-- the member may enter one, change it, or leave it empty.
-- Existing rows start empty; running this file again is a tolerated no-op.
ALTER TABLE users ADD COLUMN email VARCHAR(255) NOT NULL DEFAULT '';
