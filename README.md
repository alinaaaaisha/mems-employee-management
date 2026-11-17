# MEMS - Employee Management System

A web system for managing staff leave, medical claims, and memos.
Built as a final-year project and winner of the Gold Award at DICE 2026.

## Features
- Five user roles with role-based access
- Nine leave types with entitlement based on years of service
- Two-stage leave approval (endorse, then approve)
- Email notifications using PHPMailer
- Public holiday exclusion from leave counts
- Claim limit checks
- Search that only shows data each role is allowed to see
- Reports and export

## Built with
PHP 8.2, MariaDB/MySQL, HTML, CSS, JavaScript, PHPMailer

## Screenshots
![Login](screenshots/login.png)
![Dashboard](screenshots/dashboard.png)
![Leave application](screenshots/leave.png)
![Approval](screenshots/approval.png)

## How to run on your computer
1. Install XAMPP and copy this folder into `htdocs/mems`
2. In phpMyAdmin, create a database named `memss_db`, then import `database/schema.sql`
3. Copy `config.example.php` to `config.php` and check the database details
4. Open `http://localhost/mems` in your browser
5. Email is switched off by default. To test it, sign in as an admin, open the email settings, and enter your own SMTP details

## Notes
- All data in `database/schema.sql` is fake sample data.
- No real passwords or email logins are stored in this repository.
