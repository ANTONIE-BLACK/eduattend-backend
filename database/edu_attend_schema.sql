-- ============================================================
-- EDU-ATTEND — database schema (XAMPP: MariaDB / MySQL)
-- Database : edu_attend   (MySQL names can't contain "-" unquoted,
--            so the project "edu-attend" uses "edu_attend" here)
-- Engine   : InnoDB | Charset: utf8mb4
--
-- Run once from phpMyAdmin (Import tab) or:
--     mysql -u root < database/edu_attend_schema.sql
-- Then run setup/set_principal_password.php to set a real password.
--
-- This file does NOT drop an existing database. To start from
-- scratch, uncomment the DROP line below (this deletes all data).
-- ============================================================

-- DROP DATABASE IF EXISTS edu_attend;
CREATE DATABASE IF NOT EXISTS edu_attend
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE edu_attend;

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ============================================================
-- 1. STAFF — principal, bursars and teachers
-- ============================================================
CREATE TABLE IF NOT EXISTS staff (
    id                  INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    first_name          VARCHAR(80)  NOT NULL,
    last_name           VARCHAR(80)  NOT NULL,
    email               VARCHAR(150) NOT NULL UNIQUE,
    phone               VARCHAR(30)  NOT NULL,
    role                ENUM('principal','bursar','teacher') NOT NULL,
    gender              ENUM('M','F','Other') NULL,
    address             VARCHAR(255) NULL,
    date_of_birth       DATE NULL,
    qualification       VARCHAR(150) NULL,
    specialization      VARCHAR(150) NULL,
    hire_date           DATE NULL,
    staff_number        VARCHAR(20)  NOT NULL UNIQUE,
    max_classes         TINYINT UNSIGNED NOT NULL DEFAULT 4,
    status              ENUM('active','inactive') NOT NULL DEFAULT 'active',
    profile_picture_url VARCHAR(255) NULL,
    created_at          TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at          TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
                         ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_staff_role (role),
    INDEX idx_staff_status (status)
) ENGINE=InnoDB;

-- ============================================================
-- 2. PARENTS — parent/guardian records (a parent can have several children;
--    a child can have several parents). They sign in through `users`
--    with role = 'parent' and see the Parent Screen.
-- ============================================================
CREATE TABLE IF NOT EXISTS parents (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    first_name  VARCHAR(80)  NOT NULL,
    last_name   VARCHAR(80)  NOT NULL DEFAULT '',
    email       VARCHAR(150) NULL,
    phone       VARCHAR(30)  NULL,
    address     VARCHAR(255) NULL,
    occupation  VARCHAR(100) NULL,
    status      ENUM('active','inactive') NOT NULL DEFAULT 'active',
    created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
                 ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_parents_phone (phone),
    INDEX idx_parents_email (email)
) ENGINE=InnoDB;

