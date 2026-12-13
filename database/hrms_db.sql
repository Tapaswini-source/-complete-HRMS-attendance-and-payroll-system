-- ============================================================================
-- Forest Luxe HRMS, Attendance & Payroll Management System
-- Database Schema & Sample Data (MariaDB / MySQL InnoDB)
-- ============================================================================

SET NAMES utf8mb4;
SET time_zone = '+00:00';
SET FOREIGN_KEY_CHECKS = 0;

CREATE DATABASE IF NOT EXISTS `hrms_db`
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE `hrms_db`;

DROP TABLE IF EXISTS `audit_logs`;
DROP TABLE IF EXISTS `notifications`;
DROP TABLE IF EXISTS `payslips`;
DROP TABLE IF EXISTS `payroll`;
DROP TABLE IF EXISTS `payroll_settings`;
DROP TABLE IF EXISTS `leave_approvals`;
DROP TABLE IF EXISTS `leave_requests`;
DROP TABLE IF EXISTS `leave_types`;
DROP TABLE IF EXISTS `attendance`;
DROP TABLE IF EXISTS `employee_shifts`;
DROP TABLE IF EXISTS `shifts`;
DROP TABLE IF EXISTS `employees`;
DROP TABLE IF EXISTS `departments`;
DROP TABLE IF EXISTS `users`;
DROP TABLE IF EXISTS `company_settings`;

