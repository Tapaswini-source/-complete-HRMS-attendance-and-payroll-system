-- Verdant HRMS Upgrade: Remove Bank Details, Add Configurable GST Support & Admin-Only Salary Payment Emails
-- Preserves all existing employees, attendance, leaves, payrolls, payslips, and historical records.

SET NAMES utf8mb4;
SET @db := DATABASE();

-- 1. Safely drop foreign key and bank-related columns from salary_payments while preserving payment history
SET @fk_exists := (
  SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
  WHERE CONSTRAINT_SCHEMA = @db AND TABLE_NAME = 'salary_payments' AND CONSTRAINT_NAME = 'fk_sp_bank' AND CONSTRAINT_TYPE = 'FOREIGN KEY'
);
SET @sql_stmt := IF(@fk_exists > 0, 'ALTER TABLE salary_payments DROP FOREIGN KEY fk_sp_bank', 'SELECT 1');
PREPARE s1 FROM @sql_stmt; EXECUTE s1; DEALLOCATE PREPARE s1;

SET @col_sp_bank := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'salary_payments' AND COLUMN_NAME = 'bank_detail_id'
);
SET @sql_stmt := IF(@col_sp_bank > 0, 'ALTER TABLE salary_payments DROP COLUMN bank_detail_id, DROP COLUMN bank_name_snapshot, DROP COLUMN masked_account_snapshot, DROP COLUMN ifsc_snapshot', 'SELECT 1');
PREPARE s2 FROM @sql_stmt; EXECUTE s2; DEALLOCATE PREPARE s2;

SET @col_pr_bank := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'payment_receipts' AND COLUMN_NAME = 'bank_name_snapshot'
);
SET @sql_stmt := IF(@col_pr_bank > 0, 'ALTER TABLE payment_receipts DROP COLUMN bank_name_snapshot, DROP COLUMN masked_account_snapshot, DROP COLUMN ifsc_snapshot', 'SELECT 1');
PREPARE s3 FROM @sql_stmt; EXECUTE s3; DEALLOCATE PREPARE s3;

-- 2. Remove employee_bank_details table completely
DROP TABLE IF EXISTS `employee_bank_details`;

-- 3. Add Administrator-Configurable GST Settings to company_settings (Default GST rate = 0%, disabled by default)
SET @col_cs_gst := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'company_settings' AND COLUMN_NAME = 'gst_enabled'
);
SET @sql_stmt := IF(@col_cs_gst = 0,
  "ALTER TABLE company_settings
    ADD COLUMN gst_enabled TINYINT(1) NOT NULL DEFAULT 0 AFTER half_day_hours,
    ADD COLUMN gst_taxable_item VARCHAR(150) DEFAULT NULL AFTER gst_enabled,
    ADD COLUMN gst_rate DECIMAL(5,2) NOT NULL DEFAULT 0.00 AFTER gst_taxable_item,
    ADD COLUMN gst_taxable_base ENUM('none','custom_fixed','allowances','bonus','overtime') NOT NULL DEFAULT 'none' AFTER gst_rate,
    ADD COLUMN gst_custom_base_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER gst_taxable_base,
    ADD COLUMN gst_policy_note VARCHAR(255) DEFAULT 'Default 0% - GST is applied only to explicitly configured legally taxable items and never deducted from employee net salary.' AFTER gst_custom_base_amount",
  'SELECT 1'
);
PREPARE s4 FROM @sql_stmt; EXECUTE s4; DEALLOCATE PREPARE s4;

