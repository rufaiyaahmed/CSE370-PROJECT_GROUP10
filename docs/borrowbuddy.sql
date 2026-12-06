

-- ---------- PART 1: TABLES ----------
-- Tables are created in dependency order: a table is created only
-- after every table its foreign keys point to.

CREATE TABLE `USER` (
    user_id   INT AUTO_INCREMENT PRIMARY KEY,
    name      VARCHAR(100) NOT NULL,
    email     VARCHAR(100) NOT NULL UNIQUE,
    phone     VARCHAR(20),
    password  VARCHAR(255) NOT NULL
);

-- Subclass of USER (student_id is the key given in the EER)
CREATE TABLE STUDENT (
    student_id INT PRIMARY KEY,
    user_id    INT NOT NULL UNIQUE,
    FOREIGN KEY (user_id) REFERENCES `USER`(user_id) ON DELETE CASCADE
);

-- Subclass of USER (no attribute of its own, so user_id is its key)
CREATE TABLE ADMIN (
    user_id INT PRIMARY KEY,
    FOREIGN KEY (user_id) REFERENCES `USER`(user_id) ON DELETE CASCADE
);

-- receives: USER 1 : NOTIFICATION N (total on NOTIFICATION)
CREATE TABLE NOTIFICATION (
    notification_id INT AUTO_INCREMENT PRIMARY KEY,
    message         TEXT NOT NULL,
    type            VARCHAR(30),
    created_at      DATETIME DEFAULT CURRENT_TIMESTAMP,
    is_read         BOOLEAN DEFAULT FALSE,
    user_id         INT NOT NULL,
    FOREIGN KEY (user_id) REFERENCES `USER`(user_id) ON DELETE CASCADE
);

-- posts: STUDENT 1 : ITEM N (total on ITEM)
CREATE TABLE ITEM (
    item_id             INT AUTO_INCREMENT PRIMARY KEY,
    item_name           VARCHAR(100) NOT NULL,
    description         TEXT,
    category            VARCHAR(50),
    item_condition      VARCHAR(30),
    availability_status VARCHAR(20) DEFAULT 'available',
    max_borrow_days     INT,
    student_id          INT NOT NULL,
    FOREIGN KEY (student_id) REFERENCES STUDENT(student_id)
);

-- sends: STUDENT 1 : BORROW_REQUEST N (total on BORROW_REQUEST)
CREATE TABLE BORROW_REQUEST (
    request_id          INT AUTO_INCREMENT PRIMARY KEY,
    request_date        DATE NOT NULL,
    request_return_date DATE NOT NULL,
    status              VARCHAR(20) DEFAULT 'pending',
    student_id          INT NOT NULL,
    FOREIGN KEY (student_id) REFERENCES STUDENT(student_id)
);

-- results_in: BORROW_REQUEST 1 : 1 TRANSACTION  (request_id is UNIQUE)
-- involved_in: each transaction is for one item, an item can have many transactions
-- overdue_days is derived, so it is NOT stored (see the demo queries)
CREATE TABLE `TRANSACTION` (
    transaction_id       INT AUTO_INCREMENT PRIMARY KEY,
    borrow_date          DATE,
    expected_return_date DATE NOT NULL,
    actual_return_date   DATE,
    status               VARCHAR(20) DEFAULT 'active',
    request_id           INT NOT NULL UNIQUE,
    item_id              INT NOT NULL,
    FOREIGN KEY (request_id) REFERENCES BORROW_REQUEST(request_id),
    FOREIGN KEY (item_id)    REFERENCES ITEM(item_id)
);

-- generates: TRANSACTION 1 : 1 OVERDUE_FINE (total on OVERDUE_FINE)
CREATE TABLE OVERDUE_FINE (
    fine_id        INT AUTO_INCREMENT PRIMARY KEY,
    daily_rate     DECIMAL(8,2) NOT NULL,
    payment_status VARCHAR(20) DEFAULT 'unpaid',
    transaction_id INT NOT NULL UNIQUE,
    FOREIGN KEY (transaction_id) REFERENCES `TRANSACTION`(transaction_id)
);

