-- ============================================================
-- EDU-ATTEND migration 002 — parents, parent logins, new notification type.
--
-- ONLY for a database you already created with the first edu_attend schema.
-- (Fresh installs: just import edu_attend_schema.sql, which already has this.)
-- Run ONCE. Take a phpMyAdmin Export backup first.
-- ============================================================
USE edu_attend;

CREATE TABLE parents (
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

CREATE TABLE student_parents (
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

-- A user is now either a staff member or a parent.
ALTER TABLE users
    MODIFY staff_id INT UNSIGNED NULL,
    ADD COLUMN parent_id INT UNSIGNED NULL AFTER staff_id,
    ADD UNIQUE KEY uq_users_parent (parent_id),
    ADD CONSTRAINT fk_users_parent FOREIGN KEY (parent_id) REFERENCES parents(id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    MODIFY role ENUM('principal','bursar','teacher','parent') NOT NULL;

ALTER TABLE notifications
    MODIFY type ENUM('report_uploaded','report_approved','report_rejected',
                     'payment_recorded','student_registered','attendance_alert','general')
        NOT NULL DEFAULT 'general';

-- Next step: link the parent details already typed into existing students
-- (students.parent_name / parent_phone / parent_email) with:
--     php setup/backfill_parents.php --create-accounts
