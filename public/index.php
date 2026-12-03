<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/app.php';
start_page();

$ip = $_SERVER['REMOTE_ADDR'] ?? 'cli';
$id = (int) ($_SESSION['customer'] ?? 0);
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        require_csrf();
        $action = post('action');
        if ($action === 'register' || $action === 'login') {
            if ($action === 'register') {
                if (post('consent') !== 'yes') {
                    throw new InvalidArgumentException('Please agree to the data use notice.');
                }
                if (recent_events('register', $ip, 3600) >= 10) {
                    throw new InvalidArgumentException('Too many new accounts from this network. Try later.');
                }
                $new = register(post('name'), post('phone'), post('password'));
                log_event('register', $ip);
            } else {
                $new = login(post('phone'), post('password'), $ip);
            }
            session_regenerate_id(true);
            $_SESSION['customer'] = $new;
            redirect('index.php', 'Welcome!');
        } elseif ($action === 'logout') {
            unset($_SESSION['customer']);
            redirect('index.php', 'You have logged out.');
        } elseif ($action === 'redeem' && $id) {
            $points = redeem_code($id, post('code'), $ip, (int) config('DAILY_CODE_LIMIT', '20'));
            redirect('index.php', "Code accepted. You earned $points points.");
        } elseif ($action === 'claim' && $id) {
            $claim = claim_reward($id, (int) post('reward'));
            redirect('index.php', "Reward requested. Your claim number is $claim.");
        } else {
            throw new InvalidArgumentException('Unknown request.');
        }
    } catch (InvalidArgumentException $ex) {
        http_response_code(422);
        $error = $ex->getMessage();
    }
}

$customer = $id ? query('SELECT * FROM customers WHERE id = ?', [$id])->fetch() : false;
page_top('Box Rewards', $error);
?>
<?php if (!$customer): ?>
<section>
  <h2>Log in</h2>
  <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="login">
    <label>Mobile number <input name="phone" inputmode="numeric" maxlength="10" required></label>
    <label>Password <input type="password" name="password" required></label>
    <button>Log in</button>
  </form>
</section>
<section>
  <h2>Create an account</h2>
  <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="register">
    <label>Name <input name="name" maxlength="60" required></label>
    <label>Mobile number <input name="phone" inputmode="numeric" maxlength="10" required></label>
    <label>Password (8 or more characters) <input type="password" name="password" minlength="8" maxlength="72" required></label>
    <label class="check"><input type="checkbox" name="consent" value="yes" required>
      <span>I agree that the factory stores my name, number and reward history to run this programme.</span></label>
    <button>Register</button>
  </form>
</section>
<?php else: ?>
<section>
  <h2>Hello, <?= e($customer['name']) ?></h2>
  <p class="big"><?= balance($id) ?> points</p>
  <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="redeem">
    <label>Code from inside your box <input name="code" maxlength="20" placeholder="XXXX-XXXX-XXXX" autocomplete="off" required></label>
    <button>Add points</button>
  </form>
</section>
<section>
  <h2>Rewards</h2>
  <?php $rewards = query('SELECT * FROM rewards WHERE active = 1 AND stock > 0 ORDER BY cost')->fetchAll(); ?>
  <?php if (!$rewards): ?><p>No rewards are available right now.</p><?php endif ?>
  <?php foreach ($rewards as $r): ?>
    <form method="post" class="row"><?= csrf_field() ?><input type="hidden" name="action" value="claim">
      <input type="hidden" name="reward" value="<?= (int) $r['id'] ?>">
      <span><?= e($r['name']) ?> (<?= (int) $r['cost'] ?> points)</span>
      <button <?= balance($id) < $r['cost'] ? 'disabled' : '' ?>>Claim</button>
    </form>
  <?php endforeach ?>
</section>
<section>
  <h2>Your claims</h2>
  <ul><?php foreach (query('SELECT c.*, r.name FROM claims c JOIN rewards r ON r.id = c.reward_id WHERE customer_id = ? ORDER BY c.id DESC', [$id]) as $c): ?>
    <li>#<?= (int) $c['id'] ?> <?= e($c['name']) ?>: <?= e($c['status']) ?></li>
  <?php endforeach ?></ul>
  <h2>Points history</h2>
  <ul><?php foreach (query('SELECT * FROM ledger WHERE customer_id = ? ORDER BY id DESC LIMIT 20', [$id]) as $l): ?>
    <li><?= date('d M Y', $l['created_at']) ?>: <?= sprintf('%+d', $l['points']) ?>, <?= e($l['reason']) ?></li>
  <?php endforeach ?></ul>
  <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="logout"><button class="secondary">Log out</button></form>
</section>
<?php endif ?>
</main></body></html>