CREATE TABLE `company_settings` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_name` VARCHAR(150) NOT NULL DEFAULT 'Verdant Luxe Enterprises',
  `company_email` VARCHAR(150) DEFAULT NULL,
  `company_phone` VARCHAR(40) DEFAULT NULL,
  `company_address` TEXT DEFAULT NULL,
  `company_logo` VARCHAR(255) DEFAULT 'assets/images/logo.svg',
  `timezone` VARCHAR(64) NOT NULL DEFAULT 'Asia/Kolkata',
  `currency_symbol` VARCHAR(10) NOT NULL DEFAULT '$',
  `currency_code` VARCHAR(10) NOT NULL DEFAULT 'USD',
  `work_hours_per_day` DECIMAL(4,2) NOT NULL DEFAULT 8.00,
  `half_day_hours` DECIMAL(4,2) NOT NULL DEFAULT 4.00,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `users` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `email` VARCHAR(150) NOT NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `role` ENUM('admin','manager','employee') NOT NULL DEFAULT 'employee',
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `reset_token_hash` VARCHAR(64) DEFAULT NULL,
  `reset_token_expires_at` DATETIME DEFAULT NULL,
  `last_login_at` DATETIME DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_users_email` (`email`),
  KEY `idx_users_role_active` (`role`, `is_active`),
  KEY `idx_users_reset_token` (`reset_token_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `departments` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(100) NOT NULL,
  `description` TEXT DEFAULT NULL,
  `head_employee_id` INT UNSIGNED DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_departments_name` (`name`),
  KEY `idx_departments_head` (`head_employee_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `employees` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` INT UNSIGNED NOT NULL,
  `employee_code` VARCHAR(30) NOT NULL,
  `full_name` VARCHAR(150) NOT NULL,
  `phone` VARCHAR(30) DEFAULT NULL,
  `gender` ENUM('Male','Female','Other','Prefer not to say') DEFAULT NULL,
  `date_of_birth` DATE DEFAULT NULL,
  `address` TEXT DEFAULT NULL,
  `department_id` INT UNSIGNED DEFAULT NULL,
  `designation` VARCHAR(100) DEFAULT NULL,
  `joining_date` DATE NOT NULL,
  `employment_status` ENUM('Active','On Leave','Inactive','Terminated') NOT NULL DEFAULT 'Active',
  `manager_id` INT UNSIGNED DEFAULT NULL,
  `basic_salary` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_employees_user_id` (`user_id`),
  UNIQUE KEY `uq_employees_code` (`employee_code`),
  KEY `idx_employees_dept` (`department_id`),
  KEY `idx_employees_manager` (`manager_id`),
  KEY `idx_employees_status` (`employment_status`),
  KEY `idx_employees_name` (`full_name`),
  CONSTRAINT `fk_employees_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_employees_department` FOREIGN KEY (`department_id`) REFERENCES `departments` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_employees_manager` FOREIGN KEY (`manager_id`) REFERENCES `employees` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `departments`
  ADD CONSTRAINT `fk_departments_head` FOREIGN KEY (`head_employee_id`) REFERENCES `employees` (`id`) ON DELETE SET NULL;

CREATE TABLE `shifts` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(100) NOT NULL,
  `start_time` TIME NOT NULL,
  `end_time` TIME NOT NULL,
  `break_minutes` INT UNSIGNED NOT NULL DEFAULT 60,
  `grace_minutes` INT UNSIGNED NOT NULL DEFAULT 15,
  `is_overnight` TINYINT(1) NOT NULL DEFAULT 0,
  `description` TEXT DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_shifts_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `employee_shifts` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `employee_id` INT UNSIGNED NOT NULL,
  `shift_id` INT UNSIGNED NOT NULL,
  `effective_from` DATE NOT NULL,
  `effective_to` DATE DEFAULT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_emp_shifts_lookup` (`employee_id`, `is_active`, `effective_from`),
  KEY `idx_emp_shifts_shift` (`shift_id`),
  CONSTRAINT `fk_emp_shifts_employee` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_emp_shifts_shift` FOREIGN KEY (`shift_id`) REFERENCES `shifts` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `attendance` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `employee_id` INT UNSIGNED NOT NULL,
  `shift_id` INT UNSIGNED DEFAULT NULL,
  `attendance_date` DATE NOT NULL,
  `check_in_time` DATETIME DEFAULT NULL,
  `check_out_time` DATETIME DEFAULT NULL,
  `working_hours` DECIMAL(5,2) NOT NULL DEFAULT 0.00,
  `status` ENUM('Present','Absent','Late','Half-day') NOT NULL DEFAULT 'Present',
  `remarks` TEXT DEFAULT NULL,
  `corrected_by` INT UNSIGNED DEFAULT NULL,
  `corrected_at` DATETIME DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_attendance_emp_date` (`employee_id`, `attendance_date`),
  KEY `idx_attendance_date` (`attendance_date`),
  KEY `idx_attendance_status` (`status`),
  KEY `idx_attendance_shift` (`shift_id`),
  CONSTRAINT `fk_attendance_employee` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_attendance_shift` FOREIGN KEY (`shift_id`) REFERENCES `shifts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_attendance_corrector` FOREIGN KEY (`corrected_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `leave_types` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(80) NOT NULL,
  `annual_allowance` INT UNSIGNED NOT NULL DEFAULT 12,
  `is_paid` TINYINT(1) NOT NULL DEFAULT 1,
  `description` TEXT DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_leave_types_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `leave_requests` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `employee_id` INT UNSIGNED NOT NULL,
  `leave_type_id` INT UNSIGNED NOT NULL,
  `start_date` DATE NOT NULL,
  `end_date` DATE NOT NULL,
  `num_days` DECIMAL(5,1) NOT NULL,
  `reason` TEXT NOT NULL,
  `applied_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `manager_status` ENUM('Pending','Approved','Rejected','Skipped') NOT NULL DEFAULT 'Pending',
  `hr_status` ENUM('Pending','Approved','Rejected') NOT NULL DEFAULT 'Pending',
  `current_status` ENUM('Pending Manager','Pending HR','Approved','Rejected','Cancelled') NOT NULL DEFAULT 'Pending Manager',
  `rejection_reason` TEXT DEFAULT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_leave_emp_status` (`employee_id`, `current_status`),
  KEY `idx_leave_dates` (`start_date`, `end_date`),
  KEY `idx_leave_type` (`leave_type_id`),
  CONSTRAINT `fk_leave_employee` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_leave_type` FOREIGN KEY (`leave_type_id`) REFERENCES `leave_types` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `leave_approvals` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `leave_request_id` INT UNSIGNED NOT NULL,
  `approver_user_id` INT UNSIGNED NOT NULL,
  `approval_stage` ENUM('Manager','HR') NOT NULL,
  `decision` ENUM('Approved','Rejected') NOT NULL,
  `comments` TEXT DEFAULT NULL,
  `acted_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_leave_approval_stage` (`leave_request_id`, `approval_stage`),
  KEY `idx_leave_approver` (`approver_user_id`),
  CONSTRAINT `fk_approval_request` FOREIGN KEY (`leave_request_id`) REFERENCES `leave_requests` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_approval_user` FOREIGN KEY (`approver_user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `payroll_settings` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `setting_key` VARCHAR(100) NOT NULL,
  `setting_label` VARCHAR(150) NOT NULL,
  `setting_type` ENUM('percentage','fixed','boolean','integer') NOT NULL DEFAULT 'percentage',
  `setting_value` DECIMAL(12,4) NOT NULL DEFAULT 0.0000,
  `description` TEXT DEFAULT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_payroll_setting_key` (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `payroll` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `employee_id` INT UNSIGNED NOT NULL,
  `payroll_month` TINYINT UNSIGNED NOT NULL,
  `payroll_year` SMALLINT UNSIGNED NOT NULL,
  `basic_salary` DECIMAL(12,2) NOT NULL,
  `allowances` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `bonus` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `tax_deduction` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `other_deductions` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `unpaid_leave_days` DECIMAL(5,1) NOT NULL DEFAULT 0.0,
  `unpaid_leave_deduction` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `absent_days` DECIMAL(5,1) NOT NULL DEFAULT 0.0,
  `present_days` DECIMAL(5,1) NOT NULL DEFAULT 0.0,
  `gross_salary` DECIMAL(12,2) NOT NULL,
  `total_deductions` DECIMAL(12,2) NOT NULL,
  `net_salary` DECIMAL(12,2) NOT NULL,
  `policy_snapshot_json` TEXT DEFAULT NULL,
  `status` ENUM('Draft','Finalized','Paid') NOT NULL DEFAULT 'Finalized',
  `payment_date` DATE DEFAULT NULL,
  `generated_by` INT UNSIGNED DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_payroll_emp_period` (`employee_id`, `payroll_month`, `payroll_year`),
  KEY `idx_payroll_period` (`payroll_year`, `payroll_month`),
  KEY `idx_payroll_status` (`status`),
  CONSTRAINT `fk_payroll_employee` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_payroll_generator` FOREIGN KEY (`generated_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `payslips` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `payroll_id` INT UNSIGNED NOT NULL,
  `employee_id` INT UNSIGNED NOT NULL,
  `payslip_number` VARCHAR(40) NOT NULL,
  `employee_name_snapshot` VARCHAR(150) NOT NULL,
  `employee_code_snapshot` VARCHAR(30) NOT NULL,
  `department_snapshot` VARCHAR(100) DEFAULT NULL,
  `designation_snapshot` VARCHAR(100) DEFAULT NULL,
  `payroll_month` TINYINT UNSIGNED NOT NULL,
  `payroll_year` SMALLINT UNSIGNED NOT NULL,
  `basic_salary` DECIMAL(12,2) NOT NULL,
  `allowances` DECIMAL(12,2) NOT NULL,
  `bonus` DECIMAL(12,2) NOT NULL,
  `tax_deduction` DECIMAL(12,2) NOT NULL,
  `other_deductions` DECIMAL(12,2) NOT NULL,
  `unpaid_leave_deduction` DECIMAL(12,2) NOT NULL,
  `gross_salary` DECIMAL(12,2) NOT NULL,
  `total_deductions` DECIMAL(12,2) NOT NULL,
  `net_salary` DECIMAL(12,2) NOT NULL,
  `payment_date` DATE NOT NULL,
  `generated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_payslips_payroll` (`payroll_id`),
  UNIQUE KEY `uq_payslips_number` (`payslip_number`),
  KEY `idx_payslips_emp_period` (`employee_id`, `payroll_year`, `payroll_month`),
  CONSTRAINT `fk_payslips_payroll` FOREIGN KEY (`payroll_id`) REFERENCES `payroll` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_payslips_employee` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `notifications` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` INT UNSIGNED NOT NULL,
  `title` VARCHAR(150) NOT NULL,
  `message` TEXT NOT NULL,
  `link` VARCHAR(255) DEFAULT NULL,
  `is_read` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_notifications_user_read` (`user_id`, `is_read`),
  CONSTRAINT `fk_notifications_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `audit_logs` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` INT UNSIGNED DEFAULT NULL,
  `action` VARCHAR(100) NOT NULL,
  `entity_type` VARCHAR(60) NOT NULL,
  `entity_id` INT UNSIGNED DEFAULT NULL,
  `details` TEXT DEFAULT NULL,
  `ip_address` VARCHAR(45) DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_audit_entity` (`entity_type`, `entity_id`),
  KEY `idx_audit_created` (`created_at`),
  CONSTRAINT `fk_audit_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `company_settings`
(`id`, `company_name`, `company_email`, `company_phone`, `company_address`, `company_logo`, `timezone`, `currency_symbol`, `currency_code`, `work_hours_per_day`, `half_day_hours`)
VALUES
(1, 'Verdant Luxe Enterprises', 'hr@verdantluxe.com', '+1 (555) 234-8910', '450 Emerald Canopy Boulevard, Suite 400, Portland, OR', 'assets/images/logo.svg', 'Asia/Kolkata', '$', 'USD', 8.00, 4.00);

INSERT INTO `users` (`id`, `email`, `password_hash`, `role`, `is_active`, `last_login_at`) VALUES
(1, 'admin@verdantluxe.com', '$2y$10$VHesvYPiln2EfZWLgr.a1ucnD05eRGMfB52Ls6FNVo4jsc08jK0KS', 'admin', 1, NOW()),
(2, 'manager@verdantluxe.com', '$2y$10$pCxdS5i9h6J7JkTa2gf1Au8vUvDlBZ0NNNZRIi/PsSKZzsf9TABLK', 'manager', 1, NOW()),
(3, 'claire.vance@verdantluxe.com', '$2y$10$pCxdS5i9h6J7JkTa2gf1Au8vUvDlBZ0NNNZRIi/PsSKZzsf9TABLK', 'manager', 1, DATE_SUB(NOW(), INTERVAL 1 DAY)),
(4, 'employee@verdantluxe.com', '$2y$10$meamrC/LZB5Kx0chAZAi5eF4RWsvrrbTrsy7dqOCPJBsZAaWKGAai', 'employee', 1, NOW()),
(5, 'marcus.chen@verdantluxe.com', '$2y$10$meamrC/LZB5Kx0chAZAi5eF4RWsvrrbTrsy7dqOCPJBsZAaWKGAai', 'employee', 1, DATE_SUB(NOW(), INTERVAL 1 DAY)),
(6, 'sofia.laurent@verdantluxe.com', '$2y$10$meamrC/LZB5Kx0chAZAi5eF4RWsvrrbTrsy7dqOCPJBsZAaWKGAai', 'employee', 1, DATE_SUB(NOW(), INTERVAL 2 DAY)),
(7, 'daniel.okafor@verdantluxe.com', '$2y$10$meamrC/LZB5Kx0chAZAi5eF4RWsvrrbTrsy7dqOCPJBsZAaWKGAai', 'employee', 1, DATE_SUB(NOW(), INTERVAL 1 DAY)),
(8, 'priya.nair@verdantluxe.com', '$2y$10$meamrC/LZB5Kx0chAZAi5eF4RWsvrrbTrsy7dqOCPJBsZAaWKGAai', 'employee', 1, NOW());

INSERT INTO `departments` (`id`, `name`, `description`, `head_employee_id`) VALUES
(1, 'People & Operations', 'Human resources, talent governance, payroll administration, and workplace culture.', NULL),
(2, 'Engineering & Architecture', 'Platform architecture, software engineering, QA automation, and cloud infrastructure.', NULL),
(3, 'Finance & Advisory', 'Corporate accounting, financial compliance, treasury, and strategic forecasting.', NULL),
(4, 'Brand & Client Experience', 'Luxury client relations, design systems, and global brand partnerships.', NULL);

INSERT INTO `employees`
(`id`, `user_id`, `employee_code`, `full_name`, `phone`, `gender`, `date_of_birth`, `address`, `department_id`, `designation`, `joining_date`, `employment_status`, `manager_id`, `basic_salary`) VALUES
(1, 1, 'EMP-0001', 'Eleanor Sterling', '+1-555-0101', 'Female', '1986-04-12', '120 Cedar Ridge Ave, Portland, OR', 1, 'Chief HR Officer', '2022-01-10', 'Active', NULL, 9500.00),
(2, 2, 'EMP-0002', 'Julian Hawthorne', '+1-555-0102', 'Male', '1988-09-23', '84 Mossy Creek Rd, Portland, OR', 2, 'Engineering Manager', '2022-05-16', 'Active', 1, 8200.00),
(3, 3, 'EMP-0003', 'Claire Vance', '+1-555-0103', 'Female', '1990-02-18', '210 Alderwood Ln, Portland, OR', 4, 'Client Experience Lead', '2023-02-01', 'Active', 1, 7600.00),
(4, 4, 'EMP-0004', 'Aria Montgomery', '+1-555-0104', 'Female', '1994-07-09', '45 Fern Hollow St, Portland, OR', 2, 'Senior Full-Stack Developer', '2023-06-12', 'Active', 2, 6200.00),
(5, 5, 'EMP-0005', 'Marcus Chen', '+1-555-0105', 'Male', '1993-11-30', '312 Laurelhurst Way, Portland, OR', 2, 'Systems Reliability Engineer', '2023-09-18', 'Active', 2, 5900.00),
(6, 6, 'EMP-0006', 'Sofia Laurent', '+1-555-0106', 'Female', '1995-03-27', '78 Willamette Ter, Portland, OR', 4, 'Brand Strategist', '2024-03-04', 'Active', 3, 5200.00),
(7, 7, 'EMP-0007', 'Daniel Okafor', '+1-555-0107', 'Male', '1992-12-05', '509 Hawthorne Blvd, Portland, OR', 3, 'Financial Analyst', '2024-07-15', 'Active', 2, 5600.00),
(8, 8, 'EMP-0008', 'Priya Nair', '+1-555-0108', 'Female', '1996-05-21', '190 Magnolia Ct, Portland, OR', 1, 'People Operations Specialist', '2025-01-13', 'Active', 1, 4800.00);

UPDATE `departments` SET `head_employee_id` = 1 WHERE `id` = 1;
UPDATE `departments` SET `head_employee_id` = 2 WHERE `id` = 2;
UPDATE `departments` SET `head_employee_id` = 7 WHERE `id` = 3;
UPDATE `departments` SET `head_employee_id` = 3 WHERE `id` = 4;

INSERT INTO `shifts` (`id`, `name`, `start_time`, `end_time`, `break_minutes`, `grace_minutes`, `is_overnight`, `description`) VALUES
(1, 'Morning Shift', '09:00:00', '17:00:00', 60, 15, 0, 'Standard daytime shift from 9:00 AM to 5:00 PM with 60-minute lunch break.'),
(2, 'Evening Shift', '14:00:00', '22:00:00', 60, 15, 0, 'Afternoon to late-evening shift from 2:00 PM to 10:00 PM.'),
(3, 'Night Shift', '22:00:00', '06:00:00', 45, 15, 1, 'Overnight operations shift from 10:00 PM to 6:00 AM next day.');

INSERT INTO `employee_shifts` (`employee_id`, `shift_id`, `effective_from`, `is_active`) VALUES
(1, 1, '2024-01-01', 1),
(2, 1, '2024-01-01', 1),
(3, 1, '2024-01-01', 1),
(4, 1, '2024-01-01', 1),
(5, 3, '2024-06-01', 1),
(6, 2, '2024-06-01', 1),
(7, 1, '2024-07-15', 1),
(8, 1, '2025-01-13', 1);

INSERT INTO `attendance` (`employee_id`, `shift_id`, `attendance_date`, `check_in_time`, `check_out_time`, `working_hours`, `status`, `remarks`) VALUES
(1, 1, CURDATE(), CONCAT(CURDATE(), ' 08:52:00'), NULL, 0.00, 'Present', 'Checked in on time'),
(2, 1, CURDATE(), CONCAT(CURDATE(), ' 08:58:00'), NULL, 0.00, 'Present', 'Checked in on time'),
(3, 1, CURDATE(), CONCAT(CURDATE(), ' 09:24:00'), NULL, 0.00, 'Late', 'Arrived 24 mins after shift start'),
(8, 1, CURDATE(), CONCAT(CURDATE(), ' 08:55:00'), NULL, 0.00, 'Present', 'Checked in on time'),
(2, 1, DATE_SUB(CURDATE(), INTERVAL 1 DAY), CONCAT(DATE_SUB(CURDATE(), INTERVAL 1 DAY), ' 08:55:00'), CONCAT(DATE_SUB(CURDATE(), INTERVAL 1 DAY), ' 17:10:00'), 8.25, 'Present', NULL),
(4, 1, DATE_SUB(CURDATE(), INTERVAL 1 DAY), CONCAT(DATE_SUB(CURDATE(), INTERVAL 1 DAY), ' 09:02:00'), CONCAT(DATE_SUB(CURDATE(), INTERVAL 1 DAY), ' 17:15:00'), 8.22, 'Present', NULL),
(5, 3, DATE_SUB(CURDATE(), INTERVAL 1 DAY), CONCAT(DATE_SUB(CURDATE(), INTERVAL 1 DAY), ' 22:00:00'), CONCAT(CURDATE(), ' 06:10:00'), 8.17, 'Present', 'Overnight shift completed'),
(6, 2, DATE_SUB(CURDATE(), INTERVAL 1 DAY), CONCAT(DATE_SUB(CURDATE(), INTERVAL 1 DAY), ' 14:22:00'), CONCAT(DATE_SUB(CURDATE(), INTERVAL 1 DAY), ' 22:05:00'), 7.72, 'Late', NULL),
(7, 1, DATE_SUB(CURDATE(), INTERVAL 1 DAY), CONCAT(DATE_SUB(CURDATE(), INTERVAL 1 DAY), ' 09:05:00'), CONCAT(DATE_SUB(CURDATE(), INTERVAL 1 DAY), ' 13:15:00'), 4.17, 'Half-day', 'Afternoon personal appointment'),
(4, 1, DATE_SUB(CURDATE(), INTERVAL 2 DAY), CONCAT(DATE_SUB(CURDATE(), INTERVAL 2 DAY), ' 09:04:00'), CONCAT(DATE_SUB(CURDATE(), INTERVAL 2 DAY), ' 17:08:00'), 8.07, 'Present', NULL),
(5, 3, DATE_SUB(CURDATE(), INTERVAL 2 DAY), CONCAT(DATE_SUB(CURDATE(), INTERVAL 2 DAY), ' 21:55:00'), CONCAT(DATE_SUB(CURDATE(), INTERVAL 1 DAY), ' 06:00:00'), 8.08, 'Present', NULL),
(6, 2, DATE_SUB(CURDATE(), INTERVAL 2 DAY), CONCAT(DATE_SUB(CURDATE(), INTERVAL 2 DAY), ' 14:00:00'), CONCAT(DATE_SUB(CURDATE(), INTERVAL 2 DAY), ' 22:00:00'), 8.00, 'Present', NULL),
(7, 1, DATE_SUB(CURDATE(), INTERVAL 2 DAY), CONCAT(DATE_SUB(CURDATE(), INTERVAL 2 DAY), ' 08:59:00'), CONCAT(DATE_SUB(CURDATE(), INTERVAL 2 DAY), ' 17:02:00'), 8.05, 'Present', NULL),
(4, 1, DATE_SUB(CURDATE(), INTERVAL 3 DAY), CONCAT(DATE_SUB(CURDATE(), INTERVAL 3 DAY), ' 09:20:00'), CONCAT(DATE_SUB(CURDATE(), INTERVAL 3 DAY), ' 17:30:00'), 8.17, 'Late', NULL),
(5, 3, DATE_SUB(CURDATE(), INTERVAL 3 DAY), CONCAT(DATE_SUB(CURDATE(), INTERVAL 3 DAY), ' 22:05:00'), CONCAT(DATE_SUB(CURDATE(), INTERVAL 2 DAY), ' 06:05:00'), 8.00, 'Present', NULL),
(7, 1, DATE_SUB(CURDATE(), INTERVAL 3 DAY), NULL, NULL, 0.00, 'Absent', 'Unscheduled absence'),
(4, 1, DATE_SUB(CURDATE(), INTERVAL 4 DAY), CONCAT(DATE_SUB(CURDATE(), INTERVAL 4 DAY), ' 08:57:00'), CONCAT(DATE_SUB(CURDATE(), INTERVAL 4 DAY), ' 17:05:00'), 8.13, 'Present', NULL),
(6, 2, DATE_SUB(CURDATE(), INTERVAL 4 DAY), CONCAT(DATE_SUB(CURDATE(), INTERVAL 4 DAY), ' 14:03:00'), CONCAT(DATE_SUB(CURDATE(), INTERVAL 4 DAY), ' 22:04:00'), 8.02, 'Present', NULL);

INSERT INTO `leave_types` (`id`, `name`, `annual_allowance`, `is_paid`, `description`) VALUES
(1, 'Casual Leave', 12, 1, 'Short-notice personal or casual time off.'),
(2, 'Sick Leave', 10, 1, 'Medical recovery or health appointments.'),
(3, 'Earned Leave', 15, 1, 'Accrued annual vacation leave.'),
(4, 'Unpaid Leave', 30, 0, 'Leave without pay; deducted per configured payroll policy.');

INSERT INTO `leave_requests`
(`id`, `employee_id`, `leave_type_id`, `start_date`, `end_date`, `num_days`, `reason`, `applied_at`, `manager_status`, `hr_status`, `current_status`, `rejection_reason`) VALUES
(1, 5, 1, DATE_ADD(CURDATE(), INTERVAL 3 DAY), DATE_ADD(CURDATE(), INTERVAL 4 DAY), 2.0, 'Family travel out of town.', DATE_SUB(NOW(), INTERVAL 2 DAY), 'Pending', 'Pending', 'Pending Manager', NULL),
(2, 4, 3, DATE_ADD(CURDATE(), INTERVAL 10 DAY), DATE_ADD(CURDATE(), INTERVAL 12 DAY), 3.0, 'Annual winter break trip.', DATE_SUB(NOW(), INTERVAL 3 DAY), 'Approved', 'Pending', 'Pending HR', NULL),
(3, 6, 2, CURDATE(), CURDATE(), 1.0, 'Migraine and doctor consultation.', DATE_SUB(NOW(), INTERVAL 1 DAY), 'Approved', 'Approved', 'Approved', NULL),
(4, 7, 4, DATE_SUB(CURDATE(), INTERVAL 12 DAY), DATE_SUB(CURDATE(), INTERVAL 11 DAY), 2.0, 'Extended personal relocation tasks.', DATE_SUB(NOW(), INTERVAL 18 DAY), 'Approved', 'Approved', 'Approved', NULL);

INSERT INTO `leave_approvals` (`leave_request_id`, `approver_user_id`, `approval_stage`, `decision`, `comments`, `acted_at`) VALUES
(2, 2, 'Manager', 'Approved', 'Sprint schedule accommodates this vacation.', DATE_SUB(NOW(), INTERVAL 2 DAY)),
(3, 3, 'Manager', 'Approved', 'Approved; take care.', DATE_SUB(NOW(), INTERVAL 1 DAY)),
(3, 1, 'HR', 'Approved', 'Final HR clearance granted.', DATE_SUB(NOW(), INTERVAL 18 HOUR)),
(4, 2, 'Manager', 'Approved', 'Team coverage arranged.', DATE_SUB(NOW(), INTERVAL 16 DAY)),
(4, 1, 'HR', 'Approved', 'Approved as unpaid leave.', DATE_SUB(NOW(), INTERVAL 15 DAY));

INSERT INTO `payroll_settings` (`setting_key`, `setting_label`, `setting_type`, `setting_value`, `description`, `is_active`) VALUES
('default_allowance_pct', 'Default Allowance (% of Basic)', 'percentage', 10.0000, 'Suggested housing/commute allowance percentage prefilled during payroll calculation.', 1),
('tax_rate_pct', 'Default Income Tax Rate (%)', 'percentage', 5.0000, 'Configurable tax percentage applied to gross salary unless overridden by admin.', 1),
('other_deduction_fixed', 'Standard Other Deduction (Fixed)', 'fixed', 0.0000, 'Default fixed deduction (e.g., wellness or insurance contribution).', 1),
('working_days_per_month', 'Standard Working Days / Month', 'integer', 22.0000, 'Divisor used to calculate per-day salary for unpaid leave or absence deductions.', 1),
('deduct_unpaid_leave', 'Deduct Approved Unpaid Leave', 'boolean', 1.0000, '1 = deduct pro-rata basic salary for approved Unpaid Leave days; 0 = disabled.', 1),
('deduct_absent_days', 'Deduct Unrecorded/Absent Days', 'boolean', 1.0000, '1 = deduct pro-rata basic salary for Absent attendance rows; 0 = disabled.', 1),
('half_day_deduction_factor', 'Half-Day Deduction Factor', 'percentage', 0.5000, 'Fraction of daily salary deducted for Half-day attendance when deduction is enabled (0.5 = half day).', 1),
('late_penalty_threshold', 'Late Arrivals per 0.5 Day Deduction', 'integer', 0.0000, 'Number of Late statuses triggering 0.5-day deduction (0 = disabled).', 1);

INSERT INTO `payroll`
(`id`, `employee_id`, `payroll_month`, `payroll_year`, `basic_salary`, `allowances`, `bonus`, `tax_deduction`, `other_deductions`, `unpaid_leave_days`, `unpaid_leave_deduction`, `absent_days`, `present_days`, `gross_salary`, `total_deductions`, `net_salary`, `policy_snapshot_json`, `status`, `payment_date`, `generated_by`) VALUES
(1, 4, MONTH(DATE_SUB(CURDATE(), INTERVAL 2 MONTH)), YEAR(DATE_SUB(CURDATE(), INTERVAL 2 MONTH)), 6200.00, 620.00, 250.00, 353.50, 0.00, 0.0, 0.00, 0.0, 22.0, 7070.00, 353.50, 6716.50, '{"tax_rate_pct":5,"working_days_per_month":22}', 'Paid', LAST_DAY(DATE_SUB(CURDATE(), INTERVAL 2 MONTH)), 1),
(2, 4, MONTH(DATE_SUB(CURDATE(), INTERVAL 1 MONTH)), YEAR(DATE_SUB(CURDATE(), INTERVAL 1 MONTH)), 6200.00, 620.00, 0.00, 341.00, 50.00, 0.0, 0.00, 0.0, 22.0, 6820.00, 391.00, 6429.00, '{"tax_rate_pct":5,"working_days_per_month":22}', 'Paid', LAST_DAY(DATE_SUB(CURDATE(), INTERVAL 1 MONTH)), 1),
(3, 5, MONTH(DATE_SUB(CURDATE(), INTERVAL 1 MONTH)), YEAR(DATE_SUB(CURDATE(), INTERVAL 1 MONTH)), 5900.00, 590.00, 150.00, 332.00, 0.00, 0.0, 0.00, 0.0, 21.0, 6640.00, 332.00, 6308.00, '{"tax_rate_pct":5,"working_days_per_month":22}', 'Paid', LAST_DAY(DATE_SUB(CURDATE(), INTERVAL 1 MONTH)), 1),
(4, 6, MONTH(DATE_SUB(CURDATE(), INTERVAL 1 MONTH)), YEAR(DATE_SUB(CURDATE(), INTERVAL 1 MONTH)), 5200.00, 520.00, 0.00, 286.00, 0.00, 0.0, 0.00, 0.0, 22.0, 5720.00, 286.00, 5434.00, '{"tax_rate_pct":5,"working_days_per_month":22}', 'Paid', LAST_DAY(DATE_SUB(CURDATE(), INTERVAL 1 MONTH)), 1),
(5, 7, MONTH(DATE_SUB(CURDATE(), INTERVAL 1 MONTH)), YEAR(DATE_SUB(CURDATE(), INTERVAL 1 MONTH)), 5600.00, 560.00, 0.00, 308.00, 0.00, 0.0, 0.00, 0.0, 22.0, 6160.00, 308.00, 5852.00, '{"tax_rate_pct":5,"working_days_per_month":22}', 'Paid', LAST_DAY(DATE_SUB(CURDATE(), INTERVAL 1 MONTH)), 1);

INSERT INTO `payslips`
(`payroll_id`, `employee_id`, `payslip_number`, `employee_name_snapshot`, `employee_code_snapshot`, `department_snapshot`, `designation_snapshot`, `payroll_month`, `payroll_year`, `basic_salary`, `allowances`, `bonus`, `tax_deduction`, `other_deductions`, `unpaid_leave_deduction`, `gross_salary`, `total_deductions`, `net_salary`, `payment_date`) VALUES
(1, 4, CONCAT('PS-', DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 2 MONTH), '%Y%m'), '-0004'), 'Aria Montgomery', 'EMP-0004', 'Engineering & Architecture', 'Senior Full-Stack Developer', MONTH(DATE_SUB(CURDATE(), INTERVAL 2 MONTH)), YEAR(DATE_SUB(CURDATE(), INTERVAL 2 MONTH)), 6200.00, 620.00, 250.00, 353.50, 0.00, 0.00, 7070.00, 353.50, 6716.50, LAST_DAY(DATE_SUB(CURDATE(), INTERVAL 2 MONTH))),
(2, 4, CONCAT('PS-', DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 1 MONTH), '%Y%m'), '-0004'), 'Aria Montgomery', 'EMP-0004', 'Engineering & Architecture', 'Senior Full-Stack Developer', MONTH(DATE_SUB(CURDATE(), INTERVAL 1 MONTH)), YEAR(DATE_SUB(CURDATE(), INTERVAL 1 MONTH)), 6200.00, 620.00, 0.00, 341.00, 50.00, 0.00, 6820.00, 391.00, 6429.00, LAST_DAY(DATE_SUB(CURDATE(), INTERVAL 1 MONTH))),
(3, 5, CONCAT('PS-', DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 1 MONTH), '%Y%m'), '-0005'), 'Marcus Chen', 'EMP-0005', 'Engineering & Architecture', 'Systems Reliability Engineer', MONTH(DATE_SUB(CURDATE(), INTERVAL 1 MONTH)), YEAR(DATE_SUB(CURDATE(), INTERVAL 1 MONTH)), 5900.00, 590.00, 150.00, 332.00, 0.00, 0.00, 6640.00, 332.00, 6308.00, LAST_DAY(DATE_SUB(CURDATE(), INTERVAL 1 MONTH))),
(4, 6, CONCAT('PS-', DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 1 MONTH), '%Y%m'), '-0006'), 'Sofia Laurent', 'EMP-0006', 'Brand & Client Experience', 'Brand Strategist', MONTH(DATE_SUB(CURDATE(), INTERVAL 1 MONTH)), YEAR(DATE_SUB(CURDATE(), INTERVAL 1 MONTH)), 5200.00, 520.00, 0.00, 286.00, 0.00, 0.00, 5720.00, 286.00, 5434.00, LAST_DAY(DATE_SUB(CURDATE(), INTERVAL 1 MONTH))),
(5, 7, CONCAT('PS-', DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 1 MONTH), '%Y%m'), '-0007'), 'Daniel Okafor', 'EMP-0007', 'Finance & Advisory', 'Financial Analyst', MONTH(DATE_SUB(CURDATE(), INTERVAL 1 MONTH)), YEAR(DATE_SUB(CURDATE(), INTERVAL 1 MONTH)), 5600.00, 560.00, 0.00, 308.00, 0.00, 0.00, 6160.00, 308.00, 5852.00, LAST_DAY(DATE_SUB(CURDATE(), INTERVAL 1 MONTH)));

INSERT INTO `notifications` (`user_id`, `title`, `message`, `link`, `is_read`) VALUES
(1, 'Leave Request Awaiting Final HR Approval', 'Aria Montgomery (EMP-0004) Earned Leave was approved by manager Julian Hawthorne.', 'admin/leaves.php', 0),
(2, 'New Team Leave Request', 'Marcus Chen (EMP-0005) requested 2 days of Casual Leave.', 'manager/leave_approval.php', 0),
(4, 'Leave Approved by Manager', 'Your Earned Leave request has been approved by Julian Hawthorne and forwarded to HR.', 'employee/leave_history.php', 0),
(4, 'Payslip Available', 'Your latest monthly payslip has been published and is ready for PDF download.', 'employee/payslips.php', 0);

INSERT INTO `audit_logs` (`user_id`, `action`, `entity_type`, `entity_id`, `details`, `ip_address`) VALUES
(1, 'SYSTEM_SEED', 'company_settings', 1, 'Initialized Verdant Luxe Enterprises HRMS database and sample data.', '127.0.0.1'),
(1, 'PAYROLL_GENERATED', 'payroll', 2, 'Finalized monthly payroll for Aria Montgomery (EMP-0004).', '127.0.0.1'),
(2, 'LEAVE_MANAGER_APPROVED', 'leave_requests', 2, 'Manager approved Earned Leave for Aria Montgomery.', '127.0.0.1');

SET FOREIGN_KEY_CHECKS = 1;
