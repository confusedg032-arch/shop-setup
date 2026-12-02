-- Foundation F3. One row per call to an outside courier or SMS service, so the owner can see what
-- happened without reading server logs. The message text is never saved, only the action and result.
CREATE TABLE IF NOT EXISTS provider_calls (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  kind VARCHAR(10) NOT NULL,
  provider VARCHAR(40) NOT NULL,
  action VARCHAR(20) NOT NULL,
  reference VARCHAR(100) NULL,
  ok TINYINT(1) NOT NULL DEFAULT 0,
  error VARCHAR(255) NULL,
  duration_ms INT UNSIGNED NOT NULL DEFAULT 0,
  user_id BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_provider_calls_kind (kind, created_at),
  KEY idx_provider_calls_reference (reference)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
