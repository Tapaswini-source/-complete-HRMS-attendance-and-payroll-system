# Forest Luxe HRMS — Complete Attendance & Payroll Management System

A full-stack, database-connected Human Resource Management System (HRMS), Attendance, Shift Scheduling, Multi-Level Leave Approval, and Payroll & Payslip Management application built with **Core PHP 8+ (PDO)**, **MariaDB (XAMPP)**, **HTML5**, **CSS3**, **JavaScript**, **Bootstrap 5**, and **Chart.js**.

---

## Key Capabilities

- **Forest Luxe Design Identity**: Custom CSS variable system (`assets/css/style.css`) implementing `#0B0F0D`, `#1F2A1F`, `#3E5A3F`, `#8CA98C`, `#D9C7A3`, `#B08D57`, and `#F5F4EF` across all Admin, Manager, and Employee portals.
- **Role-Based Access Control (RBAC)**: Separate protected workspaces for **Admin**, **Manager** (strictly scoped to assigned direct reports), and **Employee** (strictly scoped to personal data and own payslips).
- **Employee & Department Management**: Auto-generated unique Employee IDs (`EMP-XXXX`), search & department filtering, safe deactivation/deletion checks, and department head assignment.
- **Attendance & Overnight Shift Engine**: Real server timestamps using the configured company timezone (`Asia/Kolkata` by default), duplicate check-in prevention, check-out validation, overnight shift workday attribution, and admin audited attendance corrections.
- **Multi-Level Leave Workflow**: Employee submits leave → Assigned Manager reviews → HR/Admin grants final approval or rejection with reason, balance verification, overlap protection, and an approved leave calendar.
- **Configurable Payroll & Immutable Payslips**: Dynamic policy settings (`payroll_settings`) for tax rate, allowance percentage, working days divisor, unpaid leave, and absence deductions; transaction-safe payroll generation preventing duplicate month/year runs; and immutable `payslips` snapshots with Print & PDF download.
- **Reports & CSV Export**: Daily/Monthly/Employee/Department Attendance reports, Leave reports, Monthly Payroll reports, and Employee Salary reports with Forest Luxe charts, print view, and UTF-8 CSV export.

---

## 1. Installing XAMPP

