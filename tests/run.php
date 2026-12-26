<?php
// Runs the whole API against a temporary database, then deletes it.
// Usage: C:\xampp\php\php.exe tests\run.php   (MySQL must be running)
if (PHP_SAPI !== 'cli') {
    exit;
}
const TEST_DB = 'tripnest_test'; // never the real "tripnest" database
const BASE = 'http://127.0.0.1:8099/api/';
putenv('TRIPNEST_DB_NAME=' . TEST_DB);
$root = dirname(__DIR__);
$c = require "$root/config/config.php";
if ($c['db_name'] !== TEST_DB) {
    exit("config.php must read TRIPNEST_DB_NAME, as in config.example.php. Stopped to protect your data.\n");
}
if ($busy = @fsockopen('127.0.0.1', 8099, $no, $msg, 1)) {
    exit("Port 8099 is already in use.\n");
}

$pdo = new PDO("mysql:host={$c['db_host']};port={$c['db_port']};charset=utf8mb4", $c['db_user'], $c['db_pass']);
$pdo->exec('DROP DATABASE IF EXISTS ' . TEST_DB);
$pdo->exec('CREATE DATABASE ' . TEST_DB . ' CHARACTER SET utf8mb4');
$pdo->exec('USE ' . TEST_DB);
foreach (['schema', 'seed'] as $file) {
    $result = $pdo->query(file_get_contents("$root/database/$file.sql"));
    while ($result->nextRowset()) {
    }
    $result->closeCursor();
}

$log = sys_get_temp_dir() . '/tripnest_test.log';
$server = proc_open([PHP_BINARY, '-S', '127.0.0.1:8099', '-t', $root], [1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']], $pipes);
register_shutdown_function(function () use ($server, $pdo) {
    proc_terminate($server);
    $pdo->exec('DROP DATABASE IF EXISTS ' . TEST_DB);
});
for ($i = 0; $i < 50 && !@file_get_contents(BASE . 'guide.php'); $i++) {
    usleep(100000);
}

$passed = $failed = 0;
function check(string $name, bool $ok, mixed $detail = null): void
{
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    if (!$ok) {
        echo "FAIL  $name  " . json_encode($detail) . "\n";
    }
}

// One Client = one browser with its own cookies.
class Client
{
    public string $cookie = '';
    public string $headers = '';

    public function call(string $path, ?array $post = null, string $type = 'application/json', ?string $raw = null): array
    {
        $ch = curl_init(BASE . $path);
        $this->headers = '';
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ["Content-Type: $type", "Cookie: $this->cookie"],
            CURLOPT_HEADERFUNCTION => function ($ch, $line) {
                $this->headers .= $line;
                if (preg_match('/^Set-Cookie: (TRIPNEST_SESSION=[^;]*)/i', $line, $m)) {
                    $this->cookie = $m[1];
                }
                return strlen($line);
            },
        ]);
        if ($post !== null || $raw !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $raw ?? json_encode((object) $post));
        }
        $text = curl_exec($ch);
        return ['status' => curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'text' => $text] + (json_decode((string) $text, true) ?? []);
    }

    public function expect(string $name, int $status, string $path, ?array $post = null): array
    {
        $r = $this->call($path, $post);
        check("$name (expected $status, got {$r['status']})", $r['status'] === $status, $r['error'] ?? substr($r['text'], 0, 200));
        return $r;
    }
}

function signed_in(string $email, string $password = 'tripnest123'): Client
{
    $c = new Client();
    $c->expect("sign in $email", 200, 'auth.php?action=login', compact('email', 'password'));
    return $c;
}

