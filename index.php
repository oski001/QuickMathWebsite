<?php
// QuickMath, PHP edition (PHP 7.4+, 64-bit). Questions, checking, timing and XP run on the server.
// XP = digits in the question x rate, up to the cap
const XP_RATE = ['add'=>6,'sub'=>6,'mul'=>18,'div'=>18,'sqr'=>30,'cub'=>60];
const XP_CAP = ['add'=>200,'sub'=>200,'mul'=>200,'div'=>200,'sqr'=>350,'cub'=>600];
// SQLite file. For production, set QUICKMATH_DB to a path outside the web root.
define('DB_FILE', getenv('QUICKMATH_DB') ?: __DIR__ . '/quickmath_data/quickmath.sqlite');

const COINS = ['add'=>1,'sub'=>1,'mul'=>2,'div'=>2,'sqr'=>4,'cub'=>8];
// id => [type, name, price, CSS background, avatar symbol]
const SHOP = [
    'bg_ocean'   => ['bg', 'Ocean', 300, 'linear-gradient(135deg,#0c4a6e,#0e7490)', ''],
    'bg_forest'  => ['bg', 'Forest', 600, 'linear-gradient(135deg,#052e16,#15803d)', ''],
    'bg_sunset'  => ['bg', 'Sunset', 1200, 'linear-gradient(135deg,#7c2d12,#be185d)', ''],
    'bg_royal'   => ['bg', 'Royal', 2500, 'linear-gradient(135deg,#2e1065,#7e22ce)', ''],
    'bg_aurora'  => ['bg', 'Aurora', 5000, 'linear-gradient(135deg,#042f2e,#0f766e,#4c1d95)', ''],
    'bg_gold'    => ['bg', 'Gold', 10000, 'linear-gradient(135deg,#422006,#a16207,#713f12)', ''],
    'av_pi'      => ['avatar', 'Pi', 500, 'linear-gradient(135deg,#2563eb,#06b6d4)', 'π'],
    'av_root'    => ['avatar', 'Root', 1000, 'linear-gradient(135deg,#059669,#84cc16)', '√'],
    'av_sigma'   => ['avatar', 'Sigma', 2000, 'linear-gradient(135deg,#7c3aed,#ec4899)', 'Σ'],
    'av_delta'   => ['avatar', 'Delta', 4000, 'linear-gradient(135deg,#dc2626,#f97316)', 'Δ'],
    'av_phi'     => ['avatar', 'Golden Ratio', 8000, 'linear-gradient(135deg,#a16207,#facc15)', 'φ'],
    'av_infinity'=> ['avatar', 'Infinity', 20000, 'linear-gradient(135deg,#020617,#6366f1,#d946ef)', '∞'],
];

// Whoever holds this nametag is the admin, so register it before opening the site
const ADMIN_NAME = 'DihMaster';
function is_admin(string $name): bool { return strcasecmp($name, ADMIN_NAME) === 0; }

const FONTS = ['grotesk', 'mono', 'serif', 'rounded', 'impact', 'comic'];
const SECTIONS = ['about', 'texts', 'stats', 'times', 'achievements'];
const ONLINE_SECONDS = 90;

// Whitelists everything a player can save on their profile
function clean_layout($in): array {
    $in = is_array($in) ? $in : [];
    $text = function ($v, int $max): string {
        $v = is_string($v) ? trim($v) : '';
        preg_match('/^.{0,' . $max . '}/us', $v, $m); // cuts by characters, empty on bad UTF-8
        return $m[0] ?? '';
    };
    $pick = fn($v, array $ok) => in_array($v, $ok, true) ? $v : $ok[0];
    $color = fn($v, string $def) => is_string($v) && preg_match('/^#[0-9a-fA-F]{6}$/D', $v) ? $v : $def;
    $blocks = [];
    foreach (array_slice(is_array($in['blocks'] ?? null) ? $in['blocks'] : [], 0, 6) as $b) {
        if (is_array($b)) $blocks[] = ['title'=>$text($b['title'] ?? '', 40), 'body'=>$text($b['body'] ?? '', 600)];
    }
    $order = array_values(array_unique(array_filter((array) ($in['order'] ?? []), fn($x) => in_array($x, SECTIONS, true))));
    return [
        'about'=>$text($in['about'] ?? '', 600), 'blocks'=>$blocks,
        'font'=>$pick($in['font'] ?? '', FONTS), 'size'=>num($in['size'] ?? null, 12, 22, 15),
        'align'=>$pick($in['align'] ?? '', ['left', 'center', 'right']),
        'accent'=>$color($in['accent'] ?? '', '#66c0f4'), 'textColor'=>$color($in['textColor'] ?? '', '#eef0ff'),
        'opacity'=>num($in['opacity'] ?? null, 40, 100, 82),
        'order'=>array_merge($order, array_values(array_diff(SECTIONS, $order))),
        'hidden'=>array_values(array_filter(SECTIONS, fn($x) => in_array($x, (array) ($in['hidden'] ?? []), true))),
    ];
}
function notify(int $uid, string $text): void {
    run('INSERT INTO notes (user_id, text, at) VALUES (?, ?, ?)', [$uid, $text, time()]);
}
function touch_user(int $uid): void { run('UPDATE users SET last_seen = ? WHERE id = ? AND last_seen < ?', [time(), $uid, time() - 30]); }
function unread(int $uid): int { return (int) run('SELECT COUNT(*) FROM notes WHERE user_id = ? AND seen = 0', [$uid])->fetchColumn(); }

function owned(int $uid): array {
    return run('SELECT item FROM items WHERE user_id = ?', [$uid])->fetchAll(PDO::FETCH_COLUMN);
}
function log_coins(int $uid, int $amount, string $note): void {
    run('INSERT INTO ledger (user_id, amount, note, at) VALUES (?, ?, ?, ?)', [$uid, $amount, $note, time()]);
}
function item_list($v): array {
    return array_values(array_unique(array_filter((array) $v, fn($i) => is_string($i) && isset(SHOP[$i]))));
}
function whole($v): int {
    if (!is_int($v) || $v < 0 || $v > 1000000000) fail('Coins must be a whole number, 0 or more.');
    return $v;
}
// Moves coins and items one way. Call only inside a transaction.
function transfer(int $from, int $to, int $coins, array $items, string $note): void {
    if ($coins) {
        if (run('UPDATE users SET coins = coins - ? WHERE id = ? AND coins >= ?', [$coins, $from, $coins])->rowCount() !== 1) fail('Not enough coins for this trade.', 409);
        run('UPDATE users SET coins = coins + ? WHERE id = ?', [$coins, $to]);
        log_coins($from, -$coins, $note);
        log_coins($to, $coins, $note);
    }
    foreach ($items as $item) {
        if (in_array($item, owned($to), true)) fail('The receiver already owns ' . SHOP[$item][1] . '.', 409);
        if (run('UPDATE items SET user_id = ? WHERE user_id = ? AND item = ?', [$to, $from, $item])->rowCount() !== 1) fail(SHOP[$item][1] . ' is no longer available.', 409);
        run("UPDATE users SET bg = CASE WHEN bg = ? THEN '' ELSE bg END, avatar = CASE WHEN avatar = ? THEN '' ELSE avatar END WHERE id = ?", [$item, $item, $from]);
    }
}

