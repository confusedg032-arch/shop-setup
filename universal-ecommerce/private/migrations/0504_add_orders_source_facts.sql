-- Task F2. Where an order came from and what sent it, so risk scoring (B), landing pages (G),
-- per-source profit (I) and pixel events (J) read the facts instead of re-parsing the request.
-- ip_hash is an HMAC of the address rather than a second copy of it: the same visitor can be
-- recognised without keeping their IP twice.
ALTER TABLE orders
  ADD COLUMN source_channel VARCHAR(20) NOT NULL DEFAULT 'storefront',
  ADD COLUMN utm_source VARCHAR(100) NULL DEFAULT NULL,
  ADD COLUMN utm_medium VARCHAR(100) NULL DEFAULT NULL,
  ADD COLUMN utm_campaign VARCHAR(100) NULL DEFAULT NULL,
  ADD COLUMN referrer VARCHAR(500) NULL DEFAULT NULL,
  ADD COLUMN user_agent VARCHAR(500) NULL DEFAULT NULL,
  ADD COLUMN ip_hash CHAR(64) NULL DEFAULT NULL;