-- ============================================================
-- 3. USERS — login accounts. Exactly one of staff_id / parent_id is set.
-- ============================================================
CREATE TABLE IF NOT EXISTS users (
    user_id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    staff_id        INT UNSIGNED NULL UNIQUE,
    parent_id       INT UNSIGNED NULL UNIQUE,
    username        VARCHAR(100) NOT NULL UNIQUE,
    password_hash   VARCHAR(255) NOT NULL,        -- bcrypt, never plain text
    role            ENUM('principal','bursar','teacher','parent') NOT NULL,
    is_first_login  TINYINT(1) NOT NULL DEFAULT 1,
    last_login_at   TIMESTAMP NULL DEFAULT NULL,
    created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
                     ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_users_staff FOREIGN KEY (staff_id) REFERENCES staff(id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_users_parent FOREIGN KEY (parent_id) REFERENCES parents(id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    INDEX idx_users_role (role)
) ENGINE=InnoDB;

-- ============================================================
-- 4. AUTH_TOKENS — bearer tokens issued by Auth::issueToken()
-- ============================================================
CREATE TABLE IF NOT EXISTS auth_tokens (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id     INT UNSIGNED NOT NULL,
    token       CHAR(64) NOT NULL UNIQUE,
    created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_tokens_user FOREIGN KEY (user_id) REFERENCES users(user_id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    INDEX idx_tokens_user (user_id),
    INDEX idx_tokens_expiry (expires_at)
) ENGINE=InnoDB;

-- ============================================================
-- 5. CLASSES — a class has at most one teacher
-- ============================================================
CREATE TABLE IF NOT EXISTS classes (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    class_name    VARCHAR(50) NOT NULL,
    class_stream  VARCHAR(50) NULL,
    class_code    VARCHAR(30) NULL,
    teacher_id    INT UNSIGNED NULL,               -- NULL = unassigned
    created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
                   ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_classes_teacher FOREIGN KEY (teacher_id) REFERENCES staff(id)
        ON DELETE SET NULL ON UPDATE CASCADE,
    UNIQUE KEY uq_class_name_stream (class_name, class_stream),
    INDEX idx_classes_teacher (teacher_id)
) ENGINE=InnoDB;

-- ============================================================
-- 6. STUDENTS — registered by StudentController::store()
--    admission_number is generated as STU-000001, STU-000002...
-- ============================================================
CREATE TABLE IF NOT EXISTS students (
    id                INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    admission_number  VARCHAR(20)  NOT NULL UNIQUE,
    first_name        VARCHAR(50)  NOT NULL,
    last_name         VARCHAR(50)  NOT NULL,
    class_id          INT UNSIGNED NOT NULL,
    gender            VARCHAR(10)  NULL,
    date_of_birth     DATE NULL,
    enrollment_date   DATE NULL,
    email             VARCHAR(100) NULL,
    phone             VARCHAR(20)  NULL,
    address           VARCHAR(255) NULL,
    parent_name       VARCHAR(120) NULL,
    parent_phone      VARCHAR(20)  NULL,
    parent_email      VARCHAR(100) NULL,
    status            ENUM('active','transferred','left') NOT NULL DEFAULT 'active',
    registered_by     INT UNSIGNED NULL,            -- staff.id
    created_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
                       ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_students_class FOREIGN KEY (class_id) REFERENCES classes(id)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_students_registrar FOREIGN KEY (registered_by) REFERENCES staff(id)
        ON DELETE SET NULL ON UPDATE CASCADE,
    INDEX idx_students_class (class_id),
    INDEX idx_students_name (last_name, first_name)
) ENGINE=InnoDB;

-- ============================================================
-- 7. STUDENT_PARENTS — links a student to one or more parents/guardians.
--    (students.parent_name/phone/email are kept as the contact captured at
--    registration; this table is what drives parent logins + notifications.)
-- ============================================================
CREATE TABLE IF NOT EXISTS student_parents (
    student_id    INT UNSIGNED NOT NULL,
    parent_id     INT UNSIGNED NOT NULL,
    relationship  ENUM('Mother','Father','Guardian','Other') NOT NULL DEFAULT 'Guardian',
    is_primary    TINYINT(1) NOT NULL DEFAULT 0,
    created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (student_id, parent_id),
    CONSTRAINT fk_sp_student FOREIGN KEY (student_id) REFERENCES students(id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_sp_parent FOREIGN KEY (parent_id) REFERENCES parents(id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    INDEX idx_sp_parent (parent_id)
) ENGINE=InnoDB;

-- ============================================================
-- 8. ATTENDANCE — one row per student per day.
--    The unique key is what makes AttendanceController::mark()'s
--    "ON DUPLICATE KEY UPDATE" work (re-marking a day overwrites it).
-- ============================================================
CREATE TABLE IF NOT EXISTS attendance (
    id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    student_id       INT UNSIGNED NOT NULL,
    class_id         INT UNSIGNED NOT NULL,
    attendance_date  DATE NOT NULL,
    status           ENUM('present','absent','late','excused') NOT NULL,
    marked_by        INT UNSIGNED NULL,              -- staff.id
    created_at       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
                      ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_att_student FOREIGN KEY (student_id) REFERENCES students(id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_att_class FOREIGN KEY (class_id) REFERENCES classes(id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_att_marker FOREIGN KEY (marked_by) REFERENCES staff(id)
        ON DELETE SET NULL ON UPDATE CASCADE,
    UNIQUE KEY uq_att_student_day (student_id, attendance_date),
    INDEX idx_att_class_date (class_id, attendance_date)
) ENGINE=InnoDB;

-- ============================================================
-- 9. PAYMENTS — recorded by the bursar (api/payments.php)
-- ============================================================
CREATE TABLE IF NOT EXISTS payments (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    student_id      INT UNSIGNED NOT NULL,
    amount          DECIMAL(12,2) NOT NULL,
    payment_method  ENUM('cash','bank_transfer','ecocash','swipe','mobile_money') NOT NULL,
    fee_type        VARCHAR(50)  NULL,
    term            VARCHAR(20)  NULL,
    academic_year   VARCHAR(20)  NULL,
    payment_date    DATE NOT NULL,
    reference       VARCHAR(50)  NULL,
    receipt_number  VARCHAR(30)  NULL UNIQUE,        -- RCP-YYYYMMDD-00001
    notes           VARCHAR(255) NULL,
    created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_payments_student FOREIGN KEY (student_id) REFERENCES students(id)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    INDEX idx_payments_student (student_id),
    INDEX idx_payments_date (payment_date)
) ENGINE=InnoDB;

-- ============================================================
-- 10. FEE_STRUCTURE — not used by the code yet (fees.php returns an
--    empty list), added so the feature has somewhere to live.
-- ============================================================
CREATE TABLE IF NOT EXISTS fee_structure (
    id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    class_id       INT UNSIGNED NULL,                -- NULL = applies to all classes
    fee_type       VARCHAR(50)  NOT NULL,
    amount         DECIMAL(12,2) NOT NULL,
    term           VARCHAR(20)  NULL,
    academic_year  VARCHAR(20)  NOT NULL,
    created_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_fee_class FOREIGN KEY (class_id) REFERENCES classes(id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    UNIQUE KEY uq_fee_item (class_id, fee_type, term, academic_year)
) ENGINE=InnoDB;

-- ============================================================
-- 11. REPORTS — submitted by staff, reviewed by the principal
-- ============================================================
CREATE TABLE IF NOT EXISTS reports (
    id                INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    report_title      VARCHAR(200) NOT NULL,
    report_type       VARCHAR(50)  NOT NULL,         -- fee, financial, student, staff, other
    description       TEXT NULL,
    academic_year     VARCHAR(20)  NULL,
    term              VARCHAR(20)  NULL,
    class_id          INT UNSIGNED NULL,
    month             VARCHAR(20)  NULL,
    content           TEXT NULL,
    remarks           TEXT NULL,
    challenges        TEXT NULL,
    recommendations   TEXT NULL,
    file_path         VARCHAR(255) NULL,
    uploaded_by       INT UNSIGNED NOT NULL,         -- staff.id
    uploaded_date     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    status            ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
    rejection_reason  VARCHAR(500) NULL,
    reviewed_by       INT UNSIGNED NULL,             -- staff.id (principal)
    reviewed_at       TIMESTAMP NULL DEFAULT NULL,
    CONSTRAINT fk_reports_uploader FOREIGN KEY (uploaded_by) REFERENCES staff(id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_reports_reviewer FOREIGN KEY (reviewed_by) REFERENCES staff(id)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_reports_class FOREIGN KEY (class_id) REFERENCES classes(id)
        ON DELETE SET NULL ON UPDATE CASCADE,
    INDEX idx_reports_status (status),
    INDEX idx_reports_uploader (uploaded_by)
) ENGINE=InnoDB;

-- ============================================================
-- 12. NOTIFICATIONS
-- ============================================================
CREATE TABLE IF NOT EXISTS notifications (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id     INT UNSIGNED NOT NULL,               -- recipient
    sender_id   INT UNSIGNED NULL,                   -- NULL = system
    title       VARCHAR(150) NOT NULL,
    message     VARCHAR(500) NOT NULL,
    type        ENUM('report_uploaded','report_approved','report_rejected',
                     'payment_recorded','student_registered','attendance_alert','general')
                NOT NULL DEFAULT 'general',
    report_id   INT UNSIGNED NULL,
    is_read     TINYINT(1) NOT NULL DEFAULT 0,
    created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_notif_user FOREIGN KEY (user_id) REFERENCES users(user_id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_notif_sender FOREIGN KEY (sender_id) REFERENCES users(user_id)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_notif_report FOREIGN KEY (report_id) REFERENCES reports(id)
        ON DELETE SET NULL ON UPDATE CASCADE,
    INDEX idx_notif_user_read (user_id, is_read)
) ENGINE=InnoDB;

-- ============================================================
-- 13. ED 46 (C1) CENSUS — header table + one child table per
--     repeating section (D–K, O). Same columns the app already sends.
-- ============================================================
CREATE TABLE IF NOT EXISTS census_forms (
    id                         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    census_year                VARCHAR(10) NOT NULL,

    -- Section A: School identification
    emis_number                VARCHAR(30)  NULL,
    school_name                VARCHAR(200) NOT NULL,
    reg_number                 VARCHAR(50)  NULL,
    reg_status                 ENUM('Registered','Satellite','Unregistered') NULL,
    department_code            VARCHAR(30)  NULL,
    station_code               VARCHAR(30)  NULL,
    year_opened                YEAR NULL,
    zimsec_centre_no           VARCHAR(30)  NULL,
    mother_emis                VARCHAR(30)  NULL,
    mother_reg_no              VARCHAR(50)  NULL,

    -- Section B: Address and head details
    physical_address           VARCHAR(500) NULL,
    postal_address             VARCHAR(500) NULL,
    suburb_village             VARCHAR(100) NULL,
    cluster_number             VARCHAR(30)  NULL,
    cluster_name               VARCHAR(100) NULL,
    ward_number                VARCHAR(30)  NULL,
    district                   VARCHAR(100) NULL,
    province                   VARCHAR(100) NULL,
    gps_latitude               DECIMAL(9,6) NULL,
    gps_longitude              DECIMAL(9,6) NULL,
    school_area_code           VARCHAR(10)  NULL,
    school_phone               VARCHAR(30)  NULL,
    school_mobile              VARCHAR(30)  NULL,
    school_email               VARCHAR(150) NULL,
    dist_to_district_office_km SMALLINT UNSIGNED NULL,
    furthest_walk_dist_km      SMALLINT UNSIGNED NULL,
    furthest_travel_dist_km    SMALLINT UNSIGNED NULL,
    ra_type                    VARCHAR(100) NULL,
    ra_name                    VARCHAR(150) NULL,
    ra_address                 VARCHAR(500) NULL,
    ra_area_code               VARCHAR(10)  NULL,
    ra_phone                   VARCHAR(30)  NULL,
    ra_mobile                  VARCHAR(30)  NULL,
    ra_email                   VARCHAR(150) NULL,
    head_surname               VARCHAR(80)  NULL,
    head_other_names           VARCHAR(100) NULL,
    head_cell                  VARCHAR(30)  NULL,
    head_area_code             VARCHAR(10)  NULL,
    head_phone                 VARCHAR(30)  NULL,
    head_email                 VARCHAR(150) NULL,

    -- Section C: School characteristics
    school_level               VARCHAR(50) NULL,
    num_sessions               VARCHAR(50) NULL,
    service_type               VARCHAR(80) NULL,
    mode_of_operation          VARCHAR(50) NULL,
    capitation_type            VARCHAR(10) NULL,
    classification             VARCHAR(30) NULL,
    location_type              VARCHAR(50) NULL,
    clinical_remedial          ENUM('Yes','No') NULL,
    multi_grade                ENUM('Yes','No') NULL,
    multi_grade_grades         LONGTEXT NULL,        -- JSON array, stored as text

    -- Section M: School Development Committee
    has_sdc                    ENUM('Yes','No') NULL,
    sdc_community_reps         ENUM('Yes','No') NULL,
    sdc_minutes_kept           ENUM('Yes','No') NULL,
    sdc_meeting_frequency      VARCHAR(30) NULL,

    -- Section N: Disasters
    hazards_selected           LONGTEXT NULL,        -- JSON array
    has_drr_plan               ENUM('Yes','No') NULL,
    has_drr_committee          ENUM('Yes','No') NULL,
    drr_training               ENUM('Yes','No') NULL,

    -- Section L: Income-generating projects
    igp_projects_selected      LONGTEXT NULL,        -- JSON array

    -- Workflow
    status                     ENUM('draft','submitted') NOT NULL DEFAULT 'draft',
    submitted_by               INT UNSIGNED NOT NULL,  -- staff.id (principal)
    submitted_date             TIMESTAMP NULL DEFAULT NULL,
    created_at                 TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at                 TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
                                ON UPDATE CURRENT_TIMESTAMP,

    CONSTRAINT fk_census_submitter FOREIGN KEY (submitted_by) REFERENCES staff(id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    UNIQUE KEY uq_census_school_year (emis_number, census_year),
    INDEX idx_census_year (census_year),
    INDEX idx_census_status (status)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS census_ict (            -- Section D
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    census_form_id  INT UNSIGNED NOT NULL,
    category        VARCHAR(100) NOT NULL,
    desktops        INT UNSIGNED NOT NULL DEFAULT 0,
    laptops         INT UNSIGNED NOT NULL DEFAULT 0,
    tablets         INT UNSIGNED NOT NULL DEFAULT 0,
    CONSTRAINT fk_ict_form FOREIGN KEY (census_form_id) REFERENCES census_forms(id)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS census_enrolment (      -- Section E
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    census_form_id  INT UNSIGNED NOT NULL,
    category        VARCHAR(100) NOT NULL,
    grade           VARCHAR(20)  NOT NULL,
    value           INT UNSIGNED NOT NULL DEFAULT 0,
    CONSTRAINT fk_enrolment_form FOREIGN KEY (census_form_id) REFERENCES census_forms(id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    UNIQUE KEY uq_enrolment_cell (census_form_id, category, grade)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS census_textbooks (      -- Section F
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    census_form_id  INT UNSIGNED NOT NULL,
    subject         VARCHAR(100) NOT NULL,
    grade           VARCHAR(20)  NOT NULL,
    tb_count        INT UNSIGNED NOT NULL DEFAULT 0,
    syl_count       INT UNSIGNED NOT NULL DEFAULT 0,
    CONSTRAINT fk_textbooks_form FOREIGN KEY (census_form_id) REFERENCES census_forms(id)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS census_staff_entries (  -- Section G
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    census_form_id  INT UNSIGNED NOT NULL,
    staff_name      VARCHAR(150) NOT NULL,
    ec_number       VARCHAR(30)  NULL,
    date_joined     DATE NULL,
    gender          ENUM('M','F') NULL,
    qualification   VARCHAR(100) NULL,
    grade_taught    VARCHAR(50)  NULL,
    CONSTRAINT fk_staffentries_form FOREIGN KEY (census_form_id) REFERENCES census_forms(id)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS census_blocks (         -- Section H
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    census_form_id  INT UNSIGNED NOT NULL,
    block_name      VARCHAR(100) NOT NULL,
    num_rooms       INT UNSIGNED NOT NULL DEFAULT 0,
    wall_material   VARCHAR(50) NULL,
    roof_material   VARCHAR(50) NULL,
    floor_material  VARCHAR(50) NULL,
    `condition`     ENUM('Good','Fair','Poor','Dilapidated') NULL,
    CONSTRAINT fk_blocks_form FOREIGN KEY (census_form_id) REFERENCES census_forms(id)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS census_toilets (        -- Section I
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    census_form_id  INT UNSIGNED NOT NULL,
    toilet_type     VARCHAR(50) NOT NULL,
    for_whom        VARCHAR(50) NOT NULL,
    toilet_count    INT UNSIGNED NOT NULL DEFAULT 0,
    functional      ENUM('Yes','No') NOT NULL DEFAULT 'Yes',
    CONSTRAINT fk_toilets_form FOREIGN KEY (census_form_id) REFERENCES census_forms(id)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS census_finance (        -- Section J
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    census_form_id  INT UNSIGNED NOT NULL,
    entry_type      ENUM('revenue','expenditure') NOT NULL,
    category        VARCHAR(100) NOT NULL,
    amount          DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    CONSTRAINT fk_finance_form FOREIGN KEY (census_form_id) REFERENCES census_forms(id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    UNIQUE KEY uq_finance_cell (census_form_id, entry_type, category)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS census_nfe (            -- Section K
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    census_form_id  INT UNSIGNED NOT NULL,
    programme       VARCHAR(100) NOT NULL,
    male_learners   INT UNSIGNED NOT NULL DEFAULT 0,
    female_learners INT UNSIGNED NOT NULL DEFAULT 0,
    age_range       VARCHAR(30) NULL,
    CONSTRAINT fk_nfe_form FOREIGN KEY (census_form_id) REFERENCES census_forms(id)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS census_damage (         -- Section O
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    census_form_id  INT UNSIGNED NOT NULL,
    facility        VARCHAR(150) NOT NULL,
    damage_type     VARCHAR(50) NULL,
    cause           VARCHAR(50) NULL,
    extent          ENUM('Minor','Major','Total Loss') NULL,
    repair_cost     DECIMAL(12,2) NULL,
    CONSTRAINT fk_damage_form FOREIGN KEY (census_form_id) REFERENCES census_forms(id)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB;

SET FOREIGN_KEY_CHECKS = 1;

-- ============================================================
-- 14. VIEWS
-- ============================================================
CREATE OR REPLACE VIEW v_staff_with_class_count AS
SELECT s.*,
       (SELECT COUNT(*) FROM classes c WHERE c.teacher_id = s.id) AS class_count
FROM staff s;

CREATE OR REPLACE VIEW v_student_payment_totals AS
SELECT st.id AS student_id, st.admission_number, st.first_name, st.last_name,
       st.class_id, COALESCE(SUM(p.amount), 0) AS total_paid
FROM students st
LEFT JOIN payments p ON p.student_id = st.id
GROUP BY st.id, st.admission_number, st.first_name, st.last_name, st.class_id;

CREATE OR REPLACE VIEW v_attendance_summary AS
SELECT class_id, attendance_date,
       SUM(status = 'present') AS present,
       SUM(status = 'absent')  AS absent,
       SUM(status = 'late')    AS late,
       SUM(status = 'excused') AS excused,
       COUNT(*)                AS total
FROM attendance
GROUP BY class_id, attendance_date;

-- ============================================================
-- 15. SEED DATA
--     The principal's password_hash below is an intentionally
--     unusable placeholder. Run setup/set_principal_password.php
--     once to set a real bcrypt hash — until then nobody can log in.
-- ============================================================
INSERT INTO staff
    (first_name, last_name, email, phone, role, staff_number, max_classes, status)
SELECT 'System', 'Principal', 'principal@school.com', '0000000000',
       'principal', 'STF-0001', 0, 'active'
WHERE NOT EXISTS (SELECT 1 FROM staff WHERE email = 'principal@school.com');

INSERT INTO users (staff_id, username, password_hash, role, is_first_login)
SELECT id, 'principal@school.com', '!UNSET!', 'principal', 0
FROM staff
WHERE email = 'principal@school.com'
  AND NOT EXISTS (SELECT 1 FROM users WHERE username = 'principal@school.com');

-- Sample classes — only inserted when the table is empty, so
-- re-running this file never duplicates them. Edit to match the
-- school's real streams.
INSERT INTO classes (class_name, class_stream, class_code)
SELECT x.class_name, x.class_stream, x.class_code FROM (
    SELECT 'ECD A' AS class_name, NULL AS class_stream, 'ECDA' AS class_code
    UNION ALL SELECT 'ECD B', NULL, 'ECDB'
    UNION ALL SELECT 'Grade 1', 'A', 'G1A'
    UNION ALL SELECT 'Grade 2', 'A', 'G2A'
    UNION ALL SELECT 'Grade 3', 'A', 'G3A'
    UNION ALL SELECT 'Grade 4', 'A', 'G4A'
    UNION ALL SELECT 'Grade 5', 'A', 'G5A'
    UNION ALL SELECT 'Grade 6', 'A', 'G6A'
    UNION ALL SELECT 'Grade 7', 'A', 'G7A'
) AS x
WHERE NOT EXISTS (SELECT 1 FROM classes);