-- 4. Add GST snapshot columns to payroll, payslips, and payment_receipts
SET @col_p_gst := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'payroll' AND COLUMN_NAME = 'gst_amount'
);
SET @sql_stmt := IF(@col_p_gst = 0,
  'ALTER TABLE payroll
    ADD COLUMN gst_enabled_snapshot TINYINT(1) NOT NULL DEFAULT 0 AFTER net_salary,
    ADD COLUMN gst_taxable_item VARCHAR(150) DEFAULT NULL AFTER gst_enabled_snapshot,
    ADD COLUMN gst_taxable_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER gst_taxable_item,
    ADD COLUMN gst_rate DECIMAL(5,2) NOT NULL DEFAULT 0.00 AFTER gst_taxable_amount,
    ADD COLUMN gst_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER gst_rate,
    ADD COLUMN gst_policy_note VARCHAR(255) DEFAULT NULL AFTER gst_amount',
  'SELECT 1'
);
PREPARE s5 FROM @sql_stmt; EXECUTE s5; DEALLOCATE PREPARE s5;

SET @col_ps_gst := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'payslips' AND COLUMN_NAME = 'gst_amount'
);
SET @sql_stmt := IF(@col_ps_gst = 0,
  'ALTER TABLE payslips
    ADD COLUMN gst_enabled_snapshot TINYINT(1) NOT NULL DEFAULT 0 AFTER net_salary,
    ADD COLUMN gst_taxable_item VARCHAR(150) DEFAULT NULL AFTER gst_enabled_snapshot,
    ADD COLUMN gst_taxable_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER gst_taxable_item,
    ADD COLUMN gst_rate DECIMAL(5,2) NOT NULL DEFAULT 0.00 AFTER gst_taxable_amount,
    ADD COLUMN gst_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER gst_rate,
    ADD COLUMN gst_policy_note VARCHAR(255) DEFAULT NULL AFTER gst_amount',
  'SELECT 1'
);
PREPARE s6 FROM @sql_stmt; EXECUTE s6; DEALLOCATE PREPARE s6;

SET @col_pr_gst := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'payment_receipts' AND COLUMN_NAME = 'gst_amount'
);
SET @sql_stmt := IF(@col_pr_gst = 0,
  'ALTER TABLE payment_receipts
    ADD COLUMN gst_taxable_item VARCHAR(150) DEFAULT NULL AFTER net_salary_paid,
    ADD COLUMN gst_taxable_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER gst_taxable_item,
    ADD COLUMN gst_rate DECIMAL(5,2) NOT NULL DEFAULT 0.00 AFTER gst_taxable_amount,
    ADD COLUMN gst_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER gst_rate',
  'SELECT 1'
);
PREPARE s7 FROM @sql_stmt; EXECUTE s7; DEALLOCATE PREPARE s7;

-- 5. Admin-only Salary Payment Email Management Log table
CREATE TABLE IF NOT EXISTS `salary_payment_emails` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `payroll_id` INT UNSIGNED NOT NULL,
  `employee_id` INT UNSIGNED NOT NULL,
  `recipient_email` VARCHAR(190) NOT NULL,
  `subject` VARCHAR(255) NOT NULL,
  `body_text` MEDIUMTEXT NOT NULL,
  `payment_date` DATE NOT NULL,
  `payment_method` ENUM('NEFT','RTGS','IMPS','UPI','Bank Transfer','Other') NOT NULL DEFAULT 'NEFT',
  `transaction_reference` VARCHAR(120) DEFAULT NULL,
  `payment_status` ENUM('Pending','Processing','Paid','Failed') NOT NULL DEFAULT 'Pending',
  `payment_remarks` TEXT DEFAULT NULL,
  `delivery_status` ENUM('Sent','Failed') NOT NULL,
  `error_message` TEXT DEFAULT NULL,
  `retry_of_id` INT UNSIGNED DEFAULT NULL,
  `retry_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `request_token` VARCHAR(64) DEFAULT NULL,
  `sent_by` INT UNSIGNED NOT NULL,
  `sent_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_spe_request_token` (`request_token`),
  KEY `idx_spe_payroll_status` (`payroll_id`, `delivery_status`),
  KEY `idx_spe_employee_sent` (`employee_id`, `sent_at`),
  CONSTRAINT `fk_spe_payroll` FOREIGN KEY (`payroll_id`) REFERENCES `payroll` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_spe_employee` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_spe_sender` FOREIGN KEY (`sent_by`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
