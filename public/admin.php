<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/app.php';
start_page();

$ip = $_SERVER['REMOTE_ADDR'] ?? 'cli';
$admin = !empty($_SESSION['owner']);
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        require_csrf();
        $action = post('action');
        if ($action === 'login') {
            $allowed = transaction(function () use ($ip): bool {
                if (recent_events('admin_fail', $ip, FAILURE_WINDOW) >= MAX_FAILURES) {
                    return false;
                }
                log_event('admin_fail', $ip);
                return true;
            });
            if (!$allowed) {
                throw new InvalidArgumentException('Too many failed logins. Try again in 15 minutes.');
            }
            if (secret('ADMIN_PASSWORD') === '' || !hash_equals(secret('ADMIN_PASSWORD'), post('password'))) {
                throw new InvalidArgumentException('Wrong password, or ADMIN_PASSWORD is not set in .env.');
            }
            query("DELETE FROM events WHERE type = 'admin_fail' AND actor = ?", [$ip]);
            session_regenerate_id(true);
            $_SESSION['owner'] = true;
            redirect('admin.php', 'Signed in.');
        }
        if (!$admin) {
            http_response_code(403);
            exit('Sign in first.');
        }
        if ($action === 'logout') {
            unset($_SESSION['owner']);
            redirect('admin.php', 'Signed out.');
        } elseif ($action === 'product') {
            $name = clean_text(post('name'), 'Product name');
            $points = positive_int(post('points'), 'Points', 10000);
            query('INSERT INTO products (name, points) VALUES (?, ?)
                ON CONFLICT(name) DO UPDATE SET points = excluded.points', [$name, $points]);
            log_event('admin', 'owner', "Product $name set to $points points");
            redirect('admin.php', 'Product saved.');
        } elseif ($action === 'batch') {
            $made = create_batch((int) post('product'), positive_int(post('quantity'), 'Quantity', 5000));
            header('Content-Type: text/csv');
            header('Content-Disposition: attachment; filename="batch-' . $made['batch'] . '-codes.csv"');
            echo "batch,code\n";
            foreach ($made['codes'] as $code) {
                echo $made['batch'] . ',' . $code . "\n";
            }
            exit;
        } elseif ($action === 'batch_status') {
            set_batch_status((int) post('id'), post('status'));
            redirect('admin.php', 'Batch updated.');
        } elseif ($action === 'reward') {
            $name = clean_text(post('name'), 'Reward name');
            query('INSERT INTO rewards (name, cost, stock) VALUES (?, ?, ?)',
                [$name, positive_int(post('cost'), 'Cost'), positive_int(post('stock'), 'Stock')]);
            log_event('admin', 'owner', "Added reward $name");
            redirect('admin.php', 'Reward added.');
        } elseif ($action === 'toggle_reward') {
            query('UPDATE rewards SET active = 1 - active WHERE id = ?', [(int) post('id')]);
            log_event('admin', 'owner', 'Toggled reward ' . (int) post('id'));
            redirect('admin.php', 'Reward updated.');
        } elseif ($action === 'claim') {
            resolve_claim((int) post('id'), post('status'));
            redirect('admin.php', 'Claim updated.');
        } elseif ($action === 'toggle_customer') {
            query('UPDATE customers SET blocked = 1 - blocked WHERE id = ?', [(int) post('id')]);
            log_event('admin', 'owner', 'Toggled hold on customer ' . (int) post('id'));
            redirect('admin.php', 'Customer updated.');
        }
        throw new InvalidArgumentException('Unknown request.');
    } catch (InvalidArgumentException $ex) {
        http_response_code(422);
        $error = $ex->getMessage();
    }
}

/** A one-button form. */
function button(string $action, int $id, string $label, string $status = ''): string
{
    return '<form method="post" class="inline">' . csrf_field()
        . '<input type="hidden" name="action" value="' . e($action) . '">'
        . '<input type="hidden" name="id" value="' . $id . '">'
        . '<input type="hidden" name="status" value="' . e($status) . '">'
        . '<button class="small">' . e($label) . '</button></form>';
}

function table(array $headings, array $rows): void
{
    echo '<div class="scroll"><table><tr>';
    foreach ($headings as $h) {
        echo '<th>' . e($h) . '</th>';
    }
    echo '</tr>';
    foreach ($rows as $row) {
        echo '<tr><td>' . implode('</td><td>', $row) . '</td></tr>'; // cells are escaped by the caller
    }
    echo '</table></div>';
}

page_top('Owner Dashboard', $error);
if (!$admin): ?>
<section><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="login">
  <label>Owner password <input type="password" name="password" required></label><button>Sign in</button>
</form></section>
<?php else:
    $count = fn (string $sql): int => (int) query($sql)->fetchColumn();
