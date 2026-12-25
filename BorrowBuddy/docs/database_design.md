# BorrowBuddy – Database Design

Database: `borrowbuddy` (MySQL / MariaDB, InnoDB engine, `utf8mb4` character set)
Files: [`database/schema.sql`](../database/schema.sql) (tables + view), [`database/seed.sql`](../database/seed.sql) (demo data), [`database/demo_queries.sql`](../database/demo_queries.sql) (SQL demonstration)

The design keeps the 11 tables of our original EER diagram and fixes the problems we found while building the application.

---

## 1. Tables at a glance

| # | Table | Primary key | Foreign keys | Purpose |
|---|-------|-------------|--------------|---------|
| 1 | `user` | `user_id` | – | Superclass: name, email, phone of every person |
| 2 | `student` | `student_id` | `user_id` → `user` | Subclass of USER; the university student ID is the key |
| 3 | `admin` | `user_id` | `user_id` → `user` | Subclass of USER; login `username` + `password_hash` |
| 4 | `item` | `item_id` | `owner_student_id` → `student` (NULL = BorrowBuddy inventory) | Items that can be lent |
| 5 | `borrow_request` | `request_id` | `student_id` → `student`, `item_id` → `item` | A student's request to borrow one item |
| 6 | `transaction` | `transaction_id` | (`request_id`, `item_id`) → `borrow_request`, `item_id` → `item` | A borrowing that started when a request was approved |
| 7 | `overdue_fine` | `fine_id` | `transaction_id` → `transaction` | Payment record of a final late fine |
| 8 | `damage_report` | `report_id` | `transaction_id` → `transaction`, `admin_id` → `admin` | Damage found on a borrowed item |
| 9 | `review` | `review_id` | `student_id` → `student`, `item_id` → `item` | Rating of an item (supporting table) |
| 10 | `saves` | (`student_id`, `item_id`) | `student_id` → `student`, `item_id` → `item` | Items a student saved – M:N (supporting table) |
| 11 | `notification` | `notification_id` | `user_id` → `user` | Messages about listings, requests, fines, damage |
| – | `transaction_details` (VIEW) | – | – | Transaction + borrower + item + **derived** overdue days and fine |

`user` and `transaction` are MySQL keywords, so they are always written as `` `user` `` and `` `transaction` ``.

---

## 2. ER diagram

```mermaid
erDiagram
    USER ||--o| STUDENT : "is a"
    USER ||--o| ADMIN : "is a"
    USER ||--o{ NOTIFICATION : receives
    STUDENT |o--o{ ITEM : "posts (owner)"
    STUDENT ||--o{ BORROW_REQUEST : sends
    ITEM ||--o{ BORROW_REQUEST : "is requested in"
    BORROW_REQUEST ||--o| TRANSACTION : "results in"
    ITEM ||--o{ TRANSACTION : "involved in"
    TRANSACTION ||--o| OVERDUE_FINE : generates
    TRANSACTION ||--o| DAMAGE_REPORT : "may have"
    ADMIN ||--o{ DAMAGE_REPORT : records
    STUDENT ||--o{ REVIEW : writes
    ITEM ||--o{ REVIEW : "is reviewed in"
    STUDENT ||--o{ SAVES : saves
    ITEM ||--o{ SAVES : "is saved in"

    USER {
        int user_id PK
        varchar name
        varchar email UK
        varchar phone
        datetime created_at
    }
    STUDENT {
        varchar student_id PK
        int user_id FK, UK
    }
    ADMIN {
        int user_id PK, FK
        varchar username UK
        varchar password_hash
    }
    ITEM {
        int item_id PK
        varchar item_name
        text description
        varchar category
        enum item_condition
        enum availability_status
        enum approval_status
        int max_borrow_days
        varchar image_path
        varchar owner_student_id FK
        varchar tracking_code UK
        varchar admin_note
        tinyint is_archived
        datetime created_at
    }
    BORROW_REQUEST {
        int request_id PK
        varchar tracking_code UK
        varchar student_id FK
        int item_id FK
        datetime request_date
        date requested_borrow_date
        date requested_return_date
        varchar purpose
        enum status
        varchar admin_note
    }
    TRANSACTION {
        int transaction_id PK
        int request_id FK, UK
        int item_id FK
        date borrow_date
        date expected_return_date
        date actual_return_date
        enum status
        decimal daily_fine_rate
        int active_item_id UK "generated"
    }
    OVERDUE_FINE {
        int fine_id PK
        int transaction_id FK, UK
        enum payment_status
        date paid_date
        datetime created_at
    }
    DAMAGE_REPORT {
        int report_id PK
        int transaction_id FK, UK
        int admin_id FK
        text description
        varchar evidence_image
        text borrower_response
        decimal compensation_amount
        enum report_status
        enum payment_status
        text final_resolution
        datetime created_at
    }
    REVIEW {
        int review_id PK
        varchar student_id FK
        int item_id FK
        tinyint rating
        text feedback
        date review_date
    }
    SAVES {
        varchar student_id PK, FK
        int item_id PK, FK
        date saved_date
    }
    NOTIFICATION {
        int notification_id PK
        int user_id FK
        varchar type
        varchar message
        tinyint is_read
        datetime created_at
    }
```

