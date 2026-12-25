-- =====================================================================
--  BorrowBuddy - Demonstration Data
--  Run AFTER schema.sql (php scripts/setup.php does both for you).
--
--  * All people and contact details are fictional.
--  * Dates are RELATIVE to today (CURDATE() - INTERVAL n DAY), so the
--    overdue examples stay overdue whenever you install the project.
--  * Every INSERT uses fixed IDs with "ON DUPLICATE KEY UPDATE", so
--    running this file again never creates duplicate rows.
--
--  Story of the sample data (D = today)
--    T1 Calculator  : returned 3 days late  -> fine BDT 30 (Paid)
--    T2 Multimeter  : returned on time      -> damage report Under Review
--    T3 DS Textbook : still borrowed, 6 days overdue  (fine accruing)
--    T4 Arduino Kit : still borrowed, due in 7 days
--    T5 DB Book     : still borrowed, 3 days overdue  (fine accruing)
--    T6 Physics Kit : returned 2 days late + damaged -> fine BDT 20 (Unpaid),
--                     damage report Open, item marked Unavailable
--    T7 Drawing Set : returned 2 days late -> fine BDT 20 (Unpaid),
--                     damage report Resolved (compensation Paid)
--    Requests 8, 9, 12 are Pending; 10 is Rejected; 11 is Cancelled.
--    Listings 11 and 12 are Pending approval; listing 13 was Rejected.
-- =====================================================================

USE borrowbuddy;

-- ---------------------------------------------------------------------
-- USER: 1 administrator + 5 students
-- ---------------------------------------------------------------------
INSERT INTO `user` (user_id, name, email, phone, created_at) VALUES
(1, 'System Administrator', 'admin@borrowbuddy.local',      NULL,          NOW() - INTERVAL 90 DAY),
(2, 'Rahim Uddin',          'rahim.uddin@g.bracu.ac.bd',    '01711200101', NOW() - INTERVAL 75 DAY),
(3, 'Nila Akter',           'nila.akter@g.bracu.ac.bd',     '01822300202', NOW() - INTERVAL 74 DAY),
(4, 'Sami Hasan',           'sami.hasan@g.bracu.ac.bd',     '01933400303', NOW() - INTERVAL 70 DAY),
(5, 'Tasnia Rahman',        'tasnia.rahman@g.bracu.ac.bd',  '01544500404', NOW() - INTERVAL 66 DAY),
(6, 'Arif Chowdhury',       'arif.chowdhury@g.bracu.ac.bd', '01655600505', NOW() - INTERVAL 60 DAY)
ON DUPLICATE KEY UPDATE user_id = user_id;

-- ---------------------------------------------------------------------
-- ADMIN: username "admin", password "admin123" (stored as a bcrypt hash
-- made with PHP password_hash()). scripts/setup.php creates this row
-- itself with a freshly generated hash; this line is only a fallback
-- for people who import the SQL files through phpMyAdmin.
-- ---------------------------------------------------------------------
INSERT INTO admin (user_id, username, password_hash) VALUES
(1, 'admin', '$2y$10$dBcPfXgLwBtX.vqtUPiEP.fA4QM9E7FDvlPtlHGxGN3msnaawYuPS')
ON DUPLICATE KEY UPDATE user_id = user_id;

-- ---------------------------------------------------------------------
-- STUDENT: university student IDs linked to their USER rows
-- ---------------------------------------------------------------------
INSERT INTO student (student_id, user_id) VALUES
('21101001', 2),
('21301042', 3),
('22101077', 4),
('22201015', 5),
('23101088', 6)
ON DUPLICATE KEY UPDATE student_id = student_id;

-- ---------------------------------------------------------------------
-- ITEM: 10 approved items, 2 pending listings, 1 rejected listing.
-- Items 7 and 8 belong to the BorrowBuddy inventory (no student owner).
-- ---------------------------------------------------------------------
INSERT INTO item (item_id, item_name, description, category, item_condition,
                  availability_status, approval_status, max_borrow_days,
                  image_path, owner_student_id, tracking_code, admin_note,
                  is_archived, created_at) VALUES
