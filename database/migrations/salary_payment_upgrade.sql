-- ============================================================================
-- Verdant HRMS – Salary Payment, Bank Details, HR Role & Self-Attendance Upgrade
-- Non-destructive / Idempotent Migration (Preserves all existing data)
-- ============================================================================

USE `hrms_db`;

-- 1. Support HR role & granular HR permissions on users
ALTER TABLE `users`
  MODIFY COLUMN `role` ENUM('admin','hr','manager','employee') NOT NULL DEFAULT 'employee',
  ADD COLUMN IF NOT EXISTS `hr_permissions` TEXT DEFAULT NULL AFTER `role`;

-- 2. Secure persistent Remember Me tokens
CREATE TABLE IF NOT EXISTS `user_remember_tokens` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` INT UNSIGNED NOT NULL,
  `selector` CHAR(24) NOT NULL,
  `validator_hash` CHAR(64) NOT NULL,
  `expires_at` DATETIME NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_urt_selector` (`selector`),
  KEY `idx_urt_user` (`user_id`),
  KEY `idx_urt_expires` (`expires_at`),
  CONSTRAINT `fk_urt_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Link user_id on attendance as well (supporting Admin, HR, Manager, Employee self-attendance)
ALTER TABLE `attendance`
  ADD COLUMN IF NOT EXISTS `user_id` INT UNSIGNED DEFAULT NULL AFTER `employee_id`,
  ADD KEY IF NOT EXISTS `idx_attendance_user_date` (`user_id`, `attendance_date`);

UPDATE `attendance` a
JOIN `employees` e ON e.id = a.employee_id
SET a.user_id = e.user_id
WHERE a.user_id IS NULL;

-- 4. Employee & Manager Bank Account Details (encrypted at rest + masked display + approval workflow)
CREATE TABLE IF NOT EXISTS `employee_bank_details` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `employee_id` INT UNSIGNED NOT NULL,
  `account_holder_name` VARCHAR(150) NOT NULL,
  `bank_name` VARCHAR(150) NOT NULL,
  `account_number_encrypted` TEXT NOT NULL,
  `account_number_last4` CHAR(4) NOT NULL,
  `ifsc_code` VARCHAR(11) NOT NULL,
  `branch_name` VARCHAR(150) NOT NULL,
  `account_type` ENUM('Savings','Current') NOT NULL DEFAULT 'Savings',
  `approval_status` ENUM('Pending','Approved','Rejected') NOT NULL DEFAULT 'Pending',
  `rejection_reason` TEXT DEFAULT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `verified_by` INT UNSIGNED DEFAULT NULL,
  `verified_at` DATETIME DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ebd_employee` (`employee_id`),
  KEY `idx_ebd_status` (`approval_status`, `is_active`),
  CONSTRAINT `fk_ebd_employee` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ebd_verifier` FOREIGN KEY (`verified_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Salary Payments table (one payment record per payroll, unique receipt number)
CREATE TABLE IF NOT EXISTS `salary_payments` (
  `payment_id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `payroll_id` INT UNSIGNED NOT NULL,
  `employee_id` INT UNSIGNED NOT NULL,
  `bank_detail_id` INT UNSIGNED DEFAULT NULL,
  `payment_receipt_number` VARCHAR(40) NOT NULL,
  `amount` DECIMAL(12,2) NOT NULL,
  `payment_date` DATE NOT NULL,
  `payment_method` ENUM('NEFT','RTGS','IMPS','UPI','Bank Transfer','Other') NOT NULL DEFAULT 'NEFT',
  `transaction_reference` VARCHAR(100) DEFAULT NULL,
  `payment_status` ENUM('Pending','Processing','Paid','Failed') NOT NULL DEFAULT 'Pending',
  `payment_remarks` TEXT DEFAULT NULL,
  `bank_name_snapshot` VARCHAR(150) DEFAULT NULL,
  `masked_account_snapshot` VARCHAR(30) DEFAULT NULL,
  `ifsc_snapshot` VARCHAR(11) DEFAULT NULL,
  `processed_by` INT UNSIGNED DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`payment_id`),
  UNIQUE KEY `uq_sp_payroll` (`payroll_id`),
  UNIQUE KEY `uq_sp_receipt_num` (`payment_receipt_number`),
  KEY `idx_sp_employee_status` (`employee_id`, `payment_status`),
  KEY `idx_sp_payment_date` (`payment_date`),
  CONSTRAINT `fk_sp_payroll` FOREIGN KEY (`payroll_id`) REFERENCES `payroll` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_sp_employee` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_sp_bank` FOREIGN KEY (`bank_detail_id`) REFERENCES `employee_bank_details` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_sp_processor` FOREIGN KEY (`processed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. Immutable Payment Receipts table
CREATE TABLE IF NOT EXISTS `payment_receipts` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `payment_id` INT UNSIGNED NOT NULL,
  `payroll_id` INT UNSIGNED NOT NULL,
  `employee_id` INT UNSIGNED NOT NULL,
  `receipt_number` VARCHAR(40) NOT NULL,
  `company_name_snapshot` VARCHAR(150) NOT NULL,
  `company_address_snapshot` TEXT DEFAULT NULL,
  `company_contact_snapshot` VARCHAR(200) DEFAULT NULL,
  `employee_name_snapshot` VARCHAR(150) NOT NULL,
  `employee_code_snapshot` VARCHAR(30) NOT NULL,
  `department_snapshot` VARCHAR(100) DEFAULT NULL,
  `designation_snapshot` VARCHAR(100) DEFAULT NULL,
  `email_snapshot` VARCHAR(150) DEFAULT NULL,
  `bank_name_snapshot` VARCHAR(150) DEFAULT NULL,
  `masked_account_snapshot` VARCHAR(30) DEFAULT NULL,
  `ifsc_snapshot` VARCHAR(11) DEFAULT NULL,
  `payroll_month` TINYINT UNSIGNED NOT NULL,
  `payroll_year` SMALLINT UNSIGNED NOT NULL,
  `payment_date` DATE NOT NULL,
  `payment_method` VARCHAR(30) NOT NULL,
  `transaction_reference` VARCHAR(100) DEFAULT NULL,
  `payment_status` VARCHAR(30) NOT NULL,
  `basic_salary` DECIMAL(12,2) NOT NULL,
  `allowances` DECIMAL(12,2) NOT NULL,
  `bonus` DECIMAL(12,2) NOT NULL,
  `overtime_pay` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `gross_salary` DECIMAL(12,2) NOT NULL,
  `income_tax` DECIMAL(12,2) NOT NULL,
  `other_deductions` DECIMAL(12,2) NOT NULL,
  `total_deductions` DECIMAL(12,2) NOT NULL,
  `net_salary_paid` DECIMAL(12,2) NOT NULL,
  `generated_by` INT UNSIGNED DEFAULT NULL,
  `generated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_pr_payment` (`payment_id`),
  UNIQUE KEY `uq_pr_payroll` (`payroll_id`),
  UNIQUE KEY `uq_pr_receipt_num` (`receipt_number`),
  KEY `idx_pr_employee` (`employee_id`, `payroll_year`, `payroll_month`),
  CONSTRAINT `fk_pr_payment` FOREIGN KEY (`payment_id`) REFERENCES `salary_payments` (`payment_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pr_payroll` FOREIGN KEY (`payroll_id`) REFERENCES `payroll` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pr_employee` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pr_generator` FOREIGN KEY (`generated_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