### Relational schema (text form)

```
user           (user_id, name, email, phone, created_at)
student        (student_id, user_id→user)
admin          (user_id→user, username, password_hash)
item           (item_id, item_name, description, category, item_condition, availability_status,
                approval_status, max_borrow_days, image_path, owner_student_id→student,
                tracking_code, admin_note, is_archived, created_at)
borrow_request (request_id, tracking_code, student_id→student, item_id→item, request_date,
                requested_borrow_date, requested_return_date, purpose, status, admin_note)
transaction    (transaction_id, (request_id, item_id)→borrow_request, item_id→item, borrow_date,
                expected_return_date, actual_return_date, status, daily_fine_rate)
overdue_fine   (fine_id, transaction_id→transaction, payment_status, paid_date, created_at)
damage_report  (report_id, transaction_id→transaction, admin_id→admin, description, evidence_image,
                borrower_response, compensation_amount, report_status, payment_status,
                final_resolution, created_at)
review         (review_id, student_id→student, item_id→item, rating, feedback, review_date)
saves          (student_id→student, item_id→item, saved_date)         -- composite PK
notification   (notification_id, user_id→user, type, message, is_read, created_at)
```

---

## 3. Relationships

| Relationship | Type | How it is implemented |
|--------------|------|-----------------------|
| USER – STUDENT, USER – ADMIN | 1:1 (specialization) | `student.user_id` UNIQUE + FK; `admin.user_id` is PK + FK |
| STUDENT posts ITEM | 1:N (optional for inventory items) | `item.owner_student_id` FK, NULL allowed |
| STUDENT sends BORROW_REQUEST | 1:N | `borrow_request.student_id` FK |
| ITEM is requested in BORROW_REQUEST | 1:N | `borrow_request.item_id` FK (**new**) |
| BORROW_REQUEST results in TRANSACTION | 1:1 | `transaction.request_id` UNIQUE |
| ITEM involved in TRANSACTION | 1:N | `transaction.item_id` FK |
| TRANSACTION generates OVERDUE_FINE | 1:1 | `overdue_fine.transaction_id` UNIQUE |
| TRANSACTION has DAMAGE_REPORT | 1:1 | `damage_report.transaction_id` UNIQUE |
| ADMIN records DAMAGE_REPORT | 1:N | `damage_report.admin_id` FK |
| STUDENT saves ITEM | M:N | `saves` table, composite PK (`student_id`, `item_id`) |
| STUDENT writes REVIEW about ITEM | 1:N + 1:N | `review.student_id`, `review.item_id`, UNIQUE(`student_id`, `item_id`) |
| USER receives NOTIFICATION | 1:N | `notification.user_id` FK |

---

## 4. Integrity rules enforced by MySQL