(1, 'Casio fx-991EX Scientific Calculator',
    'ClassWiz scientific calculator with 552 functions, spreadsheet mode and equation solver. Allowed in most university exams. Comes with its hard cover.',
    'Calculators', 'Good', 'Available', 'Approved', 7,
    NULL, '21101001', 'LS-A7MK-3PQZ-8WDX', NULL, 0, NOW() - INTERVAL 70 DAY),
(2, 'Data Structures Textbook (CLRS, 3rd Edition)',
    'Introduction to Algorithms by Cormen, Leiserson, Rivest and Stein. Some highlighting in the early chapters but every page is intact. Very useful for CSE220 and CSE221.',
    'Books', 'Fair', 'Borrowed', 'Approved', 14,
    NULL, '21301042', 'LS-B4NR-9TEH-2JCY', NULL, 0, NOW() - INTERVAL 68 DAY),
(3, 'Arduino Uno Starter Kit',
    'Arduino Uno R3 board with breadboard, jumper wires, LEDs, resistors, a servo motor, an ultrasonic sensor and a USB cable. Great for microcontroller lab projects.',
    'Electronics', 'Like New', 'Borrowed', 'Approved', 10,
    NULL, '21101001', 'LS-C8VW-5KLA-7FQM', NULL, 0, NOW() - INTERVAL 65 DAY),
(4, 'Digital Multimeter (UNI-T UT33D+)',
    'Auto-ranging digital multimeter for measuring voltage, current, resistance and continuity. Includes a pair of test probes and a 9V battery.',
    'Electronics', 'Good', 'Available', 'Approved', 7,
    NULL, '22101077', 'LS-E2XS-6RHN-4TBP', NULL, 0, NOW() - INTERVAL 62 DAY),
(5, 'Engineering Drawing Set',
    'Complete drafting set with compass, dividers, two set squares, protractor, scale ruler and mechanical pencils in a hard carry case.',
    'Stationery', 'Good', 'Available', 'Approved', 14,
    NULL, '22201015', 'LS-J9DT-3WYC-5MKG', NULL, 0, NOW() - INTERVAL 60 DAY),
(6, 'Database System Concepts (7th Edition)',
    'Silberschatz, Korth and Sudarshan. The main reference book for CSE370 Database Systems. Clean copy with no markings.',
    'Books', 'Good', 'Borrowed', 'Approved', 14,
    NULL, '23101088', 'LS-K5PE-8ZQA-2VHR', NULL, 0, NOW() - INTERVAL 58 DAY),
(7, 'USB-C Multiport Adapter',
    '7-in-1 USB-C hub with HDMI output, three USB-A ports, an SD card reader and 100W power delivery. Ideal for classroom presentations.',
    'Electronics', 'Like New', 'Available', 'Approved', 3,
    NULL, NULL, NULL, NULL, 0, NOW() - INTERVAL 55 DAY),
(8, 'Physics Laboratory Equipment Kit',
    'Vernier caliper, screw gauge, simple pendulum set and digital stopwatch for PHY111 laboratory experiments.',
    'Lab Equipment', 'Fair', 'Unavailable', 'Approved', 5,
    NULL, NULL, NULL, NULL, 0, NOW() - INTERVAL 52 DAY),
(9, 'Python Crash Course (Programming Book)',
    'Hands-on, project-based introduction to programming with Python, 3rd edition. Perfect for CSE110 beginners.',
    'Books', 'New', 'Available', 'Approved', 14,
    NULL, '22101077', 'LS-R6HY-4MCX-9NTW', NULL, 0, NOW() - INTERVAL 50 DAY),
(10, 'Geometry Set (Compass and Protractor)',
    'Metal compass, protractor, two set squares, 15 cm ruler, eraser and sharpener in a tin box.',
    'Stationery', 'Good', 'Available', 'Approved', 7,
    NULL, '21301042', 'LS-S3QJ-7EVB-6KDZ', NULL, 0, NOW() - INTERVAL 45 DAY),