// ---- Registration and sessions
$guest = new Client();
$r = $guest->expect('me as guest', 200, 'auth.php?action=me');
check('guest is null', $r['user'] === null);
$new = ['name' => 'Test Person', 'email' => 'New@Example.com', 'password' => 'secret-pass'];
$guest->expect('cannot register as admin', 422, 'auth.php?action=register', ['role' => 'ADMIN'] + $new);
$guest->expect('short password', 422, 'auth.php?action=register', ['password' => 'short'] + $new);
$guest->expect('73 byte password', 422, 'auth.php?action=register', ['password' => str_repeat('a', 73)] + $new);
$guest->expect('array password', 422, 'auth.php?action=register', ['password' => ['x']] + $new);
$guest->expect('bad email', 422, 'auth.php?action=register', ['email' => 'nope'] + $new);
$guest->expect('short name', 422, 'auth.php?action=register', ['name' => 'A'] + $new);
$user = new Client();
$user->cookie = 'TRIPNEST_SESSION=attackerchosenid0000000000';
$r = $user->expect('register', 201, 'auth.php?action=register', $new);
check('email lower-cased, traveller by default', $r['user']['email'] === 'new@example.com' && $r['user']['role'] === 'TRAVELLER');
check('no hash in the answer', !str_contains($r['text'], 'password'));
check('session id was replaced', !str_contains($user->cookie, 'attackerchosen'));
check('cookie is HttpOnly and SameSite', (bool) preg_match('/HttpOnly; SameSite=Lax/i', $user->headers), $user->headers);
$guest->expect('duplicate email', 409, 'auth.php?action=register', $new);
$hash = $pdo->query("SELECT password_hash FROM users WHERE email = 'new@example.com'")->fetchColumn();
check('password is stored hashed', password_verify('secret-pass', $hash));
$before = $user->cookie;
$user->expect('logout', 200, 'auth.php?action=logout', []);
$user->cookie = $before;
$r = $user->expect('old cookie after logout', 200, 'auth.php?action=me');
check('old session is dead', $r['user'] === null);

$a = signed_in('new@example.com', 'secret-pass');
$b = signed_in('new@example.com', 'secret-pass');
$a->expect('wrong current password', 422, 'auth.php?action=change_password', ['currentPassword' => 'x', 'newPassword' => 'another-pass']);
$a->expect('change password', 200, 'auth.php?action=change_password', ['currentPassword' => 'secret-pass', 'newPassword' => 'another-pass']);
check('this device stays signed in', $a->call('auth.php?action=me')['user'] !== null);
check('other device is signed out', $b->call('auth.php?action=me')['user'] === null);
$r = $a->expect('update profile', 200, 'auth.php?action=update_profile', ['name' => 'Renamed', 'role' => 'ADMIN']);
check('profile cannot change role', $r['user']['name'] === 'Renamed' && $r['user']['role'] === 'TRAVELLER');

// ---- Request rules
$r = $guest->call('auth.php?action=login', null, 'application/x-www-form-urlencoded', 'email=a');
check('form posts are refused (CSRF)', $r['status'] === 415);
check('broken JSON', $guest->call('auth.php?action=login', null, 'application/json', '{oops')['status'] === 400);
$guest->expect('GET login', 405, 'auth.php?action=login');
$guest->expect('unknown action', 404, 'auth.php?action=zzz');
$guest->expect('SQL injection login', 401, 'auth.php?action=login', ['email' => "' OR 1=1 -- ", 'password' => 'x']);

// ---- Public catalogue
$r = $guest->expect('destinations', 200, 'destinations.php');
check('17 destinations', count($r['destinations']) === 17);
$d = $guest->expect('one destination', 200, 'destinations.php?slug=accra')['destination'];
check('destination shape', $d['categories'] === ['beaches', 'heritage', 'city', 'food'] && $d['lat'] === 5.5571
    && $d['best_months'] === [1, 2, 3, 11, 12] && count($d['checklist']) === 6 && $d['featured'] === 1, $d);
$r = $guest->expect('month filter', 200, 'destinations.php?month=8');
check('August is waterfall season', array_column($r['destinations'], 'slug') === ['wli'] || count($r['destinations']) === 1, array_column($r['destinations'], 'slug'));
$guest->expect('bad month', 422, 'destinations.php?month=13');
$guest->expect('missing destination', 404, 'destinations.php?slug=nope');
$guest->expect('array in query', 422, 'destinations.php?q[]=x');
check('SQL in search finds nothing', $guest->call('destinations.php?q=' . urlencode("' OR '1'='1"))['destinations'] === []);
check('% is a normal character', $guest->call('destinations.php?q=%25')['destinations'] === []);
foreach ($guest->call('destinations.php?region=Volta&category=waterfalls')['destinations'] as $x) {
    check('region and category filter', $x['region'] === 'Volta' && in_array('waterfalls', $x['categories']));
}
check('28 attractions', count($guest->expect('attractions', 200, 'attractions.php')['attractions']) === 28);
$guest->expect('one attraction', 200, 'attractions.php?slug=cape-coast-castle');
foreach ($guest->call('attractions.php?hidden=1')['attractions'] as $x) {
    check('hidden gems', $x['hidden_gem'] === 1);
}
$stays = $guest->expect('stays', 200, 'accommodations.php')['accommodations'];
check('stays exist and are all approved', $stays && array_unique(array_column($stays, 'status')) === ['APPROVED']);
foreach ($guest->call('accommodations.php?type=HOTEL&minPrice=300&maxPrice=700&sort=price_desc')['accommodations'] as $x) {
    check('type and price filter', $x['type'] === 'HOTEL' && $x['price_per_night'] >= 300 && $x['price_per_night'] <= 700);
}
$guest->expect('bad type', 422, 'accommodations.php?type=TENT');
$pending = $pdo->query("SELECT slug FROM accommodations WHERE status = 'PENDING' LIMIT 1")->fetchColumn();
$guest->expect('pending stay is hidden', 404, "accommodations.php?slug=$pending");
$r = $guest->expect('lookups', 200, 'lookups.php');
check('lookups', count($r['categories']) === 9 && count($r['amenities']) === 16 && $r['stats']['destinations'] === 17);
check('search', $guest->expect('search', 200, 'search.php?q=cape')['suggestions'] !== []);
check('guide', count($guest->expect('guide', 200, 'guide.php')['checklist']) === 7);

