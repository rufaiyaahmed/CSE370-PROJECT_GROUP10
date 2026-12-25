-- =====================================================================
--  BorrowBuddy - Database Schema
--  CSE370 Database Systems Project
--
--  Creates the `borrowbuddy` database: 11 tables + 1 view.
--    * Engine  : InnoDB  (foreign keys + transactions)
--    * Charset : utf8mb4 (full Unicode)
--
--  How to run it
--    * Command line : php scripts/setup.php   (also loads seed.sql)
--    * phpMyAdmin   : Import this file first, then import seed.sql
--
--  Safe to run more than once: tables are only created if missing.
--
--  Note: `user` and `transaction` are MySQL keywords, so these two
--  table names are always written inside backticks.
-- =====================================================================

CREATE DATABASE IF NOT EXISTS borrowbuddy
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE borrowbuddy;


-- ---------------------------------------------------------------------
-- 1. USER  (superclass of STUDENT and ADMIN)
--    Attributes shared by every person in the system.
--    Change from the original: the password column moved to ADMIN,
--    because students never log in and must not need a password.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `user` (
    user_id     INT          NOT NULL AUTO_INCREMENT,
    name        VARCHAR(100) NOT NULL,
    email       VARCHAR(100) NOT NULL,
    phone       VARCHAR(20)  NULL,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id),
    CONSTRAINT uq_user_email UNIQUE (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ---------------------------------------------------------------------
-- 2. STUDENT  (subclass of USER, 1:1 with USER)
--    student_id is the university ID (e.g. 21101001) and is the key,
--    exactly as in the original EER diagram. It is VARCHAR because an
--    ID is a label that we never do arithmetic with.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS student (
    student_id  VARCHAR(20) NOT NULL,
    user_id     INT         NOT NULL,
    PRIMARY KEY (student_id),
    CONSTRAINT uq_student_user UNIQUE (user_id),          -- 1:1 with USER
    CONSTRAINT fk_student_user FOREIGN KEY (user_id)
        REFERENCES `user` (user_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ---------------------------------------------------------------------
-- 3. ADMIN  (subclass of USER, 1:1 with USER)
--    Only administrators log in, so only they have a username and a
--    password. The password is stored as a password_hash() value.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS admin (
    user_id        INT          NOT NULL,
    username       VARCHAR(50)  NOT NULL,
    password_hash  VARCHAR(255) NOT NULL,
    PRIMARY KEY (user_id),
    CONSTRAINT uq_admin_username UNIQUE (username),
    CONSTRAINT fk_admin_user FOREIGN KEY (user_id)
        REFERENCES `user` (user_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ---------------------------------------------------------------------
-- 4. ITEM  (posts: STUDENT 1 : N ITEM)
--    owner_student_id is NULL for items owned by the BorrowBuddy shared
--    inventory (items added directly by the administrator).
--    availability_status and approval_status are kept separate:
--      approval     = may the item appear on the public website?
--      availability = can it be borrowed right now?
--    is_archived hides an item without deleting its borrowing history.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS item (
    item_id              INT           NOT NULL AUTO_INCREMENT,
    item_name            VARCHAR(100)  NOT NULL,
    description          TEXT          NOT NULL,
    category             VARCHAR(50)   NOT NULL,
    item_condition       ENUM('New', 'Like New', 'Good', 'Fair', 'Poor')   NOT NULL DEFAULT 'Good',
    availability_status  ENUM('Available', 'Borrowed', 'Unavailable')     NOT NULL DEFAULT 'Available',
    approval_status      ENUM('Pending', 'Approved', 'Rejected')          NOT NULL DEFAULT 'Pending',
    max_borrow_days      INT           NOT NULL DEFAULT 7,
    image_path           VARCHAR(255)  NULL,
    owner_student_id     VARCHAR(20)   NULL,
    tracking_code        VARCHAR(20)   NULL,      -- private reference for the student who listed it
    admin_note           VARCHAR(255)  NULL,      -- e.g. reason for rejection
    is_archived          TINYINT(1)    NOT NULL DEFAULT 0,
    created_at           DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (item_id),
    CONSTRAINT uq_item_tracking_code UNIQUE (tracking_code),
    INDEX idx_item_public (approval_status, is_archived, availability_status),
    INDEX idx_item_category (category),
    CONSTRAINT fk_item_owner FOREIGN KEY (owner_student_id)
        REFERENCES student (student_id) ON UPDATE CASCADE,
    CONSTRAINT chk_item_max_days CHECK (max_borrow_days BETWEEN 1 AND 30)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ---------------------------------------------------------------------
-- 5. BORROW_REQUEST  (sends: STUDENT 1 : N BORROW_REQUEST)
--    Fix from the original: item_id was missing, so a request did not
--    say WHICH item the student wanted. Every request now names its item.
--    tracking_code is the student's private reference (no login needed).
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS borrow_request (
    request_id             INT           NOT NULL AUTO_INCREMENT,
    tracking_code          VARCHAR(20)   NOT NULL,
    student_id             VARCHAR(20)   NOT NULL,
    item_id                INT           NOT NULL,
    request_date           DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    requested_borrow_date  DATE          NOT NULL,
    requested_return_date  DATE          NOT NULL,
    purpose                VARCHAR(255)  NULL,
    status                 ENUM('Pending', 'Approved', 'Rejected', 'Cancelled') NOT NULL DEFAULT 'Pending',
    admin_note             VARCHAR(255)  NULL,
    PRIMARY KEY (request_id),
    CONSTRAINT uq_request_tracking_code UNIQUE (tracking_code),
    -- (request_id, item_id) is unique because request_id alone is unique.
    -- TRANSACTION points to this pair, so a transaction can only use the
    -- same item that its request asked for.
    CONSTRAINT uq_request_item UNIQUE (request_id, item_id),
    INDEX idx_request_status (status),
    CONSTRAINT fk_request_student FOREIGN KEY (student_id)
        REFERENCES student (student_id) ON UPDATE CASCADE,
    CONSTRAINT fk_request_item FOREIGN KEY (item_id)
        REFERENCES item (item_id),
    CONSTRAINT chk_request_dates CHECK (requested_return_date > requested_borrow_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ---------------------------------------------------------------------
-- 6. TRANSACTION  (results_in: BORROW_REQUEST 1 : 1 TRANSACTION,
--                  involved_in: ITEM 1 : N TRANSACTION)
--    Created when the administrator approves a request.
--    overdue_days and the fine amount are DERIVED attributes, so they
--    are not stored here: see the transaction_details view below.
--    "Overdue" is not a stored status either: it is calculated from
--    expected_return_date and today's date.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `transaction` (
    transaction_id        INT           NOT NULL AUTO_INCREMENT,
    request_id            INT           NOT NULL,
    item_id               INT           NOT NULL,
    borrow_date           DATE          NOT NULL,
    expected_return_date  DATE          NOT NULL,
    actual_return_date    DATE          NULL,
    status                ENUM('Active', 'Returned') NOT NULL DEFAULT 'Active',
    daily_fine_rate       DECIMAL(8,2)  NOT NULL DEFAULT 10.00,
    -- Helper column calculated by MySQL: equals item_id while the
    -- transaction is Active and NULL after the item is returned.
    -- A UNIQUE index ignores NULLs, so the index below allows only ONE
    -- active transaction per item, but any number of returned ones.
    active_item_id        INT GENERATED ALWAYS AS (IF(status = 'Active', item_id, NULL)) STORED,
    PRIMARY KEY (transaction_id),
    CONSTRAINT uq_transaction_request UNIQUE (request_id),        -- one request -> at most one transaction
    CONSTRAINT uq_one_active_per_item UNIQUE (active_item_id),    -- one item -> at most one active transaction
    INDEX idx_transaction_status (status, expected_return_date),
    CONSTRAINT fk_transaction_request FOREIGN KEY (request_id, item_id)
        REFERENCES borrow_request (request_id, item_id),
    CONSTRAINT fk_transaction_item FOREIGN KEY (item_id)
        REFERENCES item (item_id),
    CONSTRAINT chk_transaction_dates  CHECK (expected_return_date > borrow_date),
    CONSTRAINT chk_transaction_return CHECK (actual_return_date IS NULL OR actual_return_date >= borrow_date),
    CONSTRAINT chk_transaction_status CHECK (
        (status = 'Active'   AND actual_return_date IS NULL) OR
        (status = 'Returned' AND actual_return_date IS NOT NULL)
    ),
    CONSTRAINT chk_transaction_rate CHECK (daily_fine_rate >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ---------------------------------------------------------------------
-- 7. OVERDUE_FINE  (generates: TRANSACTION 1 : 1 OVERDUE_FINE)
--    A fine record is created when a late item is returned (the fine is
--    then final). The amount is NOT stored because it is derived:
--      overdue_days x daily_fine_rate   (see transaction_details)
--    UNIQUE(transaction_id) stops duplicate fines for one transaction.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS overdue_fine (
    fine_id         INT       NOT NULL AUTO_INCREMENT,
    transaction_id  INT       NOT NULL,
    payment_status  ENUM('Unpaid', 'Paid') NOT NULL DEFAULT 'Unpaid',
    paid_date       DATE      NULL,
    created_at      DATETIME  NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (fine_id),
    CONSTRAINT uq_fine_transaction UNIQUE (transaction_id),
    CONSTRAINT fk_fine_transaction FOREIGN KEY (transaction_id)
        REFERENCES `transaction` (transaction_id),
    CONSTRAINT chk_fine_paid_date CHECK (
        (payment_status = 'Paid'   AND paid_date IS NOT NULL) OR
        (payment_status = 'Unpaid' AND paid_date IS NULL)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ---------------------------------------------------------------------
-- 8. DAMAGE_REPORT  (results_in: TRANSACTION 1 : 1 DAMAGE_REPORT,
--                    reviews:    ADMIN 1 : N DAMAGE_REPORT)
--    Kept separate from OVERDUE_FINE: damage compensation and late
--    fines are different money records.
--    evidence_image is stored OUTSIDE the public web folder.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS damage_report (
    report_id            INT            NOT NULL AUTO_INCREMENT,
    transaction_id       INT            NOT NULL,
    admin_id             INT            NOT NULL,
    description          TEXT           NOT NULL,
    evidence_image       VARCHAR(255)   NULL,
    borrower_response    TEXT           NULL,
    compensation_amount  DECIMAL(10,2)  NOT NULL DEFAULT 0.00,
    report_status        ENUM('Open', 'Under Review', 'Resolved')       NOT NULL DEFAULT 'Open',
    payment_status       ENUM('Unpaid', 'Paid', 'Not Applicable')      NOT NULL DEFAULT 'Not Applicable',
    final_resolution     TEXT           NULL,
    created_at           DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (report_id),
    CONSTRAINT uq_damage_transaction UNIQUE (transaction_id),
    INDEX idx_damage_status (report_status),
    CONSTRAINT fk_damage_transaction FOREIGN KEY (transaction_id)
        REFERENCES `transaction` (transaction_id),
    CONSTRAINT fk_damage_admin FOREIGN KEY (admin_id)
        REFERENCES admin (user_id),
    CONSTRAINT chk_damage_amount CHECK (compensation_amount >= 0),
    -- No compensation -> payment is "Not Applicable"; otherwise Paid/Unpaid
    CONSTRAINT chk_damage_payment CHECK (
        (compensation_amount = 0 AND payment_status = 'Not Applicable') OR
        (compensation_amount > 0 AND payment_status IN ('Unpaid', 'Paid'))
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ---------------------------------------------------------------------
-- 9. REVIEW  (writes: STUDENT 1 : N REVIEW)   - supporting table
--    Improvement: a review now says which item it is about, and a
--    student can review the same item only once.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS review (
    review_id    INT          NOT NULL AUTO_INCREMENT,
    student_id   VARCHAR(20)  NOT NULL,
    item_id      INT          NOT NULL,
    rating       TINYINT      NOT NULL,
    feedback     TEXT         NULL,
    review_date  DATE         NOT NULL,
    PRIMARY KEY (review_id),
    CONSTRAINT uq_review_student_item UNIQUE (student_id, item_id),
    CONSTRAINT fk_review_student FOREIGN KEY (student_id)
        REFERENCES student (student_id) ON UPDATE CASCADE,
    CONSTRAINT fk_review_item FOREIGN KEY (item_id)
        REFERENCES item (item_id) ON DELETE CASCADE,
    CONSTRAINT chk_review_rating CHECK (rating BETWEEN 1 AND 5)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ---------------------------------------------------------------------
-- 10. SAVES  (saves: STUDENT M : N ITEM)   - supporting table
--     Many-to-many relationship with a composite primary key.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS saves (
    student_id  VARCHAR(20)  NOT NULL,
    item_id     INT          NOT NULL,
    saved_date  DATE         NOT NULL,
    PRIMARY KEY (student_id, item_id),
    CONSTRAINT fk_saves_student FOREIGN KEY (student_id)
        REFERENCES student (student_id) ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_saves_item FOREIGN KEY (item_id)
        REFERENCES item (item_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ---------------------------------------------------------------------
-- 11. NOTIFICATION  (receives: USER 1 : N NOTIFICATION) - supporting table
--     The application adds a row whenever something happens to a
--     student's listing, request, fine or damage report.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS notification (
    notification_id  INT           NOT NULL AUTO_INCREMENT,
    user_id          INT           NOT NULL,
    type             VARCHAR(30)   NOT NULL,
    message          VARCHAR(255)  NOT NULL,
    is_read          TINYINT(1)    NOT NULL DEFAULT 0,
    created_at       DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (notification_id),
    INDEX idx_notification_user (user_id, is_read),
    CONSTRAINT fk_notification_user FOREIGN KEY (user_id)
        REFERENCES `user` (user_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ---------------------------------------------------------------------
-- VIEW: transaction_details
--   One row per transaction with the borrower, the item and the
--   DERIVED attributes calculated live by MySQL:
--     overdue_days = MAX(0, (return date or today) - expected return date)
--     fine_amount  = overdue_days x daily_fine_rate
--   The PHP pages read from this view so the formula exists in one place.
-- ---------------------------------------------------------------------
CREATE OR REPLACE SQL SECURITY INVOKER VIEW transaction_details AS
SELECT
    t.transaction_id,
    t.request_id,
    t.item_id,
    i.item_name,
    i.category,
    r.student_id,
    u.user_id                AS borrower_user_id,
    u.name                   AS borrower_name,
    u.email                  AS borrower_email,
    u.phone                  AS borrower_phone,
    r.tracking_code,
    t.borrow_date,
    t.expected_return_date,
    t.actual_return_date,
    t.status,
    t.daily_fine_rate,
    GREATEST(DATEDIFF(COALESCE(t.actual_return_date, CURDATE()), t.expected_return_date), 0)
        AS overdue_days,
    GREATEST(DATEDIFF(COALESCE(t.actual_return_date, CURDATE()), t.expected_return_date), 0)
        * t.daily_fine_rate  AS fine_amount,
    (t.status = 'Active' AND t.expected_return_date < CURDATE()) AS is_overdue,
    f.fine_id,
    f.payment_status         AS fine_payment_status,
    f.paid_date              AS fine_paid_date,
    d.report_id              AS damage_report_id
FROM `transaction` t
JOIN borrow_request r      ON r.request_id = t.request_id
JOIN student s             ON s.student_id = r.student_id
JOIN `user` u              ON u.user_id = s.user_id
JOIN item i                ON i.item_id = t.item_id
LEFT JOIN overdue_fine f   ON f.transaction_id = t.transaction_id
LEFT JOIN damage_report d  ON d.transaction_id = t.transaction_id;
