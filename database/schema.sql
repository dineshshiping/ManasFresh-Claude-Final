-- ManasFresh complete non-destructive fresh-install schema
-- MySQL 5.7+ / MariaDB 10.3+, utf8mb4
-- Run only after confirming the mandatory application tables do not exist.

-- 18. SCHEMA MIGRATIONS (bootstrap this table first)
CREATE TABLE `schema_migrations` (
  `migration_id` VARCHAR(100) NOT NULL,
  `checksum` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `status` ENUM('running','applied','failed') NOT NULL,
  `started_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `completed_at` DATETIME NULL,
  `error_message` VARCHAR(500) NULL,
  PRIMARY KEY (`migration_id`),
  KEY `idx_schema_migrations_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 1. USERS
CREATE TABLE `users` (
  `id`                   INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name`                 VARCHAR(150) NULL,
  `email`                VARCHAR(190) NULL,
  `phone`                VARCHAR(16) NOT NULL COMMENT 'Normalized E.164 including leading +',
  `password`             VARCHAR(255) NULL,
  `is_admin`             TINYINT(1) NOT NULL DEFAULT 0,
  `wallet_balance`       DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `status`               ENUM('active','inactive','blocked') NOT NULL DEFAULT 'active',
  `last_login_at`        DATETIME NULL,
  `last_login_ip`        VARCHAR(45) NULL,
  `created_at`           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_users_email` (`email`),
  UNIQUE KEY `uniq_users_phone` (`phone`),
  KEY `idx_users_is_admin` (`is_admin`),
  KEY `idx_users_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 19. ACCESS TOKENS
CREATE TABLE `access_tokens` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` INT UNSIGNED NOT NULL,
  `token_hash` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'SHA-256; raw token is never stored',
  `device_name` VARCHAR(150) NULL,
  `last_used_at` DATETIME NULL,
  `expires_at` DATETIME NOT NULL,
  `revoked_at` DATETIME NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_access_token_hash` (`token_hash`),
  KEY `idx_access_tokens_user_active` (`user_id`, `revoked_at`, `expires_at`),
  CONSTRAINT `fk_access_tokens_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 20. IDEMPOTENCY KEYS
CREATE TABLE `idempotency_keys` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `actor_id` INT UNSIGNED NOT NULL,
  `operation` VARCHAR(80) NOT NULL,
  `idempotency_key` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'SHA-256 of client key',
  `request_hash` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `status` ENUM('processing','completed','failed') NOT NULL DEFAULT 'processing',
  `response_code` SMALLINT UNSIGNED NULL,
  `response_body` LONGTEXT NULL,
  `resource_type` VARCHAR(80) NULL,
  `resource_id` VARCHAR(100) NULL,
  `expires_at` DATETIME NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_idempotency_actor_operation_key` (`actor_id`, `operation`, `idempotency_key`),
  KEY `idx_idempotency_expiry` (`expires_at`),
  CONSTRAINT `fk_idempotency_actor`
    FOREIGN KEY (`actor_id`) REFERENCES `users` (`id`)
    ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 21. ADMIN AUDIT LOGS
CREATE TABLE `admin_audit_logs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `admin_id` INT UNSIGNED NULL,
  `admin_name` VARCHAR(150) NULL,
  `action` VARCHAR(100) NOT NULL,
  `resource_type` VARCHAR(80) NOT NULL,
  `resource_id` VARCHAR(100) NULL,
  `before_data` LONGTEXT NULL COMMENT 'Redacted JSON',
  `after_data` LONGTEXT NULL COMMENT 'Redacted JSON',
  `ip_address` VARCHAR(45) NULL,
  `request_id` CHAR(36) NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_admin_audit_admin_created` (`admin_id`, `created_at`),
  KEY `idx_admin_audit_resource` (`resource_type`, `resource_id`),
  KEY `idx_admin_audit_action_created` (`action`, `created_at`),
  CONSTRAINT `fk_admin_audit_admin`
    FOREIGN KEY (`admin_id`) REFERENCES `users` (`id`)
    ON DELETE SET NULL ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. SETTINGS
CREATE TABLE `settings` (
  `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `setting_key`   VARCHAR(100) NOT NULL,
  `setting_value` LONGTEXT NULL,
  `setting_type`  ENUM('text','number','boolean','json','password') NOT NULL DEFAULT 'text',
  `autoload`      TINYINT(1) NOT NULL DEFAULT 1,
  `created_at`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_settings_key` (`setting_key`),
  KEY `idx_settings_autoload` (`autoload`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. CATEGORIES
CREATE TABLE `categories` (
  `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `parent_id`     INT UNSIGNED NULL,
  `name`          VARCHAR(150) NOT NULL,
  `slug`          VARCHAR(190) NOT NULL,
  `description`   TEXT NULL,
  `image`         VARCHAR(255) NULL,
  `display_order` INT UNSIGNED NOT NULL DEFAULT 0,
  `status`        ENUM('active','inactive') NOT NULL DEFAULT 'active',
  `created_at`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_categories_slug` (`slug`),
  KEY `idx_categories_parent` (`parent_id`),
  KEY `idx_categories_status` (`status`),
  KEY `idx_categories_order`  (`display_order`),
  CONSTRAINT `fk_categories_parent`
    FOREIGN KEY (`parent_id`) REFERENCES `categories` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. PRODUCTS
CREATE TABLE `products` (
  `id`                INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `category_id`       INT UNSIGNED NULL,
  `sku`               VARCHAR(80)  NOT NULL,
  `name`              VARCHAR(190) NOT NULL,
  `slug`              VARCHAR(190) NOT NULL,
  `short_description` VARCHAR(500) NULL,
  `description`       LONGTEXT NULL,
  `price`             DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00 COMMENT 'GST-inclusive',
  `sale_price`        DECIMAL(12,2) UNSIGNED NULL COMMENT 'GST-inclusive when set',
  `stock`             INT UNSIGNED NOT NULL DEFAULT 0,
  `weight`            DECIMAL(10,3) UNSIGNED NOT NULL DEFAULT 0.000 COMMENT 'Actual weight (kg)',
  `length`            DECIMAL(10,2) UNSIGNED NOT NULL DEFAULT 0.00 COMMENT 'cm',
  `width`             DECIMAL(10,2) UNSIGNED NOT NULL DEFAULT 0.00 COMMENT 'cm',
  `height`            DECIMAL(10,2) UNSIGNED NOT NULL DEFAULT 0.00 COMMENT 'cm',
  `hsn_code`          VARCHAR(30) NULL,
  `gst_percent`       DECIMAL(5,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `images`            LONGTEXT NULL COMMENT 'JSON array of filenames',
  `status`            ENUM('active','inactive','draft') NOT NULL DEFAULT 'active',
  `is_featured`       TINYINT(1) NOT NULL DEFAULT 0,
  `views`             INT UNSIGNED NOT NULL DEFAULT 0,
  `created_at`        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_products_sku`  (`sku`),
  UNIQUE KEY `uniq_products_slug` (`slug`),
  KEY `idx_products_category` (`category_id`),
  KEY `idx_products_status_category_price` (`status`, `category_id`, `price`),
  KEY `idx_products_stock`    (`stock`),
  KEY `idx_products_featured` (`is_featured`),
  FULLTEXT KEY `ft_products_search` (`name`, `short_description`, `description`),
  CONSTRAINT `fk_products_category`
    FOREIGN KEY (`category_id`) REFERENCES `categories` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. SHIPPING ZONES
CREATE TABLE `shipping_zones` (
  `id`                      INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `zone_name`               VARCHAR(150) NOT NULL,
  `courier_name`            VARCHAR(150) NULL,
  `estimated_delivery_days` VARCHAR(50)  NULL,
  `is_fallback`             TINYINT(1) NOT NULL DEFAULT 0,
  `status`                  ENUM('active','inactive') NOT NULL DEFAULT 'active',
  `created_at`              DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`              DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_shipping_zone_name` (`zone_name`),
  KEY `idx_shipping_zones_fallback` (`is_fallback`),
  KEY `idx_shipping_zones_status`   (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. SHIPPING RATES
CREATE TABLE `shipping_rates` (
  `id`                      INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `zone_id`                 INT UNSIGNED NOT NULL,
  `slab_kg`                 DECIMAL(10,2) UNSIGNED NOT NULL,
  `prepaid_rate`            DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `cod_rate`                DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `prepaid_extra_per_kg`    DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `cod_extra_per_kg`        DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `cod_handling_fee`        DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `minimum_shipping_charge` DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `status`                  ENUM('active','inactive') NOT NULL DEFAULT 'active',
  `created_at`              DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`              DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_shipping_rate_zone_slab` (`zone_id`, `slab_kg`),
  KEY `idx_shipping_rates_zone` (`zone_id`),
  KEY `idx_shipping_rates_slab` (`slab_kg`),
  CONSTRAINT `fk_shipping_rates_zone`
    FOREIGN KEY (`zone_id`) REFERENCES `shipping_zones` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. PINCODES
CREATE TABLE `pincodes` (
  `id`               INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `pincode`          VARCHAR(10) NOT NULL,
  `zone_id`          INT UNSIGNED NULL,
  `city`             VARCHAR(120) NULL,
  `state`            VARCHAR(120) NULL,
  `is_cod_available` TINYINT(1) NOT NULL DEFAULT 0,
  `status`           ENUM('active','inactive') NOT NULL DEFAULT 'active',
  `created_at`       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_pincodes_pincode` (`pincode`),
  KEY `idx_pincodes_zone`   (`zone_id`),
  KEY `idx_pincodes_cod`    (`is_cod_available`),
  KEY `idx_pincodes_status` (`status`),
  CONSTRAINT `fk_pincodes_zone`
    FOREIGN KEY (`zone_id`) REFERENCES `shipping_zones` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8. ADDRESSES
CREATE TABLE `addresses` (
  `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`       INT UNSIGNED NOT NULL,
  `name`          VARCHAR(150) NOT NULL,
  `phone`         VARCHAR(16) NOT NULL,
  `address_line1` VARCHAR(255) NOT NULL,
  `address_line2` VARCHAR(255) NULL,
  `landmark`      VARCHAR(150) NULL,
  `city`          VARCHAR(120) NOT NULL,
  `state`         VARCHAR(120) NOT NULL,
  `pincode`       VARCHAR(10)  NOT NULL,
  `country`       VARCHAR(80)  NOT NULL DEFAULT 'India',
  `address_type`  ENUM('home','office','other') NOT NULL DEFAULT 'home',
  `is_default`    TINYINT(1) NOT NULL DEFAULT 0,
  `created_at`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_addresses_user_default` (`user_id`, `is_default`),
  KEY `idx_addresses_pincode` (`pincode`),
  CONSTRAINT `fk_addresses_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 9. CART
CREATE TABLE `cart` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`    INT UNSIGNED NOT NULL,
  `product_id` INT UNSIGNED NOT NULL,
  `quantity`   INT UNSIGNED NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_user_product` (`user_id`, `product_id`),
  KEY `idx_cart_user`    (`user_id`),
  KEY `idx_cart_product` (`product_id`),
  CONSTRAINT `fk_cart_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_cart_product`
    FOREIGN KEY (`product_id`) REFERENCES `products` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 10. ORDERS
CREATE TABLE `orders` (
  `id`                     BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_number`           VARCHAR(40) NOT NULL,
  `user_id`                INT UNSIGNED NOT NULL,
  `idempotency_key`        CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `subtotal`               DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `shipping_cost`          DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `discount_amount`        DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `taxable_amount`         DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `tax_amount`             DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `cgst_amount`            DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `sgst_amount`            DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `igst_amount`            DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `final_amount`           DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `total_weight_kg`        DECIMAL(10,3) UNSIGNED NOT NULL DEFAULT 0.000,
  `chargeable_weight_kg`   DECIMAL(10,3) UNSIGNED NOT NULL DEFAULT 0.000,
  `shipping_address`       LONGTEXT NOT NULL,
  `shipping_pincode`       VARCHAR(10) NULL,
  `shipping_zone_id`       INT UNSIGNED NULL,
  `shipping_zone_name`     VARCHAR(150) NULL,
  `payment_method`         ENUM('wallet','bank_transfer','upi','cod') NOT NULL,
  `payment_status`         ENUM('pending','proof_uploaded','paid','failed','refunded') NOT NULL DEFAULT 'pending',
  `order_status`           ENUM('pending','confirmed','processing','shipped','delivered','cancelled') NOT NULL DEFAULT 'pending',
  `bank_reference`         VARCHAR(150) NULL,
  `payment_proof`          VARCHAR(255) NULL,
  `proof_uploaded_at`      DATETIME NULL,
  `paid_at`                DATETIME NULL,
  `confirmed_at`           DATETIME NULL,
  `shipped_at`             DATETIME NULL,
  `delivered_at`           DATETIME NULL,
  `cancelled_at`           DATETIME NULL,
  `courier_name`           VARCHAR(150) NULL,
  `tracking_number`        VARCHAR(150) NULL,
  `notes`                  TEXT NULL,
  `admin_notes`            TEXT NULL,
  `cancel_reason`          TEXT NULL,
  `is_shipping_overridden` TINYINT(1) NOT NULL DEFAULT 0,
  `stock_restored`         TINYINT(1) NOT NULL DEFAULT 0,
  `manual_override_used`   TINYINT(1) NOT NULL DEFAULT 0,
  `invoice_number`         VARCHAR(50) NULL,
  `invoice_date`           DATETIME NULL,
  `seller_legal_name`      VARCHAR(190) NULL,
  `seller_gstin`           VARCHAR(20) NULL,
  `place_of_supply`        VARCHAR(120) NULL,
  `created_at`             DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`             DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_orders_order_number` (`order_number`),
  UNIQUE KEY `uniq_orders_invoice_number` (`invoice_number`),
  UNIQUE KEY `uniq_orders_user_idempotency` (`user_id`, `idempotency_key`),
  KEY `idx_orders_user_created` (`user_id`, `created_at`),
  KEY `idx_orders_status_created` (`order_status`, `created_at`),
  KEY `idx_orders_payment_created` (`payment_status`, `created_at`),
  KEY `idx_orders_payment_status` (`payment_status`),
  KEY `idx_orders_order_status`   (`order_status`),
  KEY `idx_orders_created`        (`created_at`),
  KEY `idx_orders_zone`           (`shipping_zone_id`),
  CONSTRAINT `fk_orders_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_orders_shipping_zone`
    FOREIGN KEY (`shipping_zone_id`) REFERENCES `shipping_zones` (`id`)
    ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- 11. ORDER ITEMS
CREATE TABLE `order_items` (
  `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_id`         BIGINT UNSIGNED NOT NULL,
  `product_id`       INT UNSIGNED NULL,
  `product_name`     VARCHAR(190) NOT NULL,
  `product_sku`      VARCHAR(80)  NOT NULL,
  `product_hsn_code` VARCHAR(30)  NULL,
  `product_weight`   DECIMAL(10,3) UNSIGNED NOT NULL DEFAULT 0.000,
  `product_length`   DECIMAL(10,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `product_width`    DECIMAL(10,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `product_height`   DECIMAL(10,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `quantity`         INT UNSIGNED NOT NULL DEFAULT 1,
  `unit_price`       DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `gst_percent`      DECIMAL(5,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `discount_amount`  DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `taxable_amount`   DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `tax_amount`       DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `cgst_amount`      DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `sgst_amount`      DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `igst_amount`      DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `total`            DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `created_at`       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_order_items_order`   (`order_id`),
  KEY `idx_order_items_product` (`product_id`),
  KEY `idx_order_items_sku`     (`product_sku`),
  CONSTRAINT `fk_order_items_order`
    FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`)
    ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_order_items_product`
    FOREIGN KEY (`product_id`) REFERENCES `products` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 12. ORDER STATUS LOGS
CREATE TABLE `order_status_logs` (
  `id`                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_id`           BIGINT UNSIGNED NOT NULL,
  `admin_id`           INT UNSIGNED NULL,
  `admin_name`         VARCHAR(150) NULL,
  `status_type`        ENUM('order_status','payment_status','shipping','wallet','system') NOT NULL,
  `old_status`         VARCHAR(80) NULL,
  `new_status`         VARCHAR(80) NOT NULL,
  `reason`             TEXT NULL,
  `is_manual_override` TINYINT(1) NOT NULL DEFAULT 0,
  `ip_address`         VARCHAR(45) NULL,
  `created_at`         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_osl_order_created` (`order_id`, `created_at`),
  KEY `idx_osl_admin`    (`admin_id`),
  KEY `idx_osl_type`     (`status_type`),
  KEY `idx_osl_created`  (`created_at`),
  KEY `idx_osl_override` (`is_manual_override`),
  CONSTRAINT `fk_osl_order`
    FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`)
    ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_osl_admin`
    FOREIGN KEY (`admin_id`) REFERENCES `users` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 13. WALLET REQUESTS
CREATE TABLE `wallet_requests` (
  `id`                   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`              INT UNSIGNED NOT NULL,
  `idempotency_key`      CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `amount`               DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `payment_proof`        VARCHAR(255) NOT NULL,
  `reference_note`       VARCHAR(255) NULL,
  `status`               ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  `admin_notes`          TEXT NULL,
  `approved_by_admin_id` INT UNSIGNED NULL,
  `approved_at`          DATETIME NULL,
  `rejected_at`          DATETIME NULL,
  `created_at`           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_wr_user_idempotency` (`user_id`, `idempotency_key`),
  KEY `idx_wr_user_created` (`user_id`, `created_at`),
  KEY `idx_wr_status_created` (`status`, `created_at`),
  KEY `idx_wr_admin`   (`approved_by_admin_id`),
  KEY `idx_wr_created` (`created_at`),
  CONSTRAINT `fk_wr_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_wr_admin`
    FOREIGN KEY (`approved_by_admin_id`) REFERENCES `users` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 14. WALLET TRANSACTIONS
CREATE TABLE `wallet_transactions` (
  `id`                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`             INT UNSIGNED NOT NULL,
  `operation_key`       CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `amount`              DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `type`                ENUM('credit','debit') NOT NULL,
  `description`         VARCHAR(500) NOT NULL,
  `order_id`            BIGINT UNSIGNED NULL,
  `wallet_request_id`   BIGINT UNSIGNED NULL,
  `reference_type`      ENUM('order','wallet_request','manual','refund','system') NOT NULL DEFAULT 'system',
  `reference_id`        VARCHAR(100) NULL,
  `balance_before`      DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `balance_after`       DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
  `created_by_admin_id` INT UNSIGNED NULL,
  `created_at`          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_wt_operation_key` (`operation_key`),
  UNIQUE KEY `uniq_wt_wallet_request` (`wallet_request_id`),
  KEY `idx_wt_user_created` (`user_id`, `created_at`),
  KEY `idx_wt_order`    (`order_id`),
  KEY `idx_wt_request`  (`wallet_request_id`),
  KEY `idx_wt_admin`    (`created_by_admin_id`),
  KEY `idx_wt_type`     (`type`),
  KEY `idx_wt_created`  (`created_at`),
  CONSTRAINT `fk_wt_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_wt_order`
    FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`)
    ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_wt_request`
    FOREIGN KEY (`wallet_request_id`) REFERENCES `wallet_requests` (`id`)
    ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_wt_admin`
    FOREIGN KEY (`created_by_admin_id`) REFERENCES `users` (`id`)
    ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TRIGGER `trg_wallet_transactions_no_update`
BEFORE UPDATE ON `wallet_transactions`
FOR EACH ROW SIGNAL SQLSTATE '45000'
SET MESSAGE_TEXT = 'wallet_transactions is append-only';

CREATE TRIGGER `trg_wallet_transactions_no_delete`
BEFORE DELETE ON `wallet_transactions`
FOR EACH ROW SIGNAL SQLSTATE '45000'
SET MESSAGE_TEXT = 'wallet_transactions is append-only';

-- 15. BLOG POSTS
CREATE TABLE `blog_posts` (
  `id`                  INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `title`               VARCHAR(190) NOT NULL,
  `slug`                VARCHAR(190) NOT NULL,
  `excerpt`             VARCHAR(500) NULL,
  `content`             LONGTEXT NOT NULL,
  `image`               VARCHAR(255) NULL,
  `views`               INT UNSIGNED NOT NULL DEFAULT 0,
  `status`              ENUM('draft','published','inactive') NOT NULL DEFAULT 'draft',
  `published_at`        DATETIME NULL,
  `created_by_admin_id` INT UNSIGNED NULL,
  `created_at`          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_blog_posts_slug` (`slug`),
  KEY `idx_bp_status_published` (`status`, `published_at`),
  KEY `idx_bp_views`  (`views`),
  KEY `idx_bp_admin`  (`created_by_admin_id`),
  FULLTEXT KEY `ft_blog_search` (`title`, `excerpt`, `content`),
  CONSTRAINT `fk_bp_admin`
    FOREIGN KEY (`created_by_admin_id`) REFERENCES `users` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 16. HERO SLIDES
CREATE TABLE `hero_slides` (
  `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `title`         VARCHAR(190) NOT NULL,
  `subtitle`      VARCHAR(500) NULL,
  `image`         VARCHAR(255) NOT NULL,
  `button_text`   VARCHAR(80)  NULL,
  `button_link`   VARCHAR(255) NULL,
  `display_order` INT UNSIGNED NOT NULL DEFAULT 0,
  `status`        ENUM('active','inactive') NOT NULL DEFAULT 'active',
  `created_at`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_hs_status` (`status`),
  KEY `idx_hs_order`  (`display_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 17. OTP ATTEMPTS
CREATE TABLE `otp_attempts` (
  `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`         INT UNSIGNED NULL COMMENT 'Required for change_phone',
  `challenge_id`    CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `phone`           VARCHAR(16) NOT NULL COMMENT 'Normalized E.164',
  `ip_address`      VARCHAR(45) NULL,
  `otp_hash`        VARCHAR(255) NOT NULL,
  `purpose`         ENUM('login','register','change_phone') NOT NULL DEFAULT 'login',
  `send_status`     ENUM('pending','sent','failed') NOT NULL DEFAULT 'pending',
  `verify_attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `is_verified`     TINYINT(1) NOT NULL DEFAULT 0,
  `expires_at`      DATETIME NOT NULL,
  `verified_at`     DATETIME NULL,
  `created_at`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_otp_challenge` (`challenge_id`),
  KEY `idx_otp_phone_created` (`phone`, `created_at`),
  KEY `idx_otp_ip_created` (`ip_address`, `created_at`),
  KEY `idx_otp_user` (`user_id`),
  KEY `idx_otp_expires` (`expires_at`),
  KEY `idx_otp_verified` (`is_verified`),
  CONSTRAINT `fk_otp_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