(11, 'Casio fx-82MS Calculator',
    'Basic scientific calculator with 240 functions. The battery was replaced last month.',
    'Calculators', 'Fair', 'Available', 'Pending', 7,
    NULL, '23101088', 'LS-U8WF-2NRK-5HAP', NULL, 0, NOW() - INTERVAL 1 DAY),
(12, 'Raspberry Pi 4 Kit (4 GB)',
    'Raspberry Pi 4 Model B with case, 32 GB microSD card with Raspberry Pi OS installed, power supply and micro-HDMI cable.',
    'Electronics', 'Good', 'Available', 'Pending', 7,
    NULL, '22201015', 'LS-V4TC-9YGM-3LEQ', NULL, 0, NOW() - INTERVAL 2 DAY),
(13, 'Lab Coat (Medium)',
    'White cotton lab coat, size M, washed and ironed.',
    'Other', 'Good', 'Available', 'Rejected', 7,
    NULL, '22101077', 'LS-X7BN-6DHS-8RJF',
    'Clothing is not accepted on BorrowBuddy. Please list academic equipment only.', 0, NOW() - INTERVAL 5 DAY)
ON DUPLICATE KEY UPDATE item_id = item_id;

-- ---------------------------------------------------------------------
-- BORROW_REQUEST: every request names its item (item_id)
-- ---------------------------------------------------------------------
INSERT INTO borrow_request (request_id, tracking_code, student_id, item_id, request_date,
                            requested_borrow_date, requested_return_date, purpose,
                            status, admin_note) VALUES
(1,  'BR-H7KD-2QMW-9XTA', '22101077', 1,  NOW() - INTERVAL 31 DAY,
     CURDATE() - INTERVAL 30 DAY, CURDATE() - INTERVAL 23 DAY, 'MAT215 mid-term exam preparation', 'Approved', NULL),
(2,  'BR-P4ZN-8VCE-3LRY', '22201015', 4,  NOW() - INTERVAL 26 DAY,
     CURDATE() - INTERVAL 25 DAY, CURDATE() - INTERVAL 18 DAY, 'EEE101 circuit lab measurements', 'Approved', NULL),
(3,  'BR-T9WB-5JHS-6MQE', '23101088', 2,  NOW() - INTERVAL 21 DAY,
     CURDATE() - INTERVAL 20 DAY, CURDATE() - INTERVAL 6 DAY,  'Studying for the CSE221 algorithms quiz', 'Approved', NULL),
(4,  'BR-N3XR-7GKP-2DUV', '21301042', 3,  NOW() - INTERVAL 4 DAY,
     CURDATE() - INTERVAL 3 DAY,  CURDATE() + INTERVAL 7 DAY,  'CSE360 microcontroller project', 'Approved', NULL),
(5,  'BR-K8QF-4YTM-5BWC', '21101001', 6,  NOW() - INTERVAL 18 DAY,
     CURDATE() - INTERVAL 17 DAY, CURDATE() - INTERVAL 3 DAY,  'CSE370 final exam revision', 'Approved', NULL),
(6,  'BR-D6LV-9RAX-4HNZ', '21101001', 8,  NOW() - INTERVAL 16 DAY,
     CURDATE() - INTERVAL 15 DAY, CURDATE() - INTERVAL 10 DAY, 'PHY111 pendulum experiment', 'Approved', NULL),
(7,  'BR-W2CJ-6PSE-8KFT', '22101077', 5,  NOW() - INTERVAL 41 DAY,
     CURDATE() - INTERVAL 40 DAY, CURDATE() - INTERVAL 26 DAY, 'Engineering drawing assignment', 'Approved', NULL),
(8,  'BR-Y5MH-3NDQ-7RGA', '22201015', 9,  NOW() - INTERVAL 1 DAY,
     CURDATE() + INTERVAL 1 DAY,  CURDATE() + INTERVAL 8 DAY,  'Learning Python for a summer project', 'Pending', NULL),
