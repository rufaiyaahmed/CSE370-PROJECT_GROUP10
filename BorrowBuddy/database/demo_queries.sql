-- =====================================================================
-- BorrowBuddy - demonstration queries (CSE370 Database Systems)
--
-- Run in phpMyAdmin (select the borrowbuddy database -> SQL tab) or:
--     mysql -u root borrowbuddy < database/demo_queries.sql
--
-- Every query uses the real BorrowBuddy schema (database/schema.sql)
-- and the demo data (database/seed.sql).
--
-- Queries that change data (INSERT / UPDATE / DELETE) are wrapped in a
-- transaction that ends with ROLLBACK, so the demo data stays the same.
-- Replace ROLLBACK with COMMIT to keep a change.
--
-- SQL features shown: SELECT, INSERT, UPDATE, DELETE, WHERE, ORDER BY,
-- GROUP BY, HAVING, INNER JOIN, LEFT JOIN, COUNT, SUM, AVG, subqueries,
-- DATEDIFF, COALESCE, GREATEST, views and transactions.
-- =====================================================================

USE borrowbuddy;


-- ---------------------------------------------------------------------
-- A. Items (Feature 1)
-- ---------------------------------------------------------------------

-- A1. SELECT + WHERE + ORDER BY: items that can be borrowed right now
SELECT item_id, item_name, category, item_condition, max_borrow_days
FROM item
WHERE approval_status = 'Approved'
  AND availability_status = 'Available'
  AND is_archived = 0
ORDER BY category, item_name;

-- A2. LEFT JOIN + COALESCE: every approved item with its owner.
--     Inventory items have no student owner, so LEFT JOIN keeps them.
SELECT i.item_id,
       i.item_name,
       COALESCE(u.name, 'BorrowBuddy Inventory') AS owner_name,
       i.owner_student_id,
       i.availability_status
FROM item i
LEFT JOIN student s ON s.student_id = i.owner_student_id
LEFT JOIN `user` u  ON u.user_id = s.user_id
WHERE i.approval_status = 'Approved'
ORDER BY owner_name, i.item_name;

-- A3. Listings waiting for administrator approval (oldest first)
SELECT i.item_id, i.item_name, i.category, u.name AS submitted_by, i.created_at
FROM item i
INNER JOIN student s ON s.student_id = i.owner_student_id
INNER JOIN `user` u  ON u.user_id = s.user_id
WHERE i.approval_status = 'Pending'
ORDER BY i.created_at;

-- A4. GROUP BY + COUNT + SUM: items per category and how many are free now
SELECT category,
       COUNT(*)                            AS total_items,
       SUM(availability_status = 'Available') AS available_now,
       SUM(availability_status = 'Borrowed')  AS borrowed_now
FROM item
WHERE approval_status = 'Approved' AND is_archived = 0
GROUP BY category
ORDER BY total_items DESC, category;

-- A5. HAVING: categories that offer more than one approved item
SELECT category, COUNT(*) AS total_items
FROM item
WHERE approval_status = 'Approved'
GROUP BY category
HAVING COUNT(*) > 1
ORDER BY total_items DESC;

-- A6. AVG + LEFT JOIN: average rating per item (unrated items show NULL)
SELECT i.item_id,
       i.item_name,
       COUNT(rv.review_id)       AS reviews,
       ROUND(AVG(rv.rating), 1)  AS average_rating
FROM item i
LEFT JOIN review rv ON rv.item_id = i.item_id
WHERE i.approval_status = 'Approved'
GROUP BY i.item_id, i.item_name
ORDER BY average_rating DESC, reviews DESC, i.item_name;

-- A7. Subquery (NOT EXISTS): approved items that have never been borrowed
SELECT i.item_id, i.item_name, i.category
FROM item i
WHERE i.approval_status = 'Approved'
  AND NOT EXISTS (SELECT 1 FROM `transaction` t WHERE t.item_id = i.item_id)
ORDER BY i.item_name;


-- ---------------------------------------------------------------------
-- B. Borrow requests (Feature 2)
-- ---------------------------------------------------------------------

-- B1. INNER JOIN (4 tables) + DATEDIFF: requests with borrower and item
SELECT r.request_id,
       r.tracking_code,
       u.name  AS borrower,
       r.student_id,
       i.item_name,
       r.requested_borrow_date,
       r.requested_return_date,
       DATEDIFF(r.requested_return_date, r.requested_borrow_date) AS requested_days,
       r.status
