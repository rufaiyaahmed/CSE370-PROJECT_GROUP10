# BorrowBuddy

**A campus item-sharing web application – CSE370 Database Systems Project**

Students lend things they do not need right now (calculators, textbooks, lab kits, electronics) and borrow what they need from other students. An administrator approves listings and requests, records returns, manages late fines and handles damage reports.

Students do **not** need an account. Every listing and borrow request gets a private tracking reference (for example `BR-K8QF-4YTM-5BWC`) that the student uses to follow the request, see the return deadline and fines, and answer a damage report.

---

## Features

### Feature 1 – Item listing and browsing
* Public catalogue with keyword search, category and availability filters and sorting, plus an item details page.
* Students list an item for lending (name, description, category, condition, maximum borrowing days, optional photo). The listing stays **Pending** until an administrator approves it, and only approved items are shown publicly.
* The administrator adds, edits, approves or rejects (with a reason), archives or restores, and deletes items. An item that has borrowing history can only be archived, so the history is never lost.
* Availability: **Available / Borrowed / Unavailable**. Approval: **Pending / Approved / Rejected**.

### Feature 2 – Borrow requests and approval
* A validated borrow form (name, student ID, email, phone, dates, purpose). The student receives a tracking reference and can cancel a request while it is still pending.
* The administrator views, searches and filters requests, then approves or rejects them (with an optional note).
* Approval runs in **one MySQL transaction**: it locks the request and the item (`SELECT … FOR UPDATE`), creates the borrowing transaction, marks the item Borrowed and notifies the student. The database itself guarantees that an item never has two active transactions.

### Feature 3 – Transactions, returns and overdue fines
* Borrowing starts when the request is approved. The return deadline is the requested period, limited to the item's maximum borrowing days.
* The administrator records returns (with the return date, and optionally marks the item as damaged) and views the borrowing history of all transactions or of one item.
* Overdue days and the fine are **derived** values calculated by MySQL, never stored:
  `overdue_days = GREATEST(DATEDIFF(COALESCE(actual_return_date, CURDATE()), expected_return_date), 0)`,
  `fine = overdue_days × daily rate` (default **BDT 10 per day**).
* While an overdue item is still out, its fine keeps growing ("accruing"). Once the item is returned the fine is final, and the administrator marks it Paid or Unpaid.
* Students see their status, deadline, overdue days and fine on the tracking page.

### Feature 4 – Damage reports
* The administrator creates a damage report for a transaction, uploads photo evidence, records the borrower's response, sets the compensation, updates the status (**Open / Under Review / Resolved**), marks the compensation paid and writes the final resolution. The damaged item can be marked Unavailable.
* Students view the report and send their response using their tracking reference. The evidence photo is private: only the administrator and the borrower can see it.
* Damage compensation is kept separate from overdue fines.

### Supporting functions
Administrator login with protected pages, a dashboard (key figures, pending requests and listings, overdue transactions, items by category, recent activity), notifications to students, and item reviews and saves shown on the item page.

---

## Technology

| Layer | Used |
|-------|------|
| Front end | HTML5, CSS3, vanilla JavaScript (no frameworks) |
| Back end | Native PHP 8 (no frameworks), PHP sessions |
| Database | MySQL / MariaDB (XAMPP), accessed through PHP PDO with prepared statements |
| Tools | XAMPP (Apache, MySQL, phpMyAdmin) |

No Composer, npm or other external libraries are needed.

---

## Requirements