(9,  'BR-F7TS-2KXW-9PJL', '23101088', 10, NOW() - INTERVAL 2 HOUR,
     CURDATE(),                   CURDATE() + INTERVAL 5 DAY,  'MAT110 geometry assignment', 'Pending', NULL),
(10, 'BR-Q3VA-8MEZ-4CHY', '22101077', 3,  NOW() - INTERVAL 6 DAY,
     CURDATE() - INTERVAL 5 DAY,  CURDATE() + INTERVAL 2 DAY,  'Robotics club demonstration', 'Rejected',
     'This kit is already borrowed by another student. Please request it again after it is returned.'),
(11, 'BR-G9RN-5WLD-6TXK', '21301042', 7,  NOW() - INTERVAL 3 DAY,
     CURDATE() - INTERVAL 2 DAY,  CURDATE() + INTERVAL 1 DAY,  'Class presentation', 'Cancelled', NULL),
(12, 'BR-M4EK-7HBV-3SQW', '21101001', 4,  NOW() - INTERVAL 5 HOUR,
     CURDATE() + INTERVAL 2 DAY,  CURDATE() + INTERVAL 7 DAY,  'EEE lab report readings', 'Pending', NULL)
ON DUPLICATE KEY UPDATE request_id = request_id;

-- ---------------------------------------------------------------------
-- TRANSACTION: created for the 7 approved requests
-- ---------------------------------------------------------------------
INSERT INTO `transaction` (transaction_id, request_id, item_id, borrow_date,
                           expected_return_date, actual_return_date, status, daily_fine_rate) VALUES
(1, 1, 1, CURDATE() - INTERVAL 30 DAY, CURDATE() - INTERVAL 23 DAY, CURDATE() - INTERVAL 20 DAY, 'Returned', 10.00),
(2, 2, 4, CURDATE() - INTERVAL 25 DAY, CURDATE() - INTERVAL 18 DAY, CURDATE() - INTERVAL 18 DAY, 'Returned', 10.00),
(3, 3, 2, CURDATE() - INTERVAL 20 DAY, CURDATE() - INTERVAL 6 DAY,  NULL,                        'Active',   10.00),
(4, 4, 3, CURDATE() - INTERVAL 3 DAY,  CURDATE() + INTERVAL 7 DAY,  NULL,                        'Active',   10.00),
(5, 5, 6, CURDATE() - INTERVAL 17 DAY, CURDATE() - INTERVAL 3 DAY,  NULL,                        'Active',   10.00),
(6, 6, 8, CURDATE() - INTERVAL 15 DAY, CURDATE() - INTERVAL 10 DAY, CURDATE() - INTERVAL 8 DAY,  'Returned', 10.00),
(7, 7, 5, CURDATE() - INTERVAL 40 DAY, CURDATE() - INTERVAL 26 DAY, CURDATE() - INTERVAL 24 DAY, 'Returned', 10.00)
ON DUPLICATE KEY UPDATE transaction_id = transaction_id;

-- ---------------------------------------------------------------------
-- OVERDUE_FINE: one row per late, returned transaction (amount is derived)
-- ---------------------------------------------------------------------
INSERT INTO overdue_fine (fine_id, transaction_id, payment_status, paid_date, created_at) VALUES
(1, 1, 'Paid',   CURDATE() - INTERVAL 19 DAY, NOW() - INTERVAL 20 DAY),
(2, 6, 'Unpaid', NULL,                        NOW() - INTERVAL 8 DAY),
(3, 7, 'Unpaid', NULL,                        NOW() - INTERVAL 24 DAY)
ON DUPLICATE KEY UPDATE fine_id = fine_id;

-- ---------------------------------------------------------------------
-- DAMAGE_REPORT: Open, Under Review and Resolved examples
-- ---------------------------------------------------------------------
INSERT INTO damage_report (report_id, transaction_id, admin_id, description, evidence_image,
                           borrower_response, compensation_amount, report_status,
                           payment_status, final_resolution, created_at) VALUES
