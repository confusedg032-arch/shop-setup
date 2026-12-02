/*M!999999\- enable the sandbox mode */ 
-- MariaDB dump 10.19-11.4.4-MariaDB, for linux-systemd (x86_64)
--
-- Host: localhost    Database: shop
-- ------------------------------------------------------
-- Server version	11.4.4-MariaDB

/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;
/*!40103 SET @OLD_TIME_ZONE=@@TIME_ZONE */;
/*!40103 SET TIME_ZONE='+00:00' */;
/*!40014 SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0 */;
/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;
/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;
/*M!100616 SET @OLD_NOTE_VERBOSITY=@@NOTE_VERBOSITY, NOTE_VERBOSITY=0 */;

--
-- Table structure for table `admin_users`
--

DROP TABLE IF EXISTS `admin_users`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `admin_users` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(100) NOT NULL,
  `email` varchar(190) NOT NULL,
  `password_hash` varchar(255) NOT NULL,
  `role` enum('owner','staff') NOT NULL DEFAULT 'staff',
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `must_change_password` tinyint(1) NOT NULL DEFAULT 0,
  `session_version` int(10) unsigned NOT NULL DEFAULT 0,
  `last_login_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_admin_users_email` (`email`)
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `admin_users`
--

/*!40000 ALTER TABLE `admin_users` DISABLE KEYS */;
INSERT INTO `admin_users` VALUES
(1,'Shop Owner','owner@example.com','$argon2id$v=19$m=65536,t=4,p=1$DcTxupL1yl7RJQU61J2sag$ytH61u8DQU8vpXXGPSVRX1lqNsCPDEeIe9hqMbL/aVo','owner',1,0,0,'2026-12-02 11:15:40','2026-12-02 10:10:41','2026-12-02 11:15:40');
/*!40000 ALTER TABLE `admin_users` ENABLE KEYS */;

--
-- Table structure for table `login_attempts`
--

DROP TABLE IF EXISTS `login_attempts`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `login_attempts` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `email` varchar(190) NOT NULL DEFAULT '',
  `ip_address` varchar(45) NOT NULL,
  `success` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_login_attempts_email` (`email`,`success`,`created_at`),
  KEY `idx_login_attempts_ip` (`ip_address`,`success`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `audit_log`
--

DROP TABLE IF EXISTS `audit_log`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `audit_log` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `action` varchar(50) NOT NULL,
  `detail` varchar(255) NOT NULL DEFAULT '',
  `ip_address` varchar(45) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_audit_log_created` (`created_at`),
  KEY `idx_audit_log_user` (`user_id`),
  CONSTRAINT `fk_audit_log_user` FOREIGN KEY (`user_id`) REFERENCES `admin_users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `categories`
--

DROP TABLE IF EXISTS `categories`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `categories` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(120) NOT NULL,
  `slug` varchar(160) NOT NULL,
  `parent_id` bigint(20) unsigned DEFAULT NULL,
  `description` text DEFAULT NULL,
  `image_path` varchar(255) DEFAULT NULL,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `is_visible` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_categories_slug` (`slug`),
  KEY `idx_categories_parent` (`parent_id`,`sort_order`),
  CONSTRAINT `fk_categories_parent` FOREIGN KEY (`parent_id`) REFERENCES `categories` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `categories`
--

/*!40000 ALTER TABLE `categories` DISABLE KEYS */;
INSERT INTO `categories` VALUES
(1,'Apparel','apparel',NULL,'Everyday clothing made from natural fabrics.',NULL,1,1,'2026-12-02 11:12:03','2026-12-02 11:12:03'),
(2,'Home & Living','home-living',NULL,'Small things that make a room feel finished.',NULL,2,1,'2026-12-02 11:12:03','2026-12-02 11:12:03'),
(3,'Accessories','accessories',NULL,'Bags, wallets and the details in between.',NULL,3,1,'2026-12-02 11:12:03','2026-12-02 11:12:03');
/*!40000 ALTER TABLE `categories` ENABLE KEYS */;

--
-- Table structure for table `content_images`
--

DROP TABLE IF EXISTS `content_images`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `content_images` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `path_large` varchar(255) NOT NULL,
  `path_medium` varchar(255) NOT NULL,
  `path_thumb` varchar(255) NOT NULL,
  `width` int(11) NOT NULL,
  `height` int(11) NOT NULL,
  `alt_text` varchar(255) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `content_images`
--

/*!40000 ALTER TABLE `content_images` DISABLE KEYS */;
/*!40000 ALTER TABLE `content_images` ENABLE KEYS */;

--
-- Table structure for table `coupon_redemptions`
--

DROP TABLE IF EXISTS `coupon_redemptions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `coupon_redemptions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `coupon_id` bigint(20) unsigned NOT NULL,
  `order_id` bigint(20) unsigned NOT NULL,
  `customer_phone` varchar(20) NOT NULL,
  `discount_amount` decimal(12,2) NOT NULL,
  `released_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_coupon_redemptions_order` (`coupon_id`,`order_id`),
  KEY `idx_coupon_redemptions_phone` (`coupon_id`,`customer_phone`,`released_at`),
  KEY `idx_coupon_redemptions_order` (`order_id`),
  CONSTRAINT `fk_coupon_redemptions_coupon` FOREIGN KEY (`coupon_id`) REFERENCES `coupons` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `coupon_redemptions`
--

/*!40000 ALTER TABLE `coupon_redemptions` DISABLE KEYS */;
/*!40000 ALTER TABLE `coupon_redemptions` ENABLE KEYS */;