1. Download **XAMPP** (PHP 8.0 or newer recommended) from [https://www.apachefriends.org/](https://www.apachefriends.org/).
2. Run the installer and install to `C:\xampp` (recommended default path on Windows).
3. Ensure **Apache**, **MySQL (MariaDB)**, and **phpMyAdmin** components are selected during installation.

---

## 2. Starting Apache and MariaDB (MySQL)

1. Open the **XAMPP Control Panel**.
2. Click **Start** next to **Apache** (ports `80` / `443`).
3. Click **Start** next to **MySQL** (MariaDB on port `3306`).
4. Verify both modules show a green **Running** status indicator.

---

## 3. Placing the HRMS Project Folder

1. Place this project folder inside your XAMPP web root:
   ```
   C:\xampp\htdocs\hrms\
   ```
2. Verify that `C:\xampp\htdocs\hrms\index.php` and `C:\xampp\htdocs\hrms\database\hrms_db.sql` exist.

---

## 4. Creating and Importing `hrms_db.sql` via phpMyAdmin

1. Open your browser and go to:
   [http://localhost/phpmyadmin/](http://localhost/phpmyadmin/)
2. Click the **Import** tab at the top (or create a database named `hrms_db` with collation `utf8mb4_unicode_ci` first).
3. Click **Choose File** and select:
   ```
   C:\xampp\htdocs\hrms\database\hrms_db.sql
   ```
4. Scroll down and click **Import** (or **Go**).
5. Confirm all **15 tables** (`attendance`, `audit_logs`, `company_settings`, `departments`, `employee_shifts`, `employees`, `leave_approvals`, `leave_requests`, `leave_types`, `notifications`, `payroll`, `payroll_settings`, `payslips`, `shifts`, `users`) are created with sample data.

> **CLI Alternative:**
> ```powershell
> C:\xampp\mysql\bin\mysql.exe -u root -e "SOURCE C:/xampp/htdocs/hrms/database/hrms_db.sql"
> ```

---

## 5. Configuring `config/database.php`

Open `config/database.php` and verify your local XAMPP MariaDB credentials:

```php
define('DB_HOST', getenv('HRMS_DB_HOST') ?: 'localhost');
define('DB_PORT', getenv('HRMS_DB_PORT') ?: '3306');
define('DB_NAME', getenv('HRMS_DB_NAME') ?: 'hrms_db');
define('DB_USER', getenv('HRMS_DB_USER') ?: 'root');
define('DB_PASS', getenv('HRMS_DB_PASS') !== false ? getenv('HRMS_DB_PASS') : '');
```

- Default XAMPP MariaDB uses user `root` with an empty password (`''`).
- If you set a MySQL `root` password or use a dedicated database user, update `DB_USER` and `DB_PASS` (or set environment variables `HRMS_DB_USER` / `HRMS_DB_PASS`).

---

## 6. Installing Dompdf (PDF Payslip Generation)

The application checks `vendor/autoload.php` and automatically uses **Dompdf** when installed, and includes a built-in Forest Luxe pure-PHP PDF 1.4 generator (`includes/PdfGenerator.php`) so PDF downloads work immediately even before installing Composer packages.

### Option A: Install Dompdf with Composer (Recommended)

1. Install Composer from [https://getcomposer.org/download/](https://getcomposer.org/download/).
2. Open a terminal in `C:\xampp\htdocs\hrms\` and run:
   ```powershell
   composer install
   ```
   *(This installs `dompdf/dompdf` listed in `composer.json` into `vendor/`.)*

### Option B: Manual Installation Without Composer

1. Download the latest packaged release of **Dompdf** (`dompdf_x-x-x.zip`) from [https://github.com/dompdf/dompdf/releases](https://github.com/dompdf/dompdf/releases).
2. Extract it into `C:\xampp\htdocs\hrms\vendor\dompdf\`.
3. Ensure `vendor/autoload.php` (from the packaged Dompdf release `dompdf/autoload.inc.php`) is required or placed at `C:\xampp\htdocs\hrms\vendor\autoload.php`.

---

## 7. Initializing the First Admin Account Securely

### Fresh Installation (Empty Database Without Seed Users)
- If you deploy the schema without seed users (zero `admin` rows in `users`), visiting `http://localhost/hrms/` automatically routes to `setup_admin.php`.
- `setup_admin.php` allows creating the initial Administrator account once using `password_hash()` and CSRF protection, then **permanently locks itself (`403 Forbidden`)** as soon as an admin account exists.
- Public self-registration (`register.php`) **always** creates `role = 'employee'` and never grants admin or manager privileges.

### Using the Pre-Seeded Database (`hrms_db.sql`)
- `database/hrms_db.sql` already includes a seeded Admin, Manager, and Employee accounts with Bcrypt-hashed passwords so you can evaluate all workflows immediately.

---

## 8. Opening the Project in a Browser

Open your browser and navigate to:

```
http://localhost/hrms/
```

---

## 9. Logging In as Admin, Manager, and Employee

Use these seeded demo accounts (from `database/hrms_db.sql`):

| Role | Email | Password | Portal |
| :--- | :--- | :--- | :--- |
| **Admin** | `admin@verdantluxe.com` | `Admin@123` | `admin/dashboard.php` |
| **Manager** | `manager@verdantluxe.com` | `Manager@123` | `manager/dashboard.php` |
| **Employee** | `employee@verdantluxe.com` | `Employee@123` | `employee/dashboard.php` |

Additional seeded accounts:
- Second Manager: `claire.vance@verdantluxe.com` / `Manager@123`
- Additional Employees: `marcus.chen@verdantluxe.com`, `sofia.laurent@verdantluxe.com`, `daniel.okafor@verdantluxe.com`, `priya.nair@verdantluxe.com` (Password: `Employee@123`)

---

## 10. Troubleshooting Database Connection Errors

- **Error: "Database Connection Unavailable" on page load**
  - Verify **MySQL** is running (green) in the XAMPP Control Panel.
  - Confirm the database `hrms_db` exists in phpMyAdmin and that `hrms_db.sql` was imported without errors.
  - Check `DB_PORT` (`3306` by default; if you changed MariaDB port in `C:\xampp\mysql\bin\my.ini`, update `DB_PORT` in `config/database.php`).
  - Confirm `pdo_mysql` extension is enabled in `C:\xampp\php\php.ini` (`extension=pdo_mysql`).
- **Port 80 conflict on Apache**
  - If Apache fails to start due to another app on port 80, change Apache's `Listen` port in `httpd.conf` (e.g., to `8080`) and access `http://localhost:8080/hrms/`.
- **Timezone mismatch on Check-In/Out**
  - Log in as Admin → **Settings** → **Company & Timezone Settings** and select your local timezone (e.g., `Asia/Kolkata`, `America/New_York`, `UTC`).

---

## 11. Configuring SMTP Email Delivery (PHPMailer & `.env`)

Verdant HRMS uses **PHPMailer** via SMTP for **Send Payslip to Employee** (`admin/payslips.php`, `admin/payslip_view.php`) and **Salary Payment Email Management** (`admin/salary_payment_emails.php`).

### Step 1: Configure `.env` (or Admin System Settings)
Copy `.env.example` to `.env` in `C:\xampp\htdocs\hrms\.env` (already created with blank placeholders and ignored by Git via `.gitignore` and blocked from HTTP access via `.htaccess`):

```env
HRMS_SMTP_HOST=smtp.gmail.com
HRMS_SMTP_PORT=587
HRMS_SMTP_USERNAME=your-email@gmail.com
HRMS_SMTP_PASS=your-16-character-app-password
HRMS_SMTP_ENCRYPTION=tls
HRMS_MAIL_FROM=your-email@gmail.com
HRMS_MAIL_FROM_NAME=Verdant HRMS
```

- **Gmail SMTP Setup**:
  1. Enable **2-Step Verification** on your Google Account.
  2. Go to Google Account → Security → **App passwords** and generate a 16-character App Password for **Mail**.
  3. Set `HRMS_SMTP_HOST=smtp.gmail.com`, `HRMS_SMTP_PORT=587`, `HRMS_SMTP_ENCRYPTION=tls` (or port `465` with `ssl`).
  4. Put your Gmail address in `HRMS_SMTP_USERNAME` and `HRMS_MAIL_FROM`, and the 16-character App Password (no spaces) in `HRMS_SMTP_PASS`.
- **UI Alternative**: Log in as Admin → **Settings** → **PHPMailer SMTP Configuration** and enter host, port, TLS/SSL, username, and write-only password (saved server-side in `config/mail.local.php`, never exposed to browsers). Process environment variables and `.env` take precedence over `config/mail.local.php` and database fields.

### Step 2: Test the SMTP Connection
1. Log in as **Admin** (`manager`, default `hr`, and `employee` roles cannot send payslip emails or test SMTP).
2. Open **Settings** → **PHPMailer SMTP Configuration** (or **Payslip Management** / **Salary Payment Email Management**).
3. Click **Test Email Configuration** to verify TCP connection, TLS/SSL handshake, and SMTP authentication before sending payslips.

### Troubleshooting SMTP Errors
- **Authentication failed (`535`)**: For Gmail/Microsoft 365, use an **App Password**, not your regular account login password.
- **TLS/SSL negotiation failed**: Ensure port `587` is paired with `tls` (STARTTLS) or port `465` is paired with `ssl` (SMTPS).
- **Connection refused / timed out**: Verify outbound port `587` or `465` is not blocked by Windows Firewall or antivirus.