function db(): PDO {
    static $db = null;
    if ($db) return $db;
    $dir = dirname(DB_FILE);
    if (!is_dir($dir)) {
        if (!mkdir($dir, 0700, true)) fail('Cannot create the data folder.', 500);
        file_put_contents("$dir/.htaccess", "Require all denied\n");
    }
    $db = new PDO('sqlite:' . DB_FILE, null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $db->exec('PRAGMA busy_timeout = 5000');
    $db->exec('PRAGMA synchronous = NORMAL');
    // Set up tables only when the schema version changes, not on every request
    if ((int) $db->query('PRAGMA user_version')->fetchColumn() < 2) {
        $db->exec('PRAGMA journal_mode = WAL');
        $db->exec('BEGIN IMMEDIATE');
        $db->exec('CREATE TABLE IF NOT EXISTS users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            nametag TEXT NOT NULL UNIQUE COLLATE NOCASE,
            pass TEXT NOT NULL,
            xp INTEGER NOT NULL DEFAULT 0,
            solved INTEGER NOT NULL DEFAULT 0,
            best_streak INTEGER NOT NULL DEFAULT 0,
            created INTEGER NOT NULL)');
        $db->exec('CREATE TABLE IF NOT EXISTS failures (ip TEXT NOT NULL, at INTEGER NOT NULL)');
        $have = array_column($db->query('PRAGMA table_info(users)')->fetchAll(), 'name');
        foreach (['coins'=>'INTEGER NOT NULL DEFAULT 0', 'bg'=>"TEXT NOT NULL DEFAULT ''", 'avatar'=>"TEXT NOT NULL DEFAULT ''", 'banned'=>'INTEGER NOT NULL DEFAULT 0', 'layout'=>"TEXT NOT NULL DEFAULT ''", 'last_seen'=>'INTEGER NOT NULL DEFAULT 0'] as $col => $type) {
            if (!in_array($col, $have, true)) $db->exec("ALTER TABLE users ADD COLUMN $col $type");
        }
        $db->exec('CREATE TABLE IF NOT EXISTS items (user_id INTEGER NOT NULL, item TEXT NOT NULL, PRIMARY KEY (user_id, item))');
        $db->exec('CREATE TABLE IF NOT EXISTS ledger (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, amount INTEGER NOT NULL, note TEXT NOT NULL, at INTEGER NOT NULL)');
        $db->exec("CREATE TABLE IF NOT EXISTS trades (id INTEGER PRIMARY KEY AUTOINCREMENT, from_id INTEGER NOT NULL, to_id INTEGER NOT NULL,
            give_items TEXT NOT NULL, give_coins INTEGER NOT NULL, want_items TEXT NOT NULL, want_coins INTEGER NOT NULL,
            status TEXT NOT NULL DEFAULT 'pending', created INTEGER NOT NULL)");
        $db->exec('CREATE TABLE IF NOT EXISTS notes (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, text TEXT NOT NULL, at INTEGER NOT NULL, seen INTEGER NOT NULL DEFAULT 0)');
        $db->exec('CREATE TABLE IF NOT EXISTS op_stats (user_id INTEGER NOT NULL, op TEXT NOT NULL, n INTEGER NOT NULL, total_ms INTEGER NOT NULL, best_ms INTEGER NOT NULL, PRIMARY KEY (user_id, op))');
        $db->exec('CREATE TABLE IF NOT EXISTS comments (id INTEGER PRIMARY KEY AUTOINCREMENT, profile_id INTEGER NOT NULL, author_id INTEGER NOT NULL, body TEXT NOT NULL, at INTEGER NOT NULL)');
        foreach (['comments(profile_id)', 'comments(author_id, at)', 'ledger(user_id)', 'notes(user_id, seen)', 'trades(from_id, status)', 'trades(to_id, status)', 'failures(ip)'] as $i => $on) {
            $db->exec("CREATE INDEX IF NOT EXISTS idx_$i ON $on");
        }
        $db->exec('PRAGMA user_version = 2');
        $db->exec('COMMIT');
    }
    return $db;
}
function run(string $sql, array $args = []): PDOStatement {
    $st = db()->prepare($sql);
    $st->execute($args);
    return $st;
}
function current_user(): ?array {
    if (empty($_SESSION['uid'])) return null;
    return run('SELECT id, nametag, xp, coins FROM users WHERE id = ? AND banned = 0', [$_SESSION['uid']])->fetch() ?: null;
}
function sign_in(int $id): void {
    session_regenerate_id(true);
    $_SESSION = ['uid'=>$id];
}
// Anti-cheat: answers faster than this, or from ranges narrower than these, earn no XP
const MIN_ANSWER_MS = 60;
const MIN_SPAN = ['a'=>10, 'b'=>10, 'sqr'=>10, 'cub'=>10];  // max - min (2-12 or wider)

function ranges_qualify(string $op, array $r): bool {
    foreach ($op === 'sqr' || $op === 'cub' ? [$op] : ['a', 'b'] as $k) {
        if (abs($r[$k.'Max'] - $r[$k.'Min']) < MIN_SPAN[$k]) return false;
    }
    return true;
}
function now_ms(): float { return hrtime(true) / 1e6; }
function reply(array $data): void {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode($data);
    exit;
}
function fail(string $msg, int $code = 400): void { http_response_code($code); reply(['error'=>$msg]); }
function num($v, int $min, int $max, int $def): int {
    return is_numeric($v) ? (int) max($min, min($max, (int) $v)) : $def;
}
function pick(int $x, int $y): int { return random_int(min($x, $y), max($x, $y)); }

function next_question(): array {
    $cfg = $_SESSION['cfg']; $r = $cfg['ranges'];
    $op = $cfg['ops'][random_int(0, count($cfg['ops']) - 1)];
    $b = 0;
    if ($op === 'sqr' || $op === 'cub') {
        $a = pick($r[$op.'Min'], $r[$op.'Max']);
        $answer = $op === 'sqr' ? $a * $a : $a * $a * $a;
        $digits = strlen((string) $a) * ($op === 'sqr' ? 2 : 3);
    } else {
        $a = pick($r['aMin'], $r['aMax']); $b = pick($r['bMin'], $r['bMax']);
        if ($op === 'sub' && $cfg['nonNeg'] && $a < $b) [$a, $b] = [$b, $a];
        if ($op === 'div') { $answer = $a; $a *= $b; }
        else $answer = $op === 'add' ? $a + $b : ($op === 'sub' ? $a - $b : $a * $b);
        $digits = strlen((string) $a) + strlen((string) $b);
    }
    $_SESSION['q'] = ['op'=>$op, 'answer'=>(string) $answer, 'digits'=>$digits, 'at'=>now_ms()];
    // The answer stays on the server; the browser only learns its length
    return ['op'=>$op, 'a'=>$a, 'b'=>$b, 'len'=>strlen((string) $answer)];
}

if (isset($_GET['api'])) {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_SERVER['HTTP_X_QUICKMATH'] ?? '') !== '1') fail('Bad request.', 403);
    session_start(['cookie_httponly'=>true, 'cookie_samesite'=>'Lax']);
    $in = json_decode(file_get_contents('php://input'), true);
    if (!is_array($in)) $in = [];
    $action = $_GET['api'];

    if ($action === 'me') {
        $u = current_user();
        if ($u) touch_user((int) $u['id']);
        reply(['user'=>$u, 'unread'=>$u ? unread((int) $u['id']) : 0]);
    }

    if ($action === 'register' || $action === 'login') {
        $name = is_string($in['nametag'] ?? null) ? trim($in['nametag']) : '';
        $pass = is_string($in['password'] ?? null) ? $in['password'] : '';
        $ip = $_SERVER['REMOTE_ADDR'] ?? '';
        if ($action === 'register') {
            if (!preg_match('/^[A-Za-z0-9_]{3,20}$/D', $name)) fail('Nametag: 3 to 20 letters, numbers or _.');
            // bcrypt only reads the first 72 bytes
            if (strlen($pass) < 8 || strlen($pass) > 72 || !preg_match('/[A-Za-z]/', $pass) || !preg_match('/[0-9]/', $pass) || strpos($pass, "\0") !== false)
                fail('Password: 8 to 72 characters with at least one letter and one number.');
            if (strcasecmp($name, $pass) === 0) fail('Password cannot be your nametag.');
            try {
                run('INSERT INTO users (nametag, pass, created) VALUES (?, ?, ?)', [$name, password_hash($pass, PASSWORD_DEFAULT), time()]);
            } catch (PDOException $e) {
                if ($e->getCode() === '23000') fail('That nametag is taken.', 409);
                throw $e;
            }
            sign_in((int) db()->lastInsertId());
        } else {
            run('DELETE FROM failures WHERE at < ?', [time() - 900]);
            if (run('SELECT COUNT(*) FROM failures WHERE ip = ?', [$ip])->fetchColumn() >= 10) fail('Too many failed logins. Try again in 15 minutes.', 429);
            $row = run('SELECT id, pass, banned FROM users WHERE nametag = ?', [$name])->fetch();
            if (!$row || !password_verify($pass, $row['pass'])) {
                run('INSERT INTO failures (ip, at) VALUES (?, ?)', [$ip, time()]);
                fail('Wrong nametag or password.', 401);
            }
            if ($row['banned']) fail('This account is banned.', 403);
            sign_in((int) $row['id']);
        }
        reply(['user'=>current_user()]);
    }

    $user = current_user();
    if (!$user) fail('Please log in.', 401);

    if ($action === 'logout') { run('UPDATE users SET last_seen = 0 WHERE id = ?', [$user['id']]); $_SESSION = []; session_destroy(); reply(['ok'=>true]); }

    $uid = (int) $user['id'];
    touch_user($uid);
    if ($action === 'notifications') {
        $list = run('SELECT text, at, seen FROM notes WHERE user_id = ? ORDER BY id DESC LIMIT 20', [$uid])->fetchAll();
        run('UPDATE notes SET seen = 1 WHERE user_id = ?', [$uid]);
        reply(['list'=>$list]);
    }
    if ($action === 'comment') {
        $pid = run('SELECT id FROM users WHERE nametag = ?', [is_string($in['nametag'] ?? null) ? $in['nametag'] : ''])->fetchColumn();
        if (!$pid) fail('Player not found.', 404);
        $body = is_string($in['body'] ?? null) ? trim($in['body']) : '';
        if (!preg_match('/^.{1,300}$/usD', $body)) fail('Comments must be 1 to 300 characters.');
        db()->exec('BEGIN IMMEDIATE');
        if (run('SELECT COUNT(*) FROM comments WHERE author_id = ? AND at > ?', [$uid, time() - 10])->fetchColumn()) fail('Wait a few seconds before commenting again.', 429);
        run('INSERT INTO comments (profile_id, author_id, body, at) VALUES (?, ?, ?, ?)', [$pid, $uid, $body, time()]);
        if ((int) $pid !== $uid) notify((int) $pid, $user['nametag'] . ' commented on your profile.');
        db()->exec('COMMIT');
        reply(['ok'=>true]);
    }
    if ($action === 'delete_comment') {
        $c = run('SELECT id, profile_id FROM comments WHERE id = ?', [(int) ($in['id'] ?? 0)])->fetch();
        if (!$c) fail('Comment not found.', 404);
        if ((int) $c['profile_id'] !== $uid && !is_admin($user['nametag'])) fail('Only the profile owner or an admin can delete this.', 403);
        run('DELETE FROM comments WHERE id = ?', [$c['id']]);
        reply(['ok'=>true]);
    }
    if ($action === 'save_profile') {
        $json = json_encode(clean_layout($in['layout'] ?? null));
        run('UPDATE users SET layout = ? WHERE id = ?', [$json, $uid]);
        reply(['ok'=>true]);
    }
    if ($action === 'search') {
        $term = is_string($in['term'] ?? null) ? substr(trim($in['term']), 0, 20) : '';
        $like = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term) . '%';
        reply(['users'=>run("SELECT nametag, xp, avatar, last_seen > " . (time() - ONLINE_SECONDS) . " AS online FROM users WHERE nametag LIKE ? ESCAPE '\\' ORDER BY xp DESC, nametag LIMIT 20", [$like])->fetchAll(), 'shop'=>SHOP]);
    }
    if ($action === 'view') {
        $name = is_string($in['nametag'] ?? null) ? $in['nametag'] : '';
        $p = run('SELECT id, nametag, xp, solved, best_streak, created, bg, avatar, banned, layout, last_seen FROM users WHERE nametag = ?', [$name])->fetch();
        if (!$p) fail('Player not found.', 404);
        $pid = (int) $p['id']; unset($p['id']);
        $p['items'] = owned($pid);
        $p['online'] = $p['last_seen'] > time() - ONLINE_SECONDS; unset($p['last_seen']);
        $p['layout'] = clean_layout(json_decode($p['layout'], true));
        $p['times'] = run('SELECT op, n, total_ms, best_ms FROM op_stats WHERE user_id = ?', [$pid])->fetchAll();
        $p['is_admin'] = is_admin($p['nametag']);
        $comments = run('SELECT c.id, c.body, c.at, u.nametag, u.xp FROM comments c JOIN users u ON u.id = c.author_id WHERE c.profile_id = ? ORDER BY c.id DESC LIMIT 50', [$pid])->fetchAll();
        $out = ['comments'=>$comments, 'profile'=>$p, 'shop'=>SHOP, 'self'=>$pid === $uid, 'mine'=>owned($uid), 'coins'=>(int) $user['coins'], 'admin'=>is_admin($user['nametag'])];
        if ($out['admin']) $out['wallet'] = (int) run('SELECT coins FROM users WHERE id = ?', [$pid])->fetchColumn();
        if ($pid === $uid) {
            $out['ledger'] = run('SELECT amount, note, at FROM ledger WHERE user_id = ? ORDER BY id DESC LIMIT 15', [$uid])->fetchAll();
            $rows = run("SELECT t.*, f.nametag AS from_name, r.nametag AS to_name FROM trades t JOIN users f ON f.id = t.from_id JOIN users r ON r.id = t.to_id
                WHERE t.status = 'pending' AND (t.from_id = ? OR t.to_id = ?) ORDER BY t.id DESC LIMIT 50", [$uid, $uid])->fetchAll();
            $out['trades'] = array_map(fn($t) => ['id'=>(int) $t['id'], 'incoming'=>(int) $t['to_id'] === $uid, 'from'=>$t['from_name'], 'to'=>$t['to_name'],
                'give_items'=>json_decode($t['give_items']), 'give_coins'=>(int) $t['give_coins'], 'want_items'=>json_decode($t['want_items']), 'want_coins'=>(int) $t['want_coins']], $rows);
        }
        reply($out);
    }
    if ($action === 'admin') {
        if (!is_admin($user['nametag'])) fail('Admins only.', 403);
        $t = run('SELECT id, nametag, coins FROM users WHERE nametag = ?', [is_string($in['nametag'] ?? null) ? $in['nametag'] : ''])->fetch();
        if (!$t) fail('Player not found.', 404);
        $do = $in['do'] ?? '';
        db()->exec('BEGIN IMMEDIATE');
        if ($do === 'xp') {
            run('UPDATE users SET xp = ? WHERE id = ?', [whole($in['value'] ?? null), $t['id']]);
        } elseif ($do === 'coins') {
            $new = whole($in['value'] ?? null);
            $old = (int) run('SELECT coins FROM users WHERE id = ?', [$t['id']])->fetchColumn();
            run('UPDATE users SET coins = ? WHERE id = ?', [$new, $t['id']]);
            log_coins((int) $t['id'], $new - $old, 'Admin adjustment');
        } elseif ($do === 'ban' || $do === 'unban') {
            if (is_admin($t['nametag'])) fail('The admin cannot be banned.');
            run('UPDATE users SET banned = ? WHERE id = ?', [$do === 'ban' ? 1 : 0, $t['id']]);
            if ($do === 'ban') run("UPDATE trades SET status = 'cancel' WHERE status = 'pending' AND (from_id = ? OR to_id = ?)", [$t['id'], $t['id']]);
        } else fail('Unknown admin action.');
        if ($do === 'xp' || $do === 'coins') notify((int) $t['id'], "An admin changed your $do.");
        db()->exec('COMMIT');
        reply(['ok'=>true]);
    }
    if ($action === 'buy' || $action === 'equip') {
        $item = is_string($in['item'] ?? null) ? $in['item'] : '';
        if ($action === 'equip' && ($item === 'bg' || $item === 'avatar')) { // back to default
            run("UPDATE users SET $item = '' WHERE id = ?", [$uid]);
            reply(['ok'=>true]);
        }
        if (!isset(SHOP[$item])) fail('Unknown item.', 404);
        [$type, $label, $price] = SHOP[$item];
        db()->exec('BEGIN IMMEDIATE');
        if ($action === 'buy') {
            if (in_array($item, owned($uid), true)) fail('You already own that.', 409);
            if (run('UPDATE users SET coins = coins - ? WHERE id = ? AND coins >= ?', [$price, $uid, $price])->rowCount() !== 1) fail('Not enough coins.', 409);
            run('INSERT INTO items (user_id, item) VALUES (?, ?)', [$uid, $item]);
            log_coins($uid, -$price, "Bought $label");
        } else {
            if (!in_array($item, owned($uid), true)) fail('You do not own that.', 403);
            run("UPDATE users SET $type = ? WHERE id = ?", [$item, $uid]);
        }
        db()->exec('COMMIT');
        reply(['ok'=>true]);
    }
    if ($action === 'offer') {
        $to = run('SELECT id FROM users WHERE nametag = ?', [is_string($in['to'] ?? null) ? $in['to'] : ''])->fetchColumn();
        if (!$to || (int) $to === $uid) fail('Pick another player to trade with.');
        $give = item_list($in['give_items'] ?? []); $want = item_list($in['want_items'] ?? []);
        $gc = whole($in['give_coins'] ?? 0); $wc = whole($in['want_coins'] ?? 0);
        if (!$give && !$want && !$gc && !$wc) fail('The trade is empty.');
        if ($gc > $user['coins']) fail('You do not have that many coins.');
        if (array_diff($give, owned($uid)) || array_diff($want, owned((int) $to))) fail('Those items are not available.', 409);
        if (array_intersect($give, owned((int) $to)) || array_intersect($want, owned($uid))) fail('One side already owns an item in this trade.', 409);
        if (run("SELECT COUNT(*) FROM trades WHERE from_id = ? AND status = 'pending'", [$uid])->fetchColumn() >= 10) fail('You have 10 pending offers. Cancel one first.', 429);
        run('INSERT INTO trades (from_id, to_id, give_items, give_coins, want_items, want_coins, created) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$uid, $to, json_encode($give), $gc, json_encode($want), $wc, time()]);
        notify((int) $to, $user['nametag'] . ' sent you a trade offer.');
        reply(['ok'=>true]);
    }
    if ($action === 'trade') {
        $do = $in['do'] ?? '';
        db()->exec('BEGIN IMMEDIATE');
        $t = run("SELECT * FROM trades WHERE id = ? AND status = 'pending'", [(int) ($in['id'] ?? 0)])->fetch();
        if (!$t) fail('That offer is no longer open.', 404);
        $side = $do === 'cancel' ? 'from_id' : 'to_id';
        if (!in_array($do, ['accept', 'decline', 'cancel'], true) || (int) $t[$side] !== $uid) fail('Not allowed.', 403);
        if ($do === 'accept') {
            $note = 'Trade #' . $t['id'];
            transfer((int) $t['from_id'], $uid, (int) $t['give_coins'], json_decode($t['give_items']), $note);
            transfer($uid, (int) $t['from_id'], (int) $t['want_coins'], json_decode($t['want_items']), $note);
        }
        run('UPDATE trades SET status = ? WHERE id = ?', [$do, $t['id']]);
        $past = ['accept'=>'accepted', 'decline'=>'declined', 'cancel'=>'cancelled'][$do];
        notify((int) ($do === 'cancel' ? $t['to_id'] : $t['from_id']), $user['nametag'] . " $past a trade offer.");
        db()->exec('COMMIT');
        reply(['ok'=>true]);
    }

    if ($action === 'start') {
        $c = is_array($in['config'] ?? null) ? $in['config'] : [];
        $ops = array_values(array_filter(array_keys(XP_RATE), fn($o) => in_array($o, (array) ($c['ops'] ?? []), true)));
        if (!$ops) fail('Select at least one operation.');
        $ranges = [];
        foreach (['aMin'=>25,'aMax'=>25,'bMin'=>25,'bMax'=>25,'sqrMin'=>30,'sqrMax'=>30,'cubMin'=>15,'cubMax'=>15] as $k => $def) {
            $ranges[$k] = num($c['ranges'][$k] ?? null, 2, 999999, substr($k, -3) === 'Min' ? 2 : $def);
        }
        $limit = empty($c['timeLimit']) ? 0 : num($c['timeLimit'], 5, 3600, 60);
        $_SESSION['cfg'] = ['ops'=>$ops, 'ranges'=>$ranges, 'nonNeg'=>!empty($c['nonNeg'])];
        $_SESSION['streak'] = 0;
        $_SESSION['deadline'] = $limit ? now_ms() + $limit * 1000 : 0;
        reply(['q'=>next_question(), 'total'=>(int) $user['xp']]);
    }

    if (!isset($_SESSION['q'])) fail('Session expired. Exit and start again.', 409);
    if ($_SESSION['deadline'] && now_ms() > $_SESSION['deadline']) reply(['over'=>true]);

    if ($action === 'skip') { $_SESSION['streak'] = 0; reply(['q'=>next_question()]); }

    if ($action === 'answer') {
        $q = $_SESSION['q'];
        if (($in['value'] ?? null) !== $q['answer']) reply(['correct'=>false]);
        $ms = max(1, now_ms() - $q['at']);
        $why = !ranges_qualify($q['op'], $_SESSION['cfg']['ranges']) ? 'range too small' : ($ms < MIN_ANSWER_MS ? 'too fast' : '');
        $xp = 0; $coins = 0;
        db()->exec('BEGIN IMMEDIATE'); // one disk write per answer
        if ($why === '') {
            $xp = min(XP_CAP[$q['op']], $q['digits'] * XP_RATE[$q['op']]);
            $_SESSION['streak']++;
            $coins = COINS[$q['op']];
            run('UPDATE users SET coins = coins + ?, xp = xp + ?, solved = solved + 1, best_streak = MAX(best_streak, ?) WHERE id = ?', [$coins, $xp, $_SESSION['streak'], $user['id']]);
        }
        if ($why === '') {
            $t = (int) round($ms);
            run('INSERT OR IGNORE INTO op_stats VALUES (?, ?, 0, 0, ?)', [$uid, $q['op'], $t]);
            run('UPDATE op_stats SET n = n + 1, total_ms = total_ms + ?, best_ms = MIN(best_ms, ?) WHERE user_id = ? AND op = ?', [$t, $t, $uid, $q['op']]);
        }
        db()->exec('COMMIT');
        $total = (int) current_user()['xp'];
        reply(['correct'=>true, 'ms'=>$ms, 'xp'=>$xp, 'why'=>$why, 'coins'=>$coins, 'total'=>$total, 'q'=>next_question()]);
    }
    fail('Unknown action.', 404);
}
// Compress the page
if (extension_loaded('zlib') && !ini_get('zlib.output_compression')) ob_start('ob_gzhandler');
?>
<!DOCTYPE html>
<html lang="en" data-theme="dark">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>QuickMath — Mental Math Trainer</title>
<link href="https://fonts.googleapis.com/css2?family=Space+Grotesk:wght@400;500;700&family=JetBrains+Mono:wght@500;700&display=swap" rel="stylesheet">
<style>
:root{--bg:#080a18;--card:rgba(22,26,52,.94);--soft:rgba(255,255,255,.05);--line:rgba(255,255,255,.1);--text:#eef0ff;--muted:#959bc4;--a:#7c6cff;--b:#22d3ee;--good:#34d399;--warn:#fbbf24;--bad:#fb7185;--mono:'JetBrains Mono',ui-monospace,monospace}
[data-theme=light]{--bg:#f3f4fd;--card:rgba(255,255,255,.95);--soft:rgba(40,40,110,.05);--line:rgba(40,40,110,.12);--text:#14162e;--muted:#5d6288;--good:#059669;--warn:#b45309;--bad:#e11d48}
*{box-sizing:border-box;margin:0}
body{font-family:'Space Grotesk',system-ui,sans-serif;background:var(--bg);color:var(--text);min-height:100vh}
body::before{content:"";position:fixed;inset:0;z-index:-1;background:radial-gradient(50rem 34rem at 8% -5%,rgba(124,108,255,.3),transparent 70%),radial-gradient(44rem 32rem at 100% 25%,rgba(34,211,238,.18),transparent 70%),radial-gradient(40rem 30rem at 40% 115%,rgba(236,72,153,.14),transparent 70%)}
.wrap{max-width:1000px;margin:auto;padding:16px}
.hidden{display:none!important}
header{display:flex;flex-wrap:wrap;gap:12px;align-items:center;justify-content:space-between}
.row{display:flex;flex-wrap:wrap;gap:10px;align-items:center}
.between{justify-content:space-between}
.logo{width:42px;height:42px;border-radius:14px;display:grid;place-items:center;font:700 22px var(--mono);color:#fff;background:linear-gradient(135deg,var(--a),var(--b));box-shadow:0 8px 24px rgba(124,108,255,.45)}
h1{font-size:20px}h2{font-size:24px}
h3,.label{font-size:11px;text-transform:uppercase;letter-spacing:.13em;color:var(--muted);margin:22px 0 10px;display:block}
.muted{color:var(--muted);font-size:12px}
.mono{font-family:var(--mono)}
.card{background:var(--card);border:1px solid var(--line);border-radius:26px;padding:24px;box-shadow:0 8px 24px rgba(5,5,30,.18)}
.box{background:var(--soft);border:1px solid var(--line);border-radius:18px;padding:14px}
button,input{font:inherit;color:inherit}
button{cursor:pointer;background:var(--soft);border:1px solid var(--line);border-radius:12px;padding:9px 14px;font-weight:700;font-size:13px;transition:border-color .15s}
button:hover{transform:translateY(-1px);border-color:var(--a)}
:focus-visible{outline:2px solid var(--b);outline-offset:2px}
.primary{background:linear-gradient(110deg,var(--a),#4f8cff,var(--b));border:0;color:#fff;font-size:16px;padding:15px 34px;border-radius:16px;box-shadow:0 12px 30px rgba(99,102,241,.42)}
.grid{display:grid;gap:10px;grid-template-columns:repeat(auto-fit,minmax(135px,1fr))}
.two{display:grid;gap:14px;grid-template-columns:repeat(auto-fit,minmax(280px,1fr))}
.pair{display:grid;gap:10px;grid-template-columns:1fr 1fr;margin-top:10px}
.op{padding:16px 8px;border-width:2px;border-radius:18px;color:var(--muted)}
.op b{display:block;font:700 26px var(--mono);margin-bottom:4px}
.on{color:var(--text);border-color:var(--a);background:linear-gradient(160deg,rgba(124,108,255,.28),rgba(34,211,238,.1));box-shadow:0 6px 22px rgba(124,108,255,.25)}
input[type=number],#answer{width:100%;background:var(--soft);border:1px solid var(--line);border-radius:12px;padding:9px 12px;font:700 14px var(--mono)}
#wall{position:fixed;inset:0;z-index:-1}
#wall::after{content:"";position:absolute;inset:0;background:radial-gradient(circle at 50% 20%,transparent,rgba(0,0,0,.6))}
.steam{--muted:#aab3cc;--soft:rgba(255,255,255,.07);--line:rgba(255,255,255,.12);max-width:860px;margin:24px auto;padding:24px;border:1px solid var(--line);box-shadow:0 10px 30px rgba(0,0,0,.5);overflow-wrap:anywhere}
.steam h2,.steam h3{color:var(--accent)}
.steam .bar i{background:var(--accent)}
.pre{white-space:pre-wrap}
.avatar{width:128px;height:128px;border-radius:0;display:grid;place-items:center;font:700 64px var(--mono);color:#fff;background:#475569;border:4px solid #6b7280;flex:none}
.avatar.on{border-color:#22c55e;box-shadow:0 0 16px rgba(34,197,94,.5)}
.avatar.small{width:48px;height:48px;font-size:24px;margin:0 auto 6px;border-width:3px}
.swatch{height:70px;border-radius:12px;margin-bottom:8px}
#bellPanel{position:absolute;right:16px;z-index:8;width:min(340px,calc(100vw - 32px));max-height:60vh;overflow:auto;padding:16px;background:var(--bg)}
#bellCount:not(:empty){margin-left:6px;background:var(--bad);color:#fff;border-radius:9px;padding:1px 6px;font-size:11px}
select,textarea,.editor input[type=text]{width:100%;background:var(--soft);border:1px solid var(--line);border-radius:10px;padding:8px;color:inherit;font:inherit}
select option{color:#111}
textarea{min-height:80px;resize:vertical}
input[type=color]{width:100%;height:36px;border:0;background:none}
input[type=range]{width:100%}
.section{margin-top:16px}
button:disabled{opacity:.45;cursor:default;transform:none}
.field{width:100%;background:var(--soft);border:1px solid var(--line);border-radius:12px;padding:11px 12px}
input[type=checkbox]{accent-color:var(--a);width:16px;height:16px}
label{font-size:12px;color:var(--muted)}
.pill{background:var(--card);border:1px solid var(--line);border-radius:12px;padding:8px 12px;font:700 13px var(--mono)}
.bar{height:7px;border-radius:9px;background:var(--soft);overflow:hidden}
.bar i{display:block;height:100%;width:0;background:linear-gradient(90deg,var(--a),var(--b));transition:width .3s}
#levelWidget{min-width:190px;text-align:left}
#levelWidget .bar{margin-top:6px}
#arena{max-width:680px;margin:24px auto;text-align:center}
#question{font:700 clamp(36px,10vw,76px)/1.15 var(--mono);min-height:170px;display:grid;place-content:center;overflow-wrap:anywhere;animation:pop .18s ease-out}
#question em{font-style:normal;color:var(--b)}
#question sup{font-size:.5em;color:var(--a)}
#answer{text-align:center;font-size:36px;padding:16px;border-width:2px;border-radius:18px;max-width:440px}
#answer:focus{outline:0;border-color:var(--a);box-shadow:0 0 0 5px rgba(124,108,255,.2)}
.flash{animation:flash .4s ease-out}
.stat b{display:block;font:700 24px var(--mono);margin-top:4px}
#toast{position:fixed;left:50%;bottom:24px;transform:translateX(-50%);z-index:9;background:var(--warn);color:#111;padding:12px 20px;border-radius:14px;font-weight:700;font-size:13px;width:max-content;max-width:90vw}
.scroll{max-height:320px;overflow:auto;border:1px solid var(--line);border-radius:16px}
table{width:100%;border-collapse:collapse;font:12px var(--mono);text-align:left}
td,th{padding:8px 12px;border-bottom:1px solid var(--line)}
tr.me{background:rgba(124,108,255,.25)}
#spark{display:flex;gap:3px;align-items:flex-end;height:90px}
#spark i{flex:1;min-width:1px;border-radius:4px 4px 0 0;background:linear-gradient(var(--b),var(--a))}
@keyframes rise{from{opacity:0;transform:translateY(10px)}}
@keyframes pop{from{opacity:.4;transform:scale(.94)}}
@keyframes flash{from{border-color:var(--good);box-shadow:0 0 0 8px rgba(52,211,153,.25)}}
@media(prefers-reduced-motion:reduce){*{animation:none!important;transition:none!important}}
</style>
</head>
<body>
<div id="wall" class="hidden"></div>
<div class="wrap">
<header>
  <div class="row"><div class="logo">∑</div><div><h1>QuickMath</h1><span class="muted">Auto-Advance Trainer</span></div></div>
  <button id="levelWidget" type="button">
    <span class="row between"><span id="lvName"></span><span id="lvXp" class="mono muted"></span></span>
    <div class="bar"><i id="lvBar"></i></div>
  </button>
  <div class="row">
    <span id="timerPill" class="pill hidden"></span>
    <span id="progressPill" class="pill hidden"></span>
    <span class="pill">Solved <span id="sSolved">0</span> · Streak <span id="sStreak">0</span> · Avg <span id="sAvg">--</span></span>
    <button id="playersBtn" type="button" class="hidden">Players</button>
    <span id="wallet" class="pill hidden" title="Wallet"></span>
    <button id="bellBtn" type="button" class="hidden" aria-label="Notifications"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9M10 21h4"/></svg><span id="bellCount"></span></button>
    <button id="meBtn" type="button" class="hidden" title="Your profile"></button>
    <button id="logoutBtn" type="button" class="hidden">Log out</button>
    <button id="soundBtn" type="button" title="Toggle sound">Sound on</button>
    <button id="themeBtn" type="button" title="Toggle light/dark">Theme</button>
  </div>
</header>

<div id="bellPanel" class="card hidden"></div>
<main style="margin-top:20px">
<section id="auth" class="card hidden" style="max-width:420px;margin:auto">
  <h2 id="authTitle">Log in</h2>
  <form id="authForm">
    <span class="label">Nametag</span><input class="field" id="nametag" autocomplete="username" maxlength="20" required>
    <span class="label">Password</span><input class="field" id="password" type="password" autocomplete="current-password" maxlength="72" required>
    <p class="muted" id="rules" style="margin-top:8px" hidden>Nametag: 3–20 letters, numbers or _. Password: 8–72 characters with a letter and a number.</p>
    <p id="authError" role="alert" style="color:var(--bad);margin-top:12px;font-size:13px"></p>
    <p class="row between" style="margin-top:14px"><button type="button" id="authSwitch">Create an account</button><button class="primary" id="authSubmit">Log in</button></p>
  </form>
</section>

<section id="players" class="card hidden">
  <div class="row between"><h2>Players</h2><button id="closePlayers" type="button">Back to Setup</button></div>
  <span class="label">Search by nametag</span><input class="field" id="search" maxlength="20" placeholder="Start typing…" aria-label="Search players">
  <div id="results" class="grid" style="margin-top:14px"></div>
</section>

<section id="profilePage" class="hidden"></section>

<section id="setup" class="card hidden">
  <div class="row between"><h2>Session Setup</h2>
    <div class="row"><button id="openLevels" type="button">Levels (1–1000)</button>
    <button type="button" data-preset="2,20,2,20,2,15,2,12">Warmup (2–20)</button>
    <button type="button" data-preset="2,99,2,99,2,30,2,15">Standard (2–99)</button>
    <button type="button" data-preset="12,999,12,999,10,50,5,25">Heavy (12–999)</button></div>
  </div>
  <span class="label">Active operations</span>
  <div id="ops" class="grid"></div>
  <div class="two" style="margin-top:18px">
    <div class="box"><b>Arithmetic ranges (+ − × ÷)</b> <span class="muted">2 – 999,999</span>
      <div class="pair"><label>First number min<input type="number" id="aMin" value="2"></label><label>First number max<input type="number" id="aMax" value="25"></label></div>
      <div class="pair"><label>Second number min<input type="number" id="bMin" value="2"></label><label>Second number max<input type="number" id="bMax" value="25"></label></div>
      <p style="margin-top:12px"><label><input type="checkbox" id="nonNeg" checked> Keep subtraction non-negative (A ≥ B)</label></p>
    </div>
    <div class="box"><b>Power base ranges (x², x³)</b> <span class="muted">2 – 999,999</span>
      <div class="pair"><label>Squares base min<input type="number" id="sqrMin" value="2"></label><label>Squares base max<input type="number" id="sqrMax" value="30"></label></div>
      <div class="pair"><label>Cubes base min<input type="number" id="cubMin" value="2"></label><label>Cubes base max<input type="number" id="cubMax" value="15"></label></div>
    </div>
    <div class="box"><b>Session time mode</b>
      <div class="pair"><button type="button" data-mode="free" class="on">Not Limited</button><button type="button" data-mode="timed">Limited</button></div>
      <p id="timeWrap" class="hidden" style="margin-top:10px"><label>Time limit (seconds: 5 – 3600)<input type="number" id="timeLimit" value="60"></label></p>
    </div>
    <div class="box"><div class="row between"><b>Questions limit</b><label><input type="checkbox" id="qEnabled"> Enable</label></div>
      <p style="margin-top:10px"><label>Target questions (1 – 1000)<input type="number" id="qCount" value="20" disabled></label></p>
    </div>
  </div>
  <p class="muted" style="margin-top:14px">To earn XP and coins: every range you use must be at least as wide as 2–12. Answers under 60ms earn nothing.</p>
  <p style="text-align:right;margin-top:22px"><button id="startBtn" type="button" class="primary">Start Session</button></p>
</section>

<section id="arena" class="hidden">
  <div class="card" id="playCard">
    <div class="row between"><span id="opBadge" class="pill"></span>
      <div class="row"><span id="xpGain" class="mono" style="color:var(--b)"></span><span id="lastTime" class="mono muted">Ready</span>
      <button id="finishBtn" type="button">Finish</button><button id="exitBtn" type="button">Exit</button></div>
    </div>
    <div class="bar" style="margin-top:14px"><i id="sessionBar"></i></div>
    <div id="question" aria-live="polite"></div>
    <input id="answer" type="text" inputmode="numeric" autocomplete="off" spellcheck="false" placeholder="?" aria-label="Your answer">
    <div class="row between muted" style="max-width:440px;margin:12px auto 0"><span>Auto-advances on match</span><button id="skipBtn" type="button">Skip (Esc)</button></div>
  </div>
  <div class="row muted" style="justify-content:center;margin-top:18px"><span>Best streak: <b id="sBest">0</b></span><span>Rate: <b id="sQpm">0</b> QPM</span><button id="focusBtn" type="button">Focus input</button></div>
</section>

<section id="summary" class="card hidden">
  <div class="row between"><div><h2>Session Complete</h2><p id="reason" class="muted"></p></div><span id="duration" class="pill"></span></div>
  <div id="kpis" class="grid" style="margin-top:18px"></div>
  <h3>Answer time per question (shorter is faster)</h3><div id="spark" class="box" style="height:110px"></div>
  <h3>Average answer time by operation</h3><div id="breakdown" class="grid"></div>
  <p class="row" style="justify-content:flex-end;margin-top:22px"><button id="backBtn" type="button">Change Setup</button><button id="againBtn" type="button" class="primary">Start Again</button></p>
</section>

<section id="levels" class="card hidden">
  <div class="row between"><div><h2>Level Progression & XP Guide</h2><p class="muted mono">XP_req(L) = ⌊50 · L^1.85 + 25 · L⌋ (cap: level 1,000)</p></div><button id="closeLevels" type="button">Back to Setup</button></div>
  <div class="box" style="margin-top:16px"><div class="row between"><b id="tabBadge" class="mono"></b><span id="tabTotal" class="mono"></span><span id="tabNext" class="mono muted"></span></div><div class="bar" style="margin-top:10px"><i id="tabBar"></i></div></div>
  <h3>Rank milestones</h3><div id="ranks" class="grid"></div>
  <h3>Question XP = digits × rate, up to a maximum</h3><div id="xpGrid" class="grid"></div>
  <div class="row between"><h3>Level requirements</h3><label>Jump to level <input type="number" id="jump" min="1" max="1000" style="width:100px"></label></div>
  <div class="scroll"><table><thead><tr><th>Level</th><th>Rank</th><th>XP to next</th><th>Cumulative XP</th></tr></thead><tbody id="rows"></tbody></table></div>
</section>
</main>
</div>
<div id="toast" class="hidden" role="status"><span id="toastMsg"></span> <button type="button" onclick="this.parentNode.classList.add('hidden')">Dismiss</button></div>

<script>
const $ = id => document.getElementById(id);
const all = s => [...document.querySelectorAll(s)];
const fmt = n => n.toLocaleString('en-US');
const fmtMs = ms => ms < 1000 ? Math.round(ms) + 'ms' : (ms / 1000).toFixed(2) + 's';
const OPS = { add:['+','Addition',6,200], sub:['−','Subtraction',6,200], mul:['×','Multiplication',18,200], div:['÷','Division',18,200], sqr:['x²','Squares',30,350], cub:['x³','Cubes',60,600] };
const TIERS = [[1,'Novice','#94a3b8'],[15,'Beginner','#84cc16'],[25,'Apprentice','#22c55e'],[50,'Student','#10b981'],[75,'Adept','#14b8a6'],[100,'Scholar','#06b6d4'],[150,'Solver','#0ea5e9'],[200,'Calculator','#3b82f6'],[250,'Analyst','#6366f1'],[300,'Tactician','#8b5cf6'],[350,'Expert','#a855f7'],[400,'Prodigy','#c026d3'],[450,'Virtuoso','#d946ef'],[500,'Mathematician','#ec4899'],[550,'Savant','#f43f5e'],[600,'Mastermind','#ef4444'],[650,'Sage','#f97316'],[700,'Grandmaster','#f59e0b'],[750,'Champion','#eab308'],[800,'Legend','#ca8a04'],[850,'Mythic','#e11d48'],[900,'Immortal','#db2777'],[950,'Transcendent','#9333ea'],[1000,'Infinite','#0891b2']];
const LIMITS = { aMin:[2,999999,2], aMax:[2,999999,25], bMin:[2,999999,2], bMax:[2,999999,25], sqrMin:[2,999999,2], sqrMax:[2,999999,30], cubMin:[2,999999,2], cubMax:[2,999999,15], timeLimit:[5,3600,60], qCount:[1,1000,20] };

const store = {
  get(k) { try { return localStorage.getItem(k); } catch { return null; } },
  set(k, v) { try { localStorage.setItem(k, v); } catch {} }
};
const xpReq = l => Math.floor(50 * Math.pow(l, 1.85) + 25 * l);
const tierOf = l => TIERS.filter(t => l >= t[0]).pop();
function levelState(total) {
  let level = 1, xp = total;
  while (level < 1000 && xp >= xpReq(level)) xp -= xpReq(level++);
  const max = level === 1000;
  return { level, xp, req: xpReq(level), max, pct: max ? 100 : xp / xpReq(level) * 100, tier: tierOf(level) };
}

const engine = (() => {
  let q;
  async function call(action, body = {}) {
    const res = await fetch('?api=' + action, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-QuickMath': '1' }, body: JSON.stringify(body) });
    const data = await res.json().catch(() => ({}));
    if (res.status === 401 && !['login', 'register'].includes(action)) signedOut();
    if (!res.ok || data.error) throw new Error(data.error || 'Server error.');
    if (data.q) q = data.q;
    return data;
  }
  return {
    call,
    start: config => call('start', { config }),
    ready: value => value.length === q.len,
    answer: value => call('answer', { value }),
    skip: () => call('skip')
  };
})();

let total = 0, run = null, ticker = null, toastTimer, xpTimer, audio;
let mode = 'free', sound = store.get('quickmath_sound_pref') !== 'false';
const active = new Set(['mul', 'add']);

function toast(msg) {
  $('toastMsg').textContent = msg; $('toast').classList.remove('hidden');
  clearTimeout(toastTimer); toastTimer = setTimeout(() => $('toast').classList.add('hidden'), 3200);
}
function show(id) { if (id !== 'profilePage') $('wall').classList.add('hidden'); ['auth','players','profilePage','setup','arena','summary','levels'].forEach(s => $(s).classList.toggle('hidden', s !== id)); }
function tone(notes) {
  if (!sound) return;
  try {
    audio = audio || new (window.AudioContext || window.webkitAudioContext)();
    audio.resume();
    notes.forEach((f, i) => {
      const o = audio.createOscillator(), g = audio.createGain(), t = audio.currentTime + i * 0.065;
      o.frequency.value = f; g.gain.setValueAtTime(0.08, t); g.gain.exponentialRampToValueAtTime(0.001, t + 0.13);
      o.connect(g).connect(audio.destination); o.start(t); o.stop(t + 0.14);
    });
  } catch {}
}
function readField(id) {
  const [min, max, def] = LIMITS[id], v = parseInt($(id).value, 10);
  const out = Number.isNaN(v) ? def : Math.min(max, Math.max(min, v));
  $(id).value = out; return out;
}
function updateLevel() {
  const s = levelState(total);
  $('lvName').innerHTML = `<b style="color:${s.tier[2]}">[${s.level}] ${s.tier[1]}</b>`;
  $('lvXp').textContent = s.max ? 'MAX' : `${fmt(s.xp)}/${fmt(s.req)}`;
  $('lvBar').style.width = s.pct + '%';
}
function updateStats() {
  const r = run, n = r.times.length;
  $('sSolved').textContent = n; $('sStreak').textContent = r.streak; $('sBest').textContent = r.best;
  $('sAvg').textContent = n ? fmtMs(r.sum / n) : '--';
  $('sQpm').textContent = n ? Math.round(n / Math.max((performance.now() - r.start) / 1000, 0.5) * 60) : 0;
  $('progressPill').classList.toggle('hidden', !r.cfg.qLimit);
  $('progressPill').textContent = `${n} / ${r.cfg.qLimit}`;
  if (r.cfg.qLimit && !r.cfg.timeLimit) $('sessionBar').style.width = n / r.cfg.qLimit * 100 + '%';
  updateLevel();
}
function showQuestion(q) {
  run.q = q;
  const [sym, name] = OPS[q.op], el = $('question');
  $('opBadge').textContent = name;
  el.innerHTML = q.op === 'sqr' || q.op === 'cub'
    ? `<span>${fmt(q.a)}<sup>${q.op === 'sqr' ? 2 : 3}</sup></span>`
    : `<span>${fmt(q.a)} <em>${sym}</em> ${fmt(q.b)}</span>`;
  el.style.animation = 'none'; void el.offsetWidth; el.style.animation = '';
  $('answer').value = ''; $('answer').focus();
}

async function start() {
  if (run) return;
  const ranges = {};
  Object.keys(LIMITS).slice(0, 8).forEach(k => ranges[k] = readField(k));
  const cfg = { ops: [...active], ranges, nonNeg: $('nonNeg').checked,
    timeLimit: mode === 'timed' ? readField('timeLimit') : 0,
    qLimit: $('qEnabled').checked ? readField('qCount') : 0 };
  const r = run = { cfg, times: [], sum: 0, streak: 0, best: 0, xp: 0, byOp: {}, busy: true, start: 0 };
  let res;
  try { res = await engine.start(cfg); }
  catch (e) { run = null; return toast(e.message); }
  if (run !== r) return;
  total = res.total; r.busy = false; r.start = performance.now();
  leaveProfile(); show('arena');
  $('answer').inputMode = cfg.nonNeg || !active.has('sub') ? 'numeric' : 'text';
  $('lastTime').textContent = 'Ready'; $('xpGain').textContent = ''; $('sessionBar').style.width = '0';
  $('timerPill').classList.toggle('hidden', !cfg.timeLimit);
  if (cfg.timeLimit) {
    const tick = () => {
      const left = cfg.timeLimit - (performance.now() - r.start) / 1000;
      $('timerPill').textContent = `Time ${Math.max(0, Math.ceil(left))}s`;
      $('sessionBar').style.width = Math.max(0, left / cfg.timeLimit * 100) + '%';
      if (left <= 0) finish('Time limit reached.');
    };
    tick(); ticker = setInterval(tick, 100);
  }
  updateStats(); showQuestion(res.q);
}

function stop() {
  clearInterval(ticker); run = null;
  $('timerPill').classList.add('hidden'); $('progressPill').classList.add('hidden');
}
function finish(reason) {
  const r = run;
  if (!r || !r.start) return;
  stop();
  const n = r.times.length, secs = Math.max((performance.now() - r.start) / 1000, 0.1);
  $('reason').textContent = reason;
  $('duration').textContent = `Total time: ${secs.toFixed(1)}s`;
  $('kpis').innerHTML = [['Total solved', n], ['Session XP', '+' + fmt(r.xp)], ['Overall avg', n ? fmtMs(r.sum / n) : '--'], ['Best streak', r.best], ['Speed (QPM)', n ? Math.round(n / secs * 60) : 0]]
    .map(([k, v]) => `<div class="box stat muted">${k}<b style="color:var(--text)">${v}</b></div>`).join('');
  const slow = Math.max(...r.times, 1);
  $('spark').innerHTML = n ? r.times.slice(-100).map(t => `<i style="height:${Math.max(4, t / slow * 100)}%" title="${fmtMs(t)}"></i>`).join('') : '<span class="muted">No answers yet</span>';
  $('breakdown').innerHTML = Object.keys(OPS).map(k => {
    const s = r.byOp[k];
    return `<div class="box stat"><span class="muted">${OPS[k][0]} ${OPS[k][1]} · ${s ? s.n : 0} solved</span><b>${s ? fmtMs(s.ms / s.n) : '--'}</b></div>`;
  }).join('');
  show('summary');
}

async function onInput() {
  const r = run;
  if (!r || r.busy) return;
  const value = $('answer').value.replace(/[,\s]/g, '').replace(/^\+/, '').replace(/^(-?)0+(?=\d)/, '$1');
  if (!/^-?\d+$/.test(value) || !engine.ready(value)) return;
  const op = r.q.op;
  let res;
  r.busy = true;
  try { res = await engine.answer(value); }
  catch (e) { r.busy = false; return toast(e.message); }
  if (run !== r) return;
  r.busy = false;
  if (res.over) return finish('Time limit reached.');
  if (!res.correct) {
    // The player may have kept typing while the answer was being checked
    if ($('answer').value.replace(/[,\s]/g, '') !== value) onInput();
    return;
  }
  const before = levelState(total).level;
  total = res.total; setWallet(me.coins + res.coins);
  const after = levelState(total).level;
  r.times.push(res.ms); r.sum += res.ms; r.streak++; r.best = Math.max(r.best, r.streak); r.xp += res.xp;
  const s = r.byOp[op] = r.byOp[op] || { n: 0, ms: 0 };
  s.n++; s.ms += res.ms;
  $('lastTime').textContent = fmtMs(res.ms);
  $('xpGain').textContent = (res.why ? `No XP: ${res.why}` : `+${fmt(res.xp)} XP, +${res.coins} coins`) + (after > before ? ` • LEVEL ${after}!` : '');
  clearTimeout(xpTimer); xpTimer = setTimeout(() => $('xpGain').textContent = '', 1200);
  const card = $('playCard');
  card.classList.remove('flash'); void card.offsetWidth; card.classList.add('flash');
  tone(after > before ? [523, 659, 784, 1047] : [520 + Math.min(r.streak * 14, 240), 780 + Math.min(r.streak * 14, 240)]);
  $('meBtn').innerHTML = nameTag({ nametag: me.nametag, xp: total });
  updateStats();
  if (r.cfg.qLimit && r.times.length >= r.cfg.qLimit) return finish(`Completed target of ${r.cfg.qLimit} questions.`);
  showQuestion(res.q);
}

async function skip() {
  const r = run;
  if (!r || r.busy) return;
  r.busy = true;
  try {
    const res = await engine.skip();
    if (run !== r) return;
    if (res.over) return finish('Time limit reached.');
    r.streak = 0; $('lastTime').textContent = 'Skipped';
    updateStats(); showQuestion(res.q);
  } catch (e) { toast(e.message); }
  r.busy = false;
}

let rowsBuilt = false;
function openLevels() {
  if (run) return toast('Exit or finish the current session to view levels.');
  const s = levelState(total);
  $('tabBadge').textContent = `[${s.level}] ${s.tier[1]}`; $('tabBadge').style.color = s.tier[2];
  $('tabTotal').textContent = `${fmt(total)} XP total`;
  $('tabNext').textContent = s.max ? 'MAX LEVEL' : `${fmt(s.xp)} / ${fmt(s.req)} XP (${s.pct.toFixed(1)}%)`;
  $('tabBar').style.width = s.pct + '%';
  $('ranks').innerHTML = TIERS.map(t => `<div class="box" style="opacity:${s.level >= t[0] ? 1 : .45};border-top:3px solid ${t[2]}"><span class="muted">Lvl ${t[0]}+</span><br><b>${t[1]}</b></div>`).join('');
  const examples = { add:[['4+4',2],['45+45',4]], sub:[['8−3',2],['45−12',4]], mul:[['2×3',2],['124×35',5]], div:[['6÷3',2],['4340÷35',6]], sqr:[['3²',2],['24²',4]], cub:[['3³',3],['15³',6]] };
  $('xpGrid').innerHTML = Object.entries(examples).map(([k, ex]) => `<div class="box"><b>${OPS[k][0]} ${OPS[k][1]}</b><div class="muted">${{add:'Tier 1 • Standard',sub:'Tier 1 • Standard',mul:'Tier 2 • Advanced',div:'Tier 2 • Advanced',sqr:'Tier 3 • Power',cub:'Tier 4 • Holy Grail'}[k]}</div><div class="muted mono">${OPS[k][2]} XP per digit · max ${OPS[k][3]}<br>${ex.map(([e, d]) => `${e}: ${Math.min(OPS[k][3], OPS[k][2] * d)} XP`).join('<br>')}</div></div>`).join('');
  if (!rowsBuilt) {
    let sum = 0, html = '';
    for (let l = 1; l <= 1000; l++) {
      const t = tierOf(l);
      html += `<tr id="row${l}"><td style="color:${t[2]}">[${l}]</td><td>${t[1]}</td><td>${l === 1000 ? 'MAX' : fmt(xpReq(l)) + ' XP'}</td><td>${fmt(sum)} XP</td></tr>`;
      sum += xpReq(l);
    }
    $('rows').innerHTML = html; rowsBuilt = true;
  }
  all('tr.me').forEach(x => x.classList.remove('me'));
  $('row' + s.level).classList.add('me');
  show('levels');
}

$('ops').innerHTML = ['mul','add','sub','div','sqr','cub'].map(k => [k, OPS[k]]).map(([k, o]) => `<button type="button" class="op ${active.has(k) ? 'on' : ''}" data-op="${k}" aria-pressed="${active.has(k)}"><b>${o[0]}</b>${o[1]}</button>`).join('');
all('[data-op]').forEach(b => b.onclick = () => {
  const k = b.dataset.op;
  if (active.has(k) && active.size === 1) return toast('At least one operation must remain active.');
  active.has(k) ? active.delete(k) : active.add(k);
  b.classList.toggle('on', active.has(k)); b.setAttribute('aria-pressed', active.has(k));
});
all('[data-preset]').forEach(b => b.onclick = () => b.dataset.preset.split(',').forEach((v, i) => $(Object.keys(LIMITS)[i]).value = v));
all('[data-mode]').forEach(b => b.onclick = () => {
  mode = b.dataset.mode;
  all('[data-mode]').forEach(x => x.classList.toggle('on', x === b));
  $('timeWrap').classList.toggle('hidden', mode !== 'timed');
});
Object.keys(LIMITS).forEach(k => $(k).onchange = () => readField(k));
$('qEnabled').onchange = () => $('qCount').disabled = !$('qEnabled').checked;
$('startBtn').onclick = $('againBtn').onclick = start;
$('finishBtn').onclick = () => finish('Finished early.');
$('exitBtn').onclick = () => { stop(); show('setup'); };
$('backBtn').onclick = $('closeLevels').onclick = () => show('setup');
$('openLevels').onclick = $('levelWidget').onclick = openLevels;
$('answer').oninput = onInput;
$('skipBtn').onclick = skip;
$('focusBtn').onclick = () => $('answer').focus();
document.addEventListener('keydown', e => { if (e.key === 'Escape' && run) { e.preventDefault(); skip(); } });
$('jump').oninput = () => $('row' + Math.min(1000, Math.max(1, parseInt($('jump').value, 10) || 1))).scrollIntoView({ block: 'nearest' });
const soundIcon = () => $('soundBtn').textContent = sound ? 'Sound on' : 'Sound off';
$('soundBtn').onclick = () => { sound = !sound; store.set('quickmath_sound_pref', sound); soundIcon(); };
$('themeBtn').onclick = () => {
  const t = document.documentElement.dataset.theme === 'dark' ? 'light' : 'dark';
  document.documentElement.dataset.theme = t; store.set('quickmath_theme_pref', t);
};
document.documentElement.dataset.theme = store.get('quickmath_theme_pref') || (matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');
soundIcon(); updateLevel();
let me = null, registering = false, searchSeq = 0, searchTimer;
function signedIn(user) {
  me = user; total = user.xp; updateLevel(); setWallet(user.coins);
  $('meBtn').innerHTML = nameTag(user);
  ['bellBtn', 'wallet', 'meBtn', 'playersBtn', 'logoutBtn', 'levelWidget'].forEach(i => $(i).classList.remove('hidden'));
  $('authForm').reset(); show('setup'); route(); poll();
}
function signedOut() {
  stop(); me = null; total = 0; view = null; draft = null; $('bellPanel').classList.add('hidden'); $('bellCount').textContent = '';
  ['bellBtn', 'wallet', 'meBtn', 'playersBtn', 'logoutBtn', 'levelWidget'].forEach(i => $(i).classList.add('hidden'));
  $('profilePage').innerHTML = ''; $('results').innerHTML = ''; $('search').value = '';
  if (registering) $('authSwitch').click();
  $('authError').textContent = '';
  show('auth');
}
$('authSwitch').onclick = () => {
  registering = !registering;
  $('authTitle').textContent = $('authSubmit').textContent = registering ? 'Create account' : 'Log in';
  $('authSwitch').textContent = registering ? 'I have an account' : 'Create an account';
  $('password').autocomplete = registering ? 'new-password' : 'current-password';
  $('rules').hidden = !registering; $('authError').textContent = '';
};
$('authForm').onsubmit = async e => {
  e.preventDefault(); $('authError').textContent = '';
  try {
    const res = await engine.call(registering ? 'register' : 'login', { nametag: $('nametag').value, password: $('password').value });
    signedIn(res.user);
  } catch (err) { $('authError').textContent = err.message; }
};
$('logoutBtn').onclick = async () => {
  try { await engine.call('logout'); signedOut(); } catch (e) { toast(e.message); }
};
async function search() {
  const seq = ++searchSeq;
  try {
    const { users, shop } = await engine.call('search', { term: $('search').value });
    if (seq !== searchSeq) return;
    $('results').innerHTML = users.map(u => {
      const s = levelState(u.xp);
      return `<button type="button" data-name="${u.nametag}">${avatar(u, shop, 'small')}${nameTag(u)}<br><span class="muted">${s.tier[1]}</span></button>`;
    }).join('') || '<span class="muted">No players found.</span>';
  } catch (e) { toast(e.message); }
}
function setWallet(coins) { me.coins = coins; $('wallet').textContent = `${fmt(coins)} coins`; }
const esc = t => String(t).replace(/[&<>"']/g, c => `&#${c.charCodeAt(0)};`);
const FONTS = { grotesk: ['Space Grotesk', "'Space Grotesk',sans-serif"], mono: ['Mono', "'JetBrains Mono',monospace"], serif: ['Serif', 'Georgia,serif'],
  rounded: ['Rounded', "'Trebuchet MS',Verdana,sans-serif"], impact: ['Impact', "Impact,'Arial Black',sans-serif"], comic: ['Comic', "'Comic Sans MS','Comic Neue',cursive"] };
const TITLES = { about: 'About', texts: 'Text boxes', stats: 'Statistics', times: 'Answer times', achievements: 'Achievements' };
function nameTag(p) {
  const s = levelState(p.xp);
  return `<b style="color:${s.tier[2]}">${p.nametag} [${s.level}]</b>`;
}
function avatar(p, shop, size = '') {
  const it = shop[p.avatar];
  return `<div class="avatar ${size} ${Number(p.online) ? 'on' : ''}" title="${Number(p.online) ? 'Active now' : 'Not active'}" ${it ? `style="background:${it[3]}"` : ''}>${it ? it[4] : p.nametag[0].toUpperCase()}</div>`;
}
let view = null, tab = 'profile', draft = null, frame = 0;
async function viewProfile(name) {
  try {
    const d = await engine.call('view', { nametag: name });
    if (location.hash !== '#u=' + name) return;
    if (!view || view.profile.nametag !== d.profile.nametag) { tab = 'profile'; draft = null; }
    if (pendingTab) { tab = pendingTab; pendingTab = null; }
    view = d; setWallet(d.coins); renderProfile(); show('profilePage');
  } catch (e) { toast(e.message); }
}
const itemName = i => view.shop[i][1] + (view.shop[i][0] === 'bg' ? ' background' : ' avatar');

function panelHtml(L) {
  const { profile: p, shop } = view, s = levelState(p.xp);
  const sections = {
    about: L.about ? `<p class="pre">${esc(L.about)}</p>` : '',
    texts: L.blocks.filter(b => b.title || b.body).map(b => `<div class="box section"><b>${esc(b.title)}</b><p class="pre">${esc(b.body)}</p></div>`).join(''),
    stats: `<p class="mono">${fmt(p.xp)} total XP · ${fmt(p.solved)} solved · best streak ${fmt(p.best_streak)}</p><p class="muted">Joined ${new Date(p.created * 1000).toLocaleDateString()}</p>`,
    times: `<div class="grid">${Object.keys(OPS).map(k => { const t = p.times.find(x => x.op === k);
      return `<div class="box"><b>${OPS[k][1]}</b><p class="mono">${t ? `avg ${fmtMs(t.total_ms / t.n)}<br>best ${fmtMs(Number(t.best_ms))}` : '--<br>--'}</p></div>`; }).join('')}</div>`,
    achievements: `<div class="grid">${[1, 2, 3, 4].map(() => '<div class="box" style="text-align:center;opacity:.55"><b>?</b><p class="muted">Coming soon</p></div>').join('')}</div>`
  };
  return `<article class="card steam" style="--accent:${L.accent};color:${L.textColor};background:rgba(15,18,32,${L.opacity / 100});font-family:${FONTS[L.font][1].replace(/"/g, "'")};font-size:${L.size}px;text-align:${L.align}">
    <div class="row" style="gap:20px">${avatar(p, shop)}<div style="text-align:left"><h2 style="color:${s.tier[2]}">${p.nametag} [${s.level}]</h2><b>${s.tier[1]}</b>${p.is_admin ? ' <span class="pill" style="display:inline-block;padding:1px 8px">Admin</span>' : ''}<div class="muted">${p.online ? 'Active now' : 'Not active'}</div></div></div>
    <div class="bar" style="margin:18px 0"><i style="width:${s.pct}%"></i></div>
    ${L.order.filter(k => !L.hidden.includes(k) && sections[k]).map(k => `${k === 'texts' ? '' : `<h3>${TITLES[k]}</h3>`}${sections[k]}`).join('')}</article>`;
}

function inventoryHtml() {
  const { profile: p, shop, self } = view;
  return `<div class="card section"><h2>${p.nametag}'s inventory</h2><div class="grid section">${p.items.filter(i => shop[i]).map(id => {
    const it = shop[id], on = p[it[0]] === id;
    const look = it[0] === 'bg' ? `<div class="swatch" style="background:${it[3]}"></div>` : `<div class="avatar small" style="background:${it[3]}">${it[4]}</div>`;
    return `<div class="box" style="text-align:center">${look}<b>${itemName(id)}</b><p class="muted">Value ${fmt(it[2])} coins</p>
      ${self ? `<button type="button" data-equip="${id}" ${on ? 'disabled' : ''}>${on ? 'Equipped' : 'Equip'}</button>` : ''}</div>`;
  }).join('') || '<p class="muted">No items.</p>'}</div></div>`;
}

function commentsHtml() {
  const { comments, self, admin } = view;
  return `<div class="card section" style="max-width:860px;margin-left:auto;margin-right:auto"><h2>Comments</h2>
    <form id="commentForm" class="editor section"><textarea name="body" maxlength="300" required placeholder="Write a comment" aria-label="Comment"></textarea><p class="section"><button>Post comment</button></p></form>
    ${comments.map(c => `<div class="box section" style="overflow-wrap:anywhere"><div class="row between">${nameTag(c)}<span class="muted">${new Date(c.at * 1000).toLocaleString()}</span></div>
      <p class="pre">${esc(c.body)}</p>${self || admin ? `<button type="button" data-delete="${c.id}">Delete</button>` : ''}</div>`).join('')}</div>`;
}

function shopHtml() {
  const { profile: p, shop } = view;
  const preview = it => it[0] === 'bg' ? `<div class="swatch" style="background:${it[3]}"></div>` : `<div class="avatar small" style="background:${it[3]}">${it[4]}</div>`;
  let html = `<div class="row between"><h2>Backgrounds and avatars</h2><div class="row"><button type="button" data-equip="bg">Default background</button><button type="button" data-equip="avatar">Default avatar</button></div></div>`;
  for (const [type, title] of [['bg', 'Backgrounds'], ['avatar', 'Avatars']]) {
    html += `<h3>${title}</h3><div class="grid">` + Object.entries(shop).filter(([, it]) => it[0] === type).map(([id, it]) => {
      const has = p.items.includes(id), on = p[type] === id;
      return `<div class="box" style="text-align:center">${preview(it)}<b>${it[1]}</b><p class="muted">${fmt(it[2])} coins</p>
        <button type="button" ${has ? `data-equip="${id}"` : `data-buy="${id}"`} ${on || (!has && view.coins < it[2]) ? 'disabled' : ''}>${on ? 'Equipped' : has ? 'Equip' : 'Buy'}</button></div>`;
    }).join('') + '</div>';
  }
  return `<div class="card section">${html}</div>`;
}

function editorHtml() {
  const L = draft;
  const opts = (list, cur) => list.map(([v, t]) => `<option value="${v}" ${v === cur ? 'selected' : ''}>${t}</option>`).join('');
  return `<div class="card section editor"><div class="row between"><h2>Editing your profile</h2><div class="row"><button type="button" data-edit="save">Save</button><button type="button" data-edit="cancel">Close without saving</button></div></div>
    <div class="grid section"><label>Font<select data-f="font">${opts(Object.entries(FONTS).map(([k, v]) => [k, v[0]]), L.font)}</select></label>
      <label>Alignment<select data-f="align">${opts([['left', 'Left'], ['center', 'Center'], ['right', 'Right']], L.align)}</select></label>
      <label>Text size<input type="range" min="12" max="22" data-f="size" value="${L.size}"></label>
      <label>Panel opacity<input type="range" min="40" max="100" data-f="opacity" value="${L.opacity}"></label>
      <label>Accent color<input type="color" data-f="accent" value="${L.accent}"></label>
      <label>Text color<input type="color" data-f="textColor" value="${L.textColor}"></label></div>
    <label class="section" style="display:block">About you<textarea maxlength="600" data-f="about">${esc(L.about)}</textarea></label>
    <h3>Text boxes (up to 6)</h3>${L.blocks.map((b, i) => `<div class="box section"><input type="text" maxlength="40" placeholder="Title" data-block="${i}" data-k="title" value="${esc(b.title)}">
      <textarea class="section" maxlength="600" placeholder="Text" data-block="${i}" data-k="body">${esc(b.body)}</textarea><button type="button" data-edit="remove" data-i="${i}">Remove box</button></div>`).join('')}
    <p class="section"><button type="button" data-edit="add" ${L.blocks.length >= 6 ? 'disabled' : ''}>Add text box</button></p>
    <h3>Sections: show, hide and reorder</h3>${L.order.map((k, i) => `<div class="row between box section"><label><input type="checkbox" data-section="${k}" ${L.hidden.includes(k) ? '' : 'checked'}> ${TITLES[k]}</label>
      <span class="row"><button type="button" data-edit="up" data-i="${i}" ${i ? '' : 'disabled'}>Up</button><button type="button" data-edit="down" data-i="${i}" ${i < L.order.length - 1 ? '' : 'disabled'}>Down</button></span></div>`).join('')}</div>${shopHtml()}`;
}

function tradeHtml() {
  const { profile: p, shop, mine, ledger, trades } = view;
  const bundle = (ids, coins) => [...ids.map(itemName), ...(coins ? [`${fmt(coins)} coins`] : [])].join(', ') || 'nothing';
  if (view.self) return `<div class="card section"><h2>Trade offers</h2>${trades.map(t => `<div class="box section"><b>${t.incoming ? 'From ' + t.from : 'To ' + t.to}</b>
      <p>${t.incoming ? 'You get' : 'You give'}: ${bundle(t.give_items, t.give_coins)}</p><p>${t.incoming ? 'You give' : 'You get'}: ${bundle(t.want_items, t.want_coins)}</p>
      <p class="row section">${t.incoming ? `<button data-trade="${t.id}" data-do="accept">Accept</button><button data-trade="${t.id}" data-do="decline">Decline</button>` : `<button data-trade="${t.id}" data-do="cancel">Cancel offer</button>`}</p></div>`).join('') || '<p class="muted">No open offers.</p>'}</div>
    <div class="card section"><h2>Wallet: ${fmt(view.coins)} coins</h2><p class="muted">Per answer: + and − 1, × and ÷ 2, squares 4, cubes 8</p>
      ${ledger.map(l => `<div class="row between mono muted"><span>${l.note}</span><span>${l.amount > 0 ? '+' : ''}${fmt(l.amount)}</span></div>`).join('') || '<p class="muted">No purchases or trades yet.</p>'}</div>`;
  const boxes = (ids, other, key) => ids.filter(i => !other.includes(i)).map(i => `<label style="display:block"><input type="checkbox" name="${key}" value="${i}"> ${itemName(i)}</label>`).join('') || '<p class="muted">No tradable items</p>';
  return `<form class="card section" id="offerForm"><h2>Offer a trade</h2><p class="muted">You have ${fmt(view.coins)} coins. ${p.nametag} must accept before anything moves.</p>
    <div class="two section"><div class="box"><b>You give</b>${boxes(mine, p.items, 'give_items')}<label>Coins<input type="number" name="give_coins" min="0" step="1" value="0"></label></div>
    <div class="box"><b>You get</b>${boxes(p.items, mine, 'want_items')}<label>Coins<input type="number" name="want_coins" min="0" step="1" value="0"></label></div></div>
    <p class="section"><button class="primary">Send offer</button></p></form>`;
}

function adminHtml() {
  const p = view.profile;
  return `<div class="card section"><h2>Admin tools</h2>${p.banned ? '<p style="color:var(--bad)">This player is banned.</p>' : ''}
    <div class="two section">${[['xp', 'Total XP', p.xp], ['coins', 'Coins', view.wallet]].map(([k, label, v]) => `<div class="box"><label>${label}<input type="number" min="0" max="1000000000" id="admin_${k}" value="${v}"></label>
      <button type="button" class="section" data-admin="${k}">Set ${label}</button></div>`).join('')}</div>
    ${p.is_admin ? '' : `<p class="section"><button type="button" data-admin="${p.banned ? 'unban' : 'ban'}">${p.banned ? 'Unban player' : 'Ban player'}</button></p>`}</div>`;
}

function renderProfile() {
  const { profile: p, shop, self } = view;
  const wall = $('wall');
  wall.style.background = shop[p.bg] ? shop[p.bg][3] : 'linear-gradient(160deg,#1b2838,#0b0f19)';
  wall.classList.remove('hidden');
  const tabs = [['profile', 'Profile'], ['inventory', 'Inventory'], ['trade', self ? 'Trades and wallet' : 'Trade'], ...(view.admin ? [['admin', 'Admin']] : [])];
  const nav = `<div class="row card" style="padding:12px;justify-content:center"><button data-nav="players">All players</button><button data-nav="setup">Back to Setup</button>
    ${tabs.map(([k, t]) => `<button data-tab="${k}" class="${tab === k ? 'on' : ''}">${t}</button>`).join('')}
    ${self && !draft ? '<button data-edit="start">Edit profile</button>' : ''}</div>`;
  const body = tab === 'inventory' ? inventoryHtml() : tab === 'trade' ? tradeHtml() : tab === 'admin' ? adminHtml()
    : `<div id="preview">${panelHtml(draft || p.layout)}</div>${draft ? editorHtml() : commentsHtml()}`;
  $('profilePage').innerHTML = nav + body;
}
async function act(action, body, done) {
  try {
    await engine.call(action, body); if (done) toast(done);
    const { user } = await engine.call('me');
    if (user) { total = user.xp; setWallet(user.coins); updateLevel(); $('meBtn').innerHTML = nameTag(user); }
  } catch (e) { toast(e.message); }
  if (me) viewProfile(view.profile.nametag);
}
async function editAction(what, i) {
  if (what === 'start') { draft = JSON.parse(JSON.stringify(view.profile.layout)); tab = 'profile'; }
  if (what === 'cancel') draft = null;
  if (what === 'add') draft.blocks.push({ title: '', body: '' });
  if (what === 'remove') draft.blocks.splice(i, 1);
  if (what === 'up' || what === 'down') { const j = what === 'up' ? i - 1 : i + 1; [draft.order[i], draft.order[j]] = [draft.order[j], draft.order[i]]; }
  if (what === 'save') {
    try { await engine.call('save_profile', { layout: draft }); } catch (e) { return toast(e.message); }
    draft = null; toast('Profile saved.'); return viewProfile(me.nametag);
  }
  renderProfile();
}
$('profilePage').oninput = e => {
  const t = e.target, d = t.dataset;
  if (!draft) return;
  if (d.f) draft[d.f] = t.type === 'range' ? Number(t.value) : t.value;
  else if (d.block) draft.blocks[d.block][d.k] = t.value;
  else if (d.section) draft.hidden = t.checked ? draft.hidden.filter(k => k !== d.section) : [...draft.hidden, d.section];
  else return;
  // only the preview, so typing keeps focus; at most one redraw per frame
  cancelAnimationFrame(frame);
  frame = requestAnimationFrame(() => { if (draft && $('preview')) $('preview').innerHTML = panelHtml(draft); });
};
$('profilePage').onclick = e => {
  const b = e.target.closest('button');
  if (!b) return;
  const d = b.dataset;
  if (d.nav) { draft = null; leaveProfile(); return d.nav === 'players' ? openPlayers() : show('setup'); }
  if (d.tab) { tab = d.tab; return renderProfile(); }
  if (d.edit) return editAction(d.edit, Number(d.i));
  if (d.admin && confirm(`Apply "${d.admin}" to ${view.profile.nametag}?`)) {
    const input = $('admin_' + d.admin);
    act('admin', { nametag: view.profile.nametag, do: d.admin, value: input ? Number(input.value) : null }, 'Done.');
  }
  if (d.buy && confirm(`Buy ${view.shop[d.buy][1]} for ${fmt(view.shop[d.buy][2])} coins?`)) act('buy', { item: d.buy });
  if (d.delete && confirm('Delete this comment?')) act('delete_comment', { id: +d.delete });
  if (d.equip) act('equip', { item: d.equip });
  if (d.trade && (d.do !== 'accept' || confirm('Accept this trade?'))) act('trade', { id: +d.trade, do: d.do });
};
$('profilePage').onsubmit = async e => {
  e.preventDefault();
  if (e.target.id === 'commentForm') {
    const button = e.target.querySelector('button');
    button.disabled = true;
    try { await engine.call('comment', { nametag: view.profile.nametag, body: e.target.elements.body.value }); }
    catch (err) { button.disabled = false; return toast(err.message); } // keeps what was typed
    return viewProfile(view.profile.nametag);
  }
  const f = new FormData(e.target);
  act('offer', { to: view.profile.nametag, give_items: f.getAll('give_items'), want_items: f.getAll('want_items'),
    give_coins: Number(f.get('give_coins')), want_coins: Number(f.get('want_coins')) }, 'Offer sent.');
};
async function poll() {
  if (!me || document.hidden) return;
  try {
    const r = await engine.call('me');
    if (!r.user) return signedOut();
    $('bellCount').textContent = r.unread || '';
    if (!run) setWallet(r.user.coins);
  } catch {}
}
setInterval(poll, 20000);
document.addEventListener('visibilitychange', poll);
$('bellBtn').onclick = async () => {
  const panel = $('bellPanel');
  if (!panel.classList.contains('hidden')) return panel.classList.add('hidden');
  try {
    const { list } = await engine.call('notifications');
    panel.innerHTML = '<b>Notifications</b>' + (list.map(n => `<div class="box section">${Number(n.seen) ? '' : '<b>New</b> '}${esc(n.text)}<div class="muted">${new Date(n.at * 1000).toLocaleString()}</div></div>`).join('') || '<p class="muted">Nothing yet.</p>')
      + '<p class="section"><button type="button" id="goTrades">Open my trades</button></p>';
    panel.classList.remove('hidden'); $('bellCount').textContent = '';
    $('goTrades').onclick = () => {
      panel.classList.add('hidden');
      if (run) return toast('Exit or finish the current session first.');
      view = view && view.self ? view : null; draft = null;
      if (view) { tab = 'trade'; viewProfile(me.nametag); if (location.hash !== '#u=' + me.nametag) openProfile(me.nametag); }
      else { pendingTab = 'trade'; openProfile(me.nametag); }
    };
  } catch (e) { toast(e.message); }
};
let pendingTab = null;
function leaveProfile() { history.replaceState(null, '', location.pathname + location.search); }
function openProfile(name) {
  if (run) return toast('Exit or finish the current session first.');
  if (location.hash === '#u=' + name) viewProfile(name); else location.hash = 'u=' + name;
}
function route() {
  const m = location.hash.match(/^#u=([A-Za-z0-9_]{3,20})$/);
  if (me && m && !run) viewProfile(m[1]);
}
window.onhashchange = route;
function openPlayers() {
  if (run) return toast('Exit or finish the current session first.');
  leaveProfile(); show('players'); search();
}
$('playersBtn').onclick = () => openPlayers();
$('meBtn').onclick = () => openProfile(me.nametag);
$('closePlayers').onclick = () => show('setup');
$('search').oninput = () => { clearTimeout(searchTimer); searchTimer = setTimeout(search, 250); };
$('results').onclick = e => { const b = e.target.closest('[data-name]'); if (b) openProfile(b.dataset.name); };
$('levelWidget').classList.add('hidden');
engine.call('me').then(r => r.user ? signedIn(r.user) : signedOut()).catch(e => { signedOut(); toast(e.message); });
</script>
</body>
</html> 