* **XAMPP** with PHP 8.0 or newer (tested with XAMPP's PHP 8.3 and MariaDB 10.11).
* PHP extensions `pdo_mysql`, `fileinfo` and `mbstring`. All three are enabled in XAMPP by default; `setup.php` checks them.
* A modern web browser.

---

## Live website (no XAMPP needed)

BorrowBuddy can also run online on free hosting (alwaysdata: PHP, MariaDB and phpMyAdmin). There, the database lives on the hosting server, so nobody has to install XAMPP or connect a database by hand. The live website does not use the demo password `admin123`.

* **Publishing changes:** double-click **`deploy.bat`**. It checks the code, uploads it and updates the database tables, and keeps all live data.
* **Showing the database:** https://phpmyadmin.alwaysdata.com, using the database login of the hosting account.
* Setup, updates, and creating your own copy on another account are described in **[docs/deployment.md](docs/deployment.md)**.

---

## Installation and running (Windows + XAMPP)

### Option A – the quickest way

1. Open the **XAMPP Control Panel** and click **Start** next to **MySQL**. Apache is not needed for this option.
2. Double-click **`setup.bat`** in the project folder. It:
   * creates `config/config.php` from `config/config.example.php`,
   * creates the `borrowbuddy` database, all 11 tables and the view,
   * creates the administrator account with a hashed password,
   * loads the demo data.
3. Double-click **`start.bat`**. It starts PHP's built-in web server and opens the website.
4. Use the website at **http://localhost:8000/**. Keep the `start.bat` window open; press `Ctrl+C` in it to stop the server.

### Option B – the same steps from the command line

```bat
cd path\to\BorrowBuddy
C:\xampp\php\php.exe scripts\setup.php
C:\xampp\php\php.exe -S localhost:8000 -t public
```

If `php` is on your PATH you can write `php` instead of `C:\xampp\php\php.exe`. If XAMPP is on another drive, change `C:` to that drive.

### Option C – import the database in phpMyAdmin

1. Start **Apache** and **MySQL** in XAMPP and open http://localhost/phpmyadmin.
2. On the **Import** tab, import **`database/schema.sql`** first, then **`database/seed.sql`**. The files create the `borrowbuddy` database themselves, and the seed also contains the administrator account.
3. Run the website with `php -S localhost:8000 -t public` (Option B) or with Apache (Option D).

### Option D – run it with XAMPP Apache

Copy the `BorrowBuddy` folder into `C:\xampp\htdocs\`, set up the database (Option A, B or C), start Apache and open **http://localhost/BorrowBuddy/**, which redirects to `public/`. The included `.htaccess` files block the private folders (`config`, `database`, `includes`, `scripts`, `uploads`, `tests`, `docs`) and stop uploaded files from running as PHP.

---

## Addresses and login

| Page | Address (Options A/B) |
|------|-----------------------|
| Public website | http://localhost:8000/ |
| Track a request or listing | http://localhost:8000/track_request.php |
| **Admin login** | **http://localhost:8000/admin/login.php** |

**Administrator account** – User ID: **`admin`** · Password: **`admin123`**

The account is created automatically during setup; its password is stored only as a `password_hash()` value. There is no admin registration page. These credentials are for **local academic demonstration only**. On a public website, change the password under **Change password** in the admin menu (the dashboard reminds you while `admin123` is in use), or run `php scripts/setup.php --admin-password`.

After 5 wrong passwords, the login form is locked for 60 seconds.

---

## Demo data

`seed.sql` contains 5 students, 13 items (10 approved, 2 pending, 1 rejected), 12 borrow requests, 7 transactions, 3 overdue fines, 3 damage reports, reviews, saves and notifications. All dates are relative to the day you install the project, so the overdue examples are always overdue.

Enter these references on the **Track** page to see the student's view:

| Reference | Situation |
|-----------|-----------|
| `BR-T9WB-5JHS-6MQE` | Textbook still borrowed, **6 days overdue**, fine BDT 60 accruing |
| `BR-K8QF-4YTM-5BWC` | Book still borrowed, **3 days overdue**, fine BDT 30 accruing |
| `BR-N3XR-7GKP-2DUV` | Arduino kit borrowed, due in 7 days |
| `BR-D6LV-9RAX-4HNZ` | Returned late (fine BDT 20 unpaid) and an **open damage report** (BDT 500) waiting for the borrower's response |
| `BR-W2CJ-6PSE-8KFT` | Damage report resolved, compensation paid |
| `BR-H7KD-2QMW-9XTA` | Returned 3 days late, fine BDT 30 paid |
| `BR-Y5MH-3NDQ-7RGA` | Pending borrow request (can be cancelled) |
| `BR-Q3VA-8MEZ-4CHY` | Rejected request with the administrator's reason |
| `LS-U8WF-2NRK-5HAP` | Item listing waiting for approval |
| `LS-X7BN-6DHS-8RJF` | Rejected listing with the reason |

The demo references are fixed so that they can be typed in. New submissions get random references.

**Restore the original demo data at any time.** This deletes and recreates only BorrowBuddy's own tables; other databases are not touched, and the admin password stays the same:

```bat
C:\xampp\php\php.exe scripts\setup.php --reset
```

or run `setup.bat --reset` from a command prompt.

---

## Database design

The database `borrowbuddy` has the **11 tables** of our EER design (`user`, `student`, `admin`, `item`, `borrow_request`, `transaction`, `overdue_fine`, `damage_report`, `review`, `saves`, `notification`) and one view, `transaction_details`, which calculates overdue days and fines. All tables use InnoDB and utf8mb4.

Main integrity rules enforced by MySQL:

* Primary keys, foreign keys and unique keys on every table (e.g. one transaction per request, one fine per transaction, one damage report per transaction, unique tracking references).
* **One active transaction per item**: a generated column `active_item_id` with a UNIQUE index.
* A transaction can only use the item of its own request: composite foreign key `(request_id, item_id)`.
* `CHECK` constraints for dates, status/date consistency, ratings, borrowing days and money amounts; `ENUM` columns for every status.

Full details, the ER diagram (Mermaid), normalization and the changes compared with the original design: **[docs/database_design.md](docs/database_design.md)**.

`database/demo_queries.sql` contains the SQL for the project demonstration: joins, aggregates, the derived fine calculation, and safe INSERT/UPDATE/DELETE examples (each wrapped in `START TRANSACTION … ROLLBACK`, so they do not change the data). It ends with commented-out statements that show the constraints rejecting invalid data. Run it in the phpMyAdmin **SQL** tab or with the `mysql` client.

---

## Testing

`tests/smoke_test.php` is an end-to-end test that uses the running website like a browser and checks the database after every step: public pages, listing an item, borrow requests, admin login and lockout, item management, approve/reject, the one-active-transaction rule, returns, fines, damage reports, evidence privacy, tracking and data consistency.

```bat
rem 1. start the website (start.bat or php -S localhost:8000 -t public), then:
C:\xampp\php\php.exe tests\smoke_test.php http://localhost:8000
rem 2. the test changes data, so restore the demo data afterwards:
C:\xampp\php\php.exe scripts\setup.php --reset
```

The test needs PHP's `curl` extension (enabled in XAMPP). If the admin password is not `admin123`, set it in the environment variable `BB_ADMIN_PASSWORD` first. Last result: **112 of 112 checks passed**.

---

## Project structure

```
BorrowBuddy/
├── config/
│   ├── config.example.php   example settings (setup copies it to config.php)
│   ├── config.php           local settings incl. the MySQL password – not in Git
│   ├── database.php         PDO connection
│   └── deploy.example.ini   example settings for deploy.bat (copied to deploy.ini – not in Git)
├── database/
│   ├── schema.sql           11 tables + the transaction_details view
│   ├── seed.sql             demo data
│   └── demo_queries.sql     SQL for the project demonstration
├── docs/
│   ├── database_design.md   tables, ER diagram, constraints, normalization
│   └── deployment.md        live website: publishing, phpMyAdmin, own copy
├── includes/                shared PHP: bootstrap, admin auth, helper functions, page layout
├── public/                  WEB ROOT – the only folder a browser can open
│   ├── index.php            home page
│   ├── items.php            browse / search / filter items
│   ├── item_details.php     item details
│   ├── lend_item.php        list an item for lending
│   ├── borrow_item.php      borrow request form
│   ├── track_request.php    track a request or listing with the reference
│   ├── damage_response.php  borrower's response to a damage report
│   ├── evidence.php         serves private damage evidence (admin or borrower only)
│   ├── admin/               login, dashboard, items, requests, transactions, fines, damage reports, password
│   ├── assets/              CSS, JavaScript, images
│   └── uploads/items/       item photos (public; PHP cannot run here)
├── scripts/setup.php        database setup (command line only)
├── tests/smoke_test.php     end-to-end test (command line only)
├── uploads/evidence/        damage evidence photos – PRIVATE, outside the web root
├── index.php                redirects to public/ when the folder is inside htdocs
├── setup.bat / start.bat    Windows shortcuts for setup and starting the site
├── deploy.bat               publishes the code to the live website (settings: config/deploy.ini)
└── .gitignore, .htaccess
```

---

## Configuration

`config/config.php` is created on the first setup from `config/config.example.php`:

| Setting | Default | Meaning |
|---------|---------|---------|
| `db.host`, `db.port` | `127.0.0.1`, `3306` | MySQL server |
| `db.name` | `borrowbuddy` | database name |
| `db.user`, `db.pass` | `root`, *(empty)* | XAMPP defaults – change `pass` if your MySQL root user has a password |
| `app.timezone` | `Asia/Dhaka` | used by PHP and MySQL date calculations |
| `app.daily_fine_rate` | `10.00` | BDT per overdue day for new transactions |
| `app.max_upload_mb` | `2` | maximum photo size |
| `app.debug` | `false` | `true` shows error details (local testing only) |

`config.php` is listed in `.gitignore`, so the real database password is never uploaded. `config.example.php` is the portable template.

---

## Security measures

* Admin password stored with `password_hash()` and checked with `password_verify()`; the session ID is regenerated at login; failed logins are rate-limited. The admin can change the password (current password required).
* Every admin page checks the session. Logging out (POST only) removes the login and issues a new session ID; an idle administrator is logged out after 2 hours.
* All SQL uses PDO **prepared statements** (real server-side prepares).
* Every form has a **CSRF token**, and everything that changes data uses **POST**.
* All output is escaped with `htmlspecialchars()` (XSS protection).
* Student records are reached only through random 12-character references (32 possible characters each), kept in the session and never in the URL. Changing a number in the address bar opens nothing.
* Uploads: the real file type is checked (`finfo` + `getimagesize`); only JPG, PNG, GIF and WEBP up to 2 MB are accepted, and each file gets a random name. Damage evidence is stored **outside** the web root and delivered by `evidence.php` only to the administrator or the borrower.
* Security headers: `X-Frame-Options`, `X-Content-Type-Options`, `Referrer-Policy`.
* Private folders, SQL files and scripts are outside `public/` and also blocked by `.htaccess` under Apache. Setup and test scripts refuse to run from a browser.

---

## Troubleshooting

| Problem | Solution |
|---------|----------|
| "Could not connect to MySQL" | Start MySQL in the XAMPP Control Panel. If your MySQL user has a password, put it in `config/config.php`. |
| "PHP was not found" (`start.bat`) | Install XAMPP, or add the folder that contains `php.exe` to the PATH. |
| Port 8000 is already in use | Start on another port: `start.bat 8080`, then open http://localhost:8080/. |
| A PHP extension is missing | In `C:\xampp\php\php.ini`, remove the `;` in front of `extension=pdo_mysql`, `extension=fileinfo` or `extension=mbstring`. |
| The demo data looks changed | Run `php scripts/setup.php --reset`. |
