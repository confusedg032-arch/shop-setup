-- password_hash and is_registered are for the later storefront login task. Nothing reads them yet.
CREATE TABLE IF NOT EXISTS customers (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  name VARCHAR(150) NOT NULL,
  phone VARCHAR(20) NOT NULL,
  email VARCHAR(190) NULL DEFAULT NULL,
  password_hash VARCHAR(255) NULL DEFAULT NULL,
  is_registered TINYINT(1) NOT NULL DEFAULT 0,
  first_order_at DATETIME NULL DEFAULT NULL,
  last_order_at DATETIME NULL DEFAULT NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_customers_phone (phone),
  KEY idx_customers_name (name),
  KEY idx_customers_email (email),
  KEY idx_customers_last_order (last_order_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