-- results_in: TRANSACTION 1 : 1 DAMAGE_REPORT
-- reviews: ADMIN 1 : DAMAGE_REPORT N
CREATE TABLE DAMAGE_REPORT (
    report_id         INT AUTO_INCREMENT PRIMARY KEY,
    description       TEXT,
    photo             VARCHAR(255),
    borrower_response TEXT,
    agreed_amount     DECIMAL(10,2),
    payment_status    VARCHAR(20),
    final_resolution  TEXT,
    transaction_id    INT NOT NULL UNIQUE,
    admin_id          INT,
    FOREIGN KEY (transaction_id) REFERENCES `TRANSACTION`(transaction_id),
    FOREIGN KEY (admin_id)       REFERENCES ADMIN(user_id)
);

-- writes: STUDENT 1 : REVIEW N (total on REVIEW)
CREATE TABLE REVIEW (
    review_id   INT AUTO_INCREMENT PRIMARY KEY,
    rating      INT CHECK (rating BETWEEN 1 AND 5),
    feedback    TEXT,
    review_date DATE,
    student_id  INT NOT NULL,
    FOREIGN KEY (student_id) REFERENCES STUDENT(student_id)
);

-- saves: STUDENT M : N ITEM, with saved_date (composite primary key)
CREATE TABLE SAVES (
    student_id INT,
    item_id    INT,
    saved_date DATE,
    PRIMARY KEY (student_id, item_id),
    FOREIGN KEY (student_id) REFERENCES STUDENT(student_id),
    FOREIGN KEY (item_id)    REFERENCES ITEM(item_id)
);

-- ---------- PART 2: SAMPLE DATA ----------
-- Insert in the same order as creation (parents before children).

INSERT INTO `USER` (user_id, name, email, phone, password) VALUES
(1, 'Rahim Uddin', 'rahim@g.bracu.ac.bd', '01711111111', 'hash_rahim'),
(2, 'Nila Akter',  'nila@g.bracu.ac.bd',  '01822222222', 'hash_nila'),
(3, 'Sami Hasan',  'sami@g.bracu.ac.bd',  '01933333333', 'hash_sami'),
(4, 'Admin One',   'admin@bracu.ac.bd',   '01544444444', 'hash_admin');

INSERT INTO STUDENT (student_id, user_id) VALUES
(101, 1), (102, 2), (103, 3);

INSERT INTO ADMIN (user_id) VALUES (4);

INSERT INTO ITEM (item_id, item_name, description, category, item_condition,
                  availability_status, max_borrow_days, student_id) VALUES
(1, 'Scientific Calculator', 'Casio fx-991',       'Electronics', 'Good', 'available', 7,  101),
(2, 'Data Structures Book',  'Cormen, 3rd edition', 'Books',       'Fair', 'borrowed',  14, 102),
(3, 'Arduino Kit',           'Uno with sensors',    'Electronics', 'Good', 'available', 10, 101);

INSERT INTO BORROW_REQUEST (request_id, request_date, request_return_date, status, student_id) VALUES
(1, '2026-11-01', '2026-11-08', 'approved', 102),
(2, '2026-11-04', '2026-11-18', 'approved', 103),
(3, '2026-12-01', '2026-12-08', 'pending',  102);

INSERT INTO `TRANSACTION` (transaction_id, borrow_date, expected_return_date,
                           actual_return_date, status, request_id, item_id) VALUES
(1, '2026-11-02', '2026-11-09', '2026-11-12', 'returned', 1, 1),
(2, '2026-11-05', '2026-11-19', NULL,         'active',   2, 2);

INSERT INTO OVERDUE_FINE (fine_id, daily_rate, payment_status, transaction_id) VALUES
(1, 10.00, 'unpaid', 1);