| Rule | Constraint |
|------|-----------|
| Unique emails, usernames and tracking references | `uq_user_email`, `uq_admin_username`, `uq_request_tracking_code`, `uq_item_tracking_code` |
| One transaction per request | `uq_transaction_request` |
| **One active transaction per item** | Generated column `active_item_id = IF(status='Active', item_id, NULL)` + UNIQUE index `uq_one_active_per_item` (NULLs are ignored by UNIQUE, so returned transactions do not count) |
| A transaction uses the item of its own request | Composite FK `fk_transaction_request (request_id, item_id)` → `borrow_request (request_id, item_id)` |
| No duplicate fines for one transaction | `uq_fine_transaction` |
| One damage report per transaction | `uq_damage_transaction` |
| Sensible dates | `chk_request_dates`, `chk_transaction_dates`, `chk_transaction_return` |
| Status matches the data | `chk_transaction_status` (Returned ⇔ return date), `chk_fine_paid_date` (Paid ⇔ paid date) |
| Compensation matches its payment status | `chk_damage_payment` (0 ⇔ "Not Applicable") |
| Value ranges | `chk_item_max_days` (1–30), `chk_review_rating` (1–5), `chk_damage_amount`, `chk_transaction_rate` |
| Fixed lists of values | `ENUM` columns for conditions and every status |
| Borrowing history is never lost | No `ON DELETE CASCADE` from items to requests/transactions; the app archives items instead of deleting them |

The application additionally approves a request inside a MySQL transaction (`START TRANSACTION … SELECT … FOR UPDATE … COMMIT`), so two administrators can never lend the same item twice.

---

## 5. Derived attributes (calculated, not stored)

```sql
overdue_days = GREATEST(DATEDIFF(COALESCE(actual_return_date, CURDATE()), expected_return_date), 0)
fine_amount  = overdue_days * daily_fine_rate        -- default rate: BDT 10 per day
is_overdue   = status = 'Active' AND expected_return_date < CURDATE()
```

They are calculated by the `transaction_details` view, so the formula exists in one place and is always up to date. While an overdue item is still out, its fine is "accruing" (it grows every day). When the late item is returned, an `overdue_fine` row is created to record whether the now-final fine is Paid or Unpaid. "Overdue" is not stored as a status either.

---

## 6. Normalization

* **1NF** – every column holds one value; no repeating groups (saved items are rows in `saves`, not a list in `student`).
* **2NF** – the only composite key is in `saves`, and its single non-key column (`saved_date`) depends on the whole key.
* **3NF** – non-key columns depend only on their table's key. Borrower details are not copied into requests or transactions; they are joined from `student`/`user`. The fine amount and overdue days are not stored because they depend on other columns (dates and rate).
* `daily_fine_rate` is stored per transaction on purpose: it records the rate that applied when the item was lent, so changing the rate later does not change old fines.

---

## 7. Changes compared with the original design

| Original design | BorrowBuddy design | Reason |
|-----------------|--------------------|--------|
| `USER.password` for everyone | Password removed from USER; `admin.username` + `admin.password_hash` | Students do not log in; only the admin needs credentials, stored with `password_hash()` |
| `STUDENT.student_id INT` | `VARCHAR(20)` | A student ID is a label (it may contain letters or leading zeros) |
| `BORROW_REQUEST` had **no `item_id`** | `item_id` added (FK) | A request must say which item is wanted |
| `BORROW_REQUEST.request_date` was the borrowing date | `request_date` (submitted at), `requested_borrow_date`, `requested_return_date`, `purpose`, `tracking_code`, `admin_note` | Clear meaning; private tracking without login |
| Transaction item not linked to the request's item | Composite FK (`request_id`, `item_id`) | The transaction can only use the requested item |
| Nothing stopped two active loans of one item | Generated `active_item_id` + UNIQUE | One active transaction per item |
| `OVERDUE_FINE.daily_rate` | `transaction.daily_fine_rate`; fine row keeps `payment_status` + `paid_date` | A fine can be calculated while the item is still out; the amount is derived, not stored |
| `ITEM.availability_status` only | + `approval_status`, `is_archived`, `image_path`, `tracking_code`, `admin_note`, `created_at`; owner may be NULL | Listing approval, safe archiving, BorrowBuddy inventory items |
| `DAMAGE_REPORT.photo`, `agreed_amount`, free-text `payment_status` | `evidence_image` (private file), `compensation_amount`, `report_status`, `payment_status` incl. "Not Applicable", `created_at`, admin required | Full damage workflow and consistent data |
| `REVIEW` had **no `item_id`** | `item_id` added + UNIQUE(`student_id`, `item_id`) | A review must say which item it is about |
| Statuses as free `VARCHAR` | `ENUM` + `CHECK` constraints | Only valid values can be stored |
| Engine/charset not specified | InnoDB + utf8mb4 everywhere | Foreign keys, transactions and full Unicode |