(1, 6, 1,
    'The outer jaw of the vernier caliper is bent and the pendulum string had snapped when the kit was returned.',
    NULL, NULL, 500.00, 'Open', 'Unpaid', NULL, NOW() - INTERVAL 8 DAY),
(2, 7, 1,
    'Two compass leads were broken and the 45 degree set square has a cracked corner.',
    NULL, 'I accept responsibility. The set square cracked when my bag fell during class.',
    150.00, 'Resolved', 'Paid',
    'The borrower paid BDT 150 for replacement parts. The owner confirmed that the set has been repaired.',
    NOW() - INTERVAL 24 DAY),
(3, 2, 1,
    'One test probe tip is worn and the probe cable insulation is slightly frayed.',
    NULL, 'The probe was already worn when I collected the multimeter. I did not damage it.',
    0.00, 'Under Review', 'Not Applicable', NULL, NOW() - INTERVAL 18 DAY)
ON DUPLICATE KEY UPDATE report_id = report_id;

-- ---------------------------------------------------------------------
-- REVIEW (supporting table)
-- ---------------------------------------------------------------------
INSERT INTO review (review_id, student_id, item_id, rating, feedback, review_date) VALUES
(1, '22101077', 1, 5, 'Worked perfectly for my MAT215 exam. The owner was very helpful.', CURDATE() - INTERVAL 19 DAY),
(2, '22201015', 4, 4, 'Accurate readings, although one probe is a little worn.',          CURDATE() - INTERVAL 17 DAY),
(3, '22101077', 5, 3, 'Useful set, but the compass leads were already fragile.',           CURDATE() - INTERVAL 23 DAY)
ON DUPLICATE KEY UPDATE review_id = review_id;

-- ---------------------------------------------------------------------
-- SAVES (supporting M:N table)
-- ---------------------------------------------------------------------
INSERT INTO saves (student_id, item_id, saved_date) VALUES
('22201015', 3, CURDATE() - INTERVAL 5 DAY),
('23101088', 9, CURDATE() - INTERVAL 2 DAY),
('21101001', 2, CURDATE() - INTERVAL 7 DAY),
('21301042', 6, CURDATE() - INTERVAL 4 DAY),
('22101077', 7, CURDATE() - INTERVAL 3 DAY)
ON DUPLICATE KEY UPDATE saved_date = saved_date;

-- ---------------------------------------------------------------------
-- NOTIFICATION (supporting table)
-- ---------------------------------------------------------------------
INSERT INTO notification (notification_id, user_id, type, message, is_read, created_at) VALUES
(1, 4, 'Request', 'Your borrow request for "Casio fx-991EX Scientific Calculator" was approved.', 1, NOW() - INTERVAL 30 DAY),
(2, 4, 'Fine',    '"Casio fx-991EX Scientific Calculator" was returned 3 days late. An overdue fine of BDT 30.00 was added.', 1, NOW() - INTERVAL 20 DAY),
(3, 2, 'Damage',  'A damage report was filed for "Physics Laboratory Equipment Kit". Please submit your response.', 0, NOW() - INTERVAL 8 DAY),
(4, 6, 'Transaction', '"Data Structures Textbook (CLRS, 3rd Edition)" is overdue. Please return it as soon as possible.', 0, NOW() - INTERVAL 5 DAY),
(5, 4, 'Request', 'Your borrow request for "Arduino Uno Starter Kit" was rejected.', 0, NOW() - INTERVAL 5 DAY),
(6, 3, 'Request', 'Your borrow request for "Arduino Uno Starter Kit" was approved.', 1, NOW() - INTERVAL 3 DAY),
(7, 6, 'Listing', 'Your listing "Casio fx-82MS Calculator" was submitted and is waiting for approval.', 0, NOW() - INTERVAL 1 DAY)
ON DUPLICATE KEY UPDATE notification_id = notification_id;