?>
<section><h2>Overview</h2>
<?php table(['Customers', 'Codes redeemed', 'Points outstanding', 'Pending claims', 'Wrong codes (24 h)'], [[
    $count('SELECT COUNT(*) FROM customers'),
    $count('SELECT COUNT(*) FROM codes WHERE customer_id IS NOT NULL'),
    $count('SELECT COALESCE(SUM(points), 0) FROM ledger'),
    $count("SELECT COUNT(*) FROM claims WHERE status = 'pending'"),
    $count("SELECT COUNT(*) FROM events WHERE type = 'code_fail' AND created_at > " . (time() - 86400)),
]]); ?>
</section>

<section><h2>Reward claims</h2>
<?php table(['#', 'Customer', 'Reward', 'Status', 'Action'], array_map(fn ($c) => [
    (int) $c['id'], e($c['customer'] . ' ' . $c['phone']), e($c['reward']), e($c['status']),
    $c['status'] === 'pending' ? button('claim', $c['id'], 'Fulfil', 'fulfilled') . button('claim', $c['id'], 'Reject', 'rejected') : '',
], query("SELECT c.id, c.status, u.name AS customer, u.phone, r.name AS reward FROM claims c
    JOIN customers u ON u.id = c.customer_id JOIN rewards r ON r.id = c.reward_id
    ORDER BY c.status = 'pending' DESC, c.id DESC LIMIT 100")->fetchAll())); ?>
</section>

<section><h2>Products</h2>
<?php $products = query('SELECT * FROM products ORDER BY name')->fetchAll();
table(['Product', 'Points per box'], array_map(fn ($p) => [e($p['name']), (int) $p['points']], $products)); ?>
<form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="product">
  <label>Name <input name="name" maxlength="60" required></label>
  <label>Points <input type="number" name="points" min="1" max="10000" required></label>
  <button>Add or update product</button></form>
</section>

<section><h2>Code batches</h2>
<?php if ($products): ?>
<form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="batch">
  <label>Product <select name="product"><?php foreach ($products as $p): ?><option value="<?= (int) $p['id'] ?>"><?= e($p['name']) ?></option><?php endforeach ?></select></label>
  <label>Number of boxes <input type="number" name="quantity" min="1" max="5000" required></label>
  <button>Generate and download codes</button>
  <p>The file is the only copy of the codes. Reload this page to see the new batch.</p></form>
<?php else: ?><p>Add a product first.</p><?php endif ?>
<?php table(['Batch', 'Product', 'Used', 'Status', 'Action'], array_map(fn ($b) => [
    (int) $b['id'], e($b['name']), (int) $b['used'] . ' / ' . (int) $b['quantity'], e($b['status']),
    $b['status'] === 'active' ? button('batch_status', $b['id'], 'Block', 'blocked') : button('batch_status', $b['id'], 'Activate', 'active'),
], query('SELECT b.*, p.name, (SELECT COUNT(*) FROM codes WHERE batch_id = b.id AND customer_id IS NOT NULL) AS used
    FROM batches b JOIN products p ON p.id = b.product_id ORDER BY b.id DESC')->fetchAll())); ?>
</section>

<section><h2>Rewards</h2>
<?php table(['Reward', 'Cost', 'Stock', 'Shown', 'Action'], array_map(fn ($r) => [
    e($r['name']), (int) $r['cost'], (int) $r['stock'], $r['active'] ? 'yes' : 'no',
    button('toggle_reward', $r['id'], $r['active'] ? 'Hide' : 'Show'),
], query('SELECT * FROM rewards ORDER BY id')->fetchAll())); ?>
<form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="reward">
  <label>Name <input name="name" maxlength="60" required></label>
  <label>Cost in points <input type="number" name="cost" min="1" required></label>
  <label>Stock <input type="number" name="stock" min="1" required></label>
  <button>Add reward</button></form>
</section>

<section><h2>Customers (most wrong codes first)</h2>
<?php table(['Name', 'Mobile', 'Points', 'Wrong codes (24 h)', 'On hold', 'Action'], array_map(fn ($u) => [
    e($u['name']), e($u['phone']), balance((int) $u['id']), (int) $u['fails'], $u['blocked'] ? 'yes' : 'no',
    button('toggle_customer', $u['id'], $u['blocked'] ? 'Release' : 'Hold'),
], query("SELECT u.*, (SELECT COUNT(*) FROM events WHERE type = 'code_fail' AND actor = CAST(u.id AS TEXT)
    AND created_at > ?) AS fails FROM customers u ORDER BY fails DESC, u.id DESC LIMIT 100", [time() - 86400])->fetchAll())); ?>
</section>

<section><h2>Recent activity</h2>
<?php table(['Time', 'Type', 'Who', 'Detail'], array_map(fn ($v) => [
    date('d M H:i', $v['created_at']), e($v['type']), e($v['actor']), e($v['detail']),
], query("SELECT * FROM events WHERE type IN ('admin','code_fail') ORDER BY id DESC LIMIT 30")->fetchAll())); ?>
<form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="logout"><button class="secondary">Sign out</button></form>
</section>
<?php endif ?>
</main></body></html>
