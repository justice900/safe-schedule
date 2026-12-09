-- =============================================================
-- جدول آمن | Safe Schedule — قاعدة البيانات (MySQL / MariaDB)
-- التشغيل: phpMyAdmin ← Import ← اختر هذا الملف
-- =============================================================

SET NAMES utf8mb4;

CREATE DATABASE IF NOT EXISTS safe_schedule
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE safe_schedule;

DROP TABLE IF EXISTS users;
DROP TABLE IF EXISTS schedule_items;
DROP TABLE IF EXISTS schedules;
DROP TABLE IF EXISTS shifts;
DROP TABLE IF EXISTS settings;
DROP TABLE IF EXISTS employees;

-- الموظفون
CREATE TABLE employees (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name          VARCHAR(100) NOT NULL,
  weekly_limit  TINYINT UNSIGNED NOT NULL DEFAULT 40,      -- الحد الأسبوعي للساعات
  created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT chk_emp_limit CHECK (weekly_limit BETWEEN 8 AND 60)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- إعدادات قواعد السلامة (صف واحد فقط id = 1)
CREATE TABLE settings (
  id           TINYINT UNSIGNED PRIMARY KEY DEFAULT 1,
  min_rest     TINYINT UNSIGNED NOT NULL DEFAULT 11,       -- أقل راحة بين ورديتين (ساعة)
  max_nights   TINYINT UNSIGNED NOT NULL DEFAULT 3,        -- أقصى ليالٍ متتالية
  max_days     TINYINT UNSIGNED NOT NULL DEFAULT 5,        -- أقصى أيام عمل متتالية
  max_hours    TINYINT UNSIGNED NOT NULL DEFAULT 40,       -- سقف الساعات الأسبوعية
  max_fatigue  DECIMAL(4,1)     NOT NULL DEFAULT 8.0,      -- حد التعب التراكمي
  CONSTRAINT chk_single_row CHECK (id = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- أنواع الورديات (الليلية تنتهي 30 = الساعة 6 صباح اليوم التالي)
CREATE TABLE shifts (
  code        CHAR(1) PRIMARY KEY,                          -- M / E / N
  name        VARCHAR(20) NOT NULL,
  start_hour  TINYINT UNSIGNED NOT NULL,
  end_hour    TINYINT UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- الجدول الأسبوعي المعتمد
CREATE TABLE schedules (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  week_start    DATE NOT NULL,
  coverage      TINYINT UNSIGNED NOT NULL DEFAULT 1,        -- عدد الموظفين لكل وردية
  search_nodes  INT UNSIGNED NOT NULL DEFAULT 0,            -- عدد حالات البحث في Backtracking
  created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT chk_coverage CHECK (coverage BETWEEN 1 AND 2)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- تفاصيل الجدول: من يعمل في أي يوم وأي وردية
CREATE TABLE schedule_items (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  schedule_id  INT UNSIGNED NOT NULL,
  employee_id  INT UNSIGNED NOT NULL,
  day_index    TINYINT UNSIGNED NOT NULL,                   -- 0 = أول يوم في الأسبوع ... 6
  shift_code   CHAR(1) NOT NULL,
  slot_index   TINYINT UNSIGNED NOT NULL DEFAULT 0,         -- رقم المقعد عند تغطية موظفين
  CONSTRAINT fk_item_schedule FOREIGN KEY (schedule_id) REFERENCES schedules(id) ON DELETE CASCADE,
  CONSTRAINT fk_item_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
  CONSTRAINT fk_item_shift    FOREIGN KEY (shift_code)  REFERENCES shifts(code),
  CONSTRAINT uq_slot      UNIQUE (schedule_id, day_index, shift_code, slot_index),  -- المقعد لا يتكرر
  CONSTRAINT uq_emp_shift UNIQUE (schedule_id, employee_id, day_index, shift_code), -- الموظف لا يتكرر في نفس الوردية
  CONSTRAINT chk_day CHECK (day_index BETWEEN 0 AND 6)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- المستخدمون والصلاحيات
-- owner: كل الصلاحيات · supervisor: الجدول والتعديل عليه · employee: جدوله فقط
-- حساب المالك يُنشأ من شاشة التطبيق أول مرة (لا توجد كلمة مرور افتراضية)
CREATE TABLE users (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  username       VARCHAR(50)  NOT NULL UNIQUE,
  display_name   VARCHAR(100) NOT NULL,
  password_hash  VARCHAR(255) NOT NULL,                      -- password_hash() بخوارزمية bcrypt
  role           ENUM('owner','supervisor','employee') NOT NULL,
  employee_id    INT UNSIGNED NULL UNIQUE,                   -- لحسابات الموظفين فقط
  created_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_user_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------- بيانات أولية ----------------
INSERT INTO settings (id) VALUES (1);

INSERT INTO shifts (code, name, start_hour, end_hour) VALUES
  ('M', 'صباحية', 6, 14),
  ('E', 'مسائية', 14, 22),
  ('N', 'ليلية', 22, 30);

INSERT INTO employees (name, weekly_limit) VALUES
  ('أحمد محمد', 40), ('خالد علي', 40), ('سعد عبدالله', 40), ('محمد فهد', 40),
  ('عبدالرحمن صالح', 40), ('تركي ناصر', 40), ('يوسف حسن', 40), ('عمر إبراهيم', 40);
