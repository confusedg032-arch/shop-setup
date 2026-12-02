CREATE TABLE IF NOT EXISTS messenger_contacts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  psid VARCHAR(40) NOT NULL,
  display_name VARCHAR(120) NULL DEFAULT NULL,
  last_message_at DATETIME NOT NULL,
  message_count INT UNSIGNED NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_messenger_contacts_psid (psid),
  KEY idx_messenger_contacts_last (last_message_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
