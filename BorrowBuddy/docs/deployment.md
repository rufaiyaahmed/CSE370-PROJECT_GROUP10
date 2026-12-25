# BorrowBuddy – Live Website and Updates

BorrowBuddy can run online for free on **alwaysdata** (Free plan: 1 GB, PHP, MariaDB, phpMyAdmin, free for life, no XAMPP needed). In the examples below, `ACCOUNT` is the alwaysdata account name, for example `borrowbuddy`.

| What | Where |
|------|-------|
| Website | `https://ACCOUNT.alwaysdata.net/` |
| Admin login | `https://ACCOUNT.alwaysdata.net/admin/login.php` |
| Database (phpMyAdmin) | https://phpmyadmin.alwaysdata.com |
| Project folder on the server | `borrowbuddy/` (the website shows only `borrowbuddy/public/`) |

The server keeps its own settings file, `borrowbuddy/config/config.php`, with the database login. It is never part of the project files, the handover ZIP or GitHub.

---

## Updating the live website

After changing the code, **double-click `deploy.bat`**. It:

1. checks every PHP file for syntax errors (nothing is published if one is broken),
2. packs the project, without local settings and uploaded photos,
3. uploads it to the server over SSH,
4. unpacks it there and runs `php scripts/setup.php`.

The live data is kept: the setup only adds missing tables and updates the view. It never loads demo data into a database that already contains data, and it never touches uploaded photos.

`deploy.bat` reads its settings from `config/deploy.ini` (see `config/deploy.example.ini`). That file holds no password: the upload uses the SSH key `%USERPROFILE%\.ssh\borrowbuddy_deploy` on the computer that set up the website. To publish from another computer, set up a key there as in steps 3 and 5 below.

**Changing an existing table** (for example adding a column) is not done automatically, because `CREATE TABLE IF NOT EXISTS` leaves existing tables as they are. Run the `ALTER TABLE` statement in phpMyAdmin, or rebuild the demo data (see below).

---

## Showing the database in a demonstration

Open https://phpmyadmin.alwaysdata.com and log in with the database user and password. The database is named `ACCOUNT_db` (for example `borrowbuddy_db`). You can browse the 11 tables and the `transaction_details` view, or paste queries from `database/demo_queries.sql` into the **SQL** tab.

---

## Admin password

The live website does not use the demo password `admin123`. To change the password, log in and open **Change password** in the admin menu.

If the password is lost, set a new one on the server (it asks for the new password):

```bat
ssh -i %USERPROFILE%\.ssh\borrowbuddy_deploy ACCOUNT@ssh-ACCOUNT.alwaysdata.net "cd borrowbuddy && php scripts/setup.php --admin-password"
```

## Restoring the demo data on the live website

This deletes all live data (items, requests, uploads) and loads the original demo data again. The admin password stays the same.

```bat
ssh -i %USERPROFILE%\.ssh\borrowbuddy_deploy ACCOUNT@ssh-ACCOUNT.alwaysdata.net "cd borrowbuddy && php scripts/setup.php --reset"
```

---

## Setting up your own live copy (for example on a teammate's account)

Each copy has its own account, database and passwords, so the database belongs to whoever owns the account.

The quickest way is to create the account (step 1) and its API token (alwaysdata panel: **Profile → Tokens**), then ask Claude Code to deploy BorrowBuddy with that account name and token. Done by hand, the steps are:

1. **Create the account.** Sign up at https://www.alwaysdata.com and choose the **Free** plan. Use a project name as the account name (it becomes the web address).
2. **In the alwaysdata panel:**
   * **Databases → MySQL**: add a user `ACCOUNT_app` with a strong password, and a database `ACCOUNT_db` that this user may fully use.
   * **Web → Sites**: edit the site `ACCOUNT.alwaysdata.net`. Set the type to **PHP**, the root directory to `/borrowbuddy/public/`, the PHP version to **8.3**, and turn on **Force HTTPS**.
   * **Remote access → SSH**: give the SSH user `ACCOUNT` a password and allow password login (needed once, in step 3).
3. **Create an SSH key and install it** (Command Prompt). The second command asks for the SSH password once:
   ```bat
   ssh-keygen -t ed25519 -f %USERPROFILE%\.ssh\borrowbuddy_deploy -N ""
   type %USERPROFILE%\.ssh\borrowbuddy_deploy.pub | ssh ACCOUNT@ssh-ACCOUNT.alwaysdata.net "mkdir -p ~/.ssh borrowbuddy/config && cat >> ~/.ssh/authorized_keys && chmod 600 ~/.ssh/authorized_keys"
   ```
4. **Create the server's settings file.** Copy `config/config.example.php` to a temporary file, for example `server-config.php`. Enter host `mysql-ACCOUNT.alwaysdata.net`, database `ACCOUNT_db`, user `ACCOUNT_app` and its password. Upload it, then delete the temporary file:
   ```bat
   scp -i %USERPROFILE%\.ssh\borrowbuddy_deploy server-config.php ACCOUNT@ssh-ACCOUNT.alwaysdata.net:borrowbuddy/config/config.php
   ```
5. **Configure `deploy.bat`.** Copy `config/deploy.example.ini` to `config/deploy.ini` and replace `youraccount` with `ACCOUNT`.
6. **Publish.** Run `deploy.bat`. The first run creates the tables and loads the demo data.
7. **Set the admin password** with the `--admin-password` command shown above, then open `https://ACCOUNT.alwaysdata.net/`.
