--

-- AI Contribution: 37%
-- Independent Contribution: 63%
--
-- AI-assisted sections:
-- - Help writing the table definitions, indexes and foreign keys.
--
-- Independently developed:
-- - The data model and the business relationships between shops, wholesalers,
--   products, orders, payments and payouts.
-- - The status and enum values that match the order workflow.
-- - The decision that the schema holds no demo accounts or transactional seeds.

SET NAMES utf8mb4;
SET time_zone = '+00:00';
SET sql_mode = 'NO_AUTO_VALUE_ON_ZERO';

CREATE DATABASE IF NOT EXISTS `ecommerce_2026A_chol_thiong`
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE `ecommerce_2026A_chol_thiong`;


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!50503 SET NAMES utf8mb4 */;
/*!40103 SET @OLD_TIME_ZONE=@@TIME_ZONE */;
/*!40103 SET TIME_ZONE='+00:00' */;
/*!40014 SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0 */;
/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;
/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;
/*!40111 SET @OLD_SQL_NOTES=@@SQL_NOTES, SQL_NOTES=0 */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `fp_audit_logs` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint unsigned DEFAULT NULL,
  `action` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL,
  `entity_type` varchar(80) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `entity_id` bigint unsigned DEFAULT NULL,
  `details` text COLLATE utf8mb4_unicode_ci,
  `ip_address` varchar(45) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `user_id` (`user_id`),
  KEY `action` (`action`,`created_at`),
  CONSTRAINT `audit_logs_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `fp_users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB AUTO_INCREMENT=154 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

/*!40000 ALTER TABLE `fp_audit_logs` DISABLE KEYS */;

