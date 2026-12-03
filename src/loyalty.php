<?php
declare(strict_types=1);

const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789'; // no 0/O, 1/I/L
const CODE_LENGTH = 12;
const MAX_FAILURES = 5;
const FAILURE_WINDOW = 900;

function log_event(string $type, string $actor, string $detail = ''): void
{
    query('INSERT INTO events (type, actor, detail, created_at) VALUES (?, ?, ?, ?)', [$type, $actor, $detail, time()]);
}

function recent_events(string $type, string $actor, int $seconds): int
{
    return (int) query('SELECT COUNT(*) FROM events WHERE type = ? AND actor = ? AND created_at > ?',
        [$type, $actor, time() - $seconds])->fetchColumn();
}

function positive_int(string $value, string $label, int $max = 1000000): int
{
    if (!ctype_digit($value) || (int) $value < 1 || (int) $value > $max) {
        throw new InvalidArgumentException("$label must be a whole number from 1 to $max.");
    }
    return (int) $value;
}

function clean_text(string $value, string $label): string
{
    $value = trim((string) preg_replace('/[\p{C}\s]+/u', ' ', $value));
    if ($value === '' || mb_strlen($value) > 60) {
        throw new InvalidArgumentException("$label must be 1 to 60 characters.");
    }
    return $value;
}

// ---------- customers ----------

function register(string $name, string $phone, string $password): int
{
    $name = clean_text($name, 'Name');
    if (!preg_match('/^[6-9]\d{9}$/', $phone)) {
        throw new InvalidArgumentException('Enter a 10-digit mobile number.');
    }
    if (strlen($password) < 8 || strlen($password) > 72) {
        throw new InvalidArgumentException('Password must be 8 to 72 characters.');
    }
    return transaction(function () use ($name, $phone, $password): int {
        if (query('SELECT 1 FROM customers WHERE phone = ?', [$phone])->fetchColumn()) {
            throw new InvalidArgumentException('That number is already registered. Log in instead.');
        }
        query('INSERT INTO customers (name, phone, password_hash, created_at) VALUES (?, ?, ?, ?)',
            [$name, $phone, password_hash($password, PASSWORD_DEFAULT), time()]);
        return (int) db()->lastInsertId();
    });
}

function login(string $phone, string $password, string $ip): int
{
    // Count the attempt BEFORE the slow password check, under the write lock.
    // Counting afterwards let parallel requests all pass the limit.
    $attempt = transaction(function () use ($phone, $ip): ?array {
        if (recent_events('login_fail', $phone, FAILURE_WINDOW) >= MAX_FAILURES
            || recent_events('login_fail_ip', $ip, FAILURE_WINDOW) >= 30) {
            return null;
        }
        log_event('login_fail', $phone);
        $first = (int) db()->lastInsertId();
        log_event('login_fail_ip', $ip);
        return [$first, (int) db()->lastInsertId()];
    });
    if ($attempt === null) {
        throw new InvalidArgumentException('Too many failed logins. Try again in 15 minutes.');
    }
    $row = query('SELECT id, password_hash FROM customers WHERE phone = ?', [$phone])->fetch();
    if (!$row || !password_verify($password, $row['password_hash'])) {
        throw new InvalidArgumentException('Wrong mobile number or password.');
    }
    query('DELETE FROM events WHERE id IN (?, ?)', $attempt); // success is not a failure
    return (int) $row['id'];
}

function balance(int $customerId): int
{
    return (int) query('SELECT COALESCE(SUM(points), 0) FROM ledger WHERE customer_id = ?', [$customerId])->fetchColumn();
}

function add_points(int $customerId, int $points, string $reason): void
{
    query('INSERT INTO ledger (customer_id, points, reason, created_at) VALUES (?, ?, ?, ?)',
        [$customerId, $points, $reason, time()]);
}

// ---------- codes ----------

function normalise_code(string $code): string
{
    return preg_replace('/[^A-Z0-9]/', '', strtoupper($code));
}

/** Keyed hash: a stolen database cannot be turned back into usable codes. */
function hash_code(string $code): string
{
    $key = secret('CODE_SECRET');
    if ($key === '') {
        throw new RuntimeException('CODE_SECRET is not set in .env');
    }
    return hash_hmac('sha256', normalise_code($code), $key);
}

/** @return array{batch:int, codes:string[]} Plain codes are returned once and never stored. */
function create_batch(int $productId, int $quantity): array
{
    return transaction(function () use ($productId, $quantity): array {
        $points = query('SELECT points FROM products WHERE id = ?', [$productId])->fetchColumn();
        if ($points === false) {
            throw new InvalidArgumentException('Choose a product.');
        }
        query('INSERT INTO batches (product_id, points, quantity, created_at) VALUES (?, ?, ?, ?)',
            [$productId, $points, $quantity, time()]);
        $batch = (int) db()->lastInsertId();
        $insert = db()->prepare('INSERT INTO codes (hash, batch_id) VALUES (?, ?)');
        $codes = [];
        for ($i = 0; $i < $quantity; $i++) {
            $code = '';
            for ($j = 0; $j < CODE_LENGTH; $j++) {
                $code .= ALPHABET[random_int(0, strlen(ALPHABET) - 1)];
            }
            $insert->execute([hash_code($code), $batch]);
            $codes[] = implode('-', str_split($code, 4));
        }
        log_event('admin', 'owner', "Created batch $batch with $quantity codes");
        return ['batch' => $batch, 'codes' => $codes];
    });
}

