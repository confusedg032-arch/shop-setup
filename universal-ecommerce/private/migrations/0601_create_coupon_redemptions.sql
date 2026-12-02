-- order_id has no foreign key on purpose (same style as stock_movements): history must outlive any later order clean-up.
CREATE TABLE IF NOT EXISTS coupon_redemptions (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  coupon_id BIGINT UNSIGNED NOT NULL,
  order_id BIGINT UNSIGNED NOT NULL,
  customer_phone VARCHAR(20) NOT NULL,
  discount_amount DECIMAL(12,2) NOT NULL,
  released_at DATETIME NULL DEFAULT NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_coupon_redemptions_order (coupon_id, order_id),
  KEY idx_coupon_redemptions_phone (coupon_id, customer_phone, released_at),
  KEY idx_coupon_redemptions_order (order_id),
  CONSTRAINT fk_coupon_redemptions_coupon FOREIGN KEY (coupon_id) REFERENCES coupons (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