FROM borrow_request r
INNER JOIN student s ON s.student_id = r.student_id
INNER JOIN `user` u  ON u.user_id = s.user_id
INNER JOIN item i    ON i.item_id = r.item_id
ORDER BY r.request_date DESC;

-- B2. Pending requests and whether their item is free (oldest first)
SELECT r.request_id, u.name AS borrower, i.item_name, i.availability_status, r.request_date
FROM borrow_request r
JOIN student s ON s.student_id = r.student_id
JOIN `user` u  ON u.user_id = s.user_id
JOIN item i    ON i.item_id = r.item_id
WHERE r.status = 'Pending'
ORDER BY r.request_date;

-- B3. GROUP BY: number of requests in each status
SELECT status, COUNT(*) AS requests
FROM borrow_request
GROUP BY status
ORDER BY requests DESC;

-- B4. Subquery in HAVING: items requested more often than the average item
SELECT i.item_id, i.item_name, COUNT(r.request_id) AS requests
FROM item i
JOIN borrow_request r ON r.item_id = i.item_id
GROUP BY i.item_id, i.item_name
HAVING COUNT(r.request_id) > (
    SELECT AVG(per_item.total)
    FROM (SELECT COUNT(*) AS total FROM borrow_request GROUP BY item_id) AS per_item
)
ORDER BY requests DESC;


-- ---------------------------------------------------------------------
-- C. Transactions and overdue fines (Feature 3)
--    Overdue days = MAX(0, (return date or today) - expected return date)
--    Fine         = overdue days x daily fine rate
-- ---------------------------------------------------------------------

-- C1. Active borrowings and the days left until the deadline
SELECT t.transaction_id,
       i.item_name,
       u.name AS borrower,
       t.borrow_date,
       t.expected_return_date,
       DATEDIFF(t.expected_return_date, CURDATE()) AS days_left
FROM `transaction` t
JOIN borrow_request r ON r.request_id = t.request_id
JOIN student s        ON s.student_id = r.student_id
JOIN `user` u         ON u.user_id = s.user_id
JOIN item i           ON i.item_id = t.item_id
WHERE t.status = 'Active'
ORDER BY t.expected_return_date;

-- C2. Overdue items: still borrowed after the deadline (DATEDIFF + GREATEST)
SELECT t.transaction_id,
       i.item_name,
       u.name AS borrower,
       u.phone,
       t.expected_return_date,
       GREATEST(DATEDIFF(CURDATE(), t.expected_return_date), 0)                     AS overdue_days,
       GREATEST(DATEDIFF(CURDATE(), t.expected_return_date), 0) * t.daily_fine_rate AS fine_so_far
FROM `transaction` t
JOIN borrow_request r ON r.request_id = t.request_id
JOIN student s        ON s.student_id = r.student_id
JOIN `user` u         ON u.user_id = s.user_id
JOIN item i           ON i.item_id = t.item_id
WHERE t.status = 'Active'
  AND t.expected_return_date < CURDATE()
ORDER BY overdue_days DESC;

-- C3. Fine calculation for every transaction.
--     COALESCE uses today's date while the item has not been returned.
SELECT t.transaction_id,
       t.expected_return_date,
       t.actual_return_date,
       GREATEST(DATEDIFF(COALESCE(t.actual_return_date, CURDATE()), t.expected_return_date), 0) AS overdue_days,
       t.daily_fine_rate,
       GREATEST(DATEDIFF(COALESCE(t.actual_return_date, CURDATE()), t.expected_return_date), 0)
           * t.daily_fine_rate AS fine_amount,
       CASE
           WHEN f.payment_status IS NOT NULL THEN f.payment_status
           WHEN t.status = 'Active' AND t.expected_return_date < CURDATE() THEN 'Accruing'
           ELSE 'No fine'
       END AS fine_status
FROM `transaction` t
LEFT JOIN overdue_fine f ON f.transaction_id = t.transaction_id
ORDER BY t.transaction_id;

-- C4. The same derived values from the transaction_details VIEW
SELECT transaction_id, item_name, borrower_name, overdue_days, fine_amount, fine_payment_status
FROM transaction_details
WHERE overdue_days > 0
ORDER BY fine_amount DESC;