INSERT INTO DAMAGE_REPORT (report_id, description, photo, borrower_response,
                           agreed_amount, payment_status, final_resolution,
                           transaction_id, admin_id) VALUES
(1, 'Calculator screen cracked', 'calc.jpg', 'I will pay for the repair',
    300.00, 'unpaid', 'Borrower pays repair cost', 1, 4);

INSERT INTO REVIEW (review_id, rating, feedback, review_date, student_id) VALUES
(1, 5, 'Smooth lending experience', '2026-11-13', 102);

INSERT INTO SAVES (student_id, item_id, saved_date) VALUES
(103, 1, '2026-11-01'),
(103, 3, '2026-11-02');

INSERT INTO NOTIFICATION (notification_id, message, type, created_at, is_read, user_id) VALUES
(1, 'Your borrow request was approved', 'request', '2026-11-01 10:00:00', TRUE,  2),
(2, 'Item returned late: fine added',   'fine',    '2026-11-12 09:00:00', FALSE, 2);

-- ---------- PART 3: DEMO ----------

-- 3.1 Show the structure
SHOW TABLES;
DESCRIBE `TRANSACTION`;

-- 3.2 Show the data
SELECT * FROM `USER`;
SELECT * FROM ITEM;

-- 3.3 Items posted by each student (posts relationship)
SELECT u.name AS owner, i.item_name, i.availability_status
FROM ITEM i
JOIN STUDENT s ON i.student_id = s.student_id
JOIN `USER` u  ON s.user_id = u.user_id;

-- 3.4 Who borrowed which item (request -> transaction -> item)
SELECT u.name AS borrower, i.item_name, t.borrow_date, t.status
FROM `TRANSACTION` t
JOIN BORROW_REQUEST r ON t.request_id = r.request_id
JOIN STUDENT s        ON r.student_id = s.student_id
JOIN `USER` u         ON s.user_id = u.user_id
JOIN ITEM i           ON t.item_id = i.item_id;

-- 3.5 Derived attribute: overdue_days is calculated, not stored
SELECT transaction_id, expected_return_date, actual_return_date,
       GREATEST(DATEDIFF(COALESCE(actual_return_date, CURDATE()),
                         expected_return_date), 0) AS overdue_days
FROM `TRANSACTION`;

-- 3.6 Fine amount = daily_rate x overdue_days
SELECT u.name AS borrower,
       f.daily_rate *
       GREATEST(DATEDIFF(COALESCE(t.actual_return_date, CURDATE()),
                         t.expected_return_date), 0) AS fine_amount
FROM OVERDUE_FINE f
JOIN `TRANSACTION` t  ON f.transaction_id = t.transaction_id
JOIN BORROW_REQUEST r ON t.request_id = r.request_id
JOIN STUDENT s        ON r.student_id = s.student_id
JOIN `USER` u         ON s.user_id = u.user_id;

-- 3.7 Items saved by Sami (saves, M:N)
SELECT i.item_name, sv.saved_date
FROM SAVES sv
JOIN ITEM i ON sv.item_id = i.item_id
WHERE sv.student_id = 103;

-- 3.8 Damage reports and the admin who reviewed them
SELECT d.report_id, d.description, d.agreed_amount, u.name AS reviewed_by
FROM DAMAGE_REPORT d
JOIN `USER` u ON d.admin_id = u.user_id;

-- 3.9 Constraints at work: run these one at a time, each should FAIL
-- INSERT INTO ITEM (item_name, student_id) VALUES ('Ghost item', 999);          -- no such student (foreign key)
-- INSERT INTO `USER` (name, email, password) VALUES ('X', 'rahim@g.bracu.ac.bd', 'p');  -- duplicate email (unique)
-- INSERT INTO REVIEW (rating, student_id) VALUES (9, 101);                      -- rating out of range (check)