// ---- Budget estimator
$e = $guest->expect('budget', 200, 'budget.php?destinationId=1&nights=3&travellers=3&style=BUDGET')['estimate'];
$min = (float) $pdo->query("SELECT MIN(price_per_night) FROM accommodations WHERE destination_id = 1 AND status = 'APPROVED' AND published = 1")->fetchColumn();
check('budget sums', $e['rooms'] === 2 && $e['days'] === 4 && $e['costs']['accommodation'] == $min * 6
    && $e['costs']['food'] == 80 * 12 && $e['total'] == array_sum($e['costs']), $e);
$guest->expect('zero nights', 422, 'budget.php?nights=0');
$guest->expect('budget unknown place', 404, 'budget.php?destinationId=999');

// ---- Saved places
$r = $guest->expect('guest cannot save', 401, 'saved.php', ['kind' => 'destination', 'id' => 1]);
check('authRequired flag', $r['authRequired'] === true);
check('save', $a->expect('save', 200, 'saved.php', ['kind' => 'destination', 'id' => 1])['saved'] === true);
$a->expect('save attraction', 200, 'saved.php', ['kind' => 'attraction', 'id' => 2]);
$r = $a->expect('list saved', 200, 'saved.php');
check('both saved', count($r['destinations']) === 1 && count($r['attractions']) === 1);
check('unsave', $a->call('saved.php', ['kind' => 'destination', 'id' => 1])['saved'] === false);
$a->expect('save missing place', 404, 'saved.php', ['kind' => 'destination', 'id' => 999]);

// ---- Trips, including another user trying to reach them
$other = signed_in('traveller@tripnest.gh');
$guest->expect('guest trips', 401, 'trips.php');
$t = $a->expect('create trip', 201, 'trips.php?action=create', ['name' => 'My trip', 'destinationId' => 1,
    'startDate' => '2027-01-10', 'endDate' => '2027-01-12', 'travellers' => 2, 'notes' => 'Ɛyɛ 🌍'])['trip'];
