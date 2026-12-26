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
function import_sql(string $file): void
{
    global $pdo, $root;
    $result = $pdo->query(file_get_contents("$root/database/$file.sql"));
    while ($result->nextRowset()) {
    }
    $result->closeCursor();
}
import_sql('schema');
import_sql('seed');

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

// One Client = one browser with its own cookies. Like the website, it asks for a
// CSRF token before its first POST and keeps the newest token from any answer.
class Client
{
    public string $cookie = '';
    public string $headers = '';
    public string $token = '';
    public array $extra = []; // more request headers

    public function call(string $path, ?array $post = null, string $type = 'application/json', ?string $raw = null): array
    {
        if (($post !== null || $raw !== null) && $this->token === '') {
            $this->call('auth.php?action=me');
        }
        $ch = curl_init(BASE . $path);
        $this->headers = '';
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ["Content-Type: $type", "Cookie: $this->cookie", "X-CSRF-Token: $this->token", ...$this->extra],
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
        $answer = json_decode((string) $text, true) ?? [];
        $this->token = $answer['csrfToken'] ?? $this->token;
        return ['status' => curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'text' => $text] + $answer;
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
$guest->expect('7 character password', 422, 'auth.php?action=register', ['password' => '1234567'] + $new);
$guest->expect('73 byte password', 422, 'auth.php?action=register', ['password' => str_repeat('a', 73)] + $new);
$guest->expect('array password', 422, 'auth.php?action=register', ['password' => ['x']] + $new);
$guest->expect('bad email', 422, 'auth.php?action=register', ['email' => 'nope'] + $new);
$guest->expect('short name', 422, 'auth.php?action=register', ['name' => 'A'] + $new);
$user = new Client();
$user->cookie = 'TRIPNEST_SESSION=attackerchosenid0000000000';
$user->call('auth.php?action=me');
check('unknown session id is replaced', !str_contains($user->cookie, 'attackerchosen'));
$guestCookie = $user->cookie;
$r = $user->expect('register', 201, 'auth.php?action=register', $new);
check('email lower-cased, traveller by default', $r['user']['email'] === 'new@example.com' && $r['user']['role'] === 'TRAVELLER');
check('no hash in the answer', !str_contains($r['text'], 'password'));
check('session id changes on sign-in', $user->cookie !== $guestCookie);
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

// ---- CSRF tokens
$t1 = $guest->expect('guest token', 200, 'auth.php?action=me')['csrfToken'];
check('token is long and stays the same', strlen($t1) === 64 && $guest->call('auth.php?action=me')['csrfToken'] === $t1);
$c = new Client();
$guestToken = $c->call('auth.php?action=me')['csrfToken'];
check('every visitor has another token', $guestToken !== $t1);
$login = ['email' => 'new@example.com', 'password' => 'another-pass'];
foreach (['wrong' => 'nonsense', 'missing' => ' ', "someone else's" => $t1] as $what => $bad) {
    $c->token = $bad;
    $r = $c->expect("$what token on sign-in", 403, 'auth.php?action=login', $login);
    check("$what token is flagged", $r['csrf'] === true);
}
$c->token = $guestToken;
$r = $c->expect('right token', 200, 'auth.php?action=login', $login);
check('sign-in gives a new token', strlen($r['csrfToken']) === 64 && $r['csrfToken'] !== $guestToken);
$c->token = $guestToken;
foreach (['auth.php?action=logout', 'auth.php?action=update_profile', 'saved.php', 'trips.php?action=create',
    'provider.php?action=save', 'admin.php?action=set_user_role'] as $path) {
    check("old token refused by $path", ($c->expect("old token $path", 403, $path, [])['csrf'] ?? null) === true);
}
$c->call('auth.php?action=me');
$old = $c->token;
$r = $c->expect('change password', 200, 'auth.php?action=change_password', ['currentPassword' => 'another-pass', 'newPassword' => 'another-pass']);
check('password change gives a new token', strlen($r['csrfToken']) === 64 && $r['csrfToken'] !== $old);
$old = $c->token;
$r = $c->expect('sign out', 200, 'auth.php?action=logout', []);
check('sign-out gives a new token', strlen($r['csrfToken']) === 64 && $r['csrfToken'] !== $old);
$c->expect('that token works for the next sign-in', 200, 'auth.php?action=login', $login);
$a = signed_in('new@example.com', 'another-pass'); // the password change above signed this one out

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

// ---- Pages of results
foreach (['destinations' => 17, 'attractions' => 28, 'accommodations' => 14] as $list => $total) {
    $all = $guest->call("$list.php");
    check("$list without page is complete", count($all[$list]) === $total && !isset($all['pagination']));
    $seen = [];
    for ($p = 1; $p <= ceil($total / 5); $p++) {
        $r = $guest->expect("$list page $p", 200, "$list.php?page=$p&perPage=5");
        check("$list page $p totals", $r['pagination'] === ['page' => $p, 'perPage' => 5, 'total' => $total, 'pages' => (int) ceil($total / 5)], $r['pagination']);
        array_push($seen, ...$r[$list]);
    }
    check("$list pages join up to the full list", $seen === $all[$list]);
    $r = $guest->expect("$list page past the end", 200, "$list.php?page=99");
    check("$list past the end is empty, 12 per page", $r[$list] === [] && $r['pagination'] === ['page' => 99, 'perPage' => 12, 'total' => $total, 'pages' => (int) ceil($total / 12)]);
}
$guest->expect('page 0', 422, 'destinations.php?page=0');
$guest->expect('page is not a number', 422, 'destinations.php?page=two');
$guest->expect('too many per page', 422, 'destinations.php?page=1&perPage=51');
$filters = 'q=a&category=nature&sort=az';
$all = $guest->call("destinations.php?$filters")['destinations'];
$r = $guest->call("destinations.php?$filters&page=2&perPage=3");
check('pages keep the filters and order', count($all) > 3 && $r['destinations'] === array_slice($all, 3, 3) && $r['pagination']['total'] === count($all), $r['pagination']);
$all = $guest->call('attractions.php?region=Volta&category=nature')['attractions'];
$r = $guest->call('attractions.php?region=Volta&category=nature&page=1&perPage=2');
check('attraction pages keep the filters', count($all) > 2 && $r['attractions'] === array_slice($all, 0, 2) && $r['pagination']['total'] === count($all), $r['pagination']);
$r = $guest->call('destinations.php?q=nothinglikethis&page=1');
check('no matches means no pages', $r['destinations'] === [] && $r['pagination']['total'] === 0 && $r['pagination']['pages'] === 0);

// ---- Stays by region
$central = $guest->expect('stays in a region', 200, 'accommodations.php?region=Central')['accommodations'];
check('only that region', count($central) === count(array_filter($stays, fn($s) => $s['region'] === 'Central')) && count($central) > 0);
$r = $guest->call('accommodations.php?region=Central&type=HOTEL&page=1&perPage=1');
check('region, type and page together', $r['accommodations'][0]['region'] === 'Central' && $r['accommodations'][0]['type'] === 'HOTEL'
    && $r['pagination']['total'] === count(array_filter($central, fn($s) => $s['type'] === 'HOTEL')), $r['pagination']);
check('unknown region', $guest->call('accommodations.php?region=Atlantis')['accommodations'] === []);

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
$stayId = $stays[0]['id'];
check('save stay', $a->expect('save stay', 200, 'saved.php', ['kind' => 'stay', 'id' => $stayId])['saved'] === true);
check('stay is listed', array_column($a->call('saved.php')['stays'], 'id') === [$stayId]);
$userId = $pdo->query("SELECT id FROM users WHERE email = 'new@example.com'")->fetchColumn();
try {
    $pdo->exec("INSERT INTO saved_places (user_id, accommodation_id) VALUES ($userId, $stayId)");
    check('database refuses a duplicate saved stay', false);
} catch (PDOException $e) {
    check('database refuses a duplicate saved stay', $e->getCode() === '23000', $e->getMessage());
}
check('unsave stay', $a->call('saved.php', ['kind' => 'stay', 'id' => $stayId])['saved'] === false);
check('no stays left', $a->call('saved.php')['stays'] === []);
$pendingId = $pdo->query("SELECT id FROM accommodations WHERE status = 'PENDING' LIMIT 1")->fetchColumn();
$a->expect('cannot save a pending stay', 404, 'saved.php', ['kind' => 'stay', 'id' => $pendingId]);
$a->expect('bad kind', 422, 'saved.php', ['kind' => 'trip', 'id' => 1]);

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
check('stop category defaults to OTHER', $item['trip']['entries'][0]['category'] === 'OTHER');
check('category totals', $item['trip']['category_totals'] == ['ACCOMMODATION' => 0, 'FOOD' => 100, 'TRANSPORT' => 0, 'ACTIVITIES' => 0, 'OTHER' => 50.5], $item['trip']['category_totals']);
$a->expect('bad stop category', 422, 'trips.php?action=add_stop', ['tripId' => $id, 'title' => 'x', 'category' => 'FUN']);
$stopForm = ['id' => $stop['entryId'], 'title' => 'Castle tour', 'category' => 'ACTIVITIES', 'entryDate' => '2027-01-11',
    'startTime' => '10:00', 'attractionId' => 1, 'notes' => 'Bring water', 'estimatedCost' => 80];
$r = $a->expect('update stop', 200, 'trips.php?action=update_stop', $stopForm)['trip'];
$e = $r['entries'][0];
check('stop is changed', count($r['entries']) === 1 && $e['id'] === $stop['entryId'] && $e['title'] === 'Castle tour' && $e['category'] === 'ACTIVITIES'
    && $e['entry_date'] === '2027-01-11' && $e['start_time'] === '10:00' && $e['attraction_id'] === 1 && $e['notes'] === 'Bring water' && $e['estimated_cost'] == 80, $e);
$pdo->exec('UPDATE attractions SET published = 0 WHERE id IN (1, 2)');
$a->expect('stop keeps an attraction hidden later', 200, 'trips.php?action=update_stop', $stopForm);
$a->expect('stop cannot switch to a hidden one', 422, 'trips.php?action=update_stop', ['attractionId' => 2] + $stopForm);
$pdo->exec('UPDATE attractions SET published = 1 WHERE id IN (1, 2)');
$a->expect('update stop needs a title', 422, 'trips.php?action=update_stop', ['title' => ''] + $stopForm);
$a->expect('update stop needs an id', 422, 'trips.php?action=update_stop', ['title' => 'x']);
$a->expect('update missing stop', 404, 'trips.php?action=update_stop', ['id' => 99999] + $stopForm);
foreach (['2027-01-09', '2027-01-13'] as $day) {
    $a->expect("cannot move stop to $day", 422, 'trips.php?action=update_stop', ['entryDate' => $day] + $stopForm);
    $r = $a->expect("cannot add stop on $day", 422, 'trips.php?action=add_stop', ['tripId' => $id, 'title' => 'x', 'entryDate' => $day]);
    check('the message names the dates', str_contains($r['error'], '2027-01-10') && str_contains($r['error'], '2027-01-12'), $r['error']);
}
$last = $a->expect('last day is allowed', 201, 'trips.php?action=add_stop', ['tripId' => $id, 'title' => 'x', 'entryDate' => '2027-01-12']);
$a->expect('remove it again', 200, 'trips.php?action=delete_stop', ['id' => $last['entryId']]);
$budgetForm = ['id' => $item['entryId'], 'label' => 'Bus', 'category' => 'TRANSPORT', 'amount' => 40.25, 'notes' => 'STC'];
$r = $a->expect('update budget', 200, 'trips.php?action=update_budget', $budgetForm)['trip'];
$b = $r['budgets'][0];
check('budget item is changed', count($r['budgets']) === 1 && $b['label'] === 'Bus' && $b['category'] === 'TRANSPORT' && $b['amount'] === 40.25 && $b['notes'] === 'STC', $b);
check('totals follow', $r['budget_total'] === 120.25 && $r['category_totals']['TRANSPORT'] === 40.25 && $r['category_totals']['FOOD'] == 0, $r['category_totals']);
$a->expect('update budget needs a label', 422, 'trips.php?action=update_budget', ['label' => ''] + $budgetForm);
$a->expect('update budget negative', 422, 'trips.php?action=update_budget', ['amount' => -1] + $budgetForm);
$a->expect('update missing budget', 404, 'trips.php?action=update_budget', ['id' => 99999] + $budgetForm);
$t3 = $a->expect('trip with only an end date', 201, 'trips.php?action=create', ['name' => 'Past', 'endDate' => '2020-01-05'])['trip'];
$r = $a->expect('default stop date fits', 201, 'trips.php?action=add_stop', ['tripId' => $t3['id'], 'title' => 'x']);
check('it is the end date', $r['trip']['entries'][0]['entry_date'] === '2020-01-05', $r['trip']['entries']);
$a->expect('delete that trip', 200, 'trips.php?action=delete', ['id' => $t3['id']]);
$t2 = $a->expect('second trip', 201, 'trips.php?action=create', ['name' => 'Pesewas'])['trip'];
$a->expect('food stop', 201, 'trips.php?action=add_stop', ['tripId' => $t2['id'], 'title' => 'Waakye', 'category' => 'FOOD', 'estimatedCost' => 0.1]);
$t2 = $a->expect('food item', 201, 'trips.php?action=add_budget', ['tripId' => $t2['id'], 'label' => 'Water', 'category' => 'FOOD', 'amount' => 0.2])['trip'];
check('stops and items share a category, to the pesewa', $t2['category_totals']['FOOD'] === 0.3 && $t2['budget_total'] === 0.3, $t2);
$a->expect('delete second trip', 200, 'trips.php?action=delete', ['id' => $t2['id']]);
check('list totals match', $a->call('trips.php')['trips'][0]['budget_total'] === 120.25);
$other->expect('other user reads trip', 404, "trips.php?id=$id");
$other->expect('other user edits trip', 404, 'trips.php?action=update', ['id' => $id, 'name' => 'Hacked']);
$other->expect('other user deletes trip', 404, 'trips.php?action=delete', ['id' => $id]);
$other->expect('other user adds stop', 404, 'trips.php?action=add_stop', ['tripId' => $id, 'title' => 'x']);
$other->expect('other user edits stop', 404, 'trips.php?action=update_stop', $stopForm);
$other->expect('other user edits budget', 404, 'trips.php?action=update_budget', $budgetForm);
$guest->expect('guest edits stop', 401, 'trips.php?action=update_stop', $stopForm);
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
check('area photo by default', $s['is_area_photo'] === 1 && $s['image_kind'] === 'AREA_ILLUSTRATION' && $s['image'] === 'assets/images/dest-accra.jpg', $s);
$photo = ['editId' => $s['id'], 'image' => 'https://example.com/lodge.jpg'];
$r = $provider->expect('own photo', 200, 'provider.php?action=save', ['isAreaPhoto' => 0] + $photo + $listing)['listing'];
check('own photo is kept', $r['image'] === 'https://example.com/lodge.jpg' && $r['is_area_photo'] === 0, $r);
$r = $provider->expect('false means 0', 200, 'provider.php?action=save', ['isAreaPhoto' => false] + $photo + $listing)['listing'];
check('false is not an area photo', $r['is_area_photo'] === 0);
$r = $provider->expect('photo of the area', 200, 'provider.php?action=save', $photo + $listing)['listing'];
check('own image, marked as area', $r['image'] === 'https://example.com/lodge.jpg' && $r['is_area_photo'] === 1);
$r = $provider->expect('no photo', 200, 'provider.php?action=save', ['isAreaPhoto' => 0, 'image' => ''] + $photo + $listing)['listing'];
check('no photo goes back to the destination', $r['image'] === 'assets/images/dest-accra.jpg' && $r['is_area_photo'] === 1, $r);
$provider->expect('bad flag', 422, 'provider.php?action=save', ['isAreaPhoto' => 2] + $photo + $listing);
foreach (['javascript:alert(1)', 'http://example.com/a.jpg', '/etc/passwd', 'https://example.com/a.jpg"onerror="x'] as $bad) {
    $provider->expect("image $bad", 422, 'provider.php?action=save', ['image' => $bad] + $photo + $listing);
}
check('public stays have the flag', array_unique(array_column($guest->call('accommodations.php')['accommodations'], 'is_area_photo')) === [1]);
$provider->expect('bad amenity', 422, 'provider.php?action=save', ['amenities' => ['Moon']] + $listing);
$provider->expect('bad phone', 422, 'provider.php?action=save', ['phone' => 'call me'] + $listing);
$guest->expect('public cannot see it yet', 404, "accommodations.php?slug={$s['slug']}");
$admin->expect('approve', 200, 'admin.php?action=set_stay_status', ['id' => $s['id'], 'status' => 'APPROVED']);
$guest->expect('public sees it', 200, "accommodations.php?slug={$s['slug']}");
$r = $provider->expect('edit listing', 200, 'provider.php?action=save', ['editId' => $s['id'], 'name' => 'Test Lodge 2'] + $listing);
check('edit needs approval again', $r['listing']['status'] === 'PENDING');
$admin->expect('reject without a note', 422, 'admin.php?action=set_stay_status', ['id' => $s['id'], 'status' => 'REJECTED']);
$admin->expect('reject with a note', 200, 'admin.php?action=set_stay_status', ['id' => $s['id'], 'status' => 'REJECTED', 'note' => 'Add a street address.']);
$own = array_column($provider->call('provider.php')['listings'], null, 'id')[$s['id']];
check('provider sees the feedback', $own['status'] === 'REJECTED' && $own['reviewer_note'] === 'Add a street address.', $own);
$guest->expect('rejected stay is hidden', 404, "accommodations.php?slug={$s['slug']}");
$r = $admin->expect('admin edits it', 200, 'provider.php?action=save', ['editId' => $s['id']] + $listing);
check('admin edit keeps the feedback', $r['listing']['status'] === 'REJECTED' && $r['listing']['reviewer_note'] === 'Add a street address.');
$r = $provider->expect('resubmit', 200, 'provider.php?action=save', ['editId' => $s['id'], 'address' => '1 Oxford Street'] + $listing);
check('resubmitting clears the feedback', $r['listing']['status'] === 'PENDING' && $r['listing']['reviewer_note'] === null);
$admin->expect('reject again', 200, 'admin.php?action=set_stay_status', ['id' => $s['id'], 'status' => 'REJECTED', 'note' => 'Still wrong.']);
$r = $admin->expect('approve after all', 200, 'admin.php?action=set_stay_status', ['id' => $s['id'], 'status' => 'APPROVED']);
check('approval clears the feedback', $r['accommodation']['reviewer_note'] === null);
check('an approved listing is not called a sample', $r['accommodation']['content_status'] === 'VERIFIED');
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
foreach (['users', 'destinations', 'attractions', 'accommodations'] as $list) {
    $all = $admin->call("admin.php?action=$list")[$list];
    $r = $admin->expect("admin $list page 2", 200, "admin.php?action=$list&page=2&perPage=2");
    check("admin $list are paged", $r[$list] === array_slice($all, 2, 2) && $r['pagination'] === ['page' => 2, 'perPage' => 2, 'total' => count($all), 'pages' => (int) ceil(count($all) / 2)], $r['pagination']);
    check("admin $list past the end", $admin->call("admin.php?action=$list&page=500")[$list] === []);
}
$r = $admin->call('admin.php?action=accommodations&status=PENDING&page=1&perPage=1');
check('admin pages keep the status', $r['accommodations'][0]['status'] === 'PENDING' && $r['pagination']['total'] === 2, $r['pagination']);
foreach (['toggle_destination', 'toggle_attraction', 'save_destination', 'save_attraction', 'delete_destination', 'delete_attraction',
    'set_stay_status', 'set_user_active', 'set_user_role', 'save_guide_item', 'delete_guide_item'] as $action) {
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
$r = $admin->expect('published false', 200, 'admin.php?action=save_destination', ['id' => $d['id'], 'published' => false]);
check('false hides it', $r['destination']['published'] === 0);
$admin->expect('list that is too long', 422, 'admin.php?action=save_destination', ['id' => $d['id'], 'tips' => array_fill(0, 101, ['title' => 'x'])]);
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
$tip = $guest->expect('guide order', 200, 'guide.php')['tips'][0];
$admin->expect('edit the first tip', 200, 'admin.php?action=save_guide_item', ['id' => $tip['id'], 'title' => 'First', 'body' => $tip['body'], 'kind' => 'TIP']);
check('an edited tip keeps its place', $guest->expect('guide order', 200, 'guide.php')['tips'][0]['title'] === 'First');
$admin->expect('tip title restored', 200, 'admin.php?action=save_guide_item', ['id' => $tip['id'], 'title' => $tip['title']]);
$admin->expect('delete guide item', 200, 'admin.php?action=delete_guide_item', ['id' => $g['id']]);
$admin->expect('cannot change own role', 422, 'admin.php?action=set_user_role', ['id' => 1, 'role' => 'TRAVELLER']);
$admin->expect('bad role', 422, 'admin.php?action=set_user_role', ['id' => $userId, 'role' => 'BOSS']);
$admin->expect('role is required', 422, 'admin.php?action=set_user_role', ['id' => $userId]);
$admin->expect('role of missing user', 404, 'admin.php?action=set_user_role', ['id' => 99999, 'role' => 'ADMIN']);
$r = $admin->expect('make provider', 200, 'admin.php?action=set_user_role', ['id' => $userId, 'role' => 'PROVIDER']);
check('role changed, no hash', $r['user']['role'] === 'PROVIDER' && !str_contains($r['text'], 'password_hash'));
$a->expect('new role works at once', 200, 'provider.php');
$admin->expect('back to traveller', 200, 'admin.php?action=set_user_role', ['id' => $userId, 'role' => 'TRAVELLER']);
$a->expect('old role stops at once', 403, 'provider.php');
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

// ---- Behind a proxy. The test server does not trust one, so faked headers do nothing.
$proxied = new Client();
$proxied->extra = ['X-Forwarded-Proto: https', 'X-Forwarded-For: 203.0.113.9'];
$proxied->expect('forwarded request', 200, 'auth.php?action=me');
check('faked https header is ignored', !preg_match('/secure/i', $proxied->headers), $proxied->headers);
$proxied->expect('wrong password with a faked address', 401, 'auth.php?action=login', ['email' => 'nobody@example.com', 'password' => 'x']);
check('faked address is ignored', $pdo->query("SELECT ip FROM login_attempts WHERE email = 'nobody@example.com'")->fetchColumn() === '127.0.0.1');
require "$root/includes/auth.php";
$_SERVER = ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_PROTO' => 'https', 'HTTP_X_FORWARDED_FOR' => '1.1.1.1, 203.0.113.9, 10.0.0.2'] + $_SERVER;
check('no proxy trusted', !is_https() && client_ip() === '10.0.0.1');
putenv('TRIPNEST_TRUST_PROXY=1');
check('one trusted proxy', is_https() && client_ip() === '10.0.0.2');
putenv('TRIPNEST_TRUST_PROXY=2');
check('two trusted proxies', client_ip() === '203.0.113.9');
$_SERVER['HTTP_X_FORWARDED_FOR'] = 'rubbish';
check('rubbish address', client_ip() === '10.0.0.1');
$_SERVER['HTTP_X_FORWARDED_PROTO'] = 'http';
check('proxy says http', !is_https());

// ---- Data for a real website: same places as the demo, but no known passwords
$tables = ['categories', 'destinations', 'destination_categories', 'destination_months', 'attractions', 'attraction_categories',
    'amenities', 'accommodation_amenities', 'budget_rates', 'guide_items'];
$pdo->exec('DROP DATABASE ' . TEST_DB);
$pdo->exec('CREATE DATABASE ' . TEST_DB . ' CHARACTER SET utf8mb4');
$pdo->exec('USE ' . TEST_DB);
import_sql('schema');
import_sql('seed');
$dump = fn() => array_map(fn($t) => $pdo->query("SELECT * FROM $t ORDER BY 1, 2")->fetchAll(PDO::FETCH_ASSOC), $tables);
$stayDump = fn() => $pdo->query('SELECT slug, name, destination_id, price_per_night, description, status FROM accommodations ORDER BY id')->fetchAll();
$demo = [$dump(), $stayDump()];
$pdo->exec('DROP DATABASE ' . TEST_DB);
$pdo->exec('CREATE DATABASE ' . TEST_DB . ' CHARACTER SET utf8mb4');
$pdo->exec('USE ' . TEST_DB);
import_sql('schema');
import_sql('seed-production');
check('seed-production.sql has the same places as seed.sql', [$dump(), $stayDump()] === $demo);
check('its only account cannot sign in', $pdo->query('SELECT password_hash, is_active FROM users')->fetchAll(PDO::FETCH_NUM) === [['!', 0]]);
check('nothing personal in it', (int) $pdo->query('SELECT (SELECT COUNT(*) FROM trips) + (SELECT COUNT(*) FROM saved_places)')->fetchColumn() === 0);
$guest->expect('demo password does not work', 401, 'auth.php?action=login', ['email' => 'admin@tripnest.gh', 'password' => 'tripnest123']);
$guest->expect('listing owner cannot sign in', 401, 'auth.php?action=login', ['email' => 'listings@tripnest.invalid', 'password' => '!']);
$guest->expect('budget works with it', 200, 'budget.php?destinationId=1');
$makeAdmin = function (string $email, string $password) use ($root): int {
    putenv("TRIPNEST_ADMIN_PASSWORD=$password");
    $run = proc_open([PHP_BINARY, "$root/database/create-admin.php", 'First Admin', $email], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $out);
    array_map('stream_get_contents', $out);
    return proc_close($run);
};
check('admin with a short password is refused', $makeAdmin('boss@example.com', 'tripnest123') === 1);
check('admin with a bad email is refused', $makeAdmin('boss', 'a-long-password') === 1);
check('first admin is created', $makeAdmin('Boss@example.com', 'a-long-password') === 0);
check('the same email is refused', $makeAdmin('boss@example.com', 'other-password') === 1);
signed_in('boss@example.com', 'a-long-password')->expect('first admin works', 200, 'admin.php?action=stats');
$r = (new Client())->call('../database/create-admin.php');
check('create-admin does nothing in a browser', $r['status'] === 404 && $r['text'] === '', $r);

$problems = preg_grep('/PHP (Warning|Notice|Deprecated|Fatal)|TripNest:/', file($log));
foreach (['auth.php?action=me' => 200, 'destinations.php?slug=nope' => 404] as $path => $status) {
    $guest->expect("headers of $path", $status, $path);
    check("security headers of $path", stripos($guest->headers, 'X-Frame-Options: DENY') && stripos($guest->headers, "default-src 'none'"), $guest->headers);
}
check('no PHP errors in the log', !$problems, array_slice(array_values($problems), 0, 5));
echo "$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
