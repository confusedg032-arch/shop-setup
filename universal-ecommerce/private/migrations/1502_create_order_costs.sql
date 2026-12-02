-- Task F5. Costs that belong to a whole order rather than to one item: packaging, a courier surcharge,
-- a return fee. They are rows of their own, so each one keeps who added it and when, and a report can
-- add them up without changing what the customer paid.
CREATE TABLE IF NOT EXISTS order_costs (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  order_id BIGINT UNSIGNED NOT NULL,
  kind ENUM('packaging','other') NOT NULL DEFAULT 'other',
  label VARCHAR(100) NULL DEFAULT NULL,
  amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  note VARCHAR(500) NULL DEFAULT NULL,
  created_by BIGINT UNSIGNED NULL DEFAULT NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_order_costs_order (order_id),
  CONSTRAINT fk_order_costs_order FOREIGN KEY (order_id) REFERENCES orders (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