function set_batch_status(int $batchId, string $status): void
{
    if (!in_array($status, ['active', 'blocked'], true)) {
        throw new InvalidArgumentException('Unknown status.');
    }
    query('UPDATE batches SET status = ? WHERE id = ?', [$status, $batchId]);
    log_event('admin', 'owner', "Batch $batchId set to $status");
}

/** @return int points earned */
function redeem_code(int $customerId, string $code, string $ip, int $dailyLimit): int
{
    // Everything, including counting failures, happens under one write lock so
    // parallel requests cannot slip past a limit. Refusals are returned, not
    // thrown, so that the failure record is committed.
    $result = transaction(function () use ($customerId, $code, $ip, $dailyLimit): int|string {
        $actor = (string) $customerId;
        if (query('SELECT blocked FROM customers WHERE id = ?', [$customerId])->fetchColumn() !== 0) {
            return 'Your account is on hold. Please contact the factory.';
        }
        if (recent_events('code_fail', $actor, FAILURE_WINDOW) >= MAX_FAILURES
            || recent_events('code_fail_ip', $ip, FAILURE_WINDOW) >= 30) {
            return 'Too many wrong codes. Try again in 15 minutes.';
        }
        if (recent_events('redeemed', $actor, 86400) >= $dailyLimit) {
            return 'You have reached the daily code limit.';
        }
        $row = query('SELECT c.hash, c.customer_id, b.id AS batch, b.points, b.status FROM codes c
            JOIN batches b ON b.id = c.batch_id WHERE c.hash = ?', [hash_code($code)])->fetch();
        if (!$row || $row['status'] !== 'active' || $row['customer_id'] !== null) {
            $why = !$row ? 'unknown code' : ($row['customer_id'] !== null ? 'already used' : $row['status'] . ' batch');
            log_event('code_fail', $actor, $why);
            log_event('code_fail_ip', $ip);
            // One message for every cause, so guessers learn nothing.
            return 'This code cannot be accepted. Check it and try again.';
        }
        query('UPDATE codes SET customer_id = ?, redeemed_at = ? WHERE hash = ?', [$customerId, time(), $row['hash']]);
        add_points($customerId, (int) $row['points'], 'Box code, batch ' . $row['batch']);
        log_event('redeemed', $actor);
        return (int) $row['points'];
    });
    if (is_string($result)) {
        throw new InvalidArgumentException($result);
    }
    return $result;
}

// ---------- rewards ----------

function claim_reward(int $customerId, int $rewardId): int
{
    return transaction(function () use ($customerId, $rewardId): int {
        if (query('SELECT blocked FROM customers WHERE id = ?', [$customerId])->fetchColumn() !== 0) {
            throw new InvalidArgumentException('Your account is on hold. Please contact the factory.');
        }
        $reward = query('SELECT * FROM rewards WHERE id = ? AND active = 1', [$rewardId])->fetch();
        if (!$reward || $reward['stock'] < 1) {
            throw new InvalidArgumentException('That reward is not available.');
        }
        if (balance($customerId) < $reward['cost']) {
            throw new InvalidArgumentException('You do not have enough points.');
        }
        query('UPDATE rewards SET stock = stock - 1 WHERE id = ?', [$rewardId]);
        query('INSERT INTO claims (customer_id, reward_id, cost, created_at) VALUES (?, ?, ?, ?)',
            [$customerId, $rewardId, $reward['cost'], time()]);
        $claim = (int) db()->lastInsertId();
        add_points($customerId, -$reward['cost'], "Reward claim $claim");
        return $claim;
    });
}

function resolve_claim(int $claimId, string $status): void
{
    if (!in_array($status, ['fulfilled', 'rejected'], true)) {
        throw new InvalidArgumentException('Unknown status.');
    }
    transaction(function () use ($claimId, $status): void {
        $claim = query("SELECT * FROM claims WHERE id = ? AND status = 'pending'", [$claimId])->fetch();
        if (!$claim) {
            throw new InvalidArgumentException('That claim has already been handled.');
        }
        query('UPDATE claims SET status = ? WHERE id = ?', [$status, $claimId]);
        if ($status === 'rejected') {
            add_points((int) $claim['customer_id'], (int) $claim['cost'], "Refund for claim $claimId");
            query('UPDATE rewards SET stock = stock + 1 WHERE id = ?', [$claim['reward_id']]);
        }
        log_event('admin', 'owner', "Claim $claimId $status");
    });
}
