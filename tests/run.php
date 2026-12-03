<?php
// Usage: php tests/run.php   (needs curl extension; uses a temporary database)
declare(strict_types=1);

$tmp = sys_get_temp_dir() . '/loyalty-test-' . bin2hex(random_bytes(4));
mkdir($tmp);
foreach (['STORAGE_DIR' => "$tmp/db", 'CODE_SECRET' => 'test-secret', 'ADMIN_PASSWORD' => 'test-owner-pass', 'DAILY_CODE_LIMIT' => '20'] as $k => $v) {
    putenv("$k=$v");
}
require dirname(__DIR__) . '/src/app.php';

$passed = $failed = 0;
function check(string $name, bool $ok): void
{
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . PHP_EOL;
}
function refusal(callable $work): string
{
    try {
        $work();
    } catch (InvalidArgumentException $e) {
        return $e->getMessage();
    }
    return '';
}

echo "-- accounts\n";
$a = register('Asha', '9876543210', 'password-1');
$b = register('Bala', '9876543211', 'password-2');
check('duplicate mobile refused', refusal(fn () => register('X', '9876543210', 'password-3')) !== '');
check('bad mobile refused', refusal(fn () => register('X', '12345', 'password-3')) !== '');
check('short password refused', refusal(fn () => register('X', '9876543219', 'abc')) !== '');
check('correct login works', login('9876543210', 'password-1', 'ip1') === $a);
for ($i = 0; $i < 5; $i++) {
    refusal(fn () => login('9876543211', 'wrong', 'ip2'));
}
check('login locks after 5 failures', str_contains(refusal(fn () => login('9876543211', 'password-2', 'ip2')), 'Too many'));

echo "-- codes\n";
query("INSERT INTO products (name, points) VALUES ('Soap box', 50)");
$batch = create_batch(1, 30);
$codes = $batch['codes'];
check('codes are unique', count(array_unique($codes)) === 30);
check('plain codes are not stored', !query('SELECT 1 FROM codes WHERE hash = ?', [normalise_code($codes[0])])->fetchColumn());
check('inactive batch refused', refusal(fn () => redeem_code($a, $codes[0], 'ip3', 20)) !== '');
set_batch_status($batch['batch'], 'active');
check('valid code earns points', redeem_code($a, strtolower($codes[0]), 'ip3', 20) === 50 && balance($a) === 50);
$used = refusal(fn () => redeem_code($b, $codes[0], 'ip4', 20));
$unknown = refusal(fn () => redeem_code($b, 'AAAA-BBBB-CCCC', 'ip4', 20));
check('reused code refused', $used !== '' && balance($b) === 0);
check('used and unknown codes give the same message', $used === $unknown);
for ($i = 0; $i < 3; $i++) {
    refusal(fn () => redeem_code($b, 'ZZZZ-ZZZZ-ZZZZ', 'ip4', 20));
}
check('locks after 5 wrong codes, even for a good one', str_contains(refusal(fn () => redeem_code($b, $codes[1], 'ip4', 20)), 'Too many'));
check('daily limit enforced', str_contains(refusal(fn () => redeem_code($a, $codes[1], 'ip3', 1)), 'daily'));
set_batch_status($batch['batch'], 'blocked');
check('blocked batch refused', refusal(fn () => redeem_code($a, $codes[2], 'ip3', 20)) !== '');
set_batch_status($batch['batch'], 'active');
query('UPDATE customers SET blocked = 1 WHERE id = ?', [$a]);
check('held account cannot redeem', str_contains(refusal(fn () => redeem_code($a, $codes[3], 'ip3', 20)), 'on hold'));
query('UPDATE customers SET blocked = 0 WHERE id = ?', [$a]);

echo "-- rewards\n";
query("INSERT INTO rewards (name, cost, stock) VALUES ('Mug', 50, 2), ('Bag', 500, 5)");
check('not enough points refused', refusal(fn () => claim_reward($a, 2)) !== '');
$claim = claim_reward($a, 1);
check('claim deducts points and stock', balance($a) === 0 && (int) query('SELECT stock FROM rewards WHERE id = 1')->fetchColumn() === 1);
check('cannot spend points twice', refusal(fn () => claim_reward($a, 1)) !== '');
resolve_claim($claim, 'rejected');
check('rejection refunds points and stock', balance($a) === 50 && (int) query('SELECT stock FROM rewards WHERE id = 1')->fetchColumn() === 2);
check('cannot refund twice', refusal(fn () => resolve_claim($claim, 'rejected')) !== '' && balance($a) === 50);