-- C5. GROUP BY + SUM + HAVING: outstanding fines per student
--     (fines still growing on overdue items + final fines not yet paid)
SELECT student_id,
       borrower_name,
       COUNT(*)         AS fines,
       SUM(fine_amount) AS outstanding_amount
FROM transaction_details
WHERE (status = 'Active' AND overdue_days > 0)
   OR fine_payment_status = 'Unpaid'
GROUP BY student_id, borrower_name
HAVING SUM(fine_amount) > 0
ORDER BY outstanding_amount DESC;

-- C6. SUM with conditions: fine totals for the whole system
SELECT COALESCE(SUM(CASE WHEN status = 'Active' THEN fine_amount END), 0)             AS accruing,
       COALESCE(SUM(CASE WHEN fine_payment_status = 'Unpaid' THEN fine_amount END), 0) AS unpaid,
       COALESCE(SUM(CASE WHEN fine_payment_status = 'Paid' THEN fine_amount END), 0)   AS collected
FROM transaction_details;

-- C7. A student's complete borrowing history (all requests, with or without a transaction)
SELECT r.request_id,
       i.item_name,
       r.status            AS request_status,
       t.borrow_date,
       t.expected_return_date,
       t.actual_return_date,
       COALESCE(t.status, '-') AS transaction_status
FROM borrow_request r
JOIN item i                ON i.item_id = r.item_id
LEFT JOIN `transaction` t  ON t.request_id = r.request_id
WHERE r.student_id = '21101001'
ORDER BY r.request_date DESC;

-- C8. Scalar subqueries: activity summary for each student
SELECT s.student_id,
       u.name,
       (SELECT COUNT(*) FROM borrow_request r WHERE r.student_id = s.student_id)                         AS requests,
       (SELECT COUNT(*) FROM borrow_request r WHERE r.student_id = s.student_id AND r.status = 'Approved') AS borrowings,
       (SELECT COUNT(*) FROM item i WHERE i.owner_student_id = s.student_id)                             AS items_listed,
       (SELECT COUNT(*) FROM saves sv WHERE sv.student_id = s.student_id)                                AS saved_items
FROM student s
JOIN `user` u ON u.user_id = s.user_id
ORDER BY u.name;


-- ---------------------------------------------------------------------
-- D. Damage reports (Feature 4)
-- ---------------------------------------------------------------------

-- D1. Damage reports with item, borrower and the administrator who recorded them
SELECT d.report_id,
       i.item_name,
       bu.name AS borrower,
       au.name AS recorded_by,
       d.report_status,
       d.compensation_amount,
       d.payment_status,
       d.created_at
FROM damage_report d
JOIN `transaction` t  ON t.transaction_id = d.transaction_id
JOIN borrow_request r ON r.request_id = t.request_id
JOIN student s        ON s.student_id = r.student_id
JOIN `user` bu        ON bu.user_id = s.user_id
JOIN item i           ON i.item_id = t.item_id
JOIN admin a          ON a.user_id = d.admin_id
JOIN `user` au        ON au.user_id = a.user_id
ORDER BY FIELD(d.report_status, 'Open', 'Under Review', 'Resolved'), d.created_at DESC;

-- D2. Reports that still need work, and whether the borrower has replied
SELECT report_id,
       report_status,
       COALESCE(borrower_response, '(no response yet)') AS borrower_response
FROM damage_report
WHERE report_status <> 'Resolved'
ORDER BY created_at;

-- D3. Unpaid compensation together with the overdue fine of the same transaction
--     (fines and compensation are separate records)
SELECT d.report_id,
       td.borrower_name,
       td.item_name,
       d.compensation_amount,
       td.fine_amount            AS overdue_fine,
       td.fine_payment_status    AS fine_status
FROM damage_report d
JOIN transaction_details td ON td.transaction_id = d.transaction_id
WHERE d.payment_status = 'Unpaid';


-- ---------------------------------------------------------------------
-- E. Changing data (each block is a transaction that is rolled back)
-- ---------------------------------------------------------------------

-- E1. INSERT: a student submits a new item listing (it starts as Pending)
START TRANSACTION;
INSERT INTO item (item_name, description, category, item_condition, max_borrow_days, owner_student_id, tracking_code)
VALUES ('Casio fx-570ES Plus', 'Scientific calculator with cover, works perfectly.', 'Calculators', 'Good', 7,
        '21101001', 'LS-TEST-2345-6789');
