-- Schema-only projection of CRM docs/database/schema_key_tables.txt (commit pinned in manifest).
-- users.is_active defaults to 0 intentionally in staging; no production data.
CREATE TABLE `roles` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(50) NOT NULL,
  `display_name` varchar(100) NOT NULL,
  `description` text DEFAULT NULL,
  `permissions` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`permissions`)),
  `is_active` tinyint(1) DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `users` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `employee_code` varchar(20) NOT NULL,
  `username` varchar(50) NOT NULL,
  `email` varchar(100) NOT NULL,
  `line_user_id` varchar(64) DEFAULT NULL,
  `line_display_name` varchar(255) DEFAULT NULL,
  `line_picture_url` varchar(500) DEFAULT NULL,
  `password` varchar(255) NOT NULL,
  `role_id` int(11) NOT NULL,
  `title` enum('นาย','นาง','นางสาว','Mr.','Mrs.','Ms.') DEFAULT 'นาย',
  `first_name_th` varchar(100) NOT NULL,
  `last_name_th` varchar(100) NOT NULL,
  `first_name_en` varchar(100) DEFAULT NULL,
  `last_name_en` varchar(100) DEFAULT NULL,
  `phone` varchar(20) DEFAULT NULL,
  `department` enum('ขาย','สินเชื่อ','รีโนเวท','บัญชี','กฎหมาย','IT','บริหาร','อื่นๆ') DEFAULT NULL,
  `position` varchar(100) DEFAULT NULL,
  `hire_date` date DEFAULT NULL,
  `is_active` tinyint(1) DEFAULT 0,
  `last_login` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `google_access_token` text DEFAULT NULL,
  `google_refresh_token` text DEFAULT NULL,
  `google_token_expires` datetime DEFAULT NULL,
  `email_created` tinyint(1) DEFAULT 0 COMMENT 'อีเมล @tp-asset.com ถูกสร้างแล้วหรือไม่',
  `email_created_at` datetime DEFAULT NULL COMMENT 'วันที่สร้างอีเมล',
  PRIMARY KEY (`id`),
  UNIQUE KEY `employee_code` (`employee_code`),
  UNIQUE KEY `username` (`username`),
  UNIQUE KEY `email` (`email`),
  UNIQUE KEY `idx_users_line_user_id` (`line_user_id`),
  KEY `idx_username` (`username`),
  KEY `idx_role_department` (`role_id`,`department`),
  CONSTRAINT `users_ibfk_1` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `system_settings` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `setting_key` varchar(100) NOT NULL,
  `setting_value` text DEFAULT NULL,
  `category` varchar(50) DEFAULT 'ทั่วไป',
  `description` text DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `setting_key` (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
ALTER TABLE users
  ADD COLUMN IF NOT EXISTS account_type VARCHAR(20) NOT NULL DEFAULT 'PERSON' AFTER is_active,
  ADD COLUMN IF NOT EXISTS is_employee TINYINT(1) NOT NULL DEFAULT 1 AFTER account_type,
  ADD COLUMN IF NOT EXISTS is_test_account TINYINT(1) NOT NULL DEFAULT 0 AFTER is_employee;
CREATE INDEX IF NOT EXISTS idx_users_account_classification
  ON users (account_type, is_employee, is_test_account, is_active);
