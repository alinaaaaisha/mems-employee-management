-- phpMyAdmin SQL Dump
-- version 5.2.1
-- https://www.phpmyadmin.net/
--
-- Host: 127.0.0.1
-- Generation Time: Sep 15, 2026 at 09:50 PM
-- Server version: 10.4.32-MariaDB
-- PHP Version: 8.2.12

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Database: `memss_db`
--

-- --------------------------------------------------------

--
-- Table structure for table `attendance`
--

CREATE TABLE `attendance` (
  `id` int(10) UNSIGNED NOT NULL,
  `user_id` int(10) UNSIGNED NOT NULL,
  `work_date` date NOT NULL,
  `clock_in` time DEFAULT NULL,
  `clock_out` time DEFAULT NULL,
  `work_hours` decimal(4,2) NOT NULL DEFAULT 0.00,
  `overtime_hours` decimal(4,2) NOT NULL DEFAULT 0.00,
  `status` enum('present','late','absent','on_leave','half_day','holiday') NOT NULL DEFAULT 'present',
  `remarks` varchar(255) DEFAULT NULL,
  `recorded_by` int(10) UNSIGNED DEFAULT NULL COMMENT 'NULL = self clock-in, otherwise the admin who keyed it',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `attendance`
--

INSERT INTO `attendance` (`id`, `user_id`, `work_date`, `clock_in`, `clock_out`, `work_hours`, `overtime_hours`, `status`, `remarks`, `recorded_by`, `created_at`, `updated_at`) VALUES
(1, 3, '2026-07-27', '08:55:00', '18:02:00', 8.00, 0.50, 'present', NULL, NULL, '2026-07-29 17:08:16', '2026-07-29 17:08:16'),
(2, 3, '2026-07-28', '09:14:00', '18:00:00', 8.00, 0.00, 'late', 'Traffic on Jalan Kuching', NULL, '2026-07-29 17:08:16', '2026-07-29 17:08:16'),
(3, 3, '2026-07-29', '08:50:00', '19:30:00', 8.00, 1.50, 'present', 'Line 3 commissioning', NULL, '2026-07-29 17:08:16', '2026-07-29 17:08:16'),
(4, 4, '2026-07-27', '08:58:00', '18:00:00', 8.00, 0.00, 'present', NULL, NULL, '2026-07-29 17:08:16', '2026-07-29 17:08:16'),
(5, 4, '2026-07-28', '08:47:00', '18:05:00', 8.00, 0.00, 'present', NULL, NULL, '2026-07-29 17:08:16', '2026-07-29 17:08:16'),
(6, 4, '2026-07-29', '08:52:00', '18:00:00', 8.00, 0.00, 'present', NULL, NULL, '2026-07-29 17:08:16', '2026-07-29 17:08:16'),
(7, 5, '2026-07-27', '07:58:00', '17:00:00', 8.00, 0.00, 'present', NULL, NULL, '2026-07-29 17:08:16', '2026-07-29 17:08:16'),
(8, 5, '2026-07-28', NULL, NULL, 0.00, 0.00, 'absent', 'No notice given', NULL, '2026-07-29 17:08:16', '2026-07-29 17:08:16'),
(9, 5, '2026-07-29', '08:00:00', '20:00:00', 8.00, 3.00, 'present', 'Emergency conveyor repair', NULL, '2026-07-29 17:08:16', '2026-07-29 17:08:16'),
(10, 6, '2026-07-27', '08:59:00', '18:00:00', 8.00, 0.00, 'present', NULL, NULL, '2026-07-29 17:08:16', '2026-07-29 17:08:16'),
(11, 6, '2026-07-28', '08:56:00', '13:00:00', 4.00, 0.00, 'half_day', 'Approved half day', NULL, '2026-07-29 17:08:16', '2026-07-29 17:08:16'),
(12, 6, '2026-07-29', '08:54:00', '18:01:00', 8.00, 0.00, 'present', NULL, NULL, '2026-07-29 17:08:16', '2026-07-29 17:08:16');

-- --------------------------------------------------------

--
-- Table structure for table `claims`
--

CREATE TABLE `claims` (
  `id` int(10) UNSIGNED NOT NULL,
  `user_id` int(10) UNSIGNED NOT NULL,
  `claim_date` date NOT NULL COMMENT 'Date the expense occurred',
  `title` varchar(150) NOT NULL,
  `description` text DEFAULT NULL,
  `amount` decimal(10,2) NOT NULL,
  `receipt_path` varchar(255) DEFAULT NULL,
  `status` enum('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  `payment_status` enum('pending','successful') NOT NULL DEFAULT 'pending',
  `reviewed_by` int(10) UNSIGNED DEFAULT NULL,
  `reviewed_at` datetime DEFAULT NULL,
  `admin_remarks` text DEFAULT NULL,
  `director_remarks` text DEFAULT NULL,
  `director_decision_at` datetime DEFAULT NULL,
  `paid_at` datetime DEFAULT NULL,
  `paid_by` int(10) UNSIGNED DEFAULT NULL,
  `payment_remarks` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `departments`
--

CREATE TABLE `departments` (
  `id` int(10) UNSIGNED NOT NULL,
  `name` varchar(100) NOT NULL,
  `division` enum('Marketing','Technical (IT)','Technical (R&D)','Operation','Executive') NOT NULL DEFAULT 'Operation',
  `manager_id` int(10) UNSIGNED DEFAULT NULL COMMENT 'Department head; NULL = not yet assigned',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `departments`
--

INSERT INTO `departments` (`id`, `name`, `division`, `manager_id`, `created_at`) VALUES
(1, 'Sales & Marketing', 'Marketing', NULL, '2026-08-12 18:28:15'),
(2, 'Project', 'Marketing', NULL, '2026-08-12 18:28:15'),
(3, 'Oversea Market', 'Marketing', NULL, '2026-08-12 18:28:15'),
(4, 'Account', 'Marketing', NULL, '2026-08-12 18:28:15'),
(5, 'Admin', 'Marketing', NULL, '2026-08-12 18:28:15'),
(6, 'Programming', 'Technical (IT)', 10, '2026-08-12 18:28:15'),
(7, 'IT System & Networking', 'Technical (IT)', NULL, '2026-08-12 18:28:15'),
(8, 'Software OEM Design', 'Technical (IT)', NULL, '2026-08-12 18:28:15'),
(9, 'Documentation', 'Technical (IT)', NULL, '2026-08-12 18:28:15'),
(10, 'Circuit Design', 'Technical (R&D)', NULL, '2026-08-12 18:28:15'),
(11, 'Hardware', 'Technical (R&D)', NULL, '2026-08-12 18:28:15'),
(12, 'OEM Design', 'Technical (R&D)', NULL, '2026-08-12 18:28:15'),
(13, 'Testing & Repair', 'Technical (R&D)', NULL, '2026-08-12 18:28:15'),
(14, 'PCB Assembly', 'Technical (R&D)', NULL, '2026-08-12 18:28:15'),
(15, 'Human Resource', 'Operation', 1, '2026-08-12 18:28:15'),
(16, 'Customer Service', 'Operation', NULL, '2026-08-12 18:28:15'),
(17, 'Production', 'Operation', NULL, '2026-08-12 18:28:15'),
(18, 'System Assembly', 'Operation', NULL, '2026-08-12 18:28:15'),
(19, 'Centralized Inventory', 'Operation', NULL, '2026-08-12 18:28:15'),
(20, 'Servicing', 'Operation', NULL, '2026-08-12 18:28:15'),
(21, 'Board of Directors', 'Executive', NULL, '2026-08-12 18:28:15');

-- --------------------------------------------------------

--
-- Table structure for table `email_log`
--

CREATE TABLE `email_log` (
  `id` int(10) UNSIGNED NOT NULL,
  `memo_id` int(10) UNSIGNED DEFAULT NULL,
  `recipient_id` int(10) UNSIGNED DEFAULT NULL,
  `recipient` varchar(150) NOT NULL,
  `subject` varchar(255) NOT NULL,
  `body_preview` varchar(500) DEFAULT NULL,
  `status` enum('sent','failed','skipped') NOT NULL DEFAULT 'skipped',
  `error_message` varchar(500) DEFAULT NULL,
  `sent_by` int(10) UNSIGNED DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `related_type` enum('memo','leave','claim','password','other') NOT NULL DEFAULT 'other' COMMENT 'What produced this email',
  `related_id` int(10) UNSIGNED DEFAULT NULL COMMENT 'Id of the memo, leave application or claim',
  `event` varchar(40) DEFAULT NULL COMMENT 'endorsed, approved, rejected, paid, submitted, reset'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `leave_applications`
--

CREATE TABLE `leave_applications` (
  `id` int(10) UNSIGNED NOT NULL,
  `user_id` int(10) UNSIGNED NOT NULL,
  `leave_type` enum('annual','sick','medical_certificate','emergency','unpaid','other') NOT NULL,
  `other_type` varchar(100) DEFAULT NULL COMMENT 'Custom leave type name when leave_type = other',
  `leave_type_id` int(10) UNSIGNED DEFAULT NULL COMMENT 'FK to leave_types; replaces the old leave_type enum',
  `start_date` date NOT NULL,
  `end_date` date NOT NULL,
  `day_portion` enum('full','morning','afternoon') NOT NULL DEFAULT 'full' COMMENT 'morning/afternoon = half day (0.5)',
  `total_days` decimal(4,1) NOT NULL DEFAULT 0.0 COMMENT 'Working days, half-days allowed',
  `reason` text DEFAULT NULL,
  `medical_certificate_path` varchar(255) DEFAULT NULL,
  `status` enum('pending','endorsed','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
  `endorsed_by` int(10) UNSIGNED DEFAULT NULL COMMENT 'User who supported the application',
  `endorsed_at` datetime DEFAULT NULL,
  `endorsement_remarks` text DEFAULT NULL,
  `reviewed_by` int(10) UNSIGNED DEFAULT NULL,
  `reviewed_at` datetime DEFAULT NULL,
  `admin_remarks` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `leave_types`
--

CREATE TABLE `leave_types` (
  `id` int(10) UNSIGNED NOT NULL,
  `code` varchar(40) NOT NULL,
  `name` varchar(100) NOT NULL,
  `description` varchar(255) DEFAULT NULL,
  `days_lt2` decimal(5,1) DEFAULT NULL COMMENT 'Under 2 years service; NULL = unlimited',
  `days_2to5` decimal(5,1) DEFAULT NULL COMMENT '2 to under 5 years',
  `days_gte5` decimal(5,1) DEFAULT NULL COMMENT '5 years and above',
  `allows_halfday` tinyint(1) NOT NULL DEFAULT 0 COMMENT '1 = Morning/Afternoon option offered',
  `requires_mc` tinyint(1) NOT NULL DEFAULT 0 COMMENT '1 = medical certificate upload shown',
  `once_only` tinyint(1) NOT NULL DEFAULT 0 COMMENT '1 = claimable once per employment, not yearly',
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `leave_types`
--

INSERT INTO `leave_types` (`id`, `code`, `name`, `description`, `days_lt2`, `days_2to5`, `days_gte5`, `allows_halfday`, `requires_mc`, `once_only`, `is_active`, `sort_order`, `created_at`) VALUES
(1, 'annual', 'Annual Leave', 'Entitlement rises with length of service.', 10.0, 14.0, 18.0, 1, 0, 0, 1, 1, '2026-08-18 18:55:06'),
(2, 'medical', 'Medical Leave / MC', 'Medical certificate required. Prolonged illness beyond entitlement is unpaid.', 14.0, 18.0, 22.0, 0, 1, 0, 1, 2, '2026-08-18 18:55:06'),
(3, 'emergency', 'Emergency Leave', 'One day per calendar year.', 1.0, 1.0, 1.0, 1, 0, 0, 1, 3, '2026-08-18 18:55:06'),
(4, 'family_death', 'Family Death Leave', 'Three days per occurrence for a death in the immediate family.', 3.0, 3.0, 3.0, 0, 0, 0, 1, 4, '2026-08-18 18:55:06'),
(5, 'maternity', 'Maternity Leave', '98 days. A miscarriage is recorded as Medical Leave instead.', 98.0, 98.0, 98.0, 0, 0, 0, 1, 5, '2026-08-18 18:55:06'),
(6, 'paternity', 'Paternity Leave', 'Seven days for a father whose wife has given birth.', 7.0, 7.0, 7.0, 0, 0, 0, 1, 6, '2026-08-18 18:55:06'),
(7, 'congratulatory', 'Congratulatory Leave', 'Three days, first marriage only.', 3.0, 3.0, 3.0, 0, 0, 1, 1, 7, '2026-08-18 18:55:06'),
(8, 'industrial_accident', 'Industrial Accident Leave', 'Up to three months (90 days) following a workplace accident.', 90.0, 90.0, 90.0, 0, 1, 0, 1, 8, '2026-08-18 18:55:06'),
(9, 'special_paid', 'Special Paid Leave', 'Granted at the company\'s discretion. No fixed entitlement.', NULL, NULL, NULL, 0, 0, 0, 1, 9, '2026-08-18 18:55:06'),
(10, 'awol', 'Absent Without Leave (AWOL)', 'Recorded by Admin/HR. More than two days absent counts as AWOL.', 0.0, 0.0, 0.0, 0, 0, 0, 1, 10, '2026-08-18 18:55:06');

-- --------------------------------------------------------

--
-- Table structure for table `memos`
--

CREATE TABLE `memos` (
  `id` int(10) UNSIGNED NOT NULL,
  `title` varchar(200) NOT NULL,
  `content` text NOT NULL,
  `target_role` enum('all','admin','director','manager','hod','staff') NOT NULL DEFAULT 'all',
  `target_department_id` int(10) UNSIGNED DEFAULT NULL COMMENT 'NULL = all departments',
  `priority` enum('low','normal','high','urgent') NOT NULL DEFAULT 'normal',
  `expires_on` date DEFAULT NULL COMMENT 'Last day the memo is shown to staff; NULL = never expires',
  `attachment_path` varchar(255) DEFAULT NULL,
  `created_by` int(10) UNSIGNED NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `memo_read_status`
--

CREATE TABLE `memo_read_status` (
  `id` int(10) UNSIGNED NOT NULL,
  `memo_id` int(10) UNSIGNED NOT NULL,
  `user_id` int(10) UNSIGNED NOT NULL,
  `is_read` tinyint(1) NOT NULL DEFAULT 0,
  `read_at` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `memo_read_status`
--

INSERT INTO `memo_read_status` (`id`, `memo_id`, `user_id`, `is_read`, `read_at`) VALUES
(1, 1, 3, 1, '2026-07-15 10:12:00'),
(2, 2, 3, 1, '2026-07-22 15:05:00'),
(3, 1, 4, 1, '2026-07-16 08:30:00'),
(4, 1, 5, 1, '2026-07-15 12:44:00'),
(5, 2, 5, 1, '2026-07-23 09:18:00'),
(6, 4, 5, 1, '2026-07-29 07:55:00'),
(7, 5, 4, 1, '2026-08-01 06:40:00'),
(8, 5, 11, 1, '2026-08-19 21:47:11'),
(9, 5, 12, 1, '2026-08-19 22:17:41'),
(10, 4, 12, 1, '2026-08-19 22:17:42'),
(11, 2, 12, 1, '2026-08-19 22:17:44'),
(12, 7, 10, 1, '2026-08-25 00:33:51'),
(13, 5, 10, 1, '2026-08-25 00:33:56'),
(14, 2, 10, 1, '2026-08-25 00:34:00'),
(15, 1, 10, 1, '2026-08-25 00:34:03'),
(16, 7, 11, 1, '2026-08-26 14:44:03'),
(17, 9, 9, 1, '2026-08-30 19:31:18');

-- --------------------------------------------------------

--
-- Table structure for table `public_holidays`
--

CREATE TABLE `public_holidays` (
  `id` int(10) UNSIGNED NOT NULL,
  `holiday_date` date NOT NULL,
  `name` varchar(120) NOT NULL,
  `scope` enum('national','selangor') NOT NULL DEFAULT 'national',
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `public_holidays`
--

INSERT INTO `public_holidays` (`id`, `holiday_date`, `name`, `scope`, `is_active`, `created_at`) VALUES
(1, '2026-01-01', 'New Year\'s Day', 'national', 1, '2026-08-19 15:13:54'),
(2, '2026-02-01', 'Thaipusam', 'selangor', 1, '2026-08-19 15:13:54'),
(3, '2026-02-02', 'Thaipusam Holiday', 'selangor', 1, '2026-08-19 15:13:54'),
(4, '2026-02-17', 'Chinese New Year', 'national', 1, '2026-08-19 15:13:54'),
(5, '2026-02-18', 'Chinese New Year Holiday', 'national', 1, '2026-08-19 15:13:54'),
(6, '2026-03-07', 'Nuzul Al-Quran', 'selangor', 1, '2026-08-19 15:13:54'),
(7, '2026-03-20', 'Hari Raya Aidilfitri Holiday', 'national', 1, '2026-08-19 15:13:54'),
(8, '2026-03-21', 'Hari Raya Aidilfitri', 'national', 1, '2026-08-19 15:13:54'),
(9, '2026-03-22', 'Hari Raya Aidilfitri Holiday', 'national', 1, '2026-08-19 15:13:54'),
(10, '2026-03-23', 'Hari Raya Aidilfitri Holiday', 'national', 1, '2026-08-19 15:13:54'),
(11, '2026-05-01', 'Labour Day', 'national', 1, '2026-08-19 15:13:54'),
(12, '2026-05-27', 'Hari Raya Haji', 'national', 1, '2026-08-19 15:13:54'),
(13, '2026-05-31', 'Wesak Day', 'national', 1, '2026-08-19 15:13:54'),
(14, '2026-06-01', 'Agong\'s Birthday', 'national', 1, '2026-08-19 15:13:54'),
(15, '2026-06-02', 'Wesak Day Holiday', 'national', 1, '2026-08-19 15:13:54'),
(16, '2026-06-17', 'Awal Muharram', 'national', 1, '2026-08-19 15:13:54'),
(17, '2026-08-25', 'Prophet Muhammad\'s Birthday', 'national', 1, '2026-08-19 15:13:54'),
(18, '2026-08-31', 'Merdeka Day', 'national', 1, '2026-08-19 15:13:54'),
(19, '2026-09-16', 'Malaysia Day', 'national', 1, '2026-08-19 15:13:54'),
(20, '2026-11-08', 'Deepavali', 'national', 1, '2026-08-19 15:13:54'),
(21, '2026-11-09', 'Deepavali Holiday', 'national', 1, '2026-08-19 15:13:54'),
(22, '2026-12-11', 'Sultan of Selangor\'s Birthday', 'selangor', 1, '2026-08-19 15:13:54'),
(23, '2026-12-25', 'Christmas Day', 'national', 1, '2026-08-19 15:13:54'),
(24, '2027-01-01', 'New Year\'s Day', 'national', 1, '2026-08-19 15:13:54'),
(25, '2027-01-22', 'Thaipusam', 'selangor', 1, '2026-08-19 15:13:54'),
(26, '2027-02-06', 'Chinese New Year', 'national', 1, '2026-08-19 15:13:54'),
(27, '2027-02-07', 'Chinese New Year Holiday', 'national', 1, '2026-08-19 15:13:54'),
(28, '2027-02-08', 'Chinese New Year Holiday', 'national', 1, '2026-08-19 15:13:54'),
(29, '2027-02-24', 'Nuzul Al-Quran', 'selangor', 1, '2026-08-19 15:13:54'),
(30, '2027-03-10', 'Hari Raya Aidilfitri', 'national', 1, '2026-08-19 15:13:54'),
(31, '2027-03-11', 'Hari Raya Aidilfitri Holiday', 'national', 1, '2026-08-19 15:13:54'),
(32, '2027-05-01', 'Labour Day', 'national', 1, '2026-08-19 15:13:54'),
(33, '2027-05-17', 'Hari Raya Haji', 'national', 1, '2026-08-19 15:13:54'),
(34, '2027-05-20', 'Wesak Day', 'national', 1, '2026-08-19 15:13:54'),
(35, '2027-06-06', 'Awal Muharram', 'national', 1, '2026-08-19 15:13:54'),
(36, '2027-06-07', 'Agong\'s Birthday', 'national', 1, '2026-08-19 15:13:54'),
(37, '2027-06-07', 'Awal Muharram Holiday', 'national', 1, '2026-08-19 15:13:54'),
(38, '2027-08-15', 'Prophet Muhammad\'s Birthday', 'national', 1, '2026-08-19 15:13:54'),
(39, '2027-08-16', 'Prophet Muhammad\'s Birthday Holiday', 'national', 1, '2026-08-19 15:13:54'),
(40, '2027-08-31', 'Merdeka Day', 'national', 1, '2026-08-19 15:13:54'),
(41, '2027-09-16', 'Malaysia Day', 'national', 1, '2026-08-19 15:13:54'),
(42, '2027-10-28', 'Deepavali', 'national', 1, '2026-08-19 15:13:54'),
(43, '2027-12-11', 'Sultan of Selangor\'s Birthday', 'selangor', 1, '2026-08-19 15:13:54'),
(44, '2027-12-25', 'Christmas Day', 'national', 1, '2026-08-19 15:13:54');

-- --------------------------------------------------------

--
-- Table structure for table `settings`
--

CREATE TABLE `settings` (
  `setting_key` varchar(60) NOT NULL,
  `setting_value` varchar(255) NOT NULL,
  `description` varchar(255) DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `settings`
--

INSERT INTO `settings` (`setting_key`, `setting_value`, `description`, `updated_at`) VALUES
('claim_annual_limit', '500.00', 'Claim limit per employee per calendar year (RM)', '2026-08-18 18:37:06'),
('notify_claim', '1', 'Email on claim approval, rejection and payment', '2026-08-30 10:39:10'),
('notify_leave', '1', 'Email on leave endorsement, approval and rejection', '2026-08-30 10:39:10'),
('notify_memo', '1', 'Email staff when a memo is published', '2026-08-30 10:39:10'),
('notify_password', '1', 'Email a temporary password on reset', '2026-08-30 10:39:10'),
('probation_auto_confirm', '1', 'Convert probation to confirmed automatically on the due date', '2026-09-15 18:57:16'),
('probation_days', '90', 'Probation length in days, counted from the join date', '2026-09-15 18:57:16'),
('probation_last_run', '2026-09-16', 'Date the automatic check last ran; keeps it to once per day', '2026-09-15 19:03:44'),
('smtp_enabled', '1', 'Set to 1 once SMTP credentials are filled in', '2026-08-30 09:31:21'),
('smtp_encryption', 'tls', 'tls or ssl', '2026-08-19 15:25:54'),
('smtp_from_email', 'mems.memo2026@gmail.com', 'From address shown to recipients', '2026-08-30 11:01:10'),
('smtp_from_name', 'MEMS No-Reply', 'From name shown to recipients', '2026-08-19 15:25:54'),
('smtp_host', 'smtp.gmail.com', 'SMTP server hostname', '2026-08-19 15:25:54'),
('smtp_password', 'wqzapqytolybexzt', 'SMTP app password', '2026-08-30 10:37:53'),
('smtp_port', '587', 'SMTP port (587 for TLS, 465 for SSL)', '2026-08-19 15:25:54'),
('smtp_username', 'mems.memo2026@gmail.com', 'SMTP account username', '2026-08-30 09:30:05');

-- --------------------------------------------------------

--
-- Table structure for table `users`
--

CREATE TABLE `users` (
  `id` int(10) UNSIGNED NOT NULL,
  `employee_id` varchar(20) NOT NULL COMMENT 'Format EMP + year + 4 digits, e.g. EMP20260001',
  `fullname` varchar(120) NOT NULL,
  `email` varchar(150) NOT NULL,
  `password` varchar(255) NOT NULL COMMENT 'bcrypt hash from password_hash(); never store plain text',
  `role` enum('staff','hod','manager','admin','director') NOT NULL DEFAULT 'staff',
  `department_id` int(10) UNSIGNED DEFAULT NULL,
  `position` varchar(100) DEFAULT NULL,
  `join_date` date DEFAULT NULL,
  `leave_balance` int(11) NOT NULL DEFAULT 14 COMMENT 'Annual leave days remaining',
  `phone` varchar(30) DEFAULT NULL,
  `ic_number` varchar(20) DEFAULT NULL COMMENT 'Malaysian NRIC; also the initial password source',
  `profile_photo` varchar(255) DEFAULT NULL,
  `employment_status` enum('active','inactive','resigned') NOT NULL DEFAULT 'active' COMMENT 'Working, not working, or left. Probation lives in confirmation_status.',
  `must_change_password` tinyint(1) NOT NULL DEFAULT 0 COMMENT '1 = force password change on next login',
  `basic_salary` decimal(10,2) NOT NULL DEFAULT 0.00,
  `reset_token` varchar(64) DEFAULT NULL,
  `reset_token_expiry` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `confirmation_status` enum('probation','confirmed') NOT NULL DEFAULT 'probation' COMMENT 'Probation or confirmed. Independent of whether they are active.',
  `confirmed_on` date DEFAULT NULL COMMENT 'Date probation ended. NULL while still on probation.',
  `confirmed_by` int(10) UNSIGNED DEFAULT NULL COMMENT 'Admin who confirmed early; NULL means the system did it on the due date'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `users`
--

INSERT INTO `users` (`id`, `employee_id`, `fullname`, `email`, `password`, `role`, `department_id`, `position`, `join_date`, `leave_balance`, `phone`, `ic_number`, `profile_photo`, `employment_status`, `must_change_password`, `basic_salary`, `reset_token`, `reset_token_expiry`, `created_at`, `updated_at`, `confirmation_status`, `confirmed_on`, `confirmed_by`) VALUES
(1, 'EMP20260001', 'Ahmad Zulkifli bin Hassan', 'admin@example.com', 'Admin123@', 'admin', 15, 'HR & Admin Manager', '2021-03-01', 20, '+60123456701', '850214-10-5001', NULL, 'active', 0, 8500.00, NULL, NULL, '2026-01-05 09:00:00', '2026-09-15 18:57:16', 'confirmed', '2021-05-30', NULL),
(2, 'EMP20260002', 'Faizal bin Rahman', 'faizal@example.com', 'Faizal123@', 'hod', 6, 'Programming Manager', '2020-09-14', 18, '+60123456702', '880730-14-5002', NULL, 'active', 0, 9200.00, NULL, NULL, '2026-01-05 09:00:00', '2026-09-15 18:57:16', 'confirmed', '2020-12-13', NULL),
(3, 'EMP20260003', 'Nur Aisyah binti Karim', 'aisyah@example.com', '$2y$10$aQxkQxdT5BRPS.e3VShx/u.DqFuVPO6.13IptPcJ1sTKWJGQX403W', 'staff', 11, 'Automation Engineer', '2022-06-15', 11, '+60123456703', '950412-08-5003', NULL, 'active', 0, 5200.00, NULL, NULL, '2026-01-05 09:00:00', '2026-09-15 18:57:16', 'confirmed', '2022-09-13', NULL),
(4, 'EMP20260004', 'Lim Wei Jian', 'weijian@example.com', '$2y$10$aQxkQxdT5BRPS.e3VShx/u.DqFuVPO6.13IptPcJ1sTKWJGQX403W', 'staff', 6, 'Software Developer', '2023-01-09', 14, '+60123456704', '970125-14-5004', NULL, 'active', 0, 4800.00, NULL, NULL, '2026-01-05 09:00:00', '2026-09-15 18:57:16', 'confirmed', '2023-04-09', NULL),
(5, 'EMP20260005', 'Ravi Kumar a/l Subramaniam', 'ravi@example.com', '$2y$10$aQxkQxdT5BRPS.e3VShx/u.DqFuVPO6.13IptPcJ1sTKWJGQX403W', 'staff', 20, 'Maintenance Technician', '2024-02-19', 13, '+60123456705', '990903-06-5005', NULL, 'active', 0, 3200.00, NULL, NULL, '2026-01-05 09:00:00', '2026-09-15 18:57:16', 'confirmed', '2024-05-19', NULL),
(6, 'EMP20260006', 'Siti Zulaikha binti Omar', 'zulaikha@example.com', '$2y$10$aQxkQxdT5BRPS.e3VShx/u.DqFuVPO6.13IptPcJ1sTKWJGQX403W', 'staff', 4, 'Account Executive', '2025-08-04', 14, '+60123456706', '011118-01-5006', NULL, 'active', 1, 4000.00, NULL, NULL, '2026-01-05 09:00:00', '2026-09-15 19:03:44', 'confirmed', '2025-11-02', NULL),
(7, 'EMP20260101', 'Rabeha binti Mohd Yassin', 'mems.memo2026+director@gmail.com', '$2y$10$PeLtLv5F.16alvYwScY9ZuwUGl2mKebTSDZVOJueBaN0t0VkrugVK', 'director', 21, 'Operation Director', '2016-01-05', 18, '+60123450101', '700214015511', NULL, 'active', 0, 0.00, NULL, NULL, '2026-08-18 18:51:22', '2026-09-15 18:57:16', 'confirmed', '2016-04-04', NULL),
(8, 'EMP20260102', 'Tan Tiew Keng', 'mems.memo2026+manager@gmail.com', '$2y$10$PeLtLv5F.16alvYwScY9ZuwUGl2mKebTSDZVOJueBaN0t0VkrugVK', 'manager', 21, 'Senior Manager', '2018-06-15', 18, '+60123450102', '780612085522', NULL, 'active', 0, 0.00, NULL, NULL, '2026-08-18 18:51:22', '2026-09-15 18:57:16', 'confirmed', '2018-09-13', NULL),
(9, 'EMP20260103', 'Noraini binti Abdul Latif', 'mems.memo2026+hr@gmail.com', '$2y$10$PeLtLv5F.16alvYwScY9ZuwUGl2mKebTSDZVOJueBaN0t0VkrugVK', 'admin', 15, 'HR & Admin Executive', '2023-03-01', 11, '+60123450103', '900318065533', NULL, 'active', 0, 0.00, NULL, NULL, '2026-08-18 18:51:22', '2026-09-15 18:57:16', 'confirmed', '2023-05-30', NULL),
(10, 'EMP20260104', 'Lim Wei Jian', 'mems.memo2026+hod@gmail.com', '$2y$10$PeLtLv5F.16alvYwScY9ZuwUGl2mKebTSDZVOJueBaN0t0VkrugVK', 'hod', 6, 'Head of Programming', '2025-02-10', 10, '+60123450104', '920425105544', NULL, 'active', 0, 0.00, NULL, NULL, '2026-08-18 18:51:22', '2026-09-15 18:57:16', 'confirmed', '2025-05-11', NULL),
(11, 'EMP20260105', 'Nur Aisyah binti Karim', 'mems.memo2026+staff1@gmail.com', '$2y$10$3KKj7KEYIFIBzBG78Wc15eV6in8AkET/gn2QbU0lmGaQcKDD78HBi', 'staff', 6, 'Software Developer', '2025-06-01', 7, '+60123450105', '000629015555', NULL, 'active', 0, 0.00, NULL, NULL, '2026-08-18 18:51:22', '2026-09-15 18:57:16', 'confirmed', '2025-08-30', NULL),
(12, 'EMP20260106', 'Ravi Kumar a/l Subramaniam', 'staff2@microctl.com.my', '$2y$10$PeLtLv5F.16alvYwScY9ZuwUGl2mKebTSDZVOJueBaN0t0VkrugVK', 'staff', 6, 'System Analyst', '2022-01-10', 14, '+60123450106', '980102075566', NULL, 'active', 0, 0.00, NULL, NULL, '2026-08-18 18:51:22', '2026-09-15 18:57:16', 'confirmed', '2022-04-10', NULL),
(13, 'EMP20260107', 'Siti Zulaikha binti Omar', 'staff3@microctl.com.my', '$2y$10$PeLtLv5F.16alvYwScY9ZuwUGl2mKebTSDZVOJueBaN0t0VkrugVK', 'staff', 17, 'Production Technician', '2017-04-03', 18, '+60123450107', '870907045577', NULL, 'active', 0, 0.00, NULL, NULL, '2026-08-18 18:51:22', '2026-09-15 18:57:16', 'confirmed', '2017-07-02', NULL),
(14, 'EMP20260108', 'Alina Ecah', 'alinaaisha878@gmail.com', '$2y$10$Y0wlYDnO8Zh5FCUerFhOCuAI9F50DhjJlcBIHT.OEB96dhOl1m7fe', 'staff', 12, 'Head Staff', '2026-08-19', 14, '0174111851', '061031030616', NULL, 'active', 1, 0.00, NULL, NULL, '2026-08-19 15:18:28', '2026-09-15 18:57:16', 'confirmed', '2026-11-17', NULL);

-- --------------------------------------------------------

--
-- Stand-in structure for view `v_leave_applications`
-- (See below for the actual view)
--
CREATE TABLE `v_leave_applications` (
`id` int(10) unsigned
,`employee_id` varchar(20)
,`employee_name` varchar(120)
,`employee_role` enum('staff','hod','manager','admin','director')
,`department` varchar(100)
,`leave_type` varchar(100)
,`other_type` varchar(100)
,`start_date` date
,`end_date` date
,`day_portion` enum('full','morning','afternoon')
,`total_days` decimal(4,1)
,`status` enum('pending','endorsed','approved','rejected','cancelled')
,`reason` text
,`endorsed_by_emp_id` varchar(20)
,`endorsed_by_name` varchar(120)
,`endorsed_at` datetime
,`reviewed_by_emp_id` varchar(20)
,`reviewed_by_name` varchar(120)
,`reviewed_at` datetime
,`admin_remarks` text
,`created_at` timestamp
,`user_id` int(10) unsigned
);

-- --------------------------------------------------------

--
-- Structure for view `v_leave_applications`
--
DROP TABLE IF EXISTS `v_leave_applications`;

CREATE ALGORITHM=UNDEFINED DEFINER=`root`@`localhost` SQL SECURITY DEFINER VIEW `v_leave_applications`  AS SELECT `la`.`id` AS `id`, `u`.`employee_id` AS `employee_id`, `u`.`fullname` AS `employee_name`, `u`.`role` AS `employee_role`, `d`.`name` AS `department`, coalesce(`lt`.`name`,`la`.`leave_type`) AS `leave_type`, `la`.`other_type` AS `other_type`, `la`.`start_date` AS `start_date`, `la`.`end_date` AS `end_date`, `la`.`day_portion` AS `day_portion`, `la`.`total_days` AS `total_days`, `la`.`status` AS `status`, `la`.`reason` AS `reason`, `e`.`employee_id` AS `endorsed_by_emp_id`, `e`.`fullname` AS `endorsed_by_name`, `la`.`endorsed_at` AS `endorsed_at`, `r`.`employee_id` AS `reviewed_by_emp_id`, `r`.`fullname` AS `reviewed_by_name`, `la`.`reviewed_at` AS `reviewed_at`, `la`.`admin_remarks` AS `admin_remarks`, `la`.`created_at` AS `created_at`, `la`.`user_id` AS `user_id` FROM (((((`leave_applications` `la` join `users` `u` on(`la`.`user_id` = `u`.`id`)) left join `departments` `d` on(`u`.`department_id` = `d`.`id`)) left join `leave_types` `lt` on(`la`.`leave_type_id` = `lt`.`id`)) left join `users` `e` on(`la`.`endorsed_by` = `e`.`id`)) left join `users` `r` on(`la`.`reviewed_by` = `r`.`id`)) ;

--
-- Indexes for dumped tables
--

--
-- Indexes for table `attendance`
--
ALTER TABLE `attendance`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_attendance_user_date` (`user_id`,`work_date`),
  ADD KEY `idx_att_date` (`work_date`),
  ADD KEY `idx_att_status` (`status`),
  ADD KEY `fk_att_recorder` (`recorded_by`);

--
-- Indexes for table `claims`
--
ALTER TABLE `claims`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_claims_user` (`user_id`),
  ADD KEY `idx_claims_status` (`status`),
  ADD KEY `idx_claims_date` (`claim_date`),
  ADD KEY `idx_claims_payment` (`payment_status`),
  ADD KEY `idx_claims_reviewer` (`reviewed_by`),
  ADD KEY `idx_claims_payer` (`paid_by`);

--
-- Indexes for table `departments`
--
ALTER TABLE `departments`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_dept_name` (`name`),
  ADD KEY `idx_dept_division` (`division`),
  ADD KEY `idx_dept_manager` (`manager_id`);

--
-- Indexes for table `email_log`
--
ALTER TABLE `email_log`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_email_memo` (`memo_id`),
  ADD KEY `idx_email_status` (`status`),
  ADD KEY `idx_email_date` (`created_at`),
  ADD KEY `fk_email_recipient` (`recipient_id`),
  ADD KEY `fk_email_sender` (`sent_by`),
  ADD KEY `idx_email_related` (`related_type`,`related_id`);

--
-- Indexes for table `leave_applications`
--
ALTER TABLE `leave_applications`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_leave_user` (`user_id`),
  ADD KEY `idx_leave_status` (`status`),
  ADD KEY `idx_leave_start_date` (`start_date`),
  ADD KEY `idx_leave_reviewer` (`reviewed_by`),
  ADD KEY `idx_leave_user_status` (`user_id`,`status`),
  ADD KEY `fk_leave_type` (`leave_type_id`);

--
-- Indexes for table `leave_types`
--
ALTER TABLE `leave_types`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_leave_type_code` (`code`),
  ADD KEY `idx_leave_type_active` (`is_active`,`sort_order`);

--
-- Indexes for table `memos`
--
ALTER TABLE `memos`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_memos_target` (`target_role`),
  ADD KEY `idx_memos_department` (`target_department_id`),
  ADD KEY `idx_memos_author` (`created_by`),
  ADD KEY `idx_memos_created` (`created_at`);

--
-- Indexes for table `memo_read_status`
--
ALTER TABLE `memo_read_status`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_memo_user` (`memo_id`,`user_id`),
  ADD KEY `idx_mrs_user` (`user_id`);

--
-- Indexes for table `public_holidays`
--
ALTER TABLE `public_holidays`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_holiday_date_name` (`holiday_date`,`name`),
  ADD KEY `idx_holiday_date` (`holiday_date`,`is_active`);

--
-- Indexes for table `settings`
--
ALTER TABLE `settings`
  ADD PRIMARY KEY (`setting_key`);

--
-- Indexes for table `users`
--
ALTER TABLE `users`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_users_employee_id` (`employee_id`),
  ADD UNIQUE KEY `uq_users_email` (`email`),
  ADD KEY `idx_users_role` (`role`),
  ADD KEY `idx_users_reset_token` (`reset_token`),
  ADD KEY `idx_users_department` (`department_id`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `attendance`
--
ALTER TABLE `attendance`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=13;

--
-- AUTO_INCREMENT for table `claims`
--
ALTER TABLE `claims`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `departments`
--
ALTER TABLE `departments`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=22;

--
-- AUTO_INCREMENT for table `email_log`
--
ALTER TABLE `email_log`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `leave_applications`
--
ALTER TABLE `leave_applications`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `leave_types`
--
ALTER TABLE `leave_types`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=12;

--
-- AUTO_INCREMENT for table `memos`
--
ALTER TABLE `memos`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `memo_read_status`
--
ALTER TABLE `memo_read_status`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=18;

--
-- AUTO_INCREMENT for table `public_holidays`
--
ALTER TABLE `public_holidays`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=45;

--
-- AUTO_INCREMENT for table `users`
--
ALTER TABLE `users`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=15;

--
-- Constraints for dumped tables
--

--
-- Constraints for table `attendance`
--
ALTER TABLE `attendance`
  ADD CONSTRAINT `fk_att_recorder` FOREIGN KEY (`recorded_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_att_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE;

--
-- Constraints for table `claims`
--
ALTER TABLE `claims`
  ADD CONSTRAINT `fk_claims_payer` FOREIGN KEY (`paid_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_claims_reviewer` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_claims_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE;

--
-- Constraints for table `departments`
--
ALTER TABLE `departments`
  ADD CONSTRAINT `fk_dept_manager` FOREIGN KEY (`manager_id`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE;

--
-- Constraints for table `email_log`
--
ALTER TABLE `email_log`
  ADD CONSTRAINT `fk_email_memo` FOREIGN KEY (`memo_id`) REFERENCES `memos` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_email_recipient` FOREIGN KEY (`recipient_id`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_email_sender` FOREIGN KEY (`sent_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE;

--
-- Constraints for table `leave_applications`
--
ALTER TABLE `leave_applications`
  ADD CONSTRAINT `fk_leave_reviewer` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_leave_type` FOREIGN KEY (`leave_type_id`) REFERENCES `leave_types` (`id`) ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_leave_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE;

--
-- Constraints for table `memos`
--
ALTER TABLE `memos`
  ADD CONSTRAINT `fk_memos_author` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_memos_department` FOREIGN KEY (`target_department_id`) REFERENCES `departments` (`id`) ON DELETE CASCADE ON UPDATE CASCADE;

--
-- Constraints for table `memo_read_status`
--
ALTER TABLE `memo_read_status`
  ADD CONSTRAINT `fk_mrs_memo` FOREIGN KEY (`memo_id`) REFERENCES `memos` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_mrs_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE;

--
-- Constraints for table `users`
--
ALTER TABLE `users`
  ADD CONSTRAINT `fk_users_department` FOREIGN KEY (`department_id`) REFERENCES `departments` (`id`) ON DELETE SET NULL ON UPDATE CASCADE;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
