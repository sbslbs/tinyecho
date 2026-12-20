<?php
declare(strict_types=1);
define('TE', 1);
require __DIR__ . '/lib.php';

ini_set('display_errors', '0');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store');

$s = load_state();
$setup = $s['auth']['hash'] === '';
$self = base_path() . 'admin.php';

function go(string $q = '', string $flash = '', bool $err = false): never {
    if ($flash !== '') setcookie('te_flash', ($err ? '!' : '') . $flash, ['path' => base_path(), 'httponly' => true, 'samesite' => 'Lax', 'secure' => is_https()]);
    header('Location: ' . base_path() . 'admin.php' . ($q !== '' ? '?' . $q : ''));
    exit;
}

function json_out(array $d, int $code = 200): never {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/* ---------- login ---------- */
if (isset($_GET['logout'])) {
    setcookie('te_auth', '', ['expires' => 1, 'path' => base_path(), 'secure' => is_https(), 'httponly' => true, 'samesite' => 'Lax']);
    go();
}
$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['pw']) && !authed($s)) {
    $pw = (string)$_POST['pw'];
    if ($setup) {
        if (mb_strlen($pw) < 8) $err = 'Use at least 8 characters.';
        else {
            mutate(function (array &$s) use ($pw) { if ($s['auth']['hash'] !== '') return; $s['auth']['hash'] = password_hash($pw, PASSWORD_DEFAULT); issue_token($s); });
            ensure_media();
            go();
        }
    } elseif (time() < (int)$s['auth']['lockUntil']) {
        $err = 'Too many wrong passwords. Try again in ' . max(1, (int)ceil(((int)$s['auth']['lockUntil'] - time()) / 60)) . ' min.';
    } elseif (password_verify($pw, $s['auth']['hash'])) {
        mutate(function (array &$s) { $s['auth']['fails'] = 0; issue_token($s); });
        go();
    } else {
        sleep(2);
        $locked = mutate(function (array &$s) {   // 8 wrong passwords in a row lock the login for 15 minutes
            $s['auth']['fails'] = (int)$s['auth']['fails'] + 1;
            if ($s['auth']['fails'] < 8) return false;
            $s['auth']['fails'] = 0; $s['auth']['lockUntil'] = time() + 900; return true;
        });
        $err = $locked ? 'Too many wrong passwords. Try again in 15 min.' : 'Wrong password.';
    }
}
$in = !$setup && authed($s);

if (!$in) {
    if (($_GET['a'] ?? '') !== '') json_out(['error' => 'Please sign in again.'], 401);
    head('tinyecho');
    echo '<main class="login"><form method="post">' . wordmark() . '<p class="muted">'
        . ($setup ? 'Choose a password for your podcast admin. You only need it once per device.' : 'Small, self-hosted podcast publishing.') . '</p>'
        . '<input type="password" name="pw" autocomplete="' . ($setup ? 'new-password' : 'current-password') . '" placeholder="Password" required autofocus>'
        . ($err ? '<p class="err">' . h($err) . '</p>' : '')
        . '<button class="primary">' . ($setup ? 'Set password' : 'Enter') . '</button></form></main>';
    foot();
    exit;
}
cleanup_retired($s);
if (($_GET['a'] ?? '') === '' && $_SERVER['REQUEST_METHOD'] === 'GET') { try { ping_due($s); } catch (Throwable) {} }   // scheduled episodes that went live since the last visit

/* ---------- chunked audio upload (JSON) ---------- */
if (($_GET['a'] ?? '') === 'chunk') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !csrf_ok($_SERVER['HTTP_X_CSRF'] ?? null)) json_out(['error' => 'Please reload the page and try again.'], 403);
    @set_time_limit(120);
    try {
        $r = receive_chunk((string)($_SERVER['HTTP_X_UPLOAD_ID'] ?? ''), (int)($_SERVER['HTTP_X_CHUNK_INDEX'] ?? -1), (int)($_SERVER['HTTP_X_CHUNK_TOTAL'] ?? 0), (string)file_get_contents('php://input'));
        json_out($r ? ['done' => true] + $r : ['done' => false]);
    } catch (Throwable $e) {
        json_out(['error' => $e->getMessage()], 400);
    }
}