SELECT item_id, item_name, approval_status, availability_status
FROM item
WHERE tracking_code = 'LS-TEST-2345-6789';
ROLLBACK;

-- E2. Approving a borrow request: every step in ONE transaction
--     (request 8 = Tasnia's pending request for "Python Crash Course")
START TRANSACTION;
SELECT r.status, i.availability_status
FROM borrow_request r
JOIN item i ON i.item_id = r.item_id
WHERE r.request_id = 8
FOR UPDATE;                                   -- lock the request and the item

INSERT INTO `transaction` (request_id, item_id, borrow_date, expected_return_date, status, daily_fine_rate)
SELECT r.request_id, r.item_id, CURDATE(),
       CURDATE() + INTERVAL DATEDIFF(r.requested_return_date, r.requested_borrow_date) DAY,
       'Active', 10.00
FROM borrow_request r
WHERE r.request_id = 8 AND r.status = 'Pending';

UPDATE borrow_request SET status = 'Approved' WHERE request_id = 8;
UPDATE item SET availability_status = 'Borrowed' WHERE item_id = 9;

SELECT transaction_id, item_name, borrower_name, borrow_date, expected_return_date, status
FROM transaction_details
WHERE request_id = 8;
ROLLBACK;                                     -- COMMIT would keep the approval

-- E3. UPDATE: recording a late return and creating its fine record
--     (transaction 3 = the overdue "Data Structures" textbook)
START TRANSACTION;
UPDATE `transaction` SET actual_return_date = CURDATE(), status = 'Returned' WHERE transaction_id = 3;
UPDATE item SET availability_status = 'Available' WHERE item_id = 2;
INSERT INTO overdue_fine (transaction_id, payment_status)
SELECT transaction_id, 'Unpaid'
FROM transaction_details
WHERE transaction_id = 3 AND overdue_days > 0;
SELECT transaction_id, actual_return_date, overdue_days, fine_amount, fine_payment_status
FROM transaction_details
WHERE transaction_id = 3;
ROLLBACK;

-- E4. UPDATE: the borrower pays an unpaid fine
START TRANSACTION;
UPDATE overdue_fine SET payment_status = 'Paid', paid_date = CURDATE() WHERE fine_id = 2;
SELECT fine_id, transaction_id, payment_status, paid_date FROM overdue_fine WHERE fine_id = 2;
ROLLBACK;

-- E5. UPDATE: resolving a damage report after the compensation is paid
START TRANSACTION;
UPDATE damage_report
SET report_status    = 'Resolved',
    payment_status   = 'Paid',
    final_resolution = 'Borrower paid for the repair. Item repaired and back in circulation.'
WHERE report_id = 1;
SELECT report_id, report_status, compensation_amount, payment_status FROM damage_report WHERE report_id = 1;
ROLLBACK;

-- E6. DELETE: a student removes an item from their saved list
START TRANSACTION;
DELETE FROM saves WHERE student_id = '21101001' AND item_id = 2;
SELECT COUNT(*) AS saved_items_left FROM saves WHERE student_id = '21101001';
ROLLBACK;


-- ---------------------------------------------------------------------
-- F. Integrity rules enforced by MySQL (each statement FAILS on purpose,
--    so they are commented out; run one at a time to see the error)
-- ---------------------------------------------------------------------

-- F1. One active transaction per item -> error 1062 (uq_one_active_per_item)
--     Item 3 (Arduino kit) is already out in active transaction 4;
--     request 10 is another (rejected) request for the same item.
-- INSERT INTO `transaction` (request_id, item_id, borrow_date, expected_return_date)
-- VALUES (10, 3, CURDATE(), CURDATE() + INTERVAL 3 DAY);

-- F2. A transaction must use the item of its own request -> error 1452 (fk_transaction_request)
-- INSERT INTO `transaction` (request_id, item_id, borrow_date, expected_return_date)
-- VALUES (8, 1, CURDATE(), CURDATE() + INTERVAL 3 DAY);

-- F3. Compensation and payment status must match -> error 4025 (chk_damage_payment)
-- UPDATE damage_report SET compensation_amount = 200, payment_status = 'Not Applicable' WHERE report_id = 3;

-- F4. Only one fine record per transaction -> error 1062 (uq_fine_transaction)
-- INSERT INTO overdue_fine (transaction_id) VALUES (1);
