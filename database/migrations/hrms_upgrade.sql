-- ============================================================================
-- Verdant HRMS Upgrade Migration Script (Non-Destructive / Idempotent)
-- Preserves all existing users, employees, attendance, leaves, payroll & payslips
-- ============================================================================

USE `hrms_db`;

-- 1. Upgrade attendance table (late & early departure tracking + On Leave status)
ALTER TABLE `attendance`
  ADD COLUMN IF NOT EXISTS `early_departure_minutes` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `working_hours`,
  ADD COLUMN IF NOT EXISTS `late_minutes` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `early_departure_minutes`,
  MODIFY COLUMN `status` ENUM('Present','Absent','Late','Half-day','On Leave') NOT NULL DEFAULT 'Present';

-- 2. Upgrade audit_logs table for structured previous/new value tracking
ALTER TABLE `audit_logs`
  ADD COLUMN IF NOT EXISTS `previous_value` TEXT DEFAULT NULL AFTER `details`,
  ADD COLUMN IF NOT EXISTS `new_value` TEXT DEFAULT NULL AFTER `previous_value`;

-- 3. Create attendance_corrections table
CREATE TABLE IF NOT EXISTS `attendance_corrections` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `attendance_id` INT UNSIGNED DEFAULT NULL,
  `employee_id` INT UNSIGNED NOT NULL,
  `request_type` ENUM('admin_correction','employee_request') NOT NULL DEFAULT 'admin_correction',
  `attendance_date` DATE NOT NULL,
  `previous_check_in` DATETIME DEFAULT NULL,
  `previous_check_out` DATETIME DEFAULT NULL,
  `previous_status` VARCHAR(30) DEFAULT NULL,
  `previous_remarks` TEXT DEFAULT NULL,
  `new_check_in` DATETIME DEFAULT NULL,
  `new_check_out` DATETIME DEFAULT NULL,
  `new_status` VARCHAR(30) DEFAULT NULL,
  `new_remarks` TEXT DEFAULT NULL,
  `reason` TEXT NOT NULL,
  `status` ENUM('Pending','Approved','Rejected','Applied') NOT NULL DEFAULT 'Applied',
  `requested_by` INT UNSIGNED DEFAULT NULL,
  `corrected_by` INT UNSIGNED DEFAULT NULL,
  `reviewed_at` DATETIME DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_ac_employee_date` (`employee_id`, `attendance_date`),
  KEY `idx_ac_status` (`status`),
  KEY `idx_ac_attendance` (`attendance_id`),
  CONSTRAINT `fk_ac_attendance` FOREIGN KEY (`attendance_id`) REFERENCES `attendance` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ac_employee` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ac_requester` FOREIGN KEY (`requested_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_ac_corrector` FOREIGN KEY (`corrected_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Upgrade payroll table with granular Indian payroll earnings, deductions, policy version & payment reference
ALTER TABLE `payroll`
  ADD COLUMN IF NOT EXISTS `hra_allowance` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `basic_salary`,
  ADD COLUMN IF NOT EXISTS `travel_allowance` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `hra_allowance`,
  ADD COLUMN IF NOT EXISTS `medical_allowance` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `travel_allowance`,
  ADD COLUMN IF NOT EXISTS `other_allowances` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `medical_allowance`,
  ADD COLUMN IF NOT EXISTS `overtime_hours` DECIMAL(6,2) NOT NULL DEFAULT 0.00 AFTER `bonus`,
  ADD COLUMN IF NOT EXISTS `overtime_pay` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `overtime_hours`,
  ADD COLUMN IF NOT EXISTS `provident_fund` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `tax_deduction`,
  ADD COLUMN IF NOT EXISTS `professional_tax` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `provident_fund`,
  ADD COLUMN IF NOT EXISTS `employee_approved_deductions` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `professional_tax`,
  ADD COLUMN IF NOT EXISTS `half_days` DECIMAL(5,1) NOT NULL DEFAULT 0.0 AFTER `absent_days`,
  ADD COLUMN IF NOT EXISTS `approved_leave_days` DECIMAL(5,1) NOT NULL DEFAULT 0.0 AFTER `present_days`,
  ADD COLUMN IF NOT EXISTS `tax_policy_version` VARCHAR(50) DEFAULT NULL AFTER `policy_snapshot_json`,
  ADD COLUMN IF NOT EXISTS `payment_reference` VARCHAR(100) DEFAULT NULL AFTER `payment_date`,
  ADD COLUMN IF NOT EXISTS `finalized_at` DATETIME DEFAULT NULL AFTER `generated_by`,
  ADD COLUMN IF NOT EXISTS `finalized_by` INT UNSIGNED DEFAULT NULL AFTER `finalized_at`;

UPDATE `payroll`
SET `other_allowances` = `allowances`
WHERE `allowances` > 0
  AND `hra_allowance` = 0
  AND `travel_allowance` = 0
  AND `medical_allowance` = 0
  AND `other_allowances` = 0;

