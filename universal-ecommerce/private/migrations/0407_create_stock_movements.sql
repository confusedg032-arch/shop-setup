-- product_id / variant_id / order_id have no foreign keys on purpose: history must survive removed variants and (later) orders.
CREATE TABLE IF NOT EXISTS stock_movements (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  product_id BIGINT UNSIGNED NOT NULL,
  variant_id BIGINT UNSIGNED NULL DEFAULT NULL,
  quantity_change INT NOT NULL,
  reason ENUM('manual','order','cancel','return','correction') NOT NULL,
  order_id BIGINT UNSIGNED NULL DEFAULT NULL,
  note VARCHAR(255) NOT NULL DEFAULT '',
  admin_user_id BIGINT UNSIGNED NULL DEFAULT NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_stock_movements_product (product_id, created_at),
  KEY idx_stock_movements_variant (variant_id),
  KEY idx_stock_movements_order (order_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