echo "-- HTTP\n";
$port = random_int(20000, 40000);
$base = "http://127.0.0.1:$port";
$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', dirname(__DIR__) . '/public'],
    [1 => ['file', "$tmp/server.log", 'a'], 2 => ['file', "$tmp/server.log", 'a']], $pipes, null,
    getenv() + ['PHP_CLI_SERVER_WORKERS' => '8']);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
    usleep(100000);
}
function client(string $url, string $jar, ?array $post = null): CurlHandle
{
    $c = curl_init($url);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => $jar, CURLOPT_COOKIEJAR => $jar, CURLOPT_TIMEOUT => 30]);
    if ($post !== null) {
        curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    return $c;
}
function http(string $url, string $jar, ?array $post = null): array
{
    $c = client($url, $jar, $post);
    $body = (string) curl_exec($c);
    $status = curl_getinfo($c, CURLINFO_RESPONSE_CODE);
    unset($c);
    return [$status, $body];
}
function token(string $url, string $jar): string
{
    preg_match('/name="csrf" value="([a-f0-9]+)"/', http($url, $jar)[1], $m);
    return $m[1] ?? '';
}

$owner = "$tmp/owner.jar";
check('owner action needs sign in', http("$base/admin.php", $owner, ['csrf' => token("$base/admin.php", $owner), 'action' => 'batch', 'product' => 1, 'quantity' => 1])[0] === 403);
check('wrong owner password refused', http("$base/admin.php", $owner, ['csrf' => token("$base/admin.php", $owner), 'action' => 'login', 'password' => 'nope'])[0] === 422);
check('owner signs in', http("$base/admin.php", $owner, ['csrf' => token("$base/admin.php", $owner), 'action' => 'login', 'password' => 'test-owner-pass'])[0] === 303);
[$status, $csv] = http("$base/admin.php", $owner, ['csrf' => token("$base/admin.php", $owner), 'action' => 'batch', 'product' => 1, 'quantity' => 3]);
check('owner downloads codes as CSV', $status === 200 && count(explode("\n", trim($csv))) === 4);
check('request without CSRF token refused', http("$base/admin.php", $owner, ['action' => 'batch', 'product' => 1, 'quantity' => 1])[0] === 422);
check('dashboard renders', str_contains(http("$base/admin.php", $owner)[1], 'Points outstanding'));

// Ten different customers submit the same code at the same moment.
$shared = $codes[5];
$multi = curl_multi_init();
$handles = [];
$ids = [];
for ($i = 0; $i < 10; $i++) {
    $jar = "$tmp/c$i.jar";
    $phone = '90000000' . sprintf('%02d', $i);
    $ids[] = register("Racer $i", $phone, 'password-9');
    http("$base/index.php", $jar, ['csrf' => token("$base/index.php", $jar), 'action' => 'login', 'phone' => $phone, 'password' => 'password-9']);
    $handles[] = client("$base/index.php", $jar, ['csrf' => token("$base/index.php", $jar), 'action' => 'redeem', 'code' => $shared]);
    curl_multi_add_handle($multi, end($handles));
}
do {
    curl_multi_exec($multi, $running);
    curl_multi_select($multi);
} while ($running);
$statuses = array_map(fn ($h) => curl_getinfo($h, CURLINFO_RESPONSE_CODE), $handles);
check('same code at once: exactly one succeeds', count(array_keys($statuses, 303)) === 1 && count(array_keys($statuses, 422)) === 9);
check('points awarded only once', array_sum(array_map('balance', $ids)) === 50);
// Twenty wrong passwords sent at once must not all be checked.
register('Target', '9111111111', 'password-t');
$multi = curl_multi_init();
$handles = [];
for ($i = 0; $i < 20; $i++) {
    $jar = "$tmp/g$i.jar";
    $handles[] = client("$base/index.php", $jar, ['csrf' => token("$base/index.php", $jar), 'action' => 'login', 'phone' => '9111111111', 'password' => "guess-$i"]);
    curl_multi_add_handle($multi, end($handles));
}
do {
    curl_multi_exec($multi, $running);
    curl_multi_select($multi);
} while ($running);
$checked = count(array_filter($handles, fn ($h) => str_contains((string) curl_multi_getcontent($h), 'Wrong mobile number')));
check("parallel guessing: at most 5 passwords checked (got $checked)", $checked <= 5);
proc_terminate($server);

echo "\n$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