UPDATE `payroll`
SET `finalized_at` = `created_at`,
    `finalized_by` = `generated_by`
WHERE `status` IN ('Finalized','Paid')
  AND `finalized_at` IS NULL;

-- 5. Upgrade payslips snapshot table
ALTER TABLE `payslips`
  ADD COLUMN IF NOT EXISTS `employee_email_snapshot` VARCHAR(150) DEFAULT NULL AFTER `designation_snapshot`,
  ADD COLUMN IF NOT EXISTS `hra_allowance` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `basic_salary`,
  ADD COLUMN IF NOT EXISTS `travel_allowance` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `hra_allowance`,
  ADD COLUMN IF NOT EXISTS `medical_allowance` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `travel_allowance`,
  ADD COLUMN IF NOT EXISTS `other_allowances` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `medical_allowance`,
  ADD COLUMN IF NOT EXISTS `overtime_pay` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `bonus`,
  ADD COLUMN IF NOT EXISTS `provident_fund` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `tax_deduction`,
  ADD COLUMN IF NOT EXISTS `professional_tax` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `provident_fund`,
  ADD COLUMN IF NOT EXISTS `employee_approved_deductions` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `professional_tax`,
  ADD COLUMN IF NOT EXISTS `payment_status_snapshot` VARCHAR(30) NOT NULL DEFAULT 'Finalized' AFTER `payment_date`,
  ADD COLUMN IF NOT EXISTS `payment_reference_snapshot` VARCHAR(100) DEFAULT NULL AFTER `payment_status_snapshot`,
  ADD COLUMN IF NOT EXISTS `tax_policy_version` VARCHAR(50) DEFAULT NULL AFTER `payment_reference_snapshot`;

UPDATE `payslips` ps
JOIN `employees` e ON e.id = ps.employee_id
JOIN `users` u ON u.id = e.user_id
JOIN `payroll` p ON p.id = ps.payroll_id
SET ps.employee_email_snapshot = COALESCE(ps.employee_email_snapshot, u.email),
    ps.other_allowances = CASE
        WHEN ps.allowances > 0 AND ps.hra_allowance = 0 AND ps.travel_allowance = 0 AND ps.medical_allowance = 0 AND ps.other_allowances = 0
        THEN ps.allowances ELSE ps.other_allowances END,
    ps.payment_status_snapshot = p.status;

-- 6. Configurable gender-neutral Indian income tax slab rules
CREATE TABLE IF NOT EXISTS `payroll_tax_rules` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `policy_version` VARCHAR(50) NOT NULL,
  `rule_name` VARCHAR(120) NOT NULL,
  `min_annual_income` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `max_annual_income` DECIMAL(14,2) DEFAULT NULL,
  `tax_rate_pct` DECIMAL(6,2) NOT NULL DEFAULT 0.00,
  `standard_deduction_annual` DECIMAL(12,2) NOT NULL DEFAULT 75000.00,
  `surcharge_cess_pct` DECIMAL(6,2) NOT NULL DEFAULT 4.00,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ptr_version_name` (`policy_version`, `rule_name`),
  KEY `idx_ptr_active` (`policy_version`, `is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `payroll_tax_rules`
(`policy_version`, `rule_name`, `min_annual_income`, `max_annual_income`, `tax_rate_pct`, `standard_deduction_annual`, `surcharge_cess_pct`, `is_active`)
VALUES
('IND-FY2026-V1', 'Slab 1: Exempt Band (0 - 4,00,000)', 0.00, 400000.00, 0.00, 75000.00, 4.00, 1),
('IND-FY2026-V1', 'Slab 2: 5% Band (4,00,001 - 8,00,000)', 400000.00, 800000.00, 5.00, 75000.00, 4.00, 1),
('IND-FY2026-V1', 'Slab 3: 10% Band (8,00,001 - 12,00,000)', 800000.00, 1200000.00, 10.00, 75000.00, 4.00, 1),
('IND-FY2026-V1', 'Slab 4: 15% Band (12,00,001 - 16,00,000)', 1200000.00, 1600000.00, 15.00, 75000.00, 4.00, 1),
('IND-FY2026-V1', 'Slab 5: 20% Band (16,00,001 - 20,00,000)', 1600000.00, 2000000.00, 20.00, 75000.00, 4.00, 1),
('IND-FY2026-V1', 'Slab 6: 25% Band (20,00,001 - 24,00,000)', 2000000.00, 2400000.00, 25.00, 75000.00, 4.00, 1),
('IND-FY2026-V1', 'Slab 7: 30% Band (Above 24,00,000)', 2400000.00, NULL, 30.00, 75000.00, 4.00, 1);