check('unicode notes', $t['notes'] === 'Ɛyɛ 🌍');
$a->expect('end before start', 422, 'trips.php?action=create', ['name' => 'Bad', 'startDate' => '2027-01-10', 'endDate' => '2027-01-09']);
$a->expect('impossible date', 422, 'trips.php?action=create', ['name' => 'Bad', 'startDate' => '2027-02-30']);
$a->expect('too many travellers', 422, 'trips.php?action=create', ['name' => 'Bad', 'travellers' => 21]);
$id = $t['id'];
$stop = $a->expect('add stop', 201, 'trips.php?action=add_stop', ['tripId' => $id, 'title' => 'Castle', 'startTime' => '09:30', 'estimatedCost' => 50.5]);
check('stop uses trip start date', $stop['trip']['entries'][0]['entry_date'] === '2027-01-10' && $stop['trip']['entries'][0]['start_time'] === '09:30');
$a->expect('negative cost', 422, 'trips.php?action=add_stop', ['tripId' => $id, 'title' => 'x', 'estimatedCost' => -1]);
$item = $a->expect('add budget', 201, 'trips.php?action=add_budget', ['tripId' => $id, 'label' => 'Food', 'category' => 'FOOD', 'amount' => 100]);
check('totals', $item['trip']['budget_total'] === 150.5, $item['trip']);
check('list totals match', $a->call('trips.php')['trips'][0]['budget_total'] === 150.5);
$other->expect('other user reads trip', 404, "trips.php?id=$id");
$other->expect('other user edits trip', 404, 'trips.php?action=update', ['id' => $id, 'name' => 'Hacked']);
$other->expect('other user deletes trip', 404, 'trips.php?action=delete', ['id' => $id]);
$other->expect('other user adds stop', 404, 'trips.php?action=add_stop', ['tripId' => $id, 'title' => 'x']);
$other->expect('other user deletes stop', 404, 'trips.php?action=delete_stop', ['id' => $stop['entryId']]);
$other->expect('other user deletes budget', 404, 'trips.php?action=delete_budget', ['id' => $item['entryId']]);
$a->expect('update trip', 200, 'trips.php?action=update', ['id' => $id, 'name' => 'New name']);
$a->expect('delete stop', 200, 'trips.php?action=delete_stop', ['id' => $stop['entryId']]);
$a->expect('delete trip', 200, 'trips.php?action=delete', ['id' => $id]);
check('budget items deleted with trip', (int) $pdo->query("SELECT COUNT(*) FROM budget_entries WHERE trip_id = $id")->fetchColumn() === 0);

// ---- Provider listings and admin approval
$provider = signed_in('provider@tripnest.gh');
$admin = signed_in('admin@tripnest.gh');
$listing = ['name' => 'Test Lodge', 'destinationId' => 1, 'type' => 'HOTEL', 'pricePerNight' => 250,
    'description' => 'A quiet place to sleep.', 'phone' => '+233 20 000 0000', 'amenities' => ['Wi-Fi']];
$a->expect('traveller cannot list', 403, 'provider.php?action=save', $listing);
$s = $provider->expect('create listing', 201, 'provider.php?action=save', ['status' => 'APPROVED'] + $listing)['listing'];
check('starts as pending', $s['status'] === 'PENDING' && $s['amenities'] === ['Wi-Fi']);
$provider->expect('bad amenity', 422, 'provider.php?action=save', ['amenities' => ['Moon']] + $listing);
$provider->expect('bad phone', 422, 'provider.php?action=save', ['phone' => 'call me'] + $listing);
$guest->expect('public cannot see it yet', 404, "accommodations.php?slug={$s['slug']}");
$admin->expect('approve', 200, 'admin.php?action=set_stay_status', ['id' => $s['id'], 'status' => 'APPROVED']);
$guest->expect('public sees it', 200, "accommodations.php?slug={$s['slug']}");
$r = $provider->expect('edit listing', 200, 'provider.php?action=save', ['editId' => $s['id'], 'name' => 'Test Lodge 2'] + $listing);
check('edit needs approval again', $r['listing']['status'] === 'PENDING');
$p2 = new Client();
$p2->expect('second provider', 201, 'auth.php?action=register', ['name' => 'Second', 'email' => 'p2@example.com', 'password' => 'secret-pass', 'role' => 'PROVIDER']);
$p2->expect('cannot edit another provider', 404, 'provider.php?action=save', ['editId' => $s['id']] + $listing);
$p2->expect('cannot delete another provider', 404, 'provider.php?action=delete', ['id' => $s['id']]);
check('own listings only', $p2->call('provider.php')['listings'] === []);
$provider->expect('delete listing', 200, 'provider.php?action=delete', ['id' => $s['id']]);

// ---- Admin
foreach (['stats', 'users', 'destinations', 'attractions', 'accommodations'] as $action) {
    $guest->expect("guest admin $action", 401, "admin.php?action=$action");
    $provider->expect("provider admin $action", 403, "admin.php?action=$action");
    $r = $admin->expect("admin $action", 200, "admin.php?action=$action");
    check("no hash in $action", !str_contains($r['text'], 'password_hash'));
}
foreach (['toggle_destination', 'toggle_attraction', 'save_destination', 'save_attraction', 'delete_destination', 'delete_attraction',
    'set_stay_status', 'set_user_active', 'save_guide_item', 'delete_guide_item'] as $action) {
    $a->expect("traveller admin $action", 403, "admin.php?action=$action", ['id' => 1]);
}
$place = ['name' => 'Lomé', 'country' => 'Togo', 'region' => 'Maritime', 'summary' => 'Capital', 'description' => 'By the sea',
    'categories' => ['city'], 'best_months' => [12, 1], 'tips' => [['title' => 'Hi', 'body' => 'There']], 'checklist' => [['label' => 'Hat']]];
