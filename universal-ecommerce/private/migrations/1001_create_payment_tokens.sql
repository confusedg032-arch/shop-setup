CREATE TABLE IF NOT EXISTS payment_tokens (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  provider VARCHAR(20) NOT NULL,
  environment VARCHAR(10) NOT NULL,
  token_value TEXT NULL,
  expires_at DATETIME NOT NULL,
  refresh_token TEXT NULL,
  refresh_expires_at DATETIME NULL DEFAULT NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_payment_tokens_provider_env (provider, environment)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