/* ---------- form actions ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_ok($_POST['csrf'] ?? null)) go('', 'That form was open too long. Please try again.', true);
    $act = (string)($_POST['act'] ?? '');
    try {
        switch ($act) {
            case 'show': save_show_form($s); break;
            case 'show-delete':
                $id = (string)$_POST['id'];
                $sh = $s['shows'][$id] ?? throw new RuntimeException('Show not found.');
                if (show_episodes($s, $id, false)) throw new RuntimeException('Delete its episodes first.');
                mutate(function (array &$s) use ($id) { unset($s['shows'][$id]); });
                if (is_dir(MEDIA_DIR . '/' . $id)) rrmdir(MEDIA_DIR . '/' . $id);
                go('', 'Show deleted.');
            case 'episode': save_episode_form($s); break;
            case 'episode-delete':
                $id = (string)$_POST['id'];
                $e = $s['episodes'][$id] ?? throw new RuntimeException('Episode not found.');
                mutate(function (array &$s) use ($id) { unset($s['episodes'][$id]); });
                $esh = $s['shows'][$e['show']];
                if (is_array($e['audio'])) delete_media($esh, $e['audio']['file']);
                if ($e['image'] !== '') delete_media($esh, $e['image']);
                if (is_array($e['transcript'])) delete_media($esh, $e['transcript']['file']);
                go('p=show&id=' . $e['show'], 'Episode deleted.');
            case 'settings':
                $tz = str_clean($_POST['timezone'] ?? '', 64);
                if ($tz !== '' && !in_array($tz, timezone_identifiers_list(), true)) throw new RuntimeException('Unknown timezone. Use a name like Europe/Lisbon.');
                $icon = $s['settings']['siteIcon']; $oldIcon = ''; $warn = '';
                if (($_FILES['siteIcon']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) { $oldIcon = $icon; [$icon, $warn] = save_cover($_FILES['siteIcon'], ['id' => '_site'], 'icon'); }
                elseif (!empty($_POST['siteIconRemove'])) { $oldIcon = $icon; $icon = ''; }
                mutate(function (array &$s) use ($tz, $icon) {
                    $s['settings']['siteIcon'] = $icon;
                    $s['settings']['siteDescription'] = str_clean($_POST['siteDescription'] ?? '', 1000);
                    $s['settings']['siteTitle'] = str_clean($_POST['siteTitle'] ?? '', 80);
                    $s['settings']['listShows'] = !empty($_POST['listShows']);
                    $s['settings']['timezone'] = $tz;
                });
                if ($oldIcon !== '') delete_media(['id' => '_site'], $oldIcon);
                go('p=settings', $warn !== '' ? 'Saved. ' . $warn : 'Saved.', $warn !== '');
            case 'password':
                if (!password_verify((string)($_POST['old'] ?? ''), $s['auth']['hash'])) throw new RuntimeException('Your current password is not right.');
                $new = (string)($_POST['new'] ?? '');
                if (mb_strlen($new) < 8) throw new RuntimeException('Use at least 8 characters.');
                mutate(function (array &$s) use ($new) { $s['auth']['hash'] = password_hash($new, PASSWORD_DEFAULT); $s['auth']['tokens'] = []; issue_token($s); });
                go('p=settings', 'Password changed. Other devices need to sign in again.');
            case 'updates':
                mutate(function (array &$s) {
                    $s['settings']['updateRepo'] = str_clean($_POST['updateRepo'] ?? '', 120);
                    $s['settings']['autoUpdate'] = !empty($_POST['autoUpdate']);
                    $tok = trim((string)($_POST['gh'] ?? ''));
                    if (!empty($_POST['ghClear'])) $s['secrets']['gh'] = ''; elseif ($tok !== '') $s['secrets']['gh'] = str_clean($tok, 200);
                    $s['update']['checkedAt'] = 0;
                });
                go('p=settings#updates', 'Saved.');
            case 'check-update':
                $info = check_update($s);
                mutate(function (array &$x) use ($info) { $x['update']['checkedAt'] = time(); $x['update']['latest'] = $info; });
                go('p=settings#updates', $info['newer'] ? 'Version ' . $info['version'] . ' is available.' : 'You have the newest version.');
            case 'install-update':
                @set_time_limit(300);
                $res = install_update($s);
                mutate(function (array &$x) use ($res) { $x['update']['log'][] = ['from' => $res['from'], 'to' => $res['to'], 'at' => time(), 'how' => 'manual']; $x['update']['log'] = array_slice($x['update']['log'], -20); if (is_array($x['update']['latest'])) $x['update']['latest']['newer'] = false; });
                go('p=settings#updates', 'Updated to ' . $res['to'] . '.');
            case 'restore':
                $res = restore_backup((string)($_POST['name'] ?? ''));
                mutate(function (array &$x) use ($res) { $x['update']['log'][] = ['from' => $res['from'], 'to' => $res['to'], 'at' => time(), 'how' => 'restore']; $x['update']['cleaned'] = ''; });
                go('p=settings#backups', 'Went back to ' . $res['to'] . '.');
            case 'person': save_person_form($s); break;
            case 'person-delete':
                $sh = $s['shows'][(string)($_POST['show'] ?? '')] ?? throw new RuntimeException('Show not found.');
                $pid = (string)($_POST['id'] ?? '');
                $old = person_by_id($sh, $pid) ?? throw new RuntimeException('Person not found.');
                mutate(function (array &$s) use ($sh, $pid) {
                    $s['shows'][$sh['id']]['people'] = array_values(array_filter($s['shows'][$sh['id']]['people'], fn($p) => $p['id'] !== $pid));
                    foreach ($s['episodes'] as &$e) if ($e['show'] === $sh['id']) $e['people'] = array_values(array_diff((array)$e['people'], [$pid]));
                    unset($e);
                });
                if ($old['img'] !== '') delete_media($sh, $old['img']);
                go('p=show&id=' . $sh['id'] . '#people', 'Removed ' . $old['name'] . '.');
            case 'geo-update':
                require_once __DIR__ . '/geo.php';
                try { $month = geo_update(); } catch (Throwable $e) { mutate(function (array &$x) use ($e) { $x['geo']['error'] = $e->getMessage(); }); throw $e; }
                mutate(function (array &$x) use ($month) { $x['geo'] = ['month' => $month, 'at' => time(), 'error' => '']; });
                go('p=stats#places', 'Location database installed. New downloads now show where listeners are.');
            case 'geo-remove':
                require_once __DIR__ . '/geo.php';
                geo_remove();
                mutate(function (array &$x) { $x['geo'] = ['month' => '', 'at' => 0, 'error' => '']; });
                go('p=stats#places', 'Location database removed. Countries already counted stay in the stats.');
            case 'backup-delete':
                delete_backup((string)($_POST['name'] ?? ''));
                go('p=settings#backups', 'Backup deleted.');
        }
        go();
    } catch (Throwable $e) {
        $back = (string)($_POST['back'] ?? '');
        go(preg_match('/^[\w=&#-]*$/', $back) ? $back : '', $e->getMessage(), true);
    }
}

function save_show_form(array $s): never {
    $id = (string)($_POST['id'] ?? '');
    $isNew = $id === '';
    $sh = $isNew ? show_defaults() : ($s['shows'][$id] ?? throw new RuntimeException('Show not found.'));
    $slug = strtolower(str_clean($_POST['slug'] ?? '', 60));
    if (!valid_slug($slug)) throw new RuntimeException('The short name may use a–z, 0–9 and dashes (and can\'t be a reserved word like "admin").');
    foreach ($s['shows'] as $o) if ($o['slug'] === $slug && $o['id'] !== $id) throw new RuntimeException('Another show already uses that short name.');
    $email = str_clean($_POST['ownerEmail'] ?? '', 120);
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('The owner email doesn\'t look right.');
    $lang = str_clean($_POST['language'] ?? 'en', 12);
    if (!preg_match('/^[a-z]{2,3}(-[A-Za-z]{2,4})?$/', $lang)) throw new RuntimeException('Pick a language from the list.');
    $funding = [];
    foreach ([1, 2] as $i) { $u = clean_url($_POST["fundUrl$i"] ?? ''); if ($u !== '') $funding[] = ['url' => $u, 'label' => str_clean($_POST["fundLabel$i"] ?? '', 60)]; }
    [$cat, $sub] = split_category((string)($_POST['category'] ?? ''));
    $more = [];
    foreach ([(string)($_POST['category2'] ?? ''), (string)($_POST['category3'] ?? '')] as $c) {
        if ($c === '') continue;
        [$c1, $c2] = split_category($c);
        $more[] = $c2 !== '' ? "$c1 > $c2" : $c1;
    }
    $custom = !empty($_POST['customColors']);
    $sh = array_merge($sh, [
        'slug' => $slug, 'title' => str_clean($_POST['title'] ?? '', 200), 'author' => str_clean($_POST['author'] ?? '', 200),
        'ownerName' => str_clean($_POST['ownerName'] ?? '', 200), 'ownerEmail' => $email, 'description' => str_clean($_POST['description'] ?? '', 4000),
        'language' => $lang, 'category' => $sub !== '' ? "$cat > $sub" : $cat, 'explicit' => !empty($_POST['explicit']),
        'type' => ($_POST['type'] ?? '') === 'serial' ? 'serial' : 'episodic', 'website' => clean_url($_POST['website'] ?? ''),
        'accent' => clean_color($_POST['accent'] ?? '', '#3D5AFE'), 'categories' => $more,
        'bg' => $custom ? clean_color($_POST['bg'] ?? '', '') : '', 'fg' => $custom ? clean_color($_POST['fg'] ?? '', '') : '',
        'font' => isset(FONTS[$_POST['font'] ?? '']) ? $_POST['font'] : 'sans', 'copyright' => str_clean($_POST['copyright'] ?? '', 200),

        'summary' => str_clean(str_replace("\n", ' ', (string)($_POST['summary'] ?? '')), 170), 'funding' => $funding,
        'hideEmail' => !empty($_POST['hideEmail']),
        'links' => ['apple' => clean_url($_POST['apple'] ?? ''), 'spotify' => clean_url($_POST['spotify'] ?? ''), 'youtube' => clean_url($_POST['youtubeLink'] ?? '')],
    ]);
    if (!empty($_POST['advanced'])) {   // only on the edit page; a new show keeps the defaults (locked, listed)
        $sh = array_merge($sh, ['locked' => !empty($_POST['locked']), 'block' => !empty($_POST['block']), 'complete' => !empty($_POST['complete']),
            'txt' => str_clean($_POST['txt'] ?? '', 500), 'newFeedUrl' => clean_url($_POST['newFeedUrl'] ?? ''), 'redirect' => !empty($_POST['redirect'])]);
    }
    if ($sh['title'] === '') throw new RuntimeException('Give the show a title.');
    if ($isNew) { $sh['id'] = bin2hex(random_bytes(5)); $sh['created'] = time(); }
    if ($sh['guid'] === '') $sh['guid'] = podcast_guid(feed_url($sh));   // fixed from the first feed address on, even if the address changes later
    $warns = []; $old = [];
    foreach (['cover' => 'cover', 'banner' => 'banner', 'icon' => 'icon'] as $field => $kind) {
        if (($_FILES[$field]['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            [$file, $w] = save_cover($_FILES[$field], $sh, $kind);
            if ($w !== '') $warns[] = $w;
            if ($sh[$field] !== '') $old[] = $sh[$field];
            $sh[$field] = $file;
        } elseif ($field !== 'cover' && !empty($_POST[$field . 'Remove']) && $sh[$field] !== '') { $old[] = $sh[$field]; $sh[$field] = ''; }
    }
    mutate(function (array &$s) use ($sh) { $s['shows'][$sh['id']] = $sh; });
    foreach ($old as $f) delete_media($sh, $f);
    if (!$isNew && show_episodes(load_state(), $sh['id'])) ping_and_mark($sh);
    go('p=show&id=' . $sh['id'], $warns ? 'Saved. ' . implode(' ', $warns) : 'Saved.', (bool)$warns);
}

/** Tells WebSub and the Podcast Index that the feed changed. */
function ping_and_mark(array $sh): void {
    @set_time_limit(60);
    ping_feed($sh);
    mutate(function (array &$x) use ($sh) { if (isset($x['shows'][$sh['id']])) $x['shows'][$sh['id']]['pingedAt'] = time(); });
}