$d = $admin->expect('create destination', 201, 'admin.php?action=save_destination', $place)['destination'];
check('saved fully', $d['country'] === 'Togo' && $d['best_months'] === [1, 12] && $d['tips'][0]['id'] === 1, $d);
$e = $admin->expect('partial edit', 200, 'admin.php?action=save_destination', ['id' => $d['id'], 'summary' => 'New'])['destination'];
check('other fields kept', $e['summary'] === 'New' && $e['checklist'] === $d['checklist'] && $e['categories'] === ['city'], $e);
$admin->expect('bad image', 422, 'admin.php?action=save_destination', ['id' => $d['id'], 'hero_image' => 'javascript:alert(1)']);
$count = $pdo->query('SELECT COUNT(*) FROM destinations')->fetchColumn();
$admin->expect('bad category', 422, 'admin.php?action=save_destination', ['categories' => ['zzz']] + $place);
check('failed save leaves nothing behind', $pdo->query('SELECT COUNT(*) FROM destinations')->fetchColumn() === $count);
$admin->expect('hide', 200, 'admin.php?action=toggle_destination', ['id' => $d['id'], 'field' => 'published']);
$guest->expect('hidden from public', 404, "destinations.php?slug={$d['slug']}");
$admin->expect('bad field', 422, 'admin.php?action=toggle_destination', ['id' => 1, 'field' => 'name']);
$admin->expect('delete destination', 200, 'admin.php?action=delete_destination', ['id' => $d['id']]);
$admin->expect('destination in use', 409, 'admin.php?action=delete_destination', ['id' => 1]);
$x = $admin->expect('create attraction', 201, 'admin.php?action=save_attraction', ['name' => 'Spot', 'region' => 'Volta', 'summary' => 's',
    'description' => 'd', 'destination_id' => 1, 'categories' => ['nature']])['attraction'];
$x = $admin->expect('edit attraction', 200, 'admin.php?action=save_attraction', ['id' => $x['id'], 'hidden_gem' => 1])['attraction'];
check('attraction edit kept link', $x['destination_id'] === 1 && $x['hidden_gem'] === 1);
$admin->expect('verify attraction', 200, 'admin.php?action=toggle_attraction', ['id' => $x['id'], 'field' => 'verified']);
$admin->expect('delete attraction', 200, 'admin.php?action=delete_attraction', ['id' => $x['id']]);
$g = $admin->expect('add guide item', 201, 'admin.php?action=save_guide_item', ['title' => 'Tip', 'body' => 'Body'])['item'];
$g = $admin->expect('edit guide item', 200, 'admin.php?action=save_guide_item', ['id' => $g['id'], 'title' => 'Tip 2'])['item'];
check('guide body kept', $g['body'] === 'Body');
$admin->expect('delete guide item', 200, 'admin.php?action=delete_guide_item', ['id' => $g['id']]);
$admin->expect('cannot block self', 422, 'admin.php?action=set_user_active', ['id' => 1, 'active' => 0]);
$admin->expect('block user', 200, 'admin.php?action=set_user_active', ['id' => 3, 'active' => 0]);
$other->expect('blocked user is out at once', 401, 'trips.php');
$guest->expect('blocked user cannot sign in', 403, 'auth.php?action=login', ['email' => 'traveller@tripnest.gh', 'password' => 'tripnest123']);

// ---- Password guessing (last, because it locks this address)
for ($i = 1; $i <= 5; $i++) {
    $guest->expect("wrong password $i", 401, 'auth.php?action=login', ['email' => 'yaw@tripnest.gh', 'password' => 'wrong']);
}
$guest->expect('locked after 5', 429, 'auth.php?action=login', ['email' => 'yaw@tripnest.gh', 'password' => 'tripnest123']);
signed_in('admin@tripnest.gh'); // other accounts still work
$pdo->exec('UPDATE login_attempts SET attempted_at = NOW() - INTERVAL 16 MINUTE');
signed_in('yaw@tripnest.gh');

$problems = preg_grep('/PHP (Warning|Notice|Deprecated|Fatal)|TripNest:/', file($log));
check('no PHP errors in the log', !$problems, array_slice(array_values($problems), 0, 5));
echo "$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