/*!40000 ALTER TABLE `fp_audit_logs` ENABLE KEYS */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `fp_auth_credentials` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint unsigned NOT NULL,
  `purpose` enum('email_verify','phone_verify','rider_setup') COLLATE utf8mb4_unicode_ci NOT NULL,
  `channel` enum('email','sms') COLLATE utf8mb4_unicode_ci NOT NULL,
  `destination` varchar(254) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `destination_hash` char(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `secret_hash` char(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `expires_at` datetime NOT NULL,
  `used_at` datetime DEFAULT NULL,
  `attempts` smallint unsigned NOT NULL DEFAULT '0',
  `max_attempts` smallint unsigned NOT NULL DEFAULT '5',
  `request_ip` varchar(45) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `user_purpose_time` (`user_id`,`purpose`,`expires_at`),
  KEY `destination_lookup` (`destination_hash`,`purpose`,`channel`,`expires_at`),
  KEY `secret_lookup` (`secret_hash`,`purpose`,`channel`),
  KEY `expiry` (`expires_at`),
  CONSTRAINT `fk_auth_credentials_user` FOREIGN KEY (`user_id`) REFERENCES `fp_users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

/*!40000 ALTER TABLE `fp_auth_credentials` DISABLE KEYS */;
/*!40000 ALTER TABLE `fp_auth_credentials` ENABLE KEYS */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `fp_cart_items` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `cart_id` bigint unsigned NOT NULL,
  `product_id` bigint unsigned NOT NULL,
  `quantity` int NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `cart_id` (`cart_id`,`product_id`),
  KEY `product_id` (`product_id`),
  CONSTRAINT `cart_items_ibfk_1` FOREIGN KEY (`cart_id`) REFERENCES `fp_carts` (`id`) ON DELETE CASCADE,
  CONSTRAINT `cart_items_ibfk_2` FOREIGN KEY (`product_id`) REFERENCES `fp_products` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

/*!40000 ALTER TABLE `fp_cart_items` DISABLE KEYS */;

/*!40000 ALTER TABLE `fp_cart_items` ENABLE KEYS */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `fp_carts` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `shop_id` bigint unsigned DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `shop_id` (`shop_id`),
  CONSTRAINT `carts_ibfk_1` FOREIGN KEY (`shop_id`) REFERENCES `fp_users` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

/*!40000 ALTER TABLE `fp_carts` DISABLE KEYS */;

/*!40000 ALTER TABLE `fp_carts` ENABLE KEYS */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `fp_categories` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `active` tinyint(1) DEFAULT '1',
  PRIMARY KEY (`id`),
  UNIQUE KEY `name` (`name`)
) ENGINE=InnoDB AUTO_INCREMENT=15 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

/*!40000 ALTER TABLE `fp_categories` DISABLE KEYS */;
INSERT INTO `fp_categories` (`id`,`name`,`active`) VALUES (1,'Food & Grains',1),(2,'Cooking Essentials',1),(3,'Drinks',1),(4,'Household',1),(5,'Stationery',1),(14,'Soda',0);
/*!40000 ALTER TABLE `fp_categories` ENABLE KEYS */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `fp_contact_enquiries` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL,
  `email` varchar(254) COLLATE utf8mb4_unicode_ci NOT NULL,
  `phone` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `subject` varchar(160) COLLATE utf8mb4_unicode_ci NOT NULL,
  `message` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `status` enum('pending','resolved','closed') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `status` (`status`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

/*!40000 ALTER TABLE `fp_contact_enquiries` DISABLE KEYS */;
/*!40000 ALTER TABLE `fp_contact_enquiries` ENABLE KEYS */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `fp_credit_ledger` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `shop_id` bigint unsigned NOT NULL,
  `order_id` bigint unsigned DEFAULT NULL,
  `entry_type` enum('charge','fee','repayment','adjustment') COLLATE utf8mb4_unicode_ci NOT NULL,
  `amount` decimal(14,2) NOT NULL,
  `note` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_by` bigint unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `order_id` (`order_id`),
  KEY `created_by` (`created_by`),
  KEY `shop_id` (`shop_id`,`created_at`),
  CONSTRAINT `credit_ledger_ibfk_1` FOREIGN KEY (`shop_id`) REFERENCES `fp_users` (`id`),
  CONSTRAINT `credit_ledger_ibfk_2` FOREIGN KEY (`order_id`) REFERENCES `fp_orders` (`id`),
  CONSTRAINT `credit_ledger_ibfk_3` FOREIGN KEY (`created_by`) REFERENCES `fp_users` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

/*!40000 ALTER TABLE `fp_credit_ledger` DISABLE KEYS */;

/*!40000 ALTER TABLE `fp_credit_ledger` ENABLE KEYS */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `fp_delivery_zones` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `wholesaler_id` bigint unsigned NOT NULL,
  `state` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `town` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `area` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL,
  `fee` decimal(12,2) NOT NULL DEFAULT '0.00',
  `free_delivery_min` decimal(12,2) NOT NULL DEFAULT '0.00',
  `active` tinyint(1) DEFAULT '1',
  PRIMARY KEY (`id`),
  KEY `wholesaler_id` (`wholesaler_id`),
  CONSTRAINT `delivery_zones_ibfk_1` FOREIGN KEY (`wholesaler_id`) REFERENCES `fp_users` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=11 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

/*!40000 ALTER TABLE `fp_delivery_zones` DISABLE KEYS */;

/*!40000 ALTER TABLE `fp_delivery_zones` ENABLE KEYS */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `fp_guest_orders` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `order_id` bigint unsigned NOT NULL,
  `guest_name` varchar(160) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `guest_email` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `guest_phone` varchar(30) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `guest_token` char(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `post_purchase_converted` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_guest_order` (`order_id`),
  UNIQUE KEY `uq_guest_token` (`guest_token`),
  KEY `idx_guest_email` (`guest_email`),
  CONSTRAINT `fk_guest_order` FOREIGN KEY (`order_id`) REFERENCES `fp_orders` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

/*!40000 ALTER TABLE `fp_guest_orders` DISABLE KEYS */;
/*!40000 ALTER TABLE `fp_guest_orders` ENABLE KEYS */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `fp_inventory_movements` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `product_id` bigint unsigned NOT NULL,
  `wholesaler_id` bigint unsigned NOT NULL,
  `movement_type` enum('opening','restock','sale','cancellation','adjustment') COLLATE utf8mb4_unicode_ci NOT NULL,
  `quantity_change` int NOT NULL,
  `stock_after` int NOT NULL,
  `note` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_by` bigint unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `created_by` (`created_by`),
  KEY `product_id` (`product_id`,`created_at`),
  KEY `wholesaler_id` (`wholesaler_id`,`created_at`),
  CONSTRAINT `inventory_movements_ibfk_1` FOREIGN KEY (`product_id`) REFERENCES `fp_products` (`id`),
  CONSTRAINT `inventory_movements_ibfk_2` FOREIGN KEY (`wholesaler_id`) REFERENCES `fp_users` (`id`),
  CONSTRAINT `inventory_movements_ibfk_3` FOREIGN KEY (`created_by`) REFERENCES `fp_users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

/*!40000 ALTER TABLE `fp_inventory_movements` DISABLE KEYS */;
-- No inventory movements are seeded.
/*!40000 ALTER TABLE `fp_inventory_movements` ENABLE KEYS */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `fp_login_attempts` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `phone` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `identifier_hash` char(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `action` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'login',
  `outcome` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'failure',
  `ip_address` varchar(45) COLLATE utf8mb4_unicode_ci NOT NULL,
  `attempted_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `phone` (`phone`,`attempted_at`),
  KEY `ip_address` (`ip_address`,`attempted_at`),
  KEY `action_identifier_time` (`action`,`identifier_hash`,`attempted_at`),
  KEY `action_ip_time` (`action`,`ip_address`,`attempted_at`)
) ENGINE=InnoDB AUTO_INCREMENT=17 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

/*!40000 ALTER TABLE `fp_login_attempts` DISABLE KEYS */;

/*!40000 ALTER TABLE `fp_login_attempts` ENABLE KEYS */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `fp_notifications` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint unsigned NOT NULL,
  `title` varchar(160) COLLATE utf8mb4_unicode_ci NOT NULL,
  `message` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `link` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `review_moderation_log_id` bigint unsigned DEFAULT NULL,
  `event_key` varchar(191) DEFAULT NULL,
  `read_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_notifications_review_moderation_log` (`review_moderation_log_id`),
  UNIQUE KEY `uq_notifications_event_key` (`event_key`),
  KEY `user_id` (`user_id`,`read_at`,`created_at`),
  CONSTRAINT `fk_notifications_review_moderation_log` FOREIGN KEY (`review_moderation_log_id`) REFERENCES `fp_review_moderation_log` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `notifications_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `fp_users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

/*!40000 ALTER TABLE `fp_notifications` DISABLE KEYS */;

/*!40000 ALTER TABLE `fp_notifications` ENABLE KEYS */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `fp_order_items` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `order_id` bigint unsigned NOT NULL,
  `product_id` bigint unsigned DEFAULT NULL,
  `product_name` varchar(180) COLLATE utf8mb4_unicode_ci NOT NULL,
  `unit` varchar(60) COLLATE utf8mb4_unicode_ci NOT NULL,
  `unit_price` decimal(14,2) NOT NULL,
  `quantity` int NOT NULL,
  `line_total` decimal(14,2) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `order_id` (`order_id`),
  KEY `product_id` (`product_id`),
  CONSTRAINT `order_items_ibfk_1` FOREIGN KEY (`order_id`) REFERENCES `fp_orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `order_items_ibfk_2` FOREIGN KEY (`product_id`) REFERENCES `fp_products` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=12 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

/*!40000 ALTER TABLE `fp_order_items` DISABLE KEYS */;

/*!40000 ALTER TABLE `fp_order_items` ENABLE KEYS */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `fp_order_status_history` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `order_id` bigint unsigned NOT NULL,
  `changed_by` bigint unsigned DEFAULT NULL,
  `old_status` varchar(40) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `new_status` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL,
  `reason` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `order_id` (`order_id`),
  KEY `changed_by` (`changed_by`),
  CONSTRAINT `order_status_history_ibfk_1` FOREIGN KEY (`order_id`) REFERENCES `fp_orders` (`id`),
  CONSTRAINT `order_status_history_ibfk_2` FOREIGN KEY (`changed_by`) REFERENCES `fp_users` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=35 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

/*!40000 ALTER TABLE `fp_order_status_history` DISABLE KEYS */;

/*!40000 ALTER TABLE `fp_order_status_history` ENABLE KEYS */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `fp_orders` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `checkout_group` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `order_number` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL,
  `shop_id` bigint unsigned DEFAULT NULL,
  `wholesaler_id` bigint unsigned NOT NULL,
  `rider_id` bigint unsigned DEFAULT NULL,
  `subtotal` decimal(14,2) NOT NULL,
  `delivery_fee` decimal(14,2) NOT NULL DEFAULT '0.00',
  `credit_fee` decimal(14,2) NOT NULL DEFAULT '0.00',
  `total` decimal(14,2) NOT NULL,
  `commission_amount` decimal(14,2) NOT NULL DEFAULT '0.00',
  `delivery_date` date DEFAULT NULL,
  `delivery_slot` enum('morning','afternoon') COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `state` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `town` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `area` varchar(120) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `landmark` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `contact_phone` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `status` enum('placed','confirmed','packed','picked_up','out_for_delivery','delivery_failed','delivered','cancelled','pending_payment','processing','ready_for_fulfilment','completed','issue_reported') COLLATE utf8mb4_unicode_ci DEFAULT 'pending_payment',
  `payment_method` enum('mobile_money','cash','credit','paystack') COLLATE utf8mb4_unicode_ci NOT NULL,
  `payment_status` enum('unpaid','awaiting_verification','paid','partially_refunded','credit_outstanding','rejected','refunded','initializing','pending','failed','abandoned','cancelled') COLLATE utf8mb4_unicode_ci DEFAULT 'unpaid',
  `due_date` date DEFAULT NULL,
  `notes` text COLLATE utf8mb4_unicode_ci,
  `guest_name` varchar(160) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `cash_collected` decimal(14,2) NOT NULL DEFAULT '0.00',
  `delivery_note` text COLLATE utf8mb4_unicode_ci,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `delivered_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `order_number` (`order_number`),
  KEY `rider_id` (`rider_id`),
  KEY `shop_id` (`shop_id`,`created_at`),
  KEY `wholesaler_id` (`wholesaler_id`,`status`),
  KEY `checkout_group` (`checkout_group`),
  CONSTRAINT `orders_ibfk_1` FOREIGN KEY (`shop_id`) REFERENCES `fp_users` (`id`),
  CONSTRAINT `orders_ibfk_2` FOREIGN KEY (`wholesaler_id`) REFERENCES `fp_users` (`id`),
  CONSTRAINT `orders_ibfk_3` FOREIGN KEY (`rider_id`) REFERENCES `fp_users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

/*!40000 ALTER TABLE `fp_orders` DISABLE KEYS */;
-- No orders are seeded.
/*!40000 ALTER TABLE `fp_orders` ENABLE KEYS */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `fp_payment_submissions` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `order_id` bigint unsigned NOT NULL,
  `transaction_id` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL,
  `sender_phone` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `submitted_by` bigint unsigned DEFAULT NULL,
  `verified_by` bigint unsigned DEFAULT NULL,
  `status` enum('awaiting_verification','verified','rejected') COLLATE utf8mb4_unicode_ci DEFAULT 'awaiting_verification',
  `reason` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `pending_order_id` bigint unsigned GENERATED ALWAYS AS ((case when (`status` = _utf8mb4'awaiting_verification') then `order_id` else NULL end)) STORED,
  `amount` decimal(14,2) NOT NULL,
  `provider` varchar(60) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `reviewed_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `transaction_id` (`transaction_id`),
  UNIQUE KEY `pending_order_id` (`pending_order_id`),
  KEY `order_id` (`order_id`),
  KEY `submitted_by` (`submitted_by`),
  KEY `verified_by` (`verified_by`),
  CONSTRAINT `payment_submissions_ibfk_1` FOREIGN KEY (`order_id`) REFERENCES `fp_orders` (`id`),
  CONSTRAINT `payment_submissions_ibfk_2` FOREIGN KEY (`submitted_by`) REFERENCES `fp_users` (`id`),
  CONSTRAINT `payment_submissions_ibfk_3` FOREIGN KEY (`verified_by`) REFERENCES `fp_users` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

/*!40000 ALTER TABLE `fp_payment_submissions` DISABLE KEYS */;
/*!40000 ALTER TABLE `fp_payment_submissions` ENABLE KEYS */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `fp_paystack_transactions` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `reference` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `checkout_group` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `shop_id` bigint unsigned DEFAULT NULL,
  `email` varchar(254) COLLATE utf8mb4_unicode_ci NOT NULL,
  `amount_minor` bigint unsigned NOT NULL,
  `currency` char(3) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'GHS',
  `status` enum('initializing','pending','success','failed','abandoned','cancelled','reversed') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'initializing',
  `provider_status` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `authorization_url` text COLLATE utf8mb4_unicode_ci,
  `access_code` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `provider_payload` longtext COLLATE utf8mb4_unicode_ci,
  `failure_reason` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `verified_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_paystack_reference` (`reference`),
  KEY `idx_paystack_checkout_status` (`checkout_group`,`status`),
  KEY `idx_paystack_shop_created` (`shop_id`,`created_at`),
  CONSTRAINT `paystack_transactions_ibfk_1` FOREIGN KEY (`shop_id`) REFERENCES `fp_users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
CREATE TABLE `fp_payout_orders` (
  `payout_id` bigint unsigned NOT NULL,
  `order_id` bigint unsigned NOT NULL,
  PRIMARY KEY (`payout_id`,`order_id`),
  UNIQUE KEY `order_id` (`order_id`),
  CONSTRAINT `payout_orders_ibfk_1` FOREIGN KEY (`payout_id`) REFERENCES `fp_wholesaler_payouts` (`id`),
  CONSTRAINT `payout_orders_ibfk_2` FOREIGN KEY (`order_id`) REFERENCES `fp_orders` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

/*!40000 ALTER TABLE `fp_payout_orders` DISABLE KEYS */;
/*!40000 ALTER TABLE `fp_payout_orders` ENABLE KEYS */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `fp_price_history` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `product_id` bigint unsigned NOT NULL,
  `old_price` decimal(14,2) DEFAULT NULL,
  `new_price` decimal(14,2) NOT NULL,
  `changed_by` bigint unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `product_id` (`product_id`),
  KEY `changed_by` (`changed_by`),
  CONSTRAINT `price_history_ibfk_1` FOREIGN KEY (`product_id`) REFERENCES `fp_products` (`id`),
  CONSTRAINT `price_history_ibfk_2` FOREIGN KEY (`changed_by`) REFERENCES `fp_users` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

/*!40000 ALTER TABLE `fp_price_history` DISABLE KEYS */;
/*!40000 ALTER TABLE `fp_price_history` ENABLE KEYS */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `fp_product_review_reports` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `review_id` bigint unsigned NOT NULL,
  `reported_by` bigint unsigned NOT NULL,
  `category` enum('spam','abusive','personal_info','fake_purchase_claim','irrelevant','other') COLLATE utf8mb4_unicode_ci NOT NULL,
  `status` enum('open','reviewed','dismissed') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'open',
  `reviewed_by` bigint unsigned DEFAULT NULL,
  `reviewed_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_product_review_reports_reviewer` (`review_id`,`reported_by`),
  KEY `idx_product_review_reports_status_created` (`status`,`created_at`),
  KEY `idx_product_review_reports_review` (`review_id`,`category`),
  KEY `idx_product_review_reports_reviewer` (`reviewed_by`),
  KEY `fk_product_review_reports_user` (`reported_by`),
  CONSTRAINT `fk_product_review_reports_admin` FOREIGN KEY (`reviewed_by`) REFERENCES `fp_users` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_product_review_reports_review` FOREIGN KEY (`review_id`) REFERENCES `fp_product_reviews` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_product_review_reports_user` FOREIGN KEY (`reported_by`) REFERENCES `fp_users` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

/*!40000 ALTER TABLE `fp_product_review_reports` DISABLE KEYS */;
/*!40000 ALTER TABLE `fp_product_review_reports` ENABLE KEYS */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `fp_product_reviews` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `order_item_id` bigint unsigned NOT NULL,
  `order_id` bigint unsigned NOT NULL,
  `product_id` bigint unsigned NOT NULL,
  `retailer_id` bigint unsigned NOT NULL,
  `rating` tinyint unsigned NOT NULL,
  `title` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `comment` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `verified_purchase` tinyint(1) NOT NULL DEFAULT '0',
  `eligibility_basis` enum('receipt','legacy_verified') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'receipt',
  `order_item_receipt_id` bigint unsigned DEFAULT NULL,
  `receipt_confirmed_at` datetime DEFAULT NULL,
  `status` enum('published','hidden','deleted','pending','rejected') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending',
  `edited_at` datetime DEFAULT NULL,
  `deleted_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_product_reviews_order_item` (`order_item_id`),
  KEY `idx_product_reviews_product_status_created` (`product_id`,`status`,`created_at`),
  KEY `idx_product_reviews_retailer_status_created` (`retailer_id`,`status`,`created_at`),
  KEY `idx_product_reviews_order` (`order_id`),
  KEY `idx_product_reviews_item_receipt` (`order_item_receipt_id`),
  CONSTRAINT `fk_product_reviews_order` FOREIGN KEY (`order_id`) REFERENCES `fp_orders` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_product_reviews_order_item` FOREIGN KEY (`order_item_id`) REFERENCES `fp_order_items` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_product_reviews_product` FOREIGN KEY (`product_id`) REFERENCES `fp_products` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_product_reviews_retailer` FOREIGN KEY (`retailer_id`) REFERENCES `fp_users` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_product_reviews_item_receipt` FOREIGN KEY (`order_item_receipt_id`) REFERENCES `fp_order_item_receipts` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `chk_product_reviews_comment` CHECK ((char_length(trim(`comment`)) between 10 and 2000)),
  CONSTRAINT `chk_product_reviews_deleted_at` CHECK ((((`status` = _utf8mb4'deleted') and (`deleted_at` is not null)) or ((`status` <> _utf8mb4'deleted') and (`deleted_at` is null)))),
  CONSTRAINT `chk_product_reviews_rating` CHECK ((`rating` between 1 and 5)),
  CONSTRAINT `chk_product_reviews_verified` CHECK ((`verified_purchase` in (0,1)))
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

/*!40000 ALTER TABLE `fp_product_reviews` DISABLE KEYS */;
/*!40000 ALTER TABLE `fp_product_reviews` ENABLE KEYS */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `fp_products` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `wholesaler_id` bigint unsigned NOT NULL,
  `category_id` bigint unsigned DEFAULT NULL,
  `name` varchar(180) COLLATE utf8mb4_unicode_ci NOT NULL,
  `brand` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `description` text COLLATE utf8mb4_unicode_ci,
  `unit` varchar(60) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'piece',
  `price` decimal(14,2) NOT NULL,
  `min_order_qty` int NOT NULL DEFAULT '1',
  `stock_qty` int NOT NULL DEFAULT '0',
  `image` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `active` tinyint(1) DEFAULT '1',
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `category_id` (`category_id`),
  KEY `wholesaler_id` (`wholesaler_id`,`active`),
  KEY `name` (`name`),
  CONSTRAINT `products_ibfk_1` FOREIGN KEY (`wholesaler_id`) REFERENCES `fp_users` (`id`),
  CONSTRAINT `products_ibfk_2` FOREIGN KEY (`category_id`) REFERENCES `fp_categories` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

/*!40000 ALTER TABLE `fp_products` DISABLE KEYS */;
-- No products are seeded.
/*!40000 ALTER TABLE `fp_products` ENABLE KEYS */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `fp_refunds` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `order_id` bigint unsigned NOT NULL,
  `amount` decimal(14,2) NOT NULL,
  `product_amount` decimal(14,2) DEFAULT NULL,
  `method` enum('mobile_money','cash','bank_transfer','other','paystack') CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `reference` varchar(120) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `reason` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_by` bigint unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_refunds_order` (`order_id`),
  UNIQUE KEY `uq_refunds_reference` (`reference`),
  KEY `created_by` (`created_by`),
  CONSTRAINT `refunds_ibfk_1` FOREIGN KEY (`order_id`) REFERENCES `fp_orders` (`id`),
  CONSTRAINT `refunds_ibfk_2` FOREIGN KEY (`created_by`) REFERENCES `fp_users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

/*!40000 ALTER TABLE `fp_refunds` DISABLE KEYS */;
/*!40000 ALTER TABLE `fp_refunds` ENABLE KEYS */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `fp_review_images` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `review_id` bigint unsigned NOT NULL,
  `stored_name` varchar(160) COLLATE utf8mb4_unicode_ci NOT NULL,
  `mime_type` enum('image/jpeg','image/png','image/webp') COLLATE utf8mb4_unicode_ci NOT NULL,
  `file_size` int unsigned NOT NULL,
  `sort_order` tinyint unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_review_images_stored_name` (`stored_name`),
  UNIQUE KEY `uq_review_images_position` (`review_id`,`sort_order`),
  CONSTRAINT `fk_review_images_review` FOREIGN KEY (`review_id`) REFERENCES `fp_product_reviews` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `chk_review_images_position` CHECK ((`sort_order` between 1 and 3)),
  CONSTRAINT `chk_review_images_size` CHECK ((`file_size` > 0))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

/*!40000 ALTER TABLE `fp_review_images` DISABLE KEYS */;
/*!40000 ALTER TABLE `fp_review_images` ENABLE KEYS */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `fp_review_moderation_log` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `review_id` bigint unsigned NOT NULL,
  `admin_id` bigint unsigned NOT NULL,
  `action` enum('hide','restore','approve','reject','remove') COLLATE utf8mb4_unicode_ci NOT NULL,
  `category` enum('spam','abusive','personal_info','fake_purchase_claim','irrelevant','other','manual') COLLATE utf8mb4_unicode_ci NOT NULL,
  `reason` varchar(1000) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_review_moderation_log_review_created` (`review_id`,`created_at`),
  KEY `idx_review_moderation_log_admin_created` (`admin_id`,`created_at`),
  CONSTRAINT `fk_review_moderation_log_admin` FOREIGN KEY (`admin_id`) REFERENCES `fp_users` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_review_moderation_log_review` FOREIGN KEY (`review_id`) REFERENCES `fp_product_reviews` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `chk_review_moderation_log_reason` CHECK ((char_length(trim(`reason`)) between 5 and 1000))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

/*!40000 ALTER TABLE `fp_review_moderation_log` DISABLE KEYS */;
/*!40000 ALTER TABLE `fp_review_moderation_log` ENABLE KEYS */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `fp_review_reports` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `review_id` bigint unsigned NOT NULL,
  `reported_by` bigint unsigned NOT NULL,
  `reason` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `status` enum('open','reviewed','dismissed') COLLATE utf8mb4_unicode_ci DEFAULT 'open',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `review_id` (`review_id`),
  KEY `reported_by` (`reported_by`),
  CONSTRAINT `review_reports_ibfk_1` FOREIGN KEY (`review_id`) REFERENCES `fp_reviews` (`id`),
  CONSTRAINT `review_reports_ibfk_2` FOREIGN KEY (`reported_by`) REFERENCES `fp_users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

/*!40000 ALTER TABLE `fp_review_reports` DISABLE KEYS */;
/*!40000 ALTER TABLE `fp_review_reports` ENABLE KEYS */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `fp_review_versions` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `review_id` bigint unsigned NOT NULL,
  `version_no` smallint unsigned NOT NULL,
  `rating` tinyint unsigned NOT NULL,
  `title` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `comment` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `edited_by` bigint unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_review_versions_review_version` (`review_id`,`version_no`),
  KEY `idx_review_versions_created` (`review_id`,`created_at`),
  KEY `fk_review_versions_editor` (`edited_by`),
  CONSTRAINT `fk_review_versions_editor` FOREIGN KEY (`edited_by`) REFERENCES `fp_users` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_review_versions_review` FOREIGN KEY (`review_id`) REFERENCES `fp_product_reviews` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `chk_review_versions_comment` CHECK ((char_length(trim(`comment`)) between 10 and 2000)),
  CONSTRAINT `chk_review_versions_number` CHECK ((`version_no` >= 1)),
  CONSTRAINT `chk_review_versions_rating` CHECK ((`rating` between 1 and 5))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

/*!40000 ALTER TABLE `fp_review_versions` DISABLE KEYS */;
/*!40000 ALTER TABLE `fp_review_versions` ENABLE KEYS */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `fp_reviews` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `order_id` bigint unsigned NOT NULL,
  `shop_id` bigint unsigned NOT NULL,
  `wholesaler_id` bigint unsigned NOT NULL,
  `product_id` bigint unsigned DEFAULT NULL,
  `review_type` enum('product','wholesaler','delivery') COLLATE utf8mb4_unicode_ci NOT NULL,
  `rating` tinyint unsigned NOT NULL,
  `comment` text COLLATE utf8mb4_unicode_ci,
  `status` enum('pending','published','rejected','hidden','flagged') COLLATE utf8mb4_unicode_ci DEFAULT 'pending',
  `response` text COLLATE utf8mb4_unicode_ci,
  `responded_by` bigint unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `review_target_id` bigint unsigned GENERATED ALWAYS AS (coalesce(`product_id`,0)) STORED,
  PRIMARY KEY (`id`),
  UNIQUE KEY `order_id` (`order_id`,`review_type`,`review_target_id`),
  KEY `shop_id` (`shop_id`),
  KEY `responded_by` (`responded_by`),
  KEY `wholesaler_id` (`wholesaler_id`,`status`),
  KEY `product_id` (`product_id`,`status`),
  CONSTRAINT `reviews_ibfk_1` FOREIGN KEY (`order_id`) REFERENCES `fp_orders` (`id`),
  CONSTRAINT `reviews_ibfk_2` FOREIGN KEY (`shop_id`) REFERENCES `fp_users` (`id`),
  CONSTRAINT `reviews_ibfk_3` FOREIGN KEY (`wholesaler_id`) REFERENCES `fp_users` (`id`),
  CONSTRAINT `reviews_ibfk_4` FOREIGN KEY (`product_id`) REFERENCES `fp_products` (`id`),
  CONSTRAINT `reviews_ibfk_5` FOREIGN KEY (`responded_by`) REFERENCES `fp_users` (`id`),
  CONSTRAINT `reviews_chk_1` CHECK ((`rating` between 1 and 5))
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

/*!40000 ALTER TABLE `fp_reviews` DISABLE KEYS */;

/*!40000 ALTER TABLE `fp_reviews` ENABLE KEYS */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `fp_settings` (
  `setting_key` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `setting_value` text COLLATE utf8mb4_unicode_ci NOT NULL,
  PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

/*!40000 ALTER TABLE `fp_settings` DISABLE KEYS */;
INSERT INTO `fp_settings` (`setting_key`,`setting_value`) VALUES ('about_description',''),('about_intro',''),('contact_address',''),('contact_email',''),('contact_phone',''),('contact_whatsapp',''),('default_commission_rate','5'),('lockout_minutes','15'),('max_login_attempts','10'),('product_review_max_image_mb','2'),('product_review_max_photos','3'),('product_review_window_days','60'),('social_facebook',''),('social_instagram',''),('social_linkedin','');
/*!40000 ALTER TABLE `fp_settings` ENABLE KEYS */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `fp_users` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `role` enum('shop','wholesaler','rider','admin') COLLATE utf8mb4_unicode_ci NOT NULL,
  `wholesaler_id` bigint unsigned DEFAULT NULL,
  `name` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL,
  `phone` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `phone_e164` varchar(16) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `email` varchar(254) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `phone_verified_at` timestamp NULL DEFAULT NULL,
  `email_verified_at` timestamp NULL DEFAULT NULL,
  `password_hash` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `business_name` varchar(160) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `business_type` varchar(60) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `state` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `town` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `area` varchar(120) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `landmark` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `verification_document` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `status` enum('pending','verified','suspended','disabled','rejected') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending',
  `credit_enabled` tinyint(1) NOT NULL DEFAULT '0',
  `credit_limit` decimal(14,2) NOT NULL DEFAULT '0.00',
  `commission_rate` decimal(5,2) NOT NULL DEFAULT '5.00',
  `session_version` bigint unsigned NOT NULL DEFAULT '1',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `phone` (`phone`),
  UNIQUE KEY `uq_users_phone_e164` (`phone_e164`),
  UNIQUE KEY `uq_users_email` (`email`),
  KEY `role` (`role`,`status`),
  KEY `wholesaler_id` (`wholesaler_id`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

/*!40000 ALTER TABLE `fp_users` DISABLE KEYS */;
INSERT INTO `fp_users`
  (`id`,`role`,`name`,`phone`,`phone_e164`,`email`,`email_verified_at`,
   `password_hash`,`business_name`,`status`,`credit_enabled`,`credit_limit`,
   `commission_rate`,`session_version`,`created_at`)
VALUES
  (1,'admin','DUKIVARA Administrator','+233500000000','+233500000000',
   'james@gmail.com',NOW(),
   '$2y$10$Uhq.cGnffbysTxuEk.LXAe9Dp6DDM0oC4M5mVMB9bE/dA8T8Ankie',
   'DUKIVARA','verified',0,0.00,0.00,1,NOW());
/*!40000 ALTER TABLE `fp_users` ENABLE KEYS */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `fp_rider_presence` (
  `rider_id` bigint unsigned NOT NULL,
  `available` tinyint(1) NOT NULL DEFAULT '0',
  `last_seen_at` datetime DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`rider_id`),
  KEY `idx_rider_presence_last_seen` (`last_seen_at`),
  CONSTRAINT `fk_rider_presence_rider` FOREIGN KEY (`rider_id`) REFERENCES `fp_users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `fp_delivery_assignments` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `order_id` bigint unsigned NOT NULL,
  `rider_id` bigint unsigned NOT NULL,
  `assigned_by` bigint unsigned DEFAULT NULL,
  `assigned_at` datetime DEFAULT NULL,
  `ended_at` datetime DEFAULT NULL,
  `ended_by` bigint unsigned DEFAULT NULL,
  `end_reason` varchar(40) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `legacy` tinyint(1) NOT NULL DEFAULT '0',
  `failure_reason` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `recipient_name` varchar(160) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `delivery_notes` text COLLATE utf8mb4_unicode_ci,
  `proof_stored_name` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `proof_mime_type` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `proof_file_size` int unsigned DEFAULT NULL,
  `completed_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `active_order_id` bigint unsigned GENERATED ALWAYS AS ((CASE WHEN (`ended_at` IS NULL AND `end_reason` IS NULL) THEN `order_id` ELSE NULL END)) STORED,
  `active_rider_id` bigint unsigned GENERATED ALWAYS AS ((CASE WHEN (`ended_at` IS NULL AND `end_reason` IS NULL) THEN `rider_id` ELSE NULL END)) STORED,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_delivery_assignments_active_order` (`active_order_id`),
  UNIQUE KEY `uq_delivery_assignments_active_rider` (`active_rider_id`),
  KEY `idx_delivery_assignments_rider` (`rider_id`,`created_at`),
  KEY `idx_delivery_assignments_order` (`order_id`,`created_at`),
  KEY `idx_delivery_assignments_actor` (`assigned_by`),
  KEY `idx_delivery_assignments_ended_by` (`ended_by`),
  CONSTRAINT `fk_delivery_assignments_order` FOREIGN KEY (`order_id`) REFERENCES `fp_orders` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_delivery_assignments_rider` FOREIGN KEY (`rider_id`) REFERENCES `fp_users` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_delivery_assignments_assigned_by` FOREIGN KEY (`assigned_by`) REFERENCES `fp_users` (`id`) ON DELETE SET NULL ON UPDATE RESTRICT,
  CONSTRAINT `fk_delivery_assignments_ended_by` FOREIGN KEY (`ended_by`) REFERENCES `fp_users` (`id`) ON DELETE SET NULL ON UPDATE RESTRICT,
  CONSTRAINT `chk_delivery_assignments_end_reason` CHECK (`end_reason` IS NULL OR `end_reason` IN ('reassigned','unassigned','cancelled','delivered','failed','legacy_closed'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `fp_wholesaler_payouts` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `wholesaler_id` bigint unsigned NOT NULL,
  `period_start` date NOT NULL,
  `period_end` date NOT NULL,
  `gross_amount` decimal(14,2) NOT NULL,
  `commission_amount` decimal(14,2) NOT NULL,
  `net_amount` decimal(14,2) NOT NULL,
  `status` enum('generated','paid') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'generated',
  `generated_by` bigint unsigned NOT NULL,
  `paid_by` bigint unsigned DEFAULT NULL,
  `paid_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `payment_reference` varchar(120) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `wholesaler_id` (`wholesaler_id`,`period_start`,`period_end`),
  UNIQUE KEY `uq_wholesaler_payouts_payment_reference` (`payment_reference`),
  KEY `generated_by` (`generated_by`),
  KEY `paid_by` (`paid_by`),
  CONSTRAINT `wholesaler_payouts_ibfk_1` FOREIGN KEY (`wholesaler_id`) REFERENCES `fp_users` (`id`),
  CONSTRAINT `wholesaler_payouts_ibfk_2` FOREIGN KEY (`generated_by`) REFERENCES `fp_users` (`id`),
  CONSTRAINT `wholesaler_payouts_ibfk_3` FOREIGN KEY (`paid_by`) REFERENCES `fp_users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

/*!40000 ALTER TABLE `fp_wholesaler_payouts` DISABLE KEYS */;
/*!40000 ALTER TABLE `fp_wholesaler_payouts` ENABLE KEYS */;
CREATE TABLE `fp_order_receipt_confirmations` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `order_id` bigint unsigned NOT NULL,
  `retailer_id` bigint unsigned NOT NULL,
  `rider_id` bigint unsigned DEFAULT NULL,
  `order_number` varchar(40) NOT NULL,
  `delivery_history_id` bigint unsigned DEFAULT NULL,
  `delivered_at` datetime NOT NULL,
  `confirmed_at` datetime NOT NULL,
  `confirmed_ip` varchar(45) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_order_receipt_confirmations_order` (`order_id`),
  KEY `idx_order_receipt_confirmations_retailer` (`retailer_id`,`confirmed_at`),
  CONSTRAINT `fk_order_receipt_confirmations_order` FOREIGN KEY (`order_id`) REFERENCES `fp_orders` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_order_receipt_confirmations_retailer` FOREIGN KEY (`retailer_id`) REFERENCES `fp_users` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_order_receipt_confirmations_rider` FOREIGN KEY (`rider_id`) REFERENCES `fp_users` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_order_receipt_confirmations_history` FOREIGN KEY (`delivery_history_id`) REFERENCES `fp_order_status_history` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `fp_delivery_disputes` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `order_id` bigint unsigned NOT NULL,
  `retailer_id` bigint unsigned NOT NULL,
  `category` enum('not_received','missing_items','damaged','incorrect','incomplete') NOT NULL,
  `details` text NOT NULL,
  `status` enum('open','under_review','resolved','dismissed') NOT NULL DEFAULT 'open',
  `resolution` enum('receipt_confirmed','replacement_received','refunded','cancelled','dismissed') DEFAULT NULL,
  `resolution_notes` text DEFAULT NULL,
  `resolved_by` bigint unsigned DEFAULT NULL,
  `resolved_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_delivery_disputes_order_status` (`order_id`,`status`),
  KEY `idx_delivery_disputes_status_created` (`status`,`created_at`),
  KEY `idx_delivery_disputes_retailer` (`retailer_id`,`created_at`),
  KEY `idx_delivery_disputes_resolver` (`resolved_by`),
  CONSTRAINT `fk_delivery_disputes_order` FOREIGN KEY (`order_id`) REFERENCES `fp_orders` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_delivery_disputes_retailer` FOREIGN KEY (`retailer_id`) REFERENCES `fp_users` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_delivery_disputes_resolver` FOREIGN KEY (`resolved_by`) REFERENCES `fp_users` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `chk_delivery_disputes_details` CHECK (char_length(trim(`details`)) BETWEEN 10 AND 2000),
  CONSTRAINT `chk_delivery_disputes_resolution` CHECK (
    (`status` IN ('open','under_review') AND `resolution` IS NULL AND `resolved_at` IS NULL)
    OR (`status` IN ('resolved','dismissed') AND `resolution` IS NOT NULL AND `resolved_by` IS NOT NULL AND `resolved_at` IS NOT NULL)
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `fp_delivery_dispute_items` (
  `dispute_id` bigint unsigned NOT NULL,
  `order_item_id` bigint unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`dispute_id`,`order_item_id`),
  KEY `idx_delivery_dispute_items_item` (`order_item_id`,`dispute_id`),
  CONSTRAINT `fk_delivery_dispute_items_dispute` FOREIGN KEY (`dispute_id`) REFERENCES `fp_delivery_disputes` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_delivery_dispute_items_order_item` FOREIGN KEY (`order_item_id`) REFERENCES `fp_order_items` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `fp_delivery_dispute_history` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `dispute_id` bigint unsigned NOT NULL,
  `actor_id` bigint unsigned NOT NULL,
  `action` varchar(60) NOT NULL,
  `old_status` varchar(40) DEFAULT NULL,
  `new_status` varchar(40) NOT NULL,
  `notes` text DEFAULT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_delivery_dispute_history_dispute` (`dispute_id`,`created_at`),
  KEY `idx_delivery_dispute_history_actor` (`actor_id`,`created_at`),
  CONSTRAINT `fk_delivery_dispute_history_dispute` FOREIGN KEY (`dispute_id`) REFERENCES `fp_delivery_disputes` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_delivery_dispute_history_actor` FOREIGN KEY (`actor_id`) REFERENCES `fp_users` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `fp_order_item_receipts` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `order_item_id` bigint unsigned NOT NULL,
  `order_id` bigint unsigned NOT NULL,
  `product_id` bigint unsigned DEFAULT NULL,
  `retailer_id` bigint unsigned NOT NULL,
  `receipt_confirmation_id` bigint unsigned DEFAULT NULL,
  `confirmed_by` bigint unsigned NOT NULL,
  `confirmation_source` enum('retailer_confirmation','dispute_resolution') NOT NULL,
  `confirmed_at` datetime NOT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_order_item_receipts_item` (`order_item_id`),
  KEY `idx_order_item_receipts_order` (`order_id`,`confirmed_at`),
  KEY `idx_order_item_receipts_product` (`product_id`,`confirmed_at`),
  CONSTRAINT `fk_order_item_receipts_item` FOREIGN KEY (`order_item_id`) REFERENCES `fp_order_items` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_order_item_receipts_order` FOREIGN KEY (`order_id`) REFERENCES `fp_orders` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_order_item_receipts_product` FOREIGN KEY (`product_id`) REFERENCES `fp_products` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_order_item_receipts_retailer` FOREIGN KEY (`retailer_id`) REFERENCES `fp_users` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_order_item_receipts_confirmation` FOREIGN KEY (`receipt_confirmation_id`) REFERENCES `fp_order_receipt_confirmations` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_order_item_receipts_confirmer` FOREIGN KEY (`confirmed_by`) REFERENCES `fp_users` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `fp_commission_ledger` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `event_key` varchar(191) NOT NULL,
  `event_type` enum('accrued','reversed','adjusted') NOT NULL,
  `order_id` bigint unsigned NOT NULL,
  `checkout_group` char(36) NOT NULL,
  `wholesaler_id` bigint unsigned NOT NULL,
  `retailer_id` bigint unsigned DEFAULT NULL,
  `gross_amount` decimal(14,2) NOT NULL,
  `commission_rate` decimal(5,2) NOT NULL DEFAULT '5.00',
  `commission_amount` decimal(14,2) NOT NULL,
  `wholesaler_net_amount` decimal(14,2) NOT NULL,
  `payment_provider` varchar(40) NOT NULL DEFAULT 'paystack',
  `payment_provider_reference` varchar(100) DEFAULT NULL,
  `provider_status` varchar(50) DEFAULT NULL,
  `created_by` bigint unsigned DEFAULT NULL,
  `notes` varchar(255) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_commission_ledger_event` (`event_key`),
  KEY `idx_commission_ledger_order_created` (`order_id`,`created_at`),
  KEY `idx_commission_ledger_wholesaler_created` (`wholesaler_id`,`created_at`),
  KEY `idx_commission_ledger_checkout` (`checkout_group`,`event_type`),
  KEY `idx_commission_ledger_retailer` (`retailer_id`,`created_at`),
  CONSTRAINT `fk_commission_ledger_order` FOREIGN KEY (`order_id`) REFERENCES `fp_orders` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_commission_ledger_wholesaler` FOREIGN KEY (`wholesaler_id`) REFERENCES `fp_users` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_commission_ledger_retailer` FOREIGN KEY (`retailer_id`) REFERENCES `fp_users` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_commission_ledger_creator` FOREIGN KEY (`created_by`) REFERENCES `fp_users` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `chk_commission_ledger_rate` CHECK (`commission_rate` = 5.00),
  CONSTRAINT `chk_commission_ledger_event_amount` CHECK (
    (`event_type` = 'accrued' AND `gross_amount` >= 0 AND `commission_amount` >= 0 AND `wholesaler_net_amount` >= 0)
    OR (`event_type` IN ('reversed','adjusted') AND `gross_amount` <= 0 AND `commission_amount` <= 0 AND `wholesaler_net_amount` <= 0)
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `fp_payout_adjustments` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `event_key` varchar(191) NOT NULL,
  `payout_id` bigint unsigned NOT NULL,
  `order_id` bigint unsigned NOT NULL,
  `gross_adjustment` decimal(14,2) NOT NULL,
  `commission_adjustment` decimal(14,2) NOT NULL,
  `net_adjustment` decimal(14,2) NOT NULL,
  `reason` varchar(255) DEFAULT NULL,
  `created_by` bigint unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_payout_adjustments_event` (`event_key`),
  KEY `idx_payout_adjustments_payout` (`payout_id`,`created_at`),
  KEY `idx_payout_adjustments_order` (`order_id`,`created_at`),
  CONSTRAINT `fk_payout_adjustments_payout` FOREIGN KEY (`payout_id`) REFERENCES `fp_wholesaler_payouts` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_payout_adjustments_order` FOREIGN KEY (`order_id`) REFERENCES `fp_orders` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_payout_adjustments_creator` FOREIGN KEY (`created_by`) REFERENCES `fp_users` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `chk_payout_adjustments_amounts` CHECK (
    `gross_adjustment` <= 0 AND `commission_adjustment` <= 0 AND `net_adjustment` <= 0
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;
/*!40014 SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS */;
/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
/*!40111 SET SQL_NOTES=@OLD_SQL_NOTES */;