-- 7. Configurable statutory & employee-approved deductions (gender-neutral, no GST)
CREATE TABLE IF NOT EXISTS `payroll_deductions` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `deduction_code` VARCHAR(50) NOT NULL,
  `deduction_name` VARCHAR(120) NOT NULL,
  `category` ENUM('income_tax','statutory_contribution','employee_approved','other') NOT NULL DEFAULT 'other',
  `calculation_method` ENUM('percentage_basic','percentage_gross','fixed') NOT NULL DEFAULT 'percentage_basic',
  `rate_or_amount` DECIMAL(12,4) NOT NULL DEFAULT 0.0000,
  `monthly_threshold` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `max_cap` DECIMAL(12,2) DEFAULT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `description` TEXT DEFAULT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_pd_code` (`deduction_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `payroll_deductions`
(`deduction_code`, `deduction_name`, `category`, `calculation_method`, `rate_or_amount`, `monthly_threshold`, `max_cap`, `is_active`, `description`)
VALUES
('PF_EMP', 'Provident Fund (Employee Contribution)', 'statutory_contribution', 'percentage_basic', 12.0000, 0.00, 1800.00, 1, 'Configurable EPF employee contribution on Basic Salary (optional monthly cap).'),
('PROF_TAX', 'Professional Tax', 'statutory_contribution', 'fixed', 200.0000, 15000.00, 200.00, 1, 'State Professional Tax applied when monthly gross exceeds configured threshold.'),
('EMP_HEALTH', 'Employee-Approved Health Insurance', 'employee_approved', 'fixed', 0.0000, 0.00, NULL, 1, 'Optional employee-opted group medical top-up deduction.'),
('OTHER_CONF', 'Other Configurable Deduction', 'other', 'fixed', 0.0000, 0.00, NULL, 1, 'Configurable miscellaneous company deduction.');

-- 8. Payroll email delivery audit log
CREATE TABLE IF NOT EXISTS `payroll_email_logs` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `payslip_id` INT UNSIGNED NOT NULL,
  `payroll_id` INT UNSIGNED NOT NULL,
  `employee_id` INT UNSIGNED NOT NULL,
  `recipient_email` VARCHAR(150) NOT NULL,
  `subject` VARCHAR(255) NOT NULL,
  `delivery_status` ENUM('Sent','Failed') NOT NULL,
  `error_message` TEXT DEFAULT NULL,
  `sent_by` INT UNSIGNED DEFAULT NULL,
  `sent_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `retry_count` INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_pel_payslip_status` (`payslip_id`, `delivery_status`),
  KEY `idx_pel_employee` (`employee_id`),
  CONSTRAINT `fk_pel_payslip` FOREIGN KEY (`payslip_id`) REFERENCES `payslips` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pel_payroll` FOREIGN KEY (`payroll_id`) REFERENCES `payroll` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pel_employee` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pel_sender` FOREIGN KEY (`sent_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 9. Non-secret SMTP metadata on company_settings (password stays in config/mail.php or env)
ALTER TABLE `company_settings`
  ADD COLUMN IF NOT EXISTS `smtp_host` VARCHAR(150) NOT NULL DEFAULT 'smtp.gmail.com' AFTER `half_day_hours`,
  ADD COLUMN IF NOT EXISTS `smtp_port` SMALLINT UNSIGNED NOT NULL DEFAULT 587 AFTER `smtp_host`,
  ADD COLUMN IF NOT EXISTS `smtp_encryption` ENUM('tls','ssl','none') NOT NULL DEFAULT 'tls' AFTER `smtp_port`,
  ADD COLUMN IF NOT EXISTS `smtp_username` VARCHAR(150) DEFAULT NULL AFTER `smtp_encryption`,
  ADD COLUMN IF NOT EXISTS `smtp_from_email` VARCHAR(150) DEFAULT NULL AFTER `smtp_username`,
  ADD COLUMN IF NOT EXISTS `smtp_from_name` VARCHAR(150) NOT NULL DEFAULT 'HR Department - Verdant Technologies' AFTER `smtp_from_email`;

-- 10. Additional configurable payroll policy settings
INSERT IGNORE INTO `payroll_settings` (`setting_key`, `setting_label`, `setting_type`, `setting_value`, `description`, `is_active`) VALUES
('hra_allowance_pct', 'House Rent Allowance (% of Basic)', 'percentage', 40.0000, 'Suggested HRA percentage of Basic Salary.', 1),
('travel_allowance_fixed', 'Travel Allowance (Fixed Monthly)', 'fixed', 200.0000, 'Default monthly conveyance / travel allowance.', 1),
('medical_allowance_fixed', 'Medical Allowance (Fixed Monthly)', 'fixed', 150.0000, 'Default monthly medical allowance.', 1),
('other_allowance_pct', 'Other Allowances (% of Basic)', 'percentage', 0.0000, 'Optional extra allowance percentage of Basic Salary.', 1),
('overtime_hourly_multiplier', 'Overtime Hourly Multiplier', 'percentage', 1.5000, 'Multiplier applied to hourly basic rate for approved overtime hours.', 1),
('use_slab_income_tax', 'Use Progressive Indian Tax Slabs (1=Slabs, 0=Flat %)', 'boolean', 1.0000, '1 = compute monthly TDS from active payroll_tax_rules slabs; 0 = use flat tax_rate_pct.', 1);