function save_person_form(array $s): never {
    $sh = $s['shows'][(string)($_POST['show'] ?? '')] ?? throw new RuntimeException('Show not found.');
    $pid = (string)($_POST['id'] ?? '');
    $p = $pid !== '' ? (person_by_id($sh, $pid) ?? throw new RuntimeException('Person not found.')) : ['id' => bin2hex(random_bytes(4)), 'name' => '', 'role' => 'host', 'img' => '', 'href' => ''];
    $p['name'] = str_clean($_POST['name'] ?? '', 120);
    if ($p['name'] === '') throw new RuntimeException('Enter a name.');
    $p['role'] = isset(PERSON_ROLES[$_POST['role'] ?? '']) ? $_POST['role'] : 'host';
    $p['href'] = clean_url($_POST['href'] ?? '');
    $old = '';
    if (($_FILES['img']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) { [$file] = save_cover($_FILES['img'], $sh, 'person'); $old = $p['img']; $p['img'] = $file; }
    elseif (!empty($_POST['imgRemove'])) { $old = $p['img']; $p['img'] = ''; }
    mutate(function (array &$s) use ($sh, $p) {
        $list = &$s['shows'][$sh['id']]['people'];
        $i = array_search($p['id'], array_column($list, 'id'), true);
        if ($i === false) $list[] = $p; else $list[$i] = $p;
        unset($list);
    });
    if ($old !== '') delete_media($sh, $old);
    go('p=show&id=' . $sh['id'] . '#people', 'Saved ' . $p['name'] . '.');
}

function save_episode_form(array $s): never {
    $id = (string)($_POST['id'] ?? '');
    $isNew = $id === '';
    $e = $isNew ? episode_defaults() : ($s['episodes'][$id] ?? throw new RuntimeException('Episode not found.'));
    $showId = $isNew ? (string)($_POST['show'] ?? '') : $e['show'];
    $sh = $s['shows'][$showId] ?? throw new RuntimeException('Show not found.');
    if ($isNew) { $e['id'] = bin2hex(random_bytes(6)); $e['show'] = $showId; $e['guid'] = uuid4(); $e['created'] = time(); }
    $title = str_clean($_POST['title'] ?? '', 250);
    if ($title === '') throw new RuntimeException('Give the episode a title.');
    $slugIn = trim((string)($_POST['slug'] ?? ''));
    $num = trim((string)($_POST['number'] ?? ''));
    $season = trim((string)($_POST['season'] ?? ''));
    $when = trim((string)($_POST['publishAt'] ?? ''));
    $ts = $when !== '' ? strtotime($when) : time();
    if ($ts === false) throw new RuntimeException('The publish date doesn\'t look right.');
    $e = array_merge($e, [
        'title' => $title, 'description' => str_clean($_POST['description'] ?? '', 20000),
        'slug' => unique_episode_slug($s, $showId, $slugIn !== '' ? $slugIn : $title, $e['id']),
        'number' => ctype_digit($num) ? (int)$num : null, 'season' => ctype_digit($season) ? (int)$season : null,
        'kind' => in_array($_POST['kind'] ?? '', ['full', 'trailer', 'bonus'], true) ? $_POST['kind'] : 'full',
        'explicit' => !empty($_POST['explicit']), 'youtube' => clean_url($_POST['youtube'] ?? ''), 'spotify' => clean_url($_POST['spotify'] ?? ''),
        'status' => ($_POST['status'] ?? '') === 'published' ? 'published' : 'draft', 'publishAt' => (int)$ts, 'updated' => time(),
        'people' => array_values(array_intersect(array_column($sh['people'], 'id'), (array)($_POST['people'] ?? []))),
    ]);
    $old = null;
    $token = (string)($_POST['upload'] ?? '');
    if ($token !== '') {
        $a = claim_upload($token, $sh, $e['slug']);
        $old = is_array($e['audio']) ? $e['audio']['file'] : null;
        $e['audio'] = $a + ['duration' => 0];
    }
    if (is_array($e['audio'])) {
        $d = parse_dur((string)($_POST['duration'] ?? ''));
        if ($d > 0) $e['audio']['duration'] = $d;
    }
    $e['chapters'] = str_clean($_POST['chapters'] ?? '', 10000);
    $olds = $old ? [$old] : [];
    $warn = '';
    if (($_FILES['image']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) { [$file, $warn] = save_cover($_FILES['image'], $sh, 'episode'); if ($e['image'] !== '') $olds[] = $e['image']; $e['image'] = $file; }
    elseif (!empty($_POST['imageRemove']) && $e['image'] !== '') { $olds[] = $e['image']; $e['image'] = ''; }
    if (($_FILES['transcript']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) { $t = save_transcript($_FILES['transcript'], $sh); if (is_array($e['transcript'])) $olds[] = $e['transcript']['file']; $e['transcript'] = $t; }
    elseif (!empty($_POST['transcriptRemove']) && is_array($e['transcript'])) { $olds[] = $e['transcript']['file']; $e['transcript'] = null; }
    if ($e['status'] === 'published' && !is_array($e['audio'])) { $e['status'] = 'draft'; $note = 'Saved as a draft: add the audio file before publishing.'; }
    mutate(function (array &$s) use ($e) { $s['episodes'][$e['id']] = $e; });
    foreach ($olds as $f) delete_media($sh, $f);
    if ($warn !== '') $note = 'Saved. ' . $warn;
    if (is_live($e)) ping_and_mark($sh);
    if (isset($note)) go('p=episode&id=' . $e['id'], $note, true);
    $msg = $e['status'] === 'draft' ? 'Draft saved.' : ((int)$e['publishAt'] > time() ? 'Scheduled for ' . date('j M Y, H:i', (int)$e['publishAt']) . '.' : 'Published. Apps that listen for updates see it within minutes, the rest within a few hours.');
    go('p=show&id=' . $showId, $msg);
}

/* ---------- layout ---------- */

function head(string $title): void {
    $v = fn($f) => base_path() . $f . '?v=' . @filemtime(__DIR__ . '/' . $f);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">'
        . '<meta name="robots" content="noindex"><title>' . h($title) . '</title><link rel="stylesheet" href="' . h($v('assets/admin.css')) . '">'
        . '<link rel="icon" href="' . h($v('assets/icon.svg')) . '" type="image/svg+xml"><link rel="apple-touch-icon" href="' . h($v('assets/icon-180.png')) . '">'
        . '<link rel="manifest" href="' . h($v('assets/admin.webmanifest')) . '"><meta name="theme-color" content="#3D5AFE"><meta name="apple-mobile-web-app-title" content="tinyecho"></head><body>';
}

function foot(): void {
    $v = base_path() . 'assets/admin.js?v=' . @filemtime(__DIR__ . '/assets/admin.js');
    echo '<script src="' . h($v) . '"></script></body></html>';
}

/** The logo: "tiny" in the highlight color, the echo thinning out letter by letter (Roboto Flex outlines, assets/wordmark.svg). */
function wordmark(): string {
    static $svg = null;
    $svg ??= trim((string)@file_get_contents(__DIR__ . '/assets/wordmark.svg'));
    return '<h1 class="wm">' . ($svg !== '' ? $svg : 'tinyecho') . '</h1>';
}

function nav(string $cur): void {
    echo '<header class="bar"><div class="wrap"><a href="' . h(base_path()) . 'admin.php" class="home">' . wordmark() . '</a><nav>';
    foreach (['' => 'Shows', 'stats' => 'Stats', 'settings' => 'Settings'] as $k => $n)
        echo '<a href="admin.php' . ($k ? "?p=$k" : '') . '"' . ($cur === $k ? ' aria-current="page"' : '') . '>' . $n . '</a>';
    echo '</nav></div></header>';
    $f = $GLOBALS['flash'];
    if ($f !== '') {
        $bad = str_starts_with($f, '!');
        echo '<div class="wrap"><p class="flash' . ($bad ? ' bad' : '') . '" role="status">' . h(ltrim($f, '!')) . '</p></div>';
    }
}

function form_open(string $act, string $back = '', bool $files = false): string {
    return '<form method="post" action="admin.php"' . ($files ? ' enctype="multipart/form-data"' : '') . '><input type="hidden" name="csrf" value="' . h(csrf()) . '"><input type="hidden" name="act" value="' . h($act) . '"><input type="hidden" name="back" value="' . h($back) . '">';
}

function field(string $label, string $input, string $hint = ''): string {
    return '<label class="field"><span>' . $label . '</span>' . $input . ($hint !== '' ? '<small>' . $hint . '</small>' : '') . '</label>';
}

function inp(string $name, mixed $val, string $type = 'text', string $extra = ''): string {
    return '<input type="' . $type . '" name="' . $name . '" value="' . h($val) . '"' . $extra . '>';
}

const MD_HINT = 'Blank lines start a new paragraph. Also works: **bold**, *italic*, [link text](https://…), lists starting with - or 1., and ## for a heading.';

function lang_select(string $val): string {
    $list = LANGUAGES;
    if (!isset($list[$val])) $list = [$val => $val] + $list;
    $o = '';
    foreach ($list as $code => $name) $o .= '<option value="' . h($code) . '"' . ($val === $code ? ' selected' : '') . '>' . h($name) . ' (' . h($code) . ')</option>';
    return '<select name="language">' . $o . '</select>';
}

function cat_select(string $name, string $val, bool $optional): string {
    $o = $optional ? '<option value="">None</option>' : '';
    foreach (APPLE_CATEGORIES as $main => $subs) {
        $o .= '<option' . ($val === $main ? ' selected' : '') . '>' . h($main) . '</option>';
        foreach ($subs as $sub) $o .= '<option value="' . h("$main > $sub") . '"' . ($val === "$main > $sub" ? ' selected' : '') . '>&nbsp;&nbsp;' . h("$main › $sub") . '</option>';
    }
    return '<select name="' . $name . '">' . $o . '</select>';
}

function tz_select(string $val): string {
    $o = '<option value="">Server default (' . h(ini_get('date.timezone') ?: 'UTC') . ')</option>';
    $groups = [];
    foreach (timezone_identifiers_list() as $tz) { [$region] = explode('/', $tz, 2); $groups[str_contains($tz, '/') ? $region : 'Other'][] = $tz; }
    foreach ($groups as $g => $list) {
        $o .= '<optgroup label="' . h($g) . '">';
        foreach ($list as $tz) {
            $off = (new DateTime('now', new DateTimeZone($tz)))->format('P');
            $o .= '<option value="' . h($tz) . '"' . ($val === $tz ? ' selected' : '') . '>' . h(str_replace(['_', '/'], [' ', ' / '], $tz)) . ' (UTC' . $off . ')</option>';
        }
        $o .= '</optgroup>';
    }
    return '<select name="timezone">' . $o . '</select>';
}

function share_box(string $label, string $value, string $copy = ''): string {
    return '<div class="feedbox"><span>' . $label . '</span><code>' . h($value) . '</code><button type="button" class="btn small" data-copy="' . h($copy ?: $value) . '">Copy</button></div>';
}

function ep_state(array $e): array {
    if ($e['status'] !== 'published') return ['Draft', 'draft'];
    if ((int)$e['publishAt'] > time()) return ['Scheduled', 'sched'];
    return ['Live', 'live'];
}

/* ---------- pages ---------- */
$p = (string)($_GET['p'] ?? '');
// read the message from the last action once, and clear it before any output (a cookie can't be cleared after that)
$flash = (string)($_COOKIE['te_flash'] ?? '');
if ($flash !== '') setcookie('te_flash', '', ['expires' => 1, 'path' => base_path(), 'httponly' => true, 'samesite' => 'Lax', 'secure' => is_https()]);
head('tinyecho');
nav(in_array($p, ['stats', 'settings'], true) ? $p : '');
echo '<main class="wrap">';

if ($p === '') {
    echo '<div class="row"><h2>Shows</h2><a class="btn primary" href="admin.php?p=show-edit">New show</a></div>';
    if (!$s['shows']) echo '<div class="empty"><p>No shows yet. Start with your first one: a title, a cover and a few details. Episodes come after.</p></div>';
    echo '<ul class="cards">';
    foreach ($s['shows'] as $sh) {
        $all = show_episodes($s, $sh['id'], false);
        $live = count(array_filter($all, 'is_live'));
        echo '<li><a href="admin.php?p=show&id=' . h($sh['id']) . '">' . ($sh['cover'] ? '<img src="' . h(cover_url($sh)) . '" alt="">' : '<span class="nocover"></span>')
            . '<div><b>' . h($sh['title']) . '</b><span class="muted">' . $live . ' live · ' . (count($all) - $live) . ' not yet</span></div></a></li>';
    }
    echo '</ul>';
}

elseif ($p === 'show') {
    $sh = $s['shows'][(string)($_GET['id'] ?? '')] ?? null;
    if (!$sh) { echo '<p>Show not found.</p>'; }
    else {
        $eps = show_episodes($s, $sh['id'], false);
        $dl = stats_summary(load_stats())['perEpisode'];
        echo '<section class="showhead">' . ($sh['cover'] ? '<img src="' . h(cover_url($sh)) . '" alt="">' : '<span class="nocover"></span>')
            . '<div><h2>' . h($sh['title']) . '</h2><p class="muted">' . h($sh['author']) . '</p>'
            . '<div class="links"><a class="btn" href="admin.php?p=show-edit&id=' . h($sh['id']) . '">Edit show</a><a class="btn" href="' . h(show_url($sh)) . '" target="_blank">Public page</a></div></div></section>';
        $probs = show_problems($sh);
        if ($probs) echo '<p class="flash bad">Before you submit the feed to Apple or Spotify, the show needs ' . h(implode(', ', $probs)) . '.</p>';
        echo '<div class="feedbox"><span>RSS feed</span><code>' . h(feed_url($sh)) . '</code><button type="button" class="btn small" data-copy="' . h(feed_url($sh)) . '">Copy</button></div>'
            . '<p class="muted small">This is the address you submit to Apple Podcasts and Spotify. For your own website: <a href="' . h(show_url($sh)) . 'episodes.json" target="_blank">episodes.json</a></p>';
        echo '<details class="share"><summary>Share and embed</summary>'
            . share_box('Follow page', show_url($sh) . 'follow') . '<p class="muted small">One page with buttons for all podcast apps. Good for your bio or a QR code.</p>'
            . share_box('Player', 'Embed code for the newest episodes', embed_code($sh)) . '<p class="muted small">Paste it into your website. Each episode also has its own embed code.</p></details>';
        echo '<div class="row"><h3>Episodes</h3><a class="btn primary" href="admin.php?p=episode&show=' . h($sh['id']) . '">New episode</a></div>';
        if (!$eps) echo '<div class="empty"><p>No episodes yet.</p></div>';
        echo '<ul class="eplist">';
        foreach ($eps as $e) {
            [$label, $cls] = ep_state($e);
            echo '<li><a href="admin.php?p=episode&id=' . h($e['id']) . '"><span class="tag ' . $cls . '">' . $label . '</span><b>' . h($e['title']) . '</b>'
                . '<span class="muted">' . ($e['number'] !== null ? '#' . (int)$e['number'] . ' · ' : '') . date('j M Y', (int)($e['publishAt'] ?: $e['created']))
                . (is_array($e['audio']) && $e['audio']['duration'] ? ' · ' . fmt_dur((int)$e['audio']['duration']) : '') . (!is_array($e['audio']) ? ' · no audio yet' : '') . '</span>'
                . '<span class="num">' . (int)($dl[$e['id']] ?? 0) . '<small> downloads</small></span></a></li>';
        }
        echo '</ul>';
        echo '<div class="row" id="people"><h3>People</h3><a class="btn" href="admin.php?p=person&show=' . h($sh['id']) . '">Add person</a></div>';
        if (!$sh['people']) echo '<div class="empty"><p>Hosts, guests and everyone else who makes the show. Hosts appear on every episode; you pick guests per episode. Apps that support it show their names and pictures.</p></div>';
        else {
            echo '<ul class="people">';
            foreach ($sh['people'] as $pp) echo '<li><a href="admin.php?p=person&show=' . h($sh['id']) . '&id=' . h($pp['id']) . '">'
                . ($pp['img'] ? '<img src="' . h(person_img($sh, $pp)) . '" alt="">' : '<span class="avatar">' . h(mb_strtoupper(mb_substr($pp['name'], 0, 1))) . '</span>')
                . '<b>' . h($pp['name']) . '</b><span class="muted">' . h(PERSON_ROLES[$pp['role']][0] ?? 'Host') . '</span></a></li>';
            echo '</ul>';
        }
    }
}

elseif ($p === 'show-edit') {
    $id = (string)($_GET['id'] ?? '');
    $sh = $id !== '' ? ($s['shows'][$id] ?? null) : show_defaults();
    if (!$sh) { echo '<p>Show not found.</p>'; }
    else {
        $isNew = $id === '';
        echo '<h2>' . ($isNew ? 'New show' : 'Edit ' . h($sh['title'])) . '</h2>';
        echo form_open('show', 'p=show-edit' . ($isNew ? '' : '&id=' . $id), true) . inp('id', $sh['id'], 'hidden');
        echo '<fieldset><legend>Basics</legend>'
            . field('Title', inp('title', $sh['title'], 'text', ' required maxlength="200" data-slug-from'))
            . field('Short name', inp('slug', $sh['slug'], 'text', ' required pattern="[a-z0-9](?:[a-z0-9\-]*[a-z0-9])?" maxlength="60" data-slug' . ($isNew ? '' : ' data-locked')),
                'Part of the feed address: ' . h(base_url()) . '<b data-slug-preview>' . h($sh['slug'] ?: 'name') . '</b>/feed' . ($isNew ? '' : '. <strong>Changing it changes the feed address</strong>, so podcast apps would lose the show.'))
            . field('Author', inp('author', $sh['author'], 'text', ' maxlength="200"'), 'Shown as the creator in podcast apps.')
            . field('Short description', inp('summary', $sh['summary'], 'text', ' maxlength="160" placeholder="One sentence about the show"'), 'Shown in search results, shared links, the start page and the follow page. Up to 160 characters.')
            . field('Description', '<textarea name="description" rows="6" maxlength="4000">' . h($sh['description']) . '</textarea>', MD_HINT);
        $cover = $sh['cover'] ? '<img class="thumb" src="' . h(cover_url($sh)) . '" alt="">' : '';
        echo field('Cover art', $cover . '<input type="file" name="cover" accept="image/jpeg,image/png">', 'Square JPEG or PNG, 1400 to 3000 px.')
            . '<div class="two">' . field('Banner', ($sh['banner'] ? '<img class="thumb wide" src="' . h(banner_url($sh)) . '" alt=""><span class="check"><input type="checkbox" name="bannerRemove" value="1"> Remove</span>' : '') . '<input type="file" name="banner" accept="image/jpeg,image/png">', 'Optional. Wide, 3:1, e.g. 1500 × 500 px. At the top of the show page and in shared links.')
            . field('Icon', ($sh['icon'] ? '<img class="thumb small" src="' . h(media_url($sh, $sh['icon'])) . '" alt=""><span class="check"><input type="checkbox" name="iconRemove" value="1"> Remove</span>' : '') . '<input type="file" name="icon" accept="image/jpeg,image/png">', 'Optional. For browser tabs and home screens; square, 512 px. Without one, the cover is used.') . '</div>'
            . '</fieldset>';
        echo '<fieldset><legend>For Apple and Spotify</legend>'
            . field('Owner name', inp('ownerName', $sh['ownerName'], 'text', ' maxlength="200"'), 'Not shown publicly in most apps. Leave empty to use the author.')
            . field('Owner email', inp('ownerEmail', $sh['ownerEmail'], 'email', ' maxlength="120"'), 'Apple and Spotify send a code here to confirm the show is yours.')
            . field('', '<span class="check"><input type="checkbox" name="hideEmail" value="1"' . ($sh['hideEmail'] ? ' checked' : '') . '> Hide the owner email in the feed</span>', 'Turn this on only after Apple and Spotify have confirmed the show, and turn it off again for a while if you add the show somewhere new.');
        $extra = array_values((array)$sh['categories']);
        echo field('Category', cat_select('category', $sh['category'], false), 'The main one. Apple only uses this one, also for its charts.')
            . '<div class="two">' . field('Second category', cat_select('category2', $extra[0] ?? '', true)) . field('Third category', cat_select('category3', $extra[1] ?? '', true)) . '</div>'
            . '<p class="muted small cat-note">Some apps (not Apple) also list the show under these.</p>'
            . field('Language', lang_select($sh['language']))
            . '<div class="two">' . field('Order', '<select name="type"><option value="episodic"' . ($sh['type'] === 'episodic' ? ' selected' : '') . '>Episodic (newest first)</option><option value="serial"' . ($sh['type'] === 'serial' ? ' selected' : '') . '>Serial (in order, like a series)</option></select>')
            . field('Explicit', '<span class="check"><input type="checkbox" name="explicit" value="1"' . ($sh['explicit'] ? ' checked' : '') . '> Contains explicit content</span>') . '</div>'
            . field('Copyright', inp('copyright', $sh['copyright'], 'text', ' maxlength="200"'), 'Optional, e.g. © 2027 Your Name.')
            . '</fieldset>';
        echo '<fieldset><legend>Where to listen</legend><p class="muted small">Once the show is listed, paste its links here. They appear as buttons on the public page.</p>'
            . field('Apple Podcasts', inp('apple', $sh['links']['apple'], 'url'))
            . field('Spotify', inp('spotify', $sh['links']['spotify'], 'url'))
            . field('YouTube', inp('youtubeLink', $sh['links']['youtube'], 'url'))
            . field('Website', inp('website', $sh['website'], 'url'), 'If the show has its own website, podcast apps link there instead of to the page here.')
            . '</fieldset>';
        $custom = $sh['bg'] !== '';
        $fonts = implode('', array_map(fn($k) => '<option value="' . $k . '"' . ($sh['font'] === $k ? ' selected' : '') . ' style="font-family:' . h(FONTS[$k][1]) . '">' . FONTS[$k][0] . '</option>', array_keys(FONTS)));
        echo '<fieldset class="looks"><legend>Looks</legend><p class="muted small">For the show page, the follow page and the embedded player.</p>'
            . '<div class="two">' . field('Highlight color', inp('accent', $sh['accent'], 'color'), 'Buttons, links and the player.') . field('Type', '<select name="font">' . $fonts . '</select>') . '</div>'
            . field('Background and text', '<span class="check"><input type="checkbox" name="customColors" value="1" data-toggle="colors"' . ($custom ? ' checked' : '') . '> Use my own colors</span>', 'Off: light or dark, following each visitor\'s device.')
            . '<div class="two" data-colors' . ($custom ? '' : ' hidden') . '>' . field('Background', inp('bg', $sh['bg'] ?: '#F4EFE6', 'color')) . field('Text', inp('fg', $sh['fg'] ?: '#1B1B1B', 'color')) . '</div>'
            . '<div class="preview" data-preview><span class="pv-title">' . h($sh['title'] ?: 'Show title') . '</span><span class="pv-text">Episode 12 · 48 min</span><span class="pv-btn">Follow</span></div>'
            . '</fieldset>';
        $fund = array_values((array)$sh['funding']);
        echo '<fieldset><legend>Support</legend><p class="muted small">Links where listeners can support the show (Ko-fi, Patreon, PayPal, your shop). They appear on the show and episode pages and, in apps that support it, next to the episodes.</p>';
        foreach ([1, 2] as $i) echo '<div class="two">' . field($i === 1 ? 'Link' : 'Second link', inp("fundUrl$i", $fund[$i - 1]['url'] ?? '', 'url', ' placeholder="https://…"')) . field('Button text', inp("fundLabel$i", $fund[$i - 1]['label'] ?? '', 'text', ' maxlength="60" placeholder="Support the show"')) . '</div>';
        echo '</fieldset>';
        if (!$isNew) echo '<details' . ($sh['newFeedUrl'] || $sh['block'] || $sh['complete'] || !$sh['locked'] || $sh['txt'] ? ' open' : '') . '><summary>Advanced</summary><fieldset><input type="hidden" name="advanced" value="1">'
            . field('Protection', '<span class="check"><input type="checkbox" name="locked" value="1"' . ($sh['locked'] ? ' checked' : '') . '> Don\'t let other hosts import this show</span>', 'Podcasting 2.0 lock. Turn it off only while you move the show to another host.')
            . field('Directories', '<span class="check"><input type="checkbox" name="block" value="1"' . ($sh['block'] ? ' checked' : '') . '> Hide from podcast directories</span>', 'The feed still works for anyone who has the address, but Apple and others don\'t list it.')
            . field('Finished', '<span class="check"><input type="checkbox" name="complete" value="1"' . ($sh['complete'] ? ' checked' : '') . '> This show won\'t get new episodes</span>')
            . field('Ownership text', inp('txt', $sh['txt'], 'text', ' maxlength="500"'), 'Some services ask you to put a code in your feed to prove it\'s yours. Paste it here (podcast:txt).')
            . field('New feed address', inp('newFeedUrl', $sh['newFeedUrl'], 'url'), 'Only if the show moves to another host or address: podcast apps then switch to the new feed.')
            . field('', '<span class="check"><input type="checkbox" name="redirect" value="1"' . ($sh['redirect'] ? ' checked' : '') . '> Also forward this feed there (301)</span>', 'Turn this on once the new feed works, after a few weeks with the new address above.')
            . '</fieldset></details>';
        echo '<div class="actions"><button class="primary">' . ($isNew ? 'Create show' : 'Save') . '</button><a class="btn" href="admin.php' . ($isNew ? '' : '?p=show&id=' . h($id)) . '">Cancel</a></div></form>';
        if (!$isNew && !show_episodes($s, $id, false)) echo form_open('show-delete', 'p=show-edit&id=' . $id) . inp('id', $id, 'hidden') . '<button class="danger" data-confirm="Delete this show and its cover art?">Delete show</button></form>';
    }
}

elseif ($p === 'person') {
    $sh = $s['shows'][(string)($_GET['show'] ?? '')] ?? null;
    $pid = (string)($_GET['id'] ?? '');
    $pp = $sh ? ($pid !== '' ? person_by_id($sh, $pid) : ['id' => '', 'name' => '', 'role' => 'host', 'img' => '', 'href' => '']) : null;
    if (!$sh || !$pp) echo '<p>Not found.</p>';
    else {
        echo '<p class="crumb"><a href="admin.php?p=show&id=' . h($sh['id']) . '#people">← ' . h($sh['title']) . '</a></p><h2>' . ($pid === '' ? 'Add person' : h($pp['name'])) . '</h2>';
        $roles = implode('', array_map(fn($k) => '<option value="' . h($k) . '"' . ($pp['role'] === $k ? ' selected' : '') . '>' . PERSON_ROLES[$k][0] . '</option>', array_keys(PERSON_ROLES)));
        echo form_open('person', 'p=person&show=' . $sh['id'] . ($pid !== '' ? '&id=' . $pid : ''), true) . inp('show', $sh['id'], 'hidden') . inp('id', $pp['id'], 'hidden')
            . '<fieldset><legend>Person</legend>' . field('Name', inp('name', $pp['name'], 'text', ' required maxlength="120"'))
            . field('Role', '<select name="role">' . $roles . '</select>', 'Hosts and the crew appear on every episode. Guests only where you pick them.')
            . field('Picture', ($pp['img'] ? '<img class="thumb round" src="' . h(person_img($sh, $pp)) . '" alt=""><span class="check"><input type="checkbox" name="imgRemove" value="1"> Remove the picture</span>' : '') . '<input type="file" name="img" accept="image/jpeg,image/png">', 'Square JPEG or PNG, around 400 px is enough.')
            . field('Link', inp('href', $pp['href'], 'url', ' placeholder="https://…"'), 'Optional: a website or profile.')
            . '</fieldset><div class="actions"><button class="primary">Save</button><a class="btn" href="admin.php?p=show&id=' . h($sh['id']) . '#people">Cancel</a></div></form>';
        if ($pid !== '') echo form_open('person-delete', 'p=person&show=' . $sh['id'] . '&id=' . $pid) . inp('show', $sh['id'], 'hidden') . inp('id', $pid, 'hidden') . '<button class="danger" data-confirm="Remove ' . h($pp['name']) . ' from the show and its episodes?">Remove person</button></form>';
    }
}

elseif ($p === 'episode') {
    $id = (string)($_GET['id'] ?? '');
    $e = $id !== '' ? ($s['episodes'][$id] ?? null) : episode_defaults();
    $showId = $id !== '' ? (string)($e['show'] ?? '') : (string)($_GET['show'] ?? '');
    $sh = $s['shows'][$showId] ?? null;
    if (!$e || !$sh) { echo '<p>Not found.</p>'; }
    else {
        $isNew = $id === '';
        if ($isNew) {   // suggest the next number
            $nums = array_filter(array_column(show_episodes($s, $showId, false), 'number'), fn($n) => $n !== null);
            $e['number'] = $nums ? max($nums) + 1 : 1;
        }
        $when = date('Y-m-d\TH:i', (int)($e['publishAt'] ?: time()));
        echo '<p class="crumb"><a href="admin.php?p=show&id=' . h($showId) . '">← ' . h($sh['title']) . '</a></p><h2>' . ($isNew ? 'New episode' : h($e['title'])) . '</h2>';
        if (!$isNew && is_live($e)) echo '<p class="muted small">Live at <a href="' . h(episode_url($sh, $e)) . '" target="_blank">' . h(episode_url($sh, $e)) . '</a></p>'
            . '<details class="share"><summary>Embed this episode</summary>' . share_box('Player', 'Embed code for this episode', embed_code($sh, $e)) . '</details>';
        echo form_open('episode', $isNew ? 'p=episode&show=' . $showId : 'p=episode&id=' . $id, true) . inp('id', $e['id'], 'hidden') . inp('show', $showId, 'hidden');
        $audio = is_array($e['audio']) ? '<p class="current">Current file: ' . h($e['audio']['file']) . ' · ' . fmt_bytes((int)$e['audio']['size']) . ' · <a href="' . h(media_url($sh, $e['audio']['file'])) . '" target="_blank">listen</a></p>' : '';
        echo '<fieldset><legend>Audio</legend>' . $audio
            . '<div class="uploader" data-endpoint="admin.php?a=chunk" data-csrf="' . h(csrf()) . '"><input type="file" accept=".mp3,.m4a,audio/mpeg,audio/mp4,audio/x-m4a" data-audio>'
            . '<div class="progress" hidden><i></i><span></span></div></div>'
            . '<input type="hidden" name="upload" value="">'
            . field('Length', inp('duration', is_array($e['audio']) && $e['audio']['duration'] ? fmt_dur((int)$e['audio']['duration']) : '', 'text', ' placeholder="h:mm:ss" pattern="[0-9:]*"'), 'Filled in from the file. MP3 at 128 kbps or more, or M4A.')
            . '</fieldset>';
        echo '<fieldset><legend>Episode</legend>'
            . field('Title', inp('title', $e['title'], 'text', ' required maxlength="250"' . ($isNew ? ' data-slug-from' : '')))
            . field('Address', inp('slug', $e['slug'], 'text', ' maxlength="60" pattern="[a-z0-9\-]*" data-slug' . ($isNew ? '' : ' data-locked')), h(show_url($sh)) . '<b data-slug-preview>' . h($e['slug'] ?: '…') . '</b>')
            . field('Show notes', '<textarea name="description" rows="10" maxlength="20000">' . h($e['description']) . '</textarea>', MD_HINT)
            . '<div class="three">' . field('Number', inp('number', $e['number'], 'number', ' min="0"')) . field('Season', inp('season', $e['season'], 'number', ' min="0"'), 'Optional')
            . field('Type', '<select name="kind">' . implode('', array_map(fn($k, $n) => '<option value="' . $k . '"' . ($e['kind'] === $k ? ' selected' : '') . ">$n</option>", ['full', 'trailer', 'bonus'], ['Full episode', 'Trailer', 'Bonus'])) . '</select>') . '</div>'
            . field('Explicit', '<span class="check"><input type="checkbox" name="explicit" value="1"' . ($e['explicit'] ? ' checked' : '') . '> Contains explicit content</span>')
            . '</fieldset>';
        if ($sh['people']) {
            $picked = (array)$e['people'];
            echo '<fieldset><legend>People in this episode</legend><p class="muted small">Hosts and crew are always in. Tick the guests of this episode. If one of the hosts isn\'t in it, tick exactly who is.</p><div class="ticks">';
            foreach ($sh['people'] as $pp) echo '<label class="check"><input type="checkbox" name="people[]" value="' . h($pp['id']) . '"' . (in_array($pp['id'], $picked, true) ? ' checked' : '') . '> ' . h($pp['name']) . ' <span class="muted">' . h(PERSON_ROLES[$pp['role']][0] ?? '') . '</span></label>';
            echo '</div><p class="muted small"><a href="admin.php?p=person&show=' . h($sh['id']) . '">Add someone new</a> (save this episode first)</p></fieldset>';
        }
        $trInfo = is_array($e['transcript']) ? '<p class="current">Current transcript: ' . h($e['transcript']['file']) . ' · <a href="' . h(media_url($sh, $e['transcript']['file'])) . '" target="_blank">open</a> <span class="check"><input type="checkbox" name="transcriptRemove" value="1"> Remove</span></p>' : '';
        echo '<fieldset><legend>Chapters and transcript</legend>'
            . '<div class="chap-tool" data-chap-tool data-src="' . (is_array($e['audio']) ? h(media_url($sh, $e['audio']['file'])) : '') . '">'
            . '<p class="muted small" data-chap-empty>Choose the audio above to mark chapters while you listen.</p>'
            . '<div data-chap-ui hidden><audio controls preload="metadata"></audio><div class="chap-actions"><button type="button" class="primary" data-chap-add>Add chapter at <span data-chap-now>0:00</span></button>'
            . '<span class="seg" role="group" aria-label="Move the player">' . implode('', array_map(fn($d) => '<button type="button" data-chap-skip="' . $d . '">' . ($d < 0 ? '−' . -$d : '+' . $d) . ($d === 5 ? ' s' : '') . '</button>', [-5, -1, 1, 5])) . '</span></div></div></div>'
            . '<div class="field chap-field" data-chap-field><span>Chapters</span>'
            . '<ol class="chap-list" data-chap-list hidden></ol><p class="muted small chap-none" data-chap-none hidden>No chapters yet.</p>'
            . '<div class="chap-foot" data-chap-foot hidden><button type="button" class="linkish" data-chap-new>+ Add chapter</button><button type="button" class="linkish" data-chap-mode>Edit as text</button><span class="muted small" data-chap-undo hidden>Chapter deleted · <button type="button" class="linkish">Undo</button></span></div>'
            . '<textarea name="chapters" rows="6" maxlength="10000" data-chap-text placeholder="0:00 Intro&#10;3:12 This week\'s pick&#10;41:05 Listener mail">' . h($e['chapters']) . '</textarea>'
            . '<small data-chap-hint>Play the episode and press <b>Add chapter</b> at each new part, then type its title. Press a chapter\'s play button to listen from there, or the pin to move it to where the player is. To paste a list (e.g. from a YouTube description), use <b>Edit as text</b>: one chapter per line, a time, then a title.</small>'
            . '<small data-chap-texthint hidden>One chapter per line: a time, then a title (a link at the end is optional).</small></div>'
            . field('Transcript', $trInfo . '<input type="file" name="transcript" accept=".vtt,.srt,text/vtt">', 'A WebVTT (.vtt) or SubRip (.srt) file, e.g. from your editing app or a transcription tool. Apple Podcasts and other apps can show it; it also appears on the episode page.')
            . field('Episode image', ($e['image'] ? '<img class="thumb" src="' . h(media_url($sh, $e['image'])) . '" alt=""><span class="check"><input type="checkbox" name="imageRemove" value="1"> Remove</span>' : '') . '<input type="file" name="image" accept="image/jpeg,image/png">', 'Optional. Its own square artwork, like the cover. Without one, apps show the cover.')
            . '</fieldset>';
        echo '<fieldset><legend>Video</legend><p class="muted small">The video lives on YouTube or Spotify, not on your server. Links appear in the show notes and the video is embedded on the episode page.</p>'
            . field('YouTube video', inp('youtube', $e['youtube'], 'url', ' placeholder="https://youtu.be/…"'))
            . field('Spotify episode', inp('spotify', $e['spotify'], 'url', ' placeholder="https://open.spotify.com/episode/…"'), 'Upload the video in Spotify for Creators first; Spotify then shows it instead of the audio.')
            . '</fieldset>';
        echo '<fieldset><legend>Publish</legend><div class="two">'
            . field('Status', '<select name="status"><option value="draft"' . ($e['status'] !== 'published' ? ' selected' : '') . '>Draft (only you see it)</option><option value="published"' . ($e['status'] === 'published' ? ' selected' : '') . '>Publish</option></select>')
            . field('Date and time', inp('publishAt', $when, 'datetime-local'), 'A date in the future schedules it. No cron job needed.') . '</div></fieldset>';
        echo '<div class="actions"><button class="primary" data-submit>Save</button><a class="btn" href="admin.php?p=show&id=' . h($showId) . '">Cancel</a></div></form>';
        if (!$isNew) echo form_open('episode-delete', 'p=episode&id=' . $id) . inp('id', $id, 'hidden') . '<button class="danger" data-confirm="Delete this episode and its audio file? This can\'t be undone.">Delete episode</button></form>';
    }
}

elseif ($p === 'stats') {
    require_once __DIR__ . '/geo.php';
    $sum = stats_summary(load_stats(), 30);
    $total = array_sum($sum['perEpisode']);
    $max = max(1, ...array_values($sum['daily']));
    echo '<h2>Stats</h2><p class="muted">Downloads are counted once per listener, episode and day. No IP addresses are stored.</p>';
    echo '<div class="kpis"><div><b>' . $total . '</b><span>downloads in total</span></div><div><b>' . array_sum($sum['daily']) . '</b><span>in the last 30 days</span></div></div>';
    echo '<div class="bars" role="img" aria-label="Downloads per day, last 30 days">';
    foreach ($sum['daily'] as $day => $n) echo '<i style="--h:' . round($n / $max * 100) . '%" title="' . h(date('j M', strtotime($day)) . ': ' . $n) . '"></i>';
    echo '</div><div class="bars-x"><span>30 days ago</span><span>today</span></div>';
    foreach ($s['shows'] as $sh) {
        $eps = show_episodes($s, $sh['id']);
        if (!$eps) continue;
        echo '<h3>' . h($sh['title']) . '</h3><table class="tbl"><tbody>';
        foreach ($eps as $e) echo '<tr><td>' . h($e['title']) . '</td><td class="muted">' . date('j M Y', (int)$e['publishAt']) . '</td><td class="num">' . (int)($sum['perEpisode'][$e['id']] ?? 0) . '</td></tr>';
        echo '</tbody></table>';
    }

    // where
    echo '<h3 id="places">Where listeners are</h3>';
    $geo = $sum['geo'];
    uasort($geo, fn($a, $b) => $b['c'] <=> $a['c']);
    $gsum = max(1, array_sum(array_column($geo, 'c')));
    if ($geo) {
        echo '<ul class="places">';
        foreach ($geo as $cc => $g) {
            arsort($g['r']);
            echo '<li><details><summary><span class="flag">' . flag((string)$cc) . '</span><b>' . h($g['n']) . '</b><span class="share-bar"><i style="width:' . round($g['c'] / $gsum * 100, 1) . '%"></i></span><span class="num">' . (int)$g['c'] . '</span></summary><table class="tbl sub"><tbody>';
            foreach ($g['r'] as $r => $n) echo '<tr><td>' . h($r === '?' ? 'Region unknown' : $r) . '</td><td class="num">' . (int)$n . '</td></tr>';
            echo '</tbody></table></details></li>';
        }
        echo '</ul>';
    }
    $gi = $s['geo'];
    if (geo_ready()) {
        echo '<p class="muted small">Country and region come from the free <a href="https://db-ip.com" target="_blank">IP Geolocation by DB-IP</a> database (updated ' . h($gi['month'] ?: 'recently') . '). Locations are approximate, and Spotify downloads are left out because Spotify fetches episodes from its own servers.' . (!$geo ? ' New downloads appear here.' : '') . '</p>'
            . '<div class="links">' . form_open('geo-update', 'p=stats') . '<button class="small">Update now</button></form>' . form_open('geo-remove', 'p=stats') . '<button class="small danger" data-confirm="Stop looking up locations? Countries already counted stay.">Turn off</button></form></div>';
    } else {
        echo '<div class="empty"><p>To see countries and regions, tinyecho needs a location database on your server (about 125 MB, from db-ip.com, free). Each download\'s IP address is looked up there and then thrown away; only the country and region are counted. With a cron job, it updates once a month.</p>'
            . ($gi['error'] ? '<p class="err">' . h($gi['error']) . '</p>' : '')
            . form_open('geo-update', 'p=stats') . '<p><button class="primary" data-busy="Downloading… this takes a minute">Download location database</button></p></form></div>';
    }

    // how and when
    $tables = [['Apps', $sum['apps']], ['Devices', $sum['devices']]];
    echo '<div class="two-col">';
    foreach ($tables as [$title, $rows]) {
        if (!$rows) continue;
        arsort($rows);
        $rs = max(1, array_sum($rows));
        echo '<div><h3>' . $title . '</h3><table class="tbl"><tbody>';
        foreach ($rows as $k => $n) echo '<tr><td>' . h($k) . '</td><td class="pct muted">' . round($n / $rs * 100) . ' %</td><td class="num">' . (int)$n . '</td></tr>';
        echo '</tbody></table></div>';
    }
    echo '</div>';
    if ($sum['hours']) {
        $hm = max(1, ...array_values($sum['hours']));
        echo '<h3>Time of day</h3><div class="bars hours" role="img" aria-label="Downloads by hour of the day">';
        for ($h = 0; $h < 24; $h++) { $n = (int)($sum['hours'][$h] ?? 0); echo '<i style="--h:' . round($n / $hm * 100) . '%" title="' . sprintf('%02d:00', $h) . ': ' . $n . '"></i>'; }
        echo '</div><div class="bars-x"><span>0:00</span><span>6:00</span><span>12:00</span><span>18:00</span><span>24:00</span></div>';
        $wm = max(1, ...array_values($sum['weekdays'] ?: [0]));
        echo '<h3>Day of the week</h3><div class="week">';
        foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $i => $d) { $n = (int)($sum['weekdays'][$i + 1] ?? 0); echo '<div><i style="--h:' . round($n / $wm * 100) . '%" title="' . $n . '"></i><span>' . $d . '</span></div>'; }
        echo '</div><p class="muted small">Times in ' . h(date_default_timezone_get()) . '. Counting started with version 0.2.0.</p>';
    }
}

elseif ($p === 'settings') {
    echo '<h2>Settings</h2>';
    $si = site_icon_url($s);
    echo '<section><h3>Start page</h3>' . form_open('settings', 'p=settings', true)
        . field('Title', inp('siteTitle', $s['settings']['siteTitle'], 'text', ' maxlength="80" placeholder="Podcasts"'), 'Shown on the start page of this address.')
        . field('Description', '<textarea name="siteDescription" rows="3" maxlength="1000">' . h($s['settings']['siteDescription']) . '</textarea>', 'Optional. A few words under the title, also used by search engines.')
        . field('Icon', ($si ? '<img class="thumb small" src="' . h($si) . '" alt=""><span class="check"><input type="checkbox" name="siteIconRemove" value="1"> Remove</span>' : '') . '<input type="file" name="siteIcon" accept="image/jpeg,image/png">', 'Optional. The browser tab icon of the start page; square, 512 px. Shows use their own icon or cover.')
        . field('Shows', '<span class="check"><input type="checkbox" name="listShows" value="1"' . ($s['settings']['listShows'] ? ' checked' : '') . '> List the shows on the start page</span>', 'Off: the start page only shows the title. Show pages and feeds work either way.')
        . field('Timezone', tz_select($s['settings']['timezone']), 'For publish dates, scheduling and listening times.')
        . '<div class="actions"><button class="primary">Save</button></div></form></section>';
    echo '<section><h3>Password</h3>' . form_open('password', 'p=settings')
        . '<div class="two">' . field('Current password', '<input type="password" name="old" autocomplete="current-password" required>') . field('New password', '<input type="password" name="new" autocomplete="new-password" minlength="8" required>') . '</div>'
        . '<div class="actions"><button>Change password</button></div></form></section>';
    $cron = base_url() . 'cron.php?key=' . $s['auth']['cron'];
    echo '<section><h3>Scheduled tasks (optional)</h3><p class="muted">tinyecho needs no cron job: scheduled episodes appear on their own. A daily cron job only tidies up unfinished uploads and, if you turn it on below, installs updates.</p>'
        . '<div class="feedbox"><span>Cron URL</span><code>' . h($cron) . '</code><button type="button" class="btn small" data-copy="' . h($cron) . '">Copy</button></div></section>';
    $u = $s['update'];
    $latest = is_array($u['latest']) ? $u['latest'] : null;
    echo '<section id="updates"><h3>Updates</h3><p>You have version <b>' . VERSION . '</b>.'
        . ($latest ? ($latest['newer'] ? ' Version <b>' . h($latest['version']) . '</b> is available.' : ' That\'s the newest.') . ' <span class="muted">Checked ' . date('j M, H:i', (int)$u['checkedAt']) . '.</span>' : '') . '</p>';
    if ($latest && $latest['newer'] && $latest['notes'] !== '') echo '<pre class="notes">' . h($latest['notes']) . '</pre>';
    echo '<div class="links">' . form_open('check-update', 'p=settings') . '<button>Check for updates</button></form>';
    if ($latest && $latest['newer']) echo form_open('install-update', 'p=settings') . '<button class="primary" data-confirm="Install version ' . h($latest['version']) . '? A backup of the current version is made first.">Install ' . h($latest['version']) . '</button></form>';
    echo '</div>' . form_open('updates', 'p=settings')
        . field('GitHub repository', inp('updateRepo', $s['settings']['updateRepo'], 'text', ' placeholder="yourname/tinyecho"'), 'Where new versions come from.')
        . field('GitHub token', '<input type="password" name="gh" autocomplete="off" placeholder="' . ($s['secrets']['gh'] !== '' ? 'Saved. Enter a new one to replace it' : 'Only for private repositories') . '">'
            . ($s['secrets']['gh'] !== '' ? '<span class="check"><input type="checkbox" name="ghClear" value="1"> Remove the saved token</span>' : ''))
        . field('Automatic updates', '<span class="check"><input type="checkbox" name="autoUpdate" value="1"' . ($s['settings']['autoUpdate'] ? ' checked' : '') . '> Let the daily cron job install new versions</span>')
        . '<div class="actions"><button>Save</button></div></form></section>';
    $bk = list_backups();
    echo '<section id="backups"><h3>Earlier versions</h3>';
    if (!$bk) echo '<p class="muted">A backup of the program files is made before every update. None yet.</p>';
    else {
        echo '<table class="tbl"><tbody>';
        foreach ($bk as $b) echo '<tr><td>v' . h($b['version']) . '</td><td class="muted">' . date('j M Y, H:i', (int)$b['at']) . ' · ' . fmt_bytes((int)$b['size']) . '</td><td class="act">'
            . form_open('restore', 'p=settings') . inp('name', $b['name'], 'hidden') . '<button class="small" data-confirm="Go back to version ' . h($b['version']) . '?">Go back</button></form>'
            . form_open('backup-delete', 'p=settings') . inp('name', $b['name'], 'hidden') . '<button class="small danger" data-confirm="Delete this backup?">Delete</button></form></td></tr>';
        echo '</tbody></table>';
    }
    echo '</section><p class="muted small"><a href="admin.php?logout=1">Sign out</a></p>';
}

else echo '<p>Not found.</p>';

echo '</main>';
foot();
