# Box Rewards: Customer Loyalty System

Each product box carries a secret one-time code. Customers register, enter codes to earn points and
claim rewards. The factory owner creates products and code batches, handles claims and watches for fraud.

**Stack:** PHP 8.1+, SQLite (PDO), plain HTML and CSS. No Composer or build step.
**Deployed link:** not deployed yet.

## Setup with XAMPP
1. Copy this folder to `C:\xampp\htdocs\loyalty`.
2. In `php.ini`, enable `pdo_sqlite` and `mbstring` (and `curl` for tests).
3. In a Command Prompt in the folder: `copy .env.example .env`, then `notepad .env`. Set your own
   `ADMIN_PASSWORD` and a long random `CODE_SECRET`. Set `STORAGE_DIR=C:/loyalty-data`.
4. Start Apache. Customers: `http://localhost/loyalty/`. Owner: `http://localhost/loyalty/admin.php`.
5. Check that `http://localhost/loyalty/.env` gives an error. The included `.htaccess` needs
   `mod_rewrite` and `AllowOverride All`.

Without Apache: `php -S 127.0.0.1:8001 -t public`

## Try it
1. Owner: add a product, then generate a batch (a CSV of codes downloads).
2. Reload, click **Activate** on the batch, and add a reward.
3. Customer: register, enter a code from the CSV, claim the reward.
4. Owner: fulfil or reject the claim.

## Tests
`php tests/run.php`; results are in [TESTING.md](TESTING.md).