--
-- Table structure for table `coupons`
--

DROP TABLE IF EXISTS `coupons`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `coupons` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(30) NOT NULL,
  `discount_type` varchar(10) NOT NULL,
  `discount_value` decimal(12,2) NOT NULL,
  `min_subtotal` decimal(12,2) DEFAULT NULL,
  `max_discount` decimal(12,2) DEFAULT NULL,
  `usage_limit` int(10) unsigned DEFAULT NULL,
  `per_customer_limit` int(10) unsigned DEFAULT NULL,
  `used_count` int(10) unsigned NOT NULL DEFAULT 0,
  `starts_at` datetime DEFAULT NULL,
  `ends_at` datetime DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `description` varchar(255) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_coupons_code` (`code`),
  KEY `idx_coupons_active` (`is_active`,`starts_at`,`ends_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `coupons`
--

/*!40000 ALTER TABLE `coupons` DISABLE KEYS */;
/*!40000 ALTER TABLE `coupons` ENABLE KEYS */;

--
-- Table structure for table `customers`
--

DROP TABLE IF EXISTS `customers`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `customers` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(150) NOT NULL,
  `phone` varchar(20) NOT NULL,
  `email` varchar(190) DEFAULT NULL,
  `password_hash` varchar(255) DEFAULT NULL,
  `is_registered` tinyint(1) NOT NULL DEFAULT 0,
  `first_order_at` datetime DEFAULT NULL,
  `last_order_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_customers_phone` (`phone`),
  KEY `idx_customers_name` (`name`),
  KEY `idx_customers_email` (`email`),
  KEY `idx_customers_last_order` (`last_order_at`),
  KEY `idx_customers_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `customers`
--

/*!40000 ALTER TABLE `customers` DISABLE KEYS */;
/*!40000 ALTER TABLE `customers` ENABLE KEYS */;

--
-- Table structure for table `home_sections`
--

DROP TABLE IF EXISTS `home_sections`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `home_sections` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `type` varchar(20) NOT NULL,
  `config` text NOT NULL,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `is_visible` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_home_sections_order` (`sort_order`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `home_sections`
--

/*!40000 ALTER TABLE `home_sections` DISABLE KEYS */;
INSERT INTO `home_sections` VALUES
(1,'hero','{\"headline\":\"Everyday goods, made to last\",\"subtitle\":\"Thoughtful clothing, bags and home pieces, made in small batches in Dhaka.\",\"button_label\":\"Shop new arrivals\",\"button_link\":\"/new\",\"image_id\":null}',1,1,'2026-12-02 11:12:20','2026-12-02 11:12:20'),
(2,'hero','{\"headline\":\"New season, new silhouettes\",\"subtitle\":\"Fresh cuts and small-batch fabrics for the months ahead.\",\"button_label\":\"See what is new\",\"button_link\":\"/new\",\"image_id\":null}',2,1,'2026-12-02 11:12:20','2026-12-02 11:12:20'),
(3,'featured_products','{\"title\":\"Featured this week\",\"source\":\"featured\",\"category_id\":null,\"count\":8}',3,1,'2026-12-02 11:12:20','2026-12-02 11:12:20'),
(4,'category_grid','{\"title\":\"Browse the shop\",\"category_ids\":[1,2,3]}',4,1,'2026-12-02 11:12:20','2026-12-02 11:12:20'),
(5,'promo_banner','{\"text\":\"Free delivery on orders over ৳2,000\",\"link\":\"/shop\",\"image_id\":null}',5,1,'2026-12-02 11:12:20','2026-12-02 11:12:20'),
(6,'trust_row','{\"items\":[{\"icon\":\"truck\",\"text\":\"Delivery in 2-4 days\"},{\"icon\":\"wallet\",\"text\":\"Cash on delivery\"},{\"icon\":\"refresh\",\"text\":\"7-day easy returns\"},{\"icon\":\"shield\",\"text\":\"Secure checkout\"}]}',6,1,'2026-12-02 11:12:20','2026-12-02 11:12:20'),
(7,'text_block','{\"title\":\"A small studio, a simple promise\",\"body\":\"We make a short list of things and try to make them properly: natural fabrics, honest hardware, and finishes that survive daily use.\\n\\nIf something is not right, write to us and we will sort it out.\"}',7,1,'2026-12-02 11:12:20','2026-12-02 11:12:20');
/*!40000 ALTER TABLE `home_sections` ENABLE KEYS */;

--
-- Table structure for table `menu_items`
--

DROP TABLE IF EXISTS `menu_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `menu_items` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `location` varchar(20) NOT NULL,
  `label` varchar(40) NOT NULL,
  `type` varchar(10) NOT NULL,
  `target` varchar(300) NOT NULL DEFAULT '',
  `parent_id` bigint(20) unsigned DEFAULT NULL,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `is_visible` tinyint(1) NOT NULL DEFAULT 1,
  `open_new_tab` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_menu_items_location` (`location`,`parent_id`,`sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `menu_items`
--

/*!40000 ALTER TABLE `menu_items` DISABLE KEYS */;
/*!40000 ALTER TABLE `menu_items` ENABLE KEYS */;

--
-- Table structure for table `messenger_contacts`
--

DROP TABLE IF EXISTS `messenger_contacts`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `messenger_contacts` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `psid` varchar(40) NOT NULL,
  `display_name` varchar(120) DEFAULT NULL,
  `last_message_at` datetime NOT NULL,
  `message_count` int(10) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_messenger_contacts_psid` (`psid`),
  KEY `idx_messenger_contacts_last` (`last_message_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `messenger_contacts`
--

/*!40000 ALTER TABLE `messenger_contacts` DISABLE KEYS */;
/*!40000 ALTER TABLE `messenger_contacts` ENABLE KEYS */;

--
-- Table structure for table `notification_outbox`
--

DROP TABLE IF EXISTS `notification_outbox`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `notification_outbox` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `event` varchar(40) NOT NULL,
  `order_id` bigint(20) unsigned DEFAULT NULL,
  `channel` varchar(20) NOT NULL,
  `subject` varchar(200) NOT NULL DEFAULT '',
  `message` mediumtext NOT NULL,
  `status` varchar(10) NOT NULL DEFAULT 'pending',
  `attempts` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `last_error` varchar(255) DEFAULT NULL,
  `next_attempt_at` datetime DEFAULT NULL,
  `locked_until` datetime DEFAULT NULL,
  `sent_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_outbox_event_order_channel` (`event`,`order_id`,`channel`),
  KEY `idx_outbox_due` (`status`,`next_attempt_at`),
  KEY `idx_outbox_order` (`order_id`),
  KEY `idx_outbox_created` (`created_at`),
  CONSTRAINT `fk_outbox_order` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `notification_outbox`
--

/*!40000 ALTER TABLE `notification_outbox` DISABLE KEYS */;
/*!40000 ALTER TABLE `notification_outbox` ENABLE KEYS */;

--
-- Table structure for table `order_events`
--

DROP TABLE IF EXISTS `order_events`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `order_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `order_id` bigint(20) unsigned NOT NULL,
  `event_type` varchar(15) NOT NULL,
  `from_value` varchar(255) DEFAULT NULL,
  `to_value` varchar(255) DEFAULT NULL,
  `note` varchar(2000) DEFAULT NULL,
  `admin_user_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_order_events_order` (`order_id`,`id`),
  KEY `fk_order_events_user` (`admin_user_id`),
  CONSTRAINT `fk_order_events_order` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_order_events_user` FOREIGN KEY (`admin_user_id`) REFERENCES `admin_users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `order_events`
--

/*!40000 ALTER TABLE `order_events` DISABLE KEYS */;
/*!40000 ALTER TABLE `order_events` ENABLE KEYS */;

--
-- Table structure for table `order_items`
--

DROP TABLE IF EXISTS `order_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `order_items` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `order_id` bigint(20) unsigned NOT NULL,
  `product_id` bigint(20) unsigned DEFAULT NULL,
  `variant_id` bigint(20) unsigned DEFAULT NULL,
  `product_name` varchar(200) NOT NULL,
  `variant_label` varchar(255) DEFAULT NULL,
  `sku` varchar(100) DEFAULT NULL,
  `unit_price` decimal(12,2) NOT NULL,
  `quantity` int(10) unsigned NOT NULL,
  `line_total` decimal(12,2) NOT NULL,
  `thumbnail_path` varchar(500) DEFAULT NULL,
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_order_items_order` (`order_id`),
  KEY `idx_order_items_product` (`product_id`),
  CONSTRAINT `fk_order_items_order` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `order_items`
--

/*!40000 ALTER TABLE `order_items` DISABLE KEYS */;
/*!40000 ALTER TABLE `order_items` ENABLE KEYS */;

--
-- Table structure for table `orders`
--

DROP TABLE IF EXISTS `orders`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `orders` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `order_number` bigint(20) unsigned DEFAULT NULL,
  `public_token` char(32) NOT NULL,
  `idempotency_key` varchar(100) DEFAULT NULL,
  `customer_id` bigint(20) unsigned DEFAULT NULL,
  `customer_name` varchar(150) NOT NULL,
  `phone` varchar(20) NOT NULL,
  `email` varchar(190) DEFAULT NULL,
  `address_line` varchar(500) NOT NULL,
  `area` varchar(100) NOT NULL,
  `district` varchar(100) NOT NULL,
  `customer_note` varchar(1000) DEFAULT NULL,
  `subtotal` decimal(12,2) NOT NULL DEFAULT 0.00,
  `discount_total` decimal(12,2) NOT NULL DEFAULT 0.00,
  `delivery_charge` decimal(12,2) NOT NULL DEFAULT 0.00,
  `total` decimal(12,2) NOT NULL DEFAULT 0.00,
  `coupon_code` varchar(50) DEFAULT NULL,
  `payment_method` varchar(10) NOT NULL,
  `payment_mode` varchar(10) NOT NULL DEFAULT 'none',
  `payment_status` varchar(25) NOT NULL DEFAULT 'unpaid',
  `payment_reference` varchar(100) DEFAULT NULL,
  `payment_sender` varchar(20) DEFAULT NULL,
  `order_status` varchar(15) NOT NULL DEFAULT 'new',
  `notification_status` varchar(15) NOT NULL DEFAULT 'not_needed',
  `notification_error` varchar(255) DEFAULT NULL,
  `admin_note` text DEFAULT NULL,
  `ip_address` varchar(45) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_orders_token` (`public_token`),
  UNIQUE KEY `uq_orders_number` (`order_number`),
  UNIQUE KEY `uq_orders_idempotency` (`idempotency_key`),
  KEY `idx_orders_status_created` (`order_status`,`created_at`),
  KEY `idx_orders_payment_status` (`payment_status`),
  KEY `idx_orders_phone` (`phone`),
  KEY `idx_orders_created` (`created_at`),
  KEY `idx_orders_customer` (`customer_id`),
  KEY `idx_orders_notification` (`notification_status`),
  KEY `idx_orders_dashboard` (`created_at`,`order_status`,`payment_status`,`total`),
  CONSTRAINT `fk_orders_customer` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `orders`
--

/*!40000 ALTER TABLE `orders` DISABLE KEYS */;
/*!40000 ALTER TABLE `orders` ENABLE KEYS */;

--
-- Table structure for table `pages`
--

DROP TABLE IF EXISTS `pages`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `pages` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `title` varchar(160) NOT NULL,
  `slug` varchar(100) NOT NULL,
  `body` mediumtext NOT NULL,
  `status` varchar(10) NOT NULL DEFAULT 'draft',
  `seo_title` varchar(70) NOT NULL DEFAULT '',
  `seo_description` varchar(160) NOT NULL DEFAULT '',
  `show_in_footer` tinyint(1) NOT NULL DEFAULT 0,
  `is_starter` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_pages_slug` (`slug`),
  KEY `idx_pages_status` (`status`,`deleted_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `pages`
--

/*!40000 ALTER TABLE `pages` DISABLE KEYS */;
/*!40000 ALTER TABLE `pages` ENABLE KEYS */;

--
-- Table structure for table `payment_tokens`
--

DROP TABLE IF EXISTS `payment_tokens`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `payment_tokens` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `provider` varchar(20) NOT NULL,
  `environment` varchar(10) NOT NULL,
  `token_value` text DEFAULT NULL,
  `expires_at` datetime NOT NULL,
  `refresh_token` text DEFAULT NULL,
  `refresh_expires_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_payment_tokens_provider_env` (`provider`,`environment`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `payment_tokens`
--

/*!40000 ALTER TABLE `payment_tokens` DISABLE KEYS */;
/*!40000 ALTER TABLE `payment_tokens` ENABLE KEYS */;

--
-- Table structure for table `payments`
--

DROP TABLE IF EXISTS `payments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `payments` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `order_id` bigint(20) unsigned NOT NULL,
  `method` varchar(10) NOT NULL,
  `mode` varchar(10) NOT NULL,
  `sandbox` tinyint(4) NOT NULL DEFAULT 0,
  `provider_payment_id` varchar(100) DEFAULT NULL,
  `provider_trx_id` varchar(100) DEFAULT NULL,
  `amount` decimal(12,2) NOT NULL,
  `refunded_amount` decimal(12,2) NOT NULL DEFAULT 0.00,
  `currency` char(3) NOT NULL DEFAULT 'BDT',
  `status` varchar(15) NOT NULL DEFAULT 'initiated',
  `provider_status_code` varchar(20) DEFAULT NULL,
  `provider_message` varchar(255) DEFAULT NULL,
  `last_error` varchar(255) DEFAULT NULL,
  `ip_address` varchar(45) NOT NULL DEFAULT '',
  `execute_started_at` datetime DEFAULT NULL,
  `completed_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_payments_provider_payment` (`provider_payment_id`),
  KEY `idx_payments_order` (`order_id`,`id`),
  KEY `idx_payments_created` (`created_at`),
  CONSTRAINT `fk_payments_order` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `payments`
--

/*!40000 ALTER TABLE `payments` DISABLE KEYS */;
/*!40000 ALTER TABLE `payments` ENABLE KEYS */;

--
-- Table structure for table `product_images`
--

DROP TABLE IF EXISTS `product_images`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `product_images` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `product_id` bigint(20) unsigned NOT NULL,
  `path_large` varchar(255) NOT NULL,
  `path_medium` varchar(255) NOT NULL,
  `path_thumb` varchar(255) NOT NULL,
  `width` int(10) unsigned NOT NULL,
  `height` int(10) unsigned NOT NULL,
  `alt_text` varchar(255) NOT NULL DEFAULT '',
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `is_primary` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_product_images_product` (`product_id`,`sort_order`),
  CONSTRAINT `fk_product_images_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=7 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `product_images`
--

/*!40000 ALTER TABLE `product_images` DISABLE KEYS */;
-- No sample photos: the owner uploads product photos from the admin panel.
/*!40000 ALTER TABLE `product_images` ENABLE KEYS */;

--
-- Table structure for table `product_option_values`
--

DROP TABLE IF EXISTS `product_option_values`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `product_option_values` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `option_id` bigint(20) unsigned NOT NULL,
  `value` varchar(50) NOT NULL,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_product_option_values_option` (`option_id`,`sort_order`),
  CONSTRAINT `fk_product_option_values_option` FOREIGN KEY (`option_id`) REFERENCES `product_options` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=11 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `product_option_values`
--

/*!40000 ALTER TABLE `product_option_values` DISABLE KEYS */;
INSERT INTO `product_option_values` VALUES
(1,1,'S',1,'2026-12-02 11:12:03','2026-12-02 11:12:03'),
(2,1,'M',2,'2026-12-02 11:12:03','2026-12-02 11:12:03'),
(3,1,'L',3,'2026-12-02 11:12:03','2026-12-02 11:12:03'),
(4,2,'White',1,'2026-12-02 11:12:03','2026-12-02 11:12:03'),
(5,2,'Black',2,'2026-12-02 11:12:03','2026-12-02 11:12:03'),
(6,3,'M',1,'2026-12-02 11:12:04','2026-12-02 11:12:04'),
(7,3,'L',2,'2026-12-02 11:12:04','2026-12-02 11:12:04'),
(8,3,'XL',3,'2026-12-02 11:12:04','2026-12-02 11:12:04'),
(9,4,'Sand',1,'2026-12-02 11:12:04','2026-12-02 11:12:04'),
(10,4,'Charcoal',2,'2026-12-02 11:12:04','2026-12-02 11:12:04');
/*!40000 ALTER TABLE `product_option_values` ENABLE KEYS */;

--
-- Table structure for table `product_options`
--

DROP TABLE IF EXISTS `product_options`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `product_options` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `product_id` bigint(20) unsigned NOT NULL,
  `name` varchar(50) NOT NULL,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_product_options_product` (`product_id`,`sort_order`),
  CONSTRAINT `fk_product_options_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `product_options`
--

/*!40000 ALTER TABLE `product_options` DISABLE KEYS */;
INSERT INTO `product_options` VALUES
(1,1,'Size',1,'2026-12-02 11:12:03','2026-12-02 11:12:03'),
(2,1,'Colour',2,'2026-12-02 11:12:03','2026-12-02 11:12:03'),
(3,2,'Size',1,'2026-12-02 11:12:04','2026-12-02 11:12:04'),
(4,4,'Colour',1,'2026-12-02 11:12:04','2026-12-02 11:12:04');
/*!40000 ALTER TABLE `product_options` ENABLE KEYS */;

--
-- Table structure for table `product_variants`
--

DROP TABLE IF EXISTS `product_variants`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `product_variants` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `product_id` bigint(20) unsigned NOT NULL,
  `sku` varchar(64) DEFAULT NULL,
  `price` decimal(12,2) DEFAULT NULL,
  `sale_price` decimal(12,2) DEFAULT NULL,
  `stock_quantity` int(11) NOT NULL DEFAULT 0,
  `image_id` bigint(20) unsigned DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_product_variants_sku` (`sku`),
  KEY `idx_product_variants_product` (`product_id`,`is_active`),
  KEY `fk_product_variants_image` (`image_id`),
  CONSTRAINT `fk_product_variants_image` FOREIGN KEY (`image_id`) REFERENCES `product_images` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_product_variants_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=12 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `product_variants`
--

/*!40000 ALTER TABLE `product_variants` DISABLE KEYS */;
INSERT INTO `product_variants` VALUES
(1,1,'TEE-S-WHT',NULL,NULL,12,NULL,1,1,'2026-12-02 11:12:03','2026-12-02 11:12:03'),
(2,1,'TEE-S-BLK',NULL,NULL,8,NULL,1,2,'2026-12-02 11:12:03','2026-12-02 11:12:03'),
(3,1,'TEE-M-WHT',NULL,NULL,20,NULL,1,3,'2026-12-02 11:12:03','2026-12-02 11:12:03'),
(4,1,'TEE-M-BLK',NULL,NULL,15,NULL,1,4,'2026-12-02 11:12:03','2026-12-02 11:12:03'),
(5,1,'TEE-L-WHT',NULL,NULL,10,NULL,1,5,'2026-12-02 11:12:03','2026-12-02 11:12:03'),
(6,1,'TEE-L-BLK',NULL,NULL,5,NULL,1,6,'2026-12-02 11:12:03','2026-12-02 11:12:03'),
(7,2,'JKT-M',NULL,NULL,6,NULL,1,1,'2026-12-02 11:12:04','2026-12-02 11:12:04'),
(8,2,'JKT-L',NULL,NULL,4,NULL,1,2,'2026-12-02 11:12:04','2026-12-02 11:12:04'),
(9,2,'JKT-XL',NULL,NULL,3,NULL,1,3,'2026-12-02 11:12:04','2026-12-02 11:12:04'),
(10,4,'MUG-SAND',NULL,NULL,18,NULL,1,1,'2026-12-02 11:12:04','2026-12-02 11:12:04'),
(11,4,'MUG-CHAR',NULL,NULL,12,NULL,1,2,'2026-12-02 11:12:04','2026-12-02 11:12:04');
/*!40000 ALTER TABLE `product_variants` ENABLE KEYS */;

--
-- Table structure for table `products`
--

DROP TABLE IF EXISTS `products`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `products` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(200) NOT NULL,
  `slug` varchar(200) NOT NULL,
  `sku` varchar(64) DEFAULT NULL,
  `short_description` varchar(500) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `category_id` bigint(20) unsigned DEFAULT NULL,
  `price` decimal(12,2) NOT NULL DEFAULT 0.00,
  `sale_price` decimal(12,2) DEFAULT NULL,
  `status` enum('draft','published','archived') NOT NULL DEFAULT 'draft',
  `is_featured` tinyint(1) NOT NULL DEFAULT 0,
  `track_stock` tinyint(1) NOT NULL DEFAULT 1,
  `stock_quantity` int(11) NOT NULL DEFAULT 0,
  `low_stock_threshold` int(11) NOT NULL DEFAULT 5,
  `allow_backorder` tinyint(1) NOT NULL DEFAULT 0,
  `has_variants` tinyint(1) NOT NULL DEFAULT 0,
  `seo_title` varchar(200) DEFAULT NULL,
  `seo_description` varchar(320) DEFAULT NULL,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `deleted_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_products_slug` (`slug`),
  UNIQUE KEY `uq_products_sku` (`sku`),
  KEY `idx_products_status` (`status`,`deleted_at`),
  KEY `idx_products_category` (`category_id`,`status`),
  KEY `idx_products_name` (`name`),
  KEY `idx_products_featured` (`is_featured`,`status`),
  CONSTRAINT `fk_products_category` FOREIGN KEY (`category_id`) REFERENCES `categories` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB AUTO_INCREMENT=7 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `products`
--

/*!40000 ALTER TABLE `products` DISABLE KEYS */;
INSERT INTO `products` VALUES
(1,'Everyday Cotton Tee','everyday-cotton-tee','TEE-COTTON','Heavyweight combed cotton, soft from the first wash.','A relaxed everyday tee in 220 gsm combed cotton. Pre-shrunk, with a ribbed neck that keeps its shape. Cut a little longer in the body so it stays tucked in.',1,890.00,690.00,'published',1,1,0,5,0,1,'Everyday Cotton Tee | Atelier & Co.','Heavyweight combed cotton, soft from the first wash.',0,NULL,'2026-12-02 11:12:03','2026-12-02 11:12:03'),
(2,'Denim Jacket','denim-jacket','JKT-DENIM','Mid-wash indigo denim with a soft, broken-in hand.','A classic trucker jacket in 12 oz indigo denim. Two chest pockets, adjustable waist tabs and a slightly boxy fit that layers well over a tee.',1,4200.00,NULL,'published',1,1,0,5,0,1,'Denim Jacket | Atelier & Co.','Mid-wash indigo denim with a soft, broken-in hand.',0,NULL,'2026-12-02 11:12:04','2026-12-02 11:12:04'),
(3,'Canvas Tote Bag','canvas-tote-bag','BAG-TOTE','Sturdy 16 oz canvas with an inside pocket.','A plain, hard-wearing tote in 16 oz natural canvas. Long handles sit comfortably on the shoulder, and a small inside pocket keeps keys and cards in place.',3,1200.00,NULL,'published',0,1,40,8,0,0,'Canvas Tote Bag | Atelier & Co.','Sturdy 16 oz canvas with an inside pocket.',0,NULL,'2026-12-02 11:12:04','2026-12-02 11:12:04'),
(4,'Ceramic Mug','ceramic-mug','MUG-CERAMIC','Stoneware mug with a matte glaze, 350 ml.','A 350 ml stoneware mug with a soft matte glaze and a comfortable handle. Dishwasher and microwave safe.',2,550.00,NULL,'published',0,1,0,5,0,1,'Ceramic Mug | Atelier & Co.','Stoneware mug with a matte glaze, 350 ml.',0,NULL,'2026-12-02 11:12:04','2026-12-02 11:12:04'),
(5,'Linen Cushion Cover','linen-cushion-cover','CUS-LINEN','Stone-washed linen, 45 x 45 cm, cover only.','A 45 x 45 cm cushion cover in stone-washed linen with a hidden zip. Gets softer with every wash. Insert not included.',2,780.00,NULL,'published',0,1,25,5,0,0,'Linen Cushion Cover | Atelier & Co.','Stone-washed linen, 45 x 45 cm, cover only.',0,NULL,'2026-12-02 11:12:04','2026-12-02 11:12:04'),
(6,'Leather Card Wallet','leather-card-wallet','WLT-CARD','Full-grain leather, four card slots and a note pocket.','A slim card wallet in full-grain vegetable-tanned leather. Four card slots, a centre note pocket and a shape that settles into your pocket after a week or two.',3,1650.00,1390.00,'published',1,1,14,5,0,0,'Leather Card Wallet | Atelier & Co.','Full-grain leather, four card slots and a note pocket.',0,NULL,'2026-12-02 11:12:05','2026-12-02 11:12:05');
/*!40000 ALTER TABLE `products` ENABLE KEYS */;

--
-- Table structure for table `schema_migrations`
--

DROP TABLE IF EXISTS `schema_migrations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `schema_migrations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `migration` varchar(190) NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_schema_migrations_migration` (`migration`)
) ENGINE=InnoDB AUTO_INCREMENT=32 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `schema_migrations`
--

/*!40000 ALTER TABLE `schema_migrations` DISABLE KEYS */;
INSERT INTO `schema_migrations` VALUES
(1,'0100_create_schema_migrations.sql','2026-12-02 10:10:41','2026-12-02 10:10:41'),
(2,'0101_create_settings.sql','2026-12-02 10:10:41','2026-12-02 10:10:41'),
(3,'0200_create_admin_users.sql','2026-12-02 10:10:41','2026-12-02 10:10:41'),
(4,'0201_create_login_attempts.sql','2026-12-02 10:10:41','2026-12-02 10:10:41'),
(5,'0202_create_audit_log.sql','2026-12-02 10:10:41','2026-12-02 10:10:41'),
(6,'0400_create_categories.sql','2026-12-02 10:10:41','2026-12-02 10:10:41'),
(7,'0401_create_products.sql','2026-12-02 10:10:41','2026-12-02 10:10:41'),
(8,'0402_create_product_options.sql','2026-12-02 10:10:41','2026-12-02 10:10:41'),
(9,'0403_create_product_option_values.sql','2026-12-02 10:10:41','2026-12-02 10:10:41'),
(10,'0404_create_product_images.sql','2026-12-02 10:10:41','2026-12-02 10:10:41'),
(11,'0405_create_product_variants.sql','2026-12-02 10:10:41','2026-12-02 10:10:41'),
(12,'0406_create_variant_option_values.sql','2026-12-02 10:10:41','2026-12-02 10:10:41'),
(13,'0407_create_stock_movements.sql','2026-12-02 10:10:41','2026-12-02 10:10:41'),
(14,'0500_create_orders.sql','2026-12-02 10:10:41','2026-12-02 10:10:41'),
(15,'0501_create_order_items.sql','2026-12-02 10:10:41','2026-12-02 10:10:41'),
(16,'0502_create_order_events.sql','2026-12-02 10:10:41','2026-12-02 10:10:41'),
(17,'0600_create_coupons.sql','2026-12-02 10:10:41','2026-12-02 10:10:41'),
(18,'0601_create_coupon_redemptions.sql','2026-12-02 10:10:41','2026-12-02 10:10:41'),
(19,'0602_create_customers.sql','2026-12-02 10:10:41','2026-12-02 10:10:41'),
(20,'0603_backfill_customers_from_orders.sql','2026-12-02 10:10:41','2026-12-02 10:10:41'),
(21,'0604_add_orders_customer_foreign_key.sql','2026-12-02 10:10:41','2026-12-02 10:10:41'),
(22,'0800_create_notification_outbox.sql','2026-12-02 10:10:41','2026-12-02 10:10:41'),
(23,'0900_create_messenger_contacts.sql','2026-12-02 10:10:41','2026-12-02 10:10:41'),
(24,'1000_create_payments.sql','2026-12-02 10:10:41','2026-12-02 10:10:41'),
(25,'1001_create_payment_tokens.sql','2026-12-02 10:10:41','2026-12-02 10:10:41'),
(26,'1200_create_menu_items.sql','2026-12-02 10:10:41','2026-12-02 10:10:41'),
(27,'1300_add_orders_dashboard_index.sql','2026-12-02 10:10:41','2026-12-02 10:10:41'),
(28,'1301_add_customers_created_index.sql','2026-12-02 10:10:41','2026-12-02 10:10:41'),
(29,'1400_create_pages.sql','2026-12-02 10:10:41','2026-12-02 10:10:41'),
(30,'1401_create_home_sections.sql','2026-12-02 10:10:41','2026-12-02 10:10:41'),
(31,'1402_create_content_images.sql','2026-12-02 10:10:41','2026-12-02 10:10:41');
/*!40000 ALTER TABLE `schema_migrations` ENABLE KEYS */;

--
-- Table structure for table `settings`
--

DROP TABLE IF EXISTS `settings`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `settings` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `setting_key` varchar(120) NOT NULL,
  `setting_value` mediumtext DEFAULT NULL,
  `is_secret` tinyint(1) NOT NULL DEFAULT 0,
  `group_name` varchar(60) NOT NULL DEFAULT 'general',
  `updated_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_settings_key` (`setting_key`),
  KEY `idx_settings_group` (`group_name`)
) ENGINE=InnoDB AUTO_INCREMENT=16 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `settings`
--

/*!40000 ALTER TABLE `settings` DISABLE KEYS */;
INSERT INTO `settings` VALUES
(1,'shop_name','Atelier & Co.',0,'shop',1,'2026-12-02 11:12:05','2026-12-02 11:12:05'),
(2,'shop_phone','01712345678',0,'shop',1,'2026-12-02 11:12:05','2026-12-02 11:12:05'),
(3,'shop_email','hello@atelier.example',0,'shop',1,'2026-12-02 11:12:05','2026-12-02 11:12:05'),
(4,'shop_address','House 12, Road 7, Dhanmondi\nDhaka 1205, Bangladesh',0,'shop',1,'2026-12-02 11:12:05','2026-12-02 11:12:05'),
(5,'delivery_charge_default','120.00',0,'delivery',1,'2026-12-02 11:12:05','2026-12-02 11:12:05'),
(6,'delivery_free_over','2000.00',0,'delivery',1,'2026-12-02 11:12:05','2026-12-02 11:12:05'),
(7,'delivery_areas','[{\"key\":\"dhaka-city\",\"label\":\"Dhaka city\",\"charge\":\"60.00\"},{\"key\":\"outside-dhaka\",\"label\":\"Outside Dhaka\",\"charge\":\"120.00\"}]',0,'delivery',1,'2026-12-02 11:12:05','2026-12-02 11:12:05'),
(8,'seo_default_title','Atelier & Co. | Everyday goods, made to last',0,'seo',1,'2026-12-02 11:12:05','2026-12-02 11:12:05'),
(9,'seo_default_description','Thoughtful clothing, bags and home pieces from a small studio in Dhaka. Cash on delivery across Bangladesh.',0,'seo',1,'2026-12-02 11:12:05','2026-12-02 11:12:05'),
(10,'seo_share_text','Everyday goods, made to last.',0,'seo',1,'2026-12-02 11:12:05','2026-12-02 11:12:05'),
(11,'announcement_enabled','1',0,'appearance',1,'2026-12-02 11:12:05','2026-12-02 11:12:05'),
(12,'announcement_text','Free delivery on orders over ৳2,000',0,'appearance',1,'2026-12-02 11:12:05','2026-12-02 11:12:05'),
(13,'announcement_link','/shop',0,'appearance',1,'2026-12-02 11:12:05','2026-12-02 11:12:05'),
(14,'footer_about','Atelier & Co. is a small studio in Dhaka making everyday clothing, bags and home pieces in natural materials.',0,'appearance',1,'2026-12-02 11:12:05','2026-12-02 11:12:05'),
(15,'footer_copyright','© 2026 Atelier & Co. All rights reserved.',0,'appearance',1,'2026-12-02 11:12:05','2026-12-02 11:12:05');
/*!40000 ALTER TABLE `settings` ENABLE KEYS */;

--
-- Table structure for table `stock_movements`
--

DROP TABLE IF EXISTS `stock_movements`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `stock_movements` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `product_id` bigint(20) unsigned NOT NULL,
  `variant_id` bigint(20) unsigned DEFAULT NULL,
  `quantity_change` int(11) NOT NULL,
  `reason` enum('manual','order','cancel','return','correction') NOT NULL,
  `order_id` bigint(20) unsigned DEFAULT NULL,
  `note` varchar(255) NOT NULL DEFAULT '',
  `admin_user_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_stock_movements_product` (`product_id`,`created_at`),
  KEY `idx_stock_movements_variant` (`variant_id`),
  KEY `idx_stock_movements_order` (`order_id`)
) ENGINE=InnoDB AUTO_INCREMENT=15 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `stock_movements`
--

/*!40000 ALTER TABLE `stock_movements` DISABLE KEYS */;
INSERT INTO `stock_movements` VALUES
(1,1,1,12,'manual',NULL,'Starting stock',1,'2026-12-02 11:12:03','2026-12-02 11:12:03'),
(2,1,2,8,'manual',NULL,'Starting stock',1,'2026-12-02 11:12:03','2026-12-02 11:12:03'),
(3,1,3,20,'manual',NULL,'Starting stock',1,'2026-12-02 11:12:03','2026-12-02 11:12:03'),
(4,1,4,15,'manual',NULL,'Starting stock',1,'2026-12-02 11:12:03','2026-12-02 11:12:03'),
(5,1,5,10,'manual',NULL,'Starting stock',1,'2026-12-02 11:12:03','2026-12-02 11:12:03'),
(6,1,6,5,'manual',NULL,'Starting stock',1,'2026-12-02 11:12:03','2026-12-02 11:12:03'),
(7,2,7,6,'manual',NULL,'Starting stock',1,'2026-12-02 11:12:04','2026-12-02 11:12:04'),
(8,2,8,4,'manual',NULL,'Starting stock',1,'2026-12-02 11:12:04','2026-12-02 11:12:04'),
(9,2,9,3,'manual',NULL,'Starting stock',1,'2026-12-02 11:12:04','2026-12-02 11:12:04'),
(10,3,NULL,40,'manual',NULL,'Starting stock',1,'2026-12-02 11:12:04','2026-12-02 11:12:04'),
(11,4,10,18,'manual',NULL,'Starting stock',1,'2026-12-02 11:12:04','2026-12-02 11:12:04'),
(12,4,11,12,'manual',NULL,'Starting stock',1,'2026-12-02 11:12:04','2026-12-02 11:12:04'),
(13,5,NULL,25,'manual',NULL,'Starting stock',1,'2026-12-02 11:12:04','2026-12-02 11:12:04'),
(14,6,NULL,14,'manual',NULL,'Starting stock',1,'2026-12-02 11:12:05','2026-12-02 11:12:05');
/*!40000 ALTER TABLE `stock_movements` ENABLE KEYS */;

--
-- Table structure for table `variant_option_values`
--

DROP TABLE IF EXISTS `variant_option_values`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `variant_option_values` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `variant_id` bigint(20) unsigned NOT NULL,
  `option_value_id` bigint(20) unsigned NOT NULL,
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_variant_option_values` (`variant_id`,`option_value_id`),
  KEY `idx_variant_option_values_value` (`option_value_id`),
  CONSTRAINT `fk_variant_option_values_value` FOREIGN KEY (`option_value_id`) REFERENCES `product_option_values` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_variant_option_values_variant` FOREIGN KEY (`variant_id`) REFERENCES `product_variants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=18 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `variant_option_values`
--

/*!40000 ALTER TABLE `variant_option_values` DISABLE KEYS */;
INSERT INTO `variant_option_values` VALUES
(1,1,1,'2026-12-02 11:12:03','2026-12-02 11:12:03'),
(2,1,4,'2026-12-02 11:12:03','2026-12-02 11:12:03'),
(3,2,1,'2026-12-02 11:12:03','2026-12-02 11:12:03'),
(4,2,5,'2026-12-02 11:12:03','2026-12-02 11:12:03'),
(5,3,2,'2026-12-02 11:12:03','2026-12-02 11:12:03'),
(6,3,4,'2026-12-02 11:12:03','2026-12-02 11:12:03'),
(7,4,2,'2026-12-02 11:12:03','2026-12-02 11:12:03'),
(8,4,5,'2026-12-02 11:12:03','2026-12-02 11:12:03'),
(9,5,3,'2026-12-02 11:12:03','2026-12-02 11:12:03'),
(10,5,4,'2026-12-02 11:12:03','2026-12-02 11:12:03'),
(11,6,3,'2026-12-02 11:12:03','2026-12-02 11:12:03'),
(12,6,5,'2026-12-02 11:12:03','2026-12-02 11:12:03'),
(13,7,6,'2026-12-02 11:12:04','2026-12-02 11:12:04'),
(14,8,7,'2026-12-02 11:12:04','2026-12-02 11:12:04'),
(15,9,8,'2026-12-02 11:12:04','2026-12-02 11:12:04'),
(16,10,9,'2026-12-02 11:12:04','2026-12-02 11:12:04'),
(17,11,10,'2026-12-02 11:12:04','2026-12-02 11:12:04');
/*!40000 ALTER TABLE `variant_option_values` ENABLE KEYS */;
/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;
/*!40014 SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS */;
/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
/*M!100616 SET NOTE_VERBOSITY=@OLD_NOTE_VERBOSITY */;

-- Dump completed on 2026-12-02 13:10:13
