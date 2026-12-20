<?php
declare(strict_types=1);
if (!defined('TE')) { http_response_code(404); exit; }

const VERSION = '0.4.0';
const DEFAULT_REPO = '';   // e.g. 'yourname/tinyecho', used when Settings → Updates is empty
const DATA_DIR = __DIR__ . '/data';
const MEDIA_DIR = __DIR__ . '/media';
const STATE_FILE = DATA_DIR . '/state.php';
const STATS_FILE = DATA_DIR . '/stats.php';
const GUARD = "<?php http_response_code(404); exit; ?>\n";
const AUDIO_TYPES = ['mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4'];
const IMAGE_TYPES = ['jpg' => 'image/jpeg', 'png' => 'image/png'];
const PODCAST_NS = 'ead4c236-bf58-58c6-a2c6-a6b28d128cb6'; // Podcasting 2.0 namespace for podcast:guid

/* ---------------- storage ---------------- */

function defaults(): array {
    return [
        'auth' => ['hash' => '', 'tokens' => [], 'cron' => bin2hex(random_bytes(16)), 'fails' => 0, 'lockUntil' => 0],
        'secrets' => ['gh' => ''],
        'settings' => ['siteTitle' => '', 'siteDescription' => '', 'siteIcon' => '', 'listShows' => true, 'timezone' => '', 'updateRepo' => '', 'autoUpdate' => false],
        'shows' => [], 'episodes' => [],
        'update' => ['checkedAt' => 0, 'latest' => null, 'log' => [], 'cleaned' => ''],
        'geo' => ['month' => '', 'at' => 0, 'error' => ''],
    ];
}

function show_defaults(): array {
    return [
        'id' => '', 'slug' => '', 'title' => '', 'author' => '', 'ownerName' => '', 'ownerEmail' => '', 'description' => '',
        'language' => 'en', 'category' => 'Arts', 'explicit' => false, 'type' => 'episodic', 'cover' => '', 'website' => '',
        'accent' => '#3D5AFE', 'bg' => '', 'fg' => '', 'font' => 'sans', 'categories' => [], 'people' => [],
        'summary' => '', 'banner' => '', 'icon' => '', 'funding' => [], 'hideEmail' => false, 'locked' => true, 'block' => false, 'complete' => false,
        'txt' => '', 'redirect' => false, 'pingedAt' => 0, 'links' => ['apple' => '', 'spotify' => '', 'youtube' => ''], 'guid' => '', 'newFeedUrl' => '',
        'copyright' => '', 'created' => 0,
    ];
}

function episode_defaults(): array {
    return [
        'id' => '', 'show' => '', 'title' => '', 'slug' => '', 'description' => '', 'audio' => null, 'number' => null, 'season' => null,
        'kind' => 'full', 'explicit' => false, 'status' => 'draft', 'publishAt' => 0, 'youtube' => '', 'spotify' => '',
        'guid' => '', 'people' => [], 'image' => '', 'transcript' => null, 'chapters' => '', 'created' => 0, 'updated' => 0,
    ];
}

function ensure_dir(): void {
    if (!is_dir(DATA_DIR)) mkdir(DATA_DIR, 0750, true);
    if (!is_file(DATA_DIR . '/.htaccess')) {
        file_put_contents(DATA_DIR . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
        file_put_contents(DATA_DIR . '/index.html', '');
    }
}

/** media/ is public (audio and images are served directly by the web server), but never runs scripts. */
function ensure_media(string $showId = ''): string {
    if (!is_dir(MEDIA_DIR)) mkdir(MEDIA_DIR, 0755, true);
    if (!is_file(MEDIA_DIR . '/.htaccess') || !str_contains((string)file_get_contents(MEDIA_DIR . '/.htaccess'), 'vtt')) {
        file_put_contents(MEDIA_DIR . '/.htaccess',
            "<FilesMatch \"(?i)\\.(php\\d?|phtml|phar|pl|py|cgi|sh|shtml)$\">\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n</FilesMatch>\n"
            . "<IfModule mod_mime.c>\nAddType audio/mpeg .mp3\nAddType audio/mp4 .m4a\nAddType text/vtt .vtt\nAddType application/x-subrip .srt\n</IfModule>\n");
        file_put_contents(MEDIA_DIR . '/index.html', '');
    }
    if ($showId === '') return MEDIA_DIR;
    $d = MEDIA_DIR . '/' . $showId;
    if (!is_dir($d)) { mkdir($d, 0755, true); file_put_contents("$d/index.html", ''); }
    return $d;
}

function load_state(): array {
    $d = defaults();
    if (!is_file(STATE_FILE)) return $d;
    $raw = (string)file_get_contents(STATE_FILE);
    $s = json_decode(substr($raw, strpos($raw, "\n") + 1), true);
    if (!is_array($s)) return $d;
    $s += $d;
    foreach (['auth', 'secrets', 'settings', 'update', 'geo'] as $k) $s[$k] = (is_array($s[$k]) ? $s[$k] : []) + $d[$k];
    foreach ($s['shows'] as &$sh) { $sh += show_defaults(); $sh['links'] = (array)$sh['links'] + show_defaults()['links']; }
    unset($sh);
    foreach ($s['episodes'] as &$e) $e += episode_defaults();
    unset($e);
    $tz = (string)$s['settings']['timezone'];
    if ($tz !== '' && in_array($tz, timezone_identifiers_list(), true)) date_default_timezone_set($tz);
    return $s;
}

function save_state(array $s): void {
    ensure_dir();
    $tmp = STATE_FILE . '.' . bin2hex(random_bytes(4));
    file_put_contents($tmp, GUARD . json_encode($s, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    rename($tmp, STATE_FILE);
}

/** Read-modify-write under an exclusive lock. $fn receives the state by reference. */
function mutate(callable $fn): mixed {
    ensure_dir();
    $fh = fopen(DATA_DIR . '/.lock', 'c');
    flock($fh, LOCK_EX);
    try {
        $s = load_state();
        $r = $fn($s);
        save_state($s);
        return $r;
    } finally {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
}

function side_load(string $file, array $default): array {
    if (!is_file($file)) return $default;
    $raw = (string)file_get_contents($file);
    $j = json_decode(substr($raw, strpos($raw, "\n") + 1), true);
    return is_array($j) ? $j + $default : $default;
}

function side_save(string $file, array $data): void {
    ensure_dir();
    $tmp = $file . '.' . bin2hex(random_bytes(4));
    file_put_contents($tmp, GUARD . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    rename($tmp, $file);
}

/* ---------------- urls and auth ---------------- */

function is_https(): bool {
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}

/** The folder the app lives in, as seen from the web ("/" or "/podcasts/"). */
function base_path(): string {
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    return $dir . '/';
}

function base_url(): string {
    return (is_https() ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . base_path();
}

function authed(array $s): bool {
    $t = (string)($_COOKIE['te_auth'] ?? '');
    if ($t === '' || $s['auth']['hash'] === '') return false;
    $h = hash('sha256', $t);
    foreach ($s['auth']['tokens'] as $x) if (hash_equals((string)$x, $h)) return true;
    return false;
}

function issue_token(array &$s): void {
    $t = bin2hex(random_bytes(24));
    $s['auth']['tokens'][] = hash('sha256', $t);
    $s['auth']['tokens'] = array_values(array_slice($s['auth']['tokens'], -10));
    setcookie('te_auth', $t, ['expires' => time() + 31536000, 'path' => base_path(), 'secure' => is_https(), 'httponly' => true, 'samesite' => 'Lax']);
    $_COOKIE['te_auth'] = $t;
}

/** Every form and upload carries this, so another site can't act in your name. */
function csrf(): string {
    return hash_hmac('sha256', 'csrf', (string)($_COOKIE['te_auth'] ?? ''));
}

function csrf_ok(?string $v): bool {
    return ($_COOKIE['te_auth'] ?? '') !== '' && is_string($v) && hash_equals(csrf(), $v);
}

/* ---------------- helpers ---------------- */

function str_clean(mixed $v, int $max = 300): string {
    return mb_substr(trim(str_replace("\r", '', (string)$v)), 0, $max);
}

function h(mixed $v): string {
    return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function slugify(string $t, int $max = 60): string {
    $t = mb_strtolower(trim($t));
    $t = strtr($t, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
    if (function_exists('iconv')) $t = (string)@iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $t);
    $t = trim((string)preg_replace('/[^a-z0-9]+/', '-', $t), '-');
    return substr($t, 0, $max) ?: 'episode';
}

function valid_slug(string $s): bool {
    return (bool)preg_match('/^[a-z0-9](?:[a-z0-9-]{0,58}[a-z0-9])?$/', $s) && !in_array($s, ['admin', 'admin.php', 'media', 'data', 'assets', 'index.php', 'cron.php', 'api.php', 'feed', 'shows.json'], true);
}

function uuid4(): string {
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
}

/** Podcasting 2.0 guid: UUIDv5 of the feed URL without scheme and trailing slashes. */
function podcast_guid(string $feedUrl): string {
    $name = rtrim((string)preg_replace('~^[a-z]+://~i', '', $feedUrl), '/');
    $h = sha1(hex2bin(str_replace('-', '', PODCAST_NS)) . $name);
    $h[12] = '5';
    $h[16] = dechex((hexdec($h[16]) & 0x3) | 0x8);
    return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4) . '-' . substr($h, 20, 12);
}

function fmt_dur(int $sec): string {
    return $sec >= 3600 ? sprintf('%d:%02d:%02d', intdiv($sec, 3600), intdiv($sec % 3600, 60), $sec % 60) : sprintf('%d:%02d', intdiv($sec, 60), $sec % 60);
}

function parse_dur(string $t): int {
    $t = trim($t);
    if ($t === '') return 0;
    if (ctype_digit($t)) return (int)$t;
    $p = array_map('intval', explode(':', $t));
    $sec = 0;
    foreach ($p as $n) $sec = $sec * 60 + $n;
    return $sec;
}

function fmt_bytes(int $b): string {
    return $b >= 1048576 ? round($b / 1048576, 1) . ' MB' : max(1, round($b / 1024)) . ' KB';
}

/** Inline Markdown on already escaped text: **bold**, *italic*, `code`, [text](link), bare links. */
function md_inline(string $t): string {
    $links = [];
    $t = (string)preg_replace_callback('~\[([^\]\n]+)\]\((https?://[^\s)]+)\)~', function ($m) use (&$links) {
        $links[] = '<a href="' . $m[2] . '">' . $m[1] . '</a>';
        return "\x01" . (count($links) - 1) . "\x01";
    }, $t);
    $t = (string)preg_replace('~https?://[^\s<\x01]+[^\s<.,;:!?)\]\'"\x01]~', '<a href="$0">$0</a>', $t);
    $t = (string)preg_replace('~`([^`\n]+)`~', '<code>$1</code>', $t);
    $t = (string)preg_replace('~\*\*(?=\S)(.+?)(?<=\S)\*\*~', '<strong>$1</strong>', $t);
    $t = (string)preg_replace('~(?<![\w*])\*(?=\S)([^*\n]+?)(?<=\S)\*(?![\w*])~', '<em>$1</em>', $t);
    $t = (string)preg_replace('~(?<![\w/])_(?=\S)([^_\n]+?)(?<=\S)_(?![\w/])~', '<em>$1</em>', $t);
    return (string)preg_replace_callback("~\x01(\d+)\x01~", fn($m) => $links[(int)$m[1]], $t);
}

/** Show notes → HTML. Plain text works as before (blank lines make paragraphs); a little Markdown works too:
 *  **bold**, *italic*, [links](https://…), lists with - or 1., headings with # or ##. */
function text_html(string $t): string {
    $out = [];
    foreach (preg_split("/\n{2,}/", trim(str_replace("\r", '', $t))) ?: [] as $block) {
        if (trim($block) === '') continue;
        $lines = explode("\n", h(trim($block)));
        if (preg_match('/^#{1,3} /', $lines[0]) && count($lines) === 1) { $out[] = '<h3>' . md_inline((string)preg_replace('/^#{1,3} /', '', $lines[0])) . '</h3>'; continue; }
        $isUl = !array_filter($lines, fn($l) => !preg_match('/^\s*[-*•] /', $l));
        $isOl = !array_filter($lines, fn($l) => !preg_match('/^\s*\d+[.)] /', $l));
        if ($isUl || $isOl) {
            $items = array_map(fn($l) => '<li>' . md_inline((string)preg_replace($isUl ? '/^\s*[-*•] /' : '/^\s*\d+[.)] /', '', $l)) . '</li>', $lines);
            $out[] = ($isUl ? '<ul>' : '<ol>') . implode('', $items) . ($isUl ? '</ul>' : '</ol>');
            continue;
        }
        $out[] = '<p>' . implode("<br>\n", array_map('md_inline', $lines)) . '</p>';
    }
    return implode("\n", $out);
}

/** Show notes as plain text (for previews and search results). */
function text_plain(string $t, int $max = 0): string {
    $t = (string)preg_replace(['~\[([^\]]+)\]\([^)]+\)~', '~[*_`#]+~', '~^\s*[-•]\s+~m', '/\s+/'], ['$1', '', '', ' '], $t);
    $t = trim($t);
    return $max ? mb_strimwidth($t, 0, $max, '…') : $t;
}

/* ---------------- chapters and transcripts ---------------- */

/** "0:00 Intro" or "1:02:03 Topic https://link" per line → [['start' => seconds, 'title' => …, 'url' => …], …] in order. */
function parse_chapters(string $t): array {
    $out = [];
    foreach (explode("\n", str_replace("\r", '', $t)) as $line) {
        if (!preg_match('/^\s*\(?((?:\d{1,2}:)?\d{1,2}:\d{2})\)?\s*[-–—:·]?\s*(.+?)\s*$/u', $line, $m)) continue;
        $url = '';
        if (preg_match('~\s(https?://\S+)$~', $m[2], $u)) { $url = $u[1]; $m[2] = trim(substr($m[2], 0, -strlen($u[0]))); }
        if ($m[2] === '') continue;
        $out[] = ['start' => parse_dur($m[1]), 'title' => mb_substr($m[2], 0, 200), 'url' => $url];
    }
    usort($out, fn($a, $b) => $a['start'] <=> $b['start']);
    return $out;
}

function chapters_json(array $e): array {
    return ['version' => '1.2.0', 'chapters' => array_map(fn($c) => array_filter(['startTime' => $c['start'], 'title' => $c['title'], 'url' => $c['url'] ?: null], fn($v) => $v !== null), parse_chapters($e['chapters']))];
}

/** Stores an uploaded VTT or SRT transcript. Returns ['file' => …, 'type' => …]. */
function save_transcript(array $f, array $sh): array {
    if (($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) throw new RuntimeException('The transcript didn\'t arrive. Please try again.');
    if ((int)$f['size'] > 5 * 1024 * 1024) throw new RuntimeException('The transcript is larger than 5 MB.');
    $txt = (string)file_get_contents($f['tmp_name']);
    $txt = (string)preg_replace('/^\xEF\xBB\xBF/', '', $txt);
    if (!mb_check_encoding($txt, 'UTF-8')) throw new RuntimeException('The transcript must be a UTF-8 text file.');
    if (str_starts_with(ltrim($txt), 'WEBVTT')) [$ext, $type] = ['vtt', 'text/vtt'];
    elseif (preg_match('/^\s*\d+\s*\n\s*\d{1,2}:\d{2}:\d{2}[,.]\d{3}\s*-->/', $txt)) [$ext, $type] = ['srt', 'application/x-subrip'];
    else throw new RuntimeException('Transcripts must be WebVTT (.vtt) or SubRip (.srt) files.');
    $name = 'transcript-' . substr(bin2hex(random_bytes(4)), 0, 6) . '.' . $ext;
    if (file_put_contents(ensure_media($sh['id']) . '/' . $name, $txt) === false) throw new RuntimeException('Could not save the transcript.');
    return ['file' => $name, 'type' => $type];
}

/** The transcript as readable paragraphs: [['t' => start seconds, 'speaker' => …, 'text' => …], …], consecutive lines of one speaker joined. */
function transcript_paragraphs(array $sh, array $e, int $limit = 4000): array {
    if (!is_array($e['transcript'])) return [];
    $raw = (string)@file_get_contents(MEDIA_DIR . '/' . $sh['id'] . '/' . $e['transcript']['file']);
    $out = [];
    foreach (preg_split("/\n\s*\n/", str_replace("\r", '', $raw)) ?: [] as $cue) {
        if (!preg_match('/(\d{1,2}:)?(\d{1,2}):(\d{2})[.,]\d{3}\s*-->/', $cue, $m)) continue;
        $lines = array_values(array_filter(array_slice(explode("\n", $cue), 1), fn($l) => !str_contains($l, '-->') && trim($l) !== ''));
        $text = trim(implode(' ', $lines));
        $speaker = '';
        if (preg_match('/^<v(?:\.[^ >]*)? ([^>]+)>/', $text, $v)) $speaker = trim($v[1]);
        elseif (preg_match('/^([\p{L} .\'-]{2,30}):\s/u', $text, $v)) { $speaker = $v[1]; $text = substr($text, strlen($v[0])); }
        $text = trim(strip_tags(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        if ($text === '') continue;
        $t = (int)$m[1] * 3600 + (int)$m[2] * 60 + (int)$m[3];
        $last = count($out) - 1;
        if ($last >= 0 && $out[$last]['speaker'] === $speaker && mb_strlen($out[$last]['text']) < 600) $out[$last]['text'] .= ' ' . $text;
        else $out[] = ['t' => $t, 'speaker' => $speaker, 'text' => $text];
        if (count($out) >= $limit) break;
    }
    return $out;
}

/* ---------------- telling apps about new episodes ---------------- */

const WEBSUB_HUB = 'https://pubsubhubbub.appspot.com/';

/** Asks WebSub and the Podcast Index to fetch the feed now, so new episodes show up in minutes instead of hours. Best effort. */
function ping_feed(array $sh): bool {
    if (!function_exists('curl_init')) return false;
    $feed = feed_url($sh);
    $ok = false;
    foreach ([[WEBSUB_HUB, http_build_query(['hub.mode' => 'publish', 'hub.url' => $feed])], ['https://api.podcastindex.org/api/1.0/hub/pubnotify?url=' . rawurlencode($feed), null]] as [$url, $post]) {
        $h = curl_init($url);
        curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 4, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_USERAGENT => 'tinyecho/' . VERSION, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS]
            + ($post !== null ? [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $post] : []));
        curl_exec($h);
        $code = (int)curl_getinfo($h, CURLINFO_HTTP_CODE);
        $ok = $ok || ($code >= 200 && $code < 300);
    }
    return $ok;
}

/** Pings for shows whose newest live episode is newer than the last ping (scheduled ones included). */
function ping_due(array $s): array {
    $done = [];
    foreach ($s['shows'] as $sh) {
        $eps = show_episodes($s, $sh['id']);
        if (!$eps || (int)$eps[0]['publishAt'] <= (int)$sh['pingedAt']) continue;
        ping_feed($sh);
        $done[] = $sh['id'];
    }
    if ($done) mutate(function (array &$x) use ($done) { foreach ($done as $id) if (isset($x['shows'][$id])) $x['shows'][$id]['pingedAt'] = time(); });
    return $done;
}

function youtube_id(string $u): string {
    if (preg_match('~(?:youtube(?:-nocookie)?\.com/(?:watch\?(?:.*&)?v=|embed/|live/|shorts/)|youtu\.be/)([\w-]{11})~', $u, $m)) return $m[1];
    return preg_match('/^[\w-]{11}$/', $u) ? $u : '';
}

function clean_url(string $u): string {
    $u = trim($u);
    return preg_match('~^https?://[^\s"<>]+$~i', $u) ? $u : '';
}

function clean_color(string $c, string $fallback): string {
    return preg_match('/^#[0-9a-fA-F]{6}$/', trim($c)) ? strtoupper(trim($c)) : $fallback;
}

/* ---------------- shows and episodes ---------------- */

function show_by_slug(array $s, string $slug): ?array {
    foreach ($s['shows'] as $sh) if ($sh['slug'] === $slug) return $sh;
    return null;
}

function is_live(array $e, ?int $now = null): bool {
    return $e['status'] === 'published' && is_array($e['audio']) && (int)$e['publishAt'] <= ($now ?? time());
}

/** Episodes of a show, newest first. $live: only those listeners can see. */
function show_episodes(array $s, string $showId, bool $live = true): array {
    $out = array_values(array_filter($s['episodes'], fn($e) => $e['show'] === $showId && (!$live || is_live($e))));
    usort($out, fn($a, $b) => [(int)$b['publishAt'], $b['created']] <=> [(int)$a['publishAt'], $a['created']]);
    return $out;
}

function episode_by_slug(array $s, string $showId, string $slug): ?array {
    foreach ($s['episodes'] as $e) if ($e['show'] === $showId && $e['slug'] === $slug) return $e;
    return null;
}

function unique_episode_slug(array $s, string $showId, string $want, string $selfId = ''): string {
    $base = $want = slugify($want);
    for ($i = 2; ; $i++) {
        $clash = false;
        foreach ($s['episodes'] as $e) if ($e['show'] === $showId && $e['id'] !== $selfId && $e['slug'] === $want) { $clash = true; break; }
        if (!$clash) return $want;
        $want = substr($base, 0, 56) . '-' . $i;
    }
}

function show_url(array $sh): string { return base_url() . rawurlencode($sh['slug']) . '/'; }
function feed_url(array $sh): string { return base_url() . rawurlencode($sh['slug']) . '/feed'; }
function episode_url(array $sh, array $e): string { return show_url($sh) . rawurlencode($e['slug']); }
function media_url(array $sh, string $file): string { return base_url() . 'media/' . rawurlencode($sh['id']) . '/' . rawurlencode($file); }
function cover_url(array $sh): string { return $sh['cover'] !== '' ? media_url($sh, $sh['cover']) : ''; }
function banner_url(array $sh): string { return $sh['banner'] !== '' ? media_url($sh, $sh['banner']) : ''; }
/** The small icon for browser tabs and home screens: its own, else the cover. */
function icon_url(array $sh): string { return $sh['icon'] !== '' ? media_url($sh, $sh['icon']) : cover_url($sh); }
function site_icon_url(array $s): string { return $s['settings']['siteIcon'] !== '' ? base_url() . 'media/_site/' . rawurlencode($s['settings']['siteIcon']) : ''; }
/** The one-line description: its own, else the start of the description. */
function show_summary(array $sh): string { return $sh['summary'] !== '' ? $sh['summary'] : text_plain($sh['description'], 160); }

/** The enclosure points at a counting address that forwards to the file. */
function play_url(array $sh, array $e): string {
    $ext = pathinfo((string)$e['audio']['file'], PATHINFO_EXTENSION);
    return show_url($sh) . 'play/' . rawurlencode($e['id']) . '.' . $ext;
}

const APPLE_CATEGORIES = [
    'Arts' => ['Books', 'Design', 'Fashion & Beauty', 'Food', 'Performing Arts', 'Visual Arts'],
    'Business' => ['Careers', 'Entrepreneurship', 'Investing', 'Management', 'Marketing', 'Non-Profit'],
    'Comedy' => ['Comedy Interviews', 'Improv', 'Stand-Up'],
    'Education' => ['Courses', 'How To', 'Language Learning', 'Self-Improvement'],
    'Fiction' => ['Comedy Fiction', 'Drama', 'Science Fiction'],
    'Government' => [],
    'History' => [],
    'Health & Fitness' => ['Alternative Health', 'Fitness', 'Medicine', 'Mental Health', 'Nutrition', 'Sexuality'],
    'Kids & Family' => ['Education for Kids', 'Parenting', 'Pets & Animals', 'Stories for Kids'],
    'Leisure' => ['Animation & Manga', 'Automotive', 'Aviation', 'Crafts', 'Games', 'Hobbies', 'Home & Garden', 'Video Games'],
    'Music' => ['Music Commentary', 'Music History', 'Music Interviews'],
    'News' => ['Business News', 'Daily News', 'Entertainment News', 'News Commentary', 'Politics', 'Sports News', 'Tech News'],
    'Religion & Spirituality' => ['Buddhism', 'Christianity', 'Hinduism', 'Islam', 'Judaism', 'Religion', 'Spirituality'],
    'Science' => ['Astronomy', 'Chemistry', 'Earth Sciences', 'Life Sciences', 'Mathematics', 'Natural Sciences', 'Nature', 'Physics', 'Social Sciences'],
    'Society & Culture' => ['Documentary', 'Personal Journals', 'Philosophy', 'Places & Travel', 'Relationships'],
    'Sports' => ['Baseball', 'Basketball', 'Cricket', 'Fantasy Sports', 'Football', 'Golf', 'Hockey', 'Rugby', 'Running', 'Soccer', 'Swimming', 'Tennis', 'Volleyball', 'Wilderness', 'Wrestling'],
    'Technology' => [],
    'True Crime' => [],
    'TV & Film' => ['After Shows', 'Film History', 'Film Interviews', 'Film Reviews', 'TV Reviews'],
];

/** "Leisure > Animation & Manga" → ['Leisure', 'Animation & Manga'] (sub may be ''). */
function split_category(string $c): array {
    [$main, $sub] = array_pad(array_map('trim', explode('>', $c, 2)), 2, '');
    if (!isset(APPLE_CATEGORIES[$main])) return ['Arts', ''];
    return [$main, in_array($sub, APPLE_CATEGORIES[$main], true) ? $sub : ''];
}

/** The main category first, then up to two more. Apple only reads the first. */
function show_categories(array $sh): array {
    $out = [$sh['category']];
    foreach ((array)$sh['categories'] as $c) if ($c !== '' && !in_array($c, $out, true)) $out[] = $c;
    return array_slice($out, 0, 3);
}

const LANGUAGES = ['de' => 'German', 'en' => 'English', 'en-GB' => 'English (UK)', 'en-US' => 'English (US)', 'ja' => 'Japanese', 'fr' => 'French', 'es' => 'Spanish', 'it' => 'Italian',
    'nl' => 'Dutch', 'pt' => 'Portuguese', 'pt-BR' => 'Portuguese (Brazil)', 'pl' => 'Polish', 'cs' => 'Czech', 'da' => 'Danish', 'sv' => 'Swedish', 'nb' => 'Norwegian', 'fi' => 'Finnish',
    'tr' => 'Turkish', 'el' => 'Greek', 'hu' => 'Hungarian', 'ro' => 'Romanian', 'uk' => 'Ukrainian', 'ru' => 'Russian', 'ar' => 'Arabic', 'he' => 'Hebrew', 'fa' => 'Persian',
    'hi' => 'Hindi', 'zh' => 'Chinese', 'zh-TW' => 'Chinese (Traditional)', 'ko' => 'Korean', 'th' => 'Thai', 'vi' => 'Vietnamese', 'id' => 'Indonesian', 'ms' => 'Malay', 'tl' => 'Tagalog', 'sw' => 'Swahili'];

/* People (Podcasting 2.0 podcast:person): a show keeps a list; hosts appear on the whole feed, anyone can be added to an episode. */
const PERSON_ROLES = ['host' => ['Host', 'cast'], 'co-host' => ['Co-host', 'cast'], 'guest' => ['Guest', 'cast'], 'producer' => ['Producer', 'creative direction'],
                      'editor' => ['Editor', 'audio post-production'], 'composer' => ['Composer', 'music production'], 'cover art designer' => ['Cover art designer', 'visuals']];

function person_img(array $sh, array $p): string { return $p['img'] !== '' ? media_url($sh, $p['img']) : ''; }

function person_tag(array $sh, array $p): string {
    $role = isset(PERSON_ROLES[$p['role']]) ? $p['role'] : 'host';
    $img = person_img($sh, $p);
    return '<podcast:person group="' . x(PERSON_ROLES[$role][1]) . '" role="' . x($role) . '"' . ($img !== '' ? ' img="' . x($img) . '"' : '')
        . ($p['href'] !== '' ? ' href="' . x($p['href']) . '"' : '') . '>' . x($p['name']) . '</podcast:person>';
}

function person_json(array $sh, array $p): array {
    return ['name' => $p['name'], 'role' => $p['role'], 'roleLabel' => PERSON_ROLES[$p['role']][0] ?? 'Host', 'image' => person_img($sh, $p), 'link' => $p['href']];
}

function person_by_id(array $sh, string $id): ?array {
    foreach ($sh['people'] as $p) if ($p['id'] === $id) return $p;
    return null;
}

/** Everyone in an episode, in the show's order. Nobody picked: [] (the show's lineup applies). Only guests picked: the regular crew plus them.
 *  Item-level podcast:person tags replace the show's in apps, so the regular crew has to be repeated. */
function episode_people(array $sh, array $e): array {
    $picked = array_values(array_filter($sh['people'], fn($p) => in_array($p['id'], (array)$e['people'], true)));
    if (!$picked) return [];
    $onlyGuests = !array_filter($picked, fn($p) => $p['role'] !== 'guest');
    return array_values(array_filter($sh['people'], fn($p) => in_array($p, $picked, true) || ($onlyGuests && $p['role'] !== 'guest')));
}

/* ---------------- looks ---------------- */

const FONTS = [
    'sans' => ['Sans', 'system-ui, -apple-system, "Segoe UI", Roboto, sans-serif'],
    'serif' => ['Serif', 'ui-serif, "Iowan Old Style", "Palatino Linotype", Palatino, Georgia, serif'],
    'rounded' => ['Rounded', 'ui-rounded, "SF Pro Rounded", "Arial Rounded MT Bold", system-ui, sans-serif'],
    'mono' => ['Mono', 'ui-monospace, "SF Mono", Menlo, Consolas, "Liberation Mono", monospace'],
];

/** Black or white, whichever reads better on $hex. */
function ink_for(string $hex): string {
    $c = array_map(fn($h) => hexdec($h) / 255, str_split(ltrim($hex, '#'), 2));
    $l = array_map(fn($v) => $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4, $c);
    $lum = 0.2126 * $l[0] + 0.7152 * $l[1] + 0.0722 * $l[2];
    return $lum > 0.4 ? '#111111' : '#FFFFFF';
}

/** CSS custom properties for a show's pages. Empty colors follow the visitor's light or dark mode. */
function theme_css(?array $sh): string {
    $accent = $sh ? clean_color($sh['accent'], '#3D5AFE') : '#3D5AFE';
    $v = ['--accent:' . $accent, '--accent-ink:' . ink_for($accent), '--font:' . (FONTS[$sh['font'] ?? 'sans'][1] ?? FONTS['sans'][1])];
    $bg = $sh ? clean_color($sh['bg'], '') : '';
    $fg = $sh ? clean_color($sh['fg'], '') : '';
    if ($bg !== '') { $v[] = '--bg:' . $bg; $v[] = 'color-scheme:' . (ink_for($bg) === '#FFFFFF' ? 'dark' : 'light'); if ($fg === '') $fg = ink_for($bg) === '#FFFFFF' ? '#F2F2F0' : '#161616'; }
    if ($fg !== '') $v[] = '--fg:' . $fg;
    return ':root{' . implode(';', $v) . '}';
}

/** What a show still needs before Apple and Spotify accept the feed. */
function show_problems(array $sh): array {
    $p = [];
    if ($sh['title'] === '') $p[] = 'a title';
    if ($sh['author'] === '') $p[] = 'an author';
    if ($sh['description'] === '') $p[] = 'a description';
    if ($sh['cover'] === '') $p[] = 'cover art';
    if ($sh['ownerEmail'] === '') $p[] = 'an owner email (Apple uses it to confirm the show is yours)';
    return $p;
}

/* ---------------- uploads ---------------- */

/** Checks the first bytes, so a renamed file of another kind is refused. */
function sniff_audio(string $path): string {
    $b = (string)file_get_contents($path, false, null, 0, 12);
    if (str_starts_with($b, 'ID3') || (strlen($b) > 1 && ord($b[0]) === 0xFF && (ord($b[1]) & 0xE0) === 0xE0)) return 'mp3';
    if (substr($b, 4, 4) === 'ftyp') return 'm4a';
    return '';
}

function upload_dir(): string {
    ensure_dir();
    $d = DATA_DIR . '/uploads';
    if (!is_dir($d)) mkdir($d, 0750, true);
    return $d;
}

/** Appends one chunk of a browser upload. Returns the finished upload's token on the last chunk. */
function receive_chunk(string $id, int $index, int $total, string $data): ?array {
    if (!preg_match('/^[a-f0-9]{16,40}$/', $id) || $index < 0 || $total < 1 || $index >= $total || $total > 4000) throw new RuntimeException('Bad upload request.');
    $part = upload_dir() . "/$id.part";
    $size = is_file($part) ? (int)filesize($part) : 0;
    if ($index === 0 && $size > 0) { unlink($part); $size = 0; }
    $have = is_file("$part.n") ? (int)file_get_contents("$part.n") : 0;
    if ($index > 0 && $index === $have - 1 && $index + 1 < $total) return null;   // a retried chunk that already arrived
    if ($index !== ($index === 0 ? 0 : $have)) throw new RuntimeException('Upload chunks arrived out of order. Please try again.');
    if ($size + strlen($data) > 2 * 1024 * 1024 * 1024) throw new RuntimeException('That file is too large.');
    if (file_put_contents($part, $data, FILE_APPEND | LOCK_EX) === false) throw new RuntimeException('Could not save the upload. Is the server full?');
    file_put_contents("$part.n", (string)($index + 1));
    if ($index + 1 < $total) return null;
    @unlink("$part.n");
    $ext = sniff_audio($part);
    if ($ext === '') { unlink($part); throw new RuntimeException('This doesn\'t look like an MP3 or M4A file.'); }
    rename($part, upload_dir() . "/$id.$ext");
    return ['token' => "$id.$ext", 'size' => (int)filesize(upload_dir() . "/$id.$ext"), 'type' => AUDIO_TYPES[$ext]];
}

/** Moves a finished upload into the show's media folder. Returns the file name. */
function claim_upload(string $token, array $sh, string $slug): array {
    if (!preg_match('/^([a-f0-9]{16,40})\.(mp3|m4a)$/', $token, $m)) throw new RuntimeException('Upload not found.');
    $src = upload_dir() . '/' . $token;
    if (!is_file($src)) throw new RuntimeException('The upload expired. Please upload the file again.');
    $name = substr($slug, 0, 50) . '-' . substr(bin2hex(random_bytes(4)), 0, 6) . '.' . $m[2];
    $dst = ensure_media($sh['id']) . '/' . $name;
    if (!rename($src, $dst)) throw new RuntimeException('Could not move the upload into media/.');
    @chmod($dst, 0644);
    return ['file' => $name, 'size' => (int)filesize($dst), 'type' => AUDIO_TYPES[$m[2]]];
}

/** Finished or half-finished uploads nobody saved, older than a day. */
function clean_uploads(): int {
    $n = 0;
    foreach (glob(DATA_DIR . '/uploads/*') ?: [] as $f) if (filemtime($f) < time() - 86400) { @unlink($f); $n++; }
    return $n;
}

function delete_media(array $sh, ?string $file): void {
    if (!$file || str_contains($file, '/') || str_contains($file, '..')) return;
    @unlink(MEDIA_DIR . '/' . $sh['id'] . '/' . $file);
}

/** Stores an uploaded cover image (from $_FILES). Returns [file name, warning]. */
function save_cover(array $f, array $sh, string $prefix = 'cover'): array {
    if (($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) throw new RuntimeException(match ((int)($f['error'] ?? 0)) {
        UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The image is larger than your server allows.',
        default => 'The image didn\'t arrive. Please try again.',
    });
    $info = @getimagesize($f['tmp_name']);
    $ext = match ($info[2] ?? 0) { IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', default => '' };
    if ($ext === '') throw new RuntimeException('Images must be JPEG or PNG.');
    [$w, $hgt] = $info;
    $warn = '';
    if ($prefix === 'cover' || $prefix === 'episode') {
        if ($w !== $hgt) $warn = "The image is $w × $hgt px. Apple and Spotify want a square image.";
        elseif ($w < 1400 || $w > 3000) $warn = "The image is $w px wide. Apple wants between 1400 and 3000 px.";
    } elseif ($prefix === 'banner') {
        if (abs($w / max(1, $hgt) - 3) > 0.2) $warn = "The banner is $w × $hgt px. It looks best at 3:1, for example 1500 × 500 px.";
    } elseif ($prefix === 'icon' && ($w !== $hgt || $w < 180)) {
        $warn = "The icon is $w × $hgt px. A square of at least 192 px works best.";
    }
    $name = $prefix . '-' . substr(bin2hex(random_bytes(4)), 0, 6) . '.' . $ext;
    $dst = ensure_media($sh['id']) . '/' . $name;
    if (!move_uploaded_file($f['tmp_name'], $dst)) throw new RuntimeException('Could not save the image.');
    @chmod($dst, 0644);
    return [$name, $warn];
}

/* ---------------- feed ---------------- */

function x(mixed $v): string {
    return htmlspecialchars((string)$v, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function cdata(string $v): string {
    return '<![CDATA[' . str_replace(']]>', ']]]]><![CDATA[>', $v) . ']]>';
}

function episode_html(array $e): string {
    $html = text_html($e['description']);
    // timestamps in the notes: Apple, Spotify and many apps make them clickable
    $ch = parse_chapters($e['chapters']);
    if ($ch && !preg_match('/\b\d{1,2}:\d{2}\b/', $e['description'])) {
        $html .= "\n<p>" . implode("<br>\n", array_map(fn($c) => fmt_dur($c['start']) . ' ' . h($c['title']), $ch)) . '</p>';
    }
    $more = [];
    if ($e['youtube'] !== '') $more[] = '<a href="' . h($e['youtube']) . '">Watch on YouTube</a>';
    if ($e['spotify'] !== '') $more[] = '<a href="' . h($e['spotify']) . '">Watch on Spotify</a>';
    return $html . ($more ? "\n<p>" . implode(' · ', $more) . '</p>' : '');
}

function build_feed(array $s, array $sh): string {
    [$cat, $sub] = split_category($sh['category']);
    $self = feed_url($sh);
    $link = $sh['website'] ?: show_url($sh);
    $eps = show_episodes($s, $sh['id']);
    $o = [];
    $o[] = '<?xml version="1.0" encoding="UTF-8"?>';
    $o[] = '<rss version="2.0" xmlns:itunes="http://www.itunes.com/dtds/podcast-1.0.dtd" xmlns:podcast="https://podcastindex.org/namespace/1.0" xmlns:atom="http://www.w3.org/2005/Atom" xmlns:content="http://purl.org/rss/1.0/modules/content/">';
    $o[] = '<channel>';
    $o[] = '<title>' . x($sh['title']) . '</title>';
    $o[] = '<link>' . x($link) . '</link>';
    $o[] = '<atom:link href="' . x($self) . '" rel="self" type="application/rss+xml"/>';
    $o[] = '<atom:link href="' . WEBSUB_HUB . '" rel="hub"/>';
    $o[] = '<description>' . cdata(text_html($sh['description'])) . '</description>';
    $o[] = '<language>' . x($sh['language']) . '</language>';
    if ($sh['copyright'] !== '') $o[] = '<copyright>' . x($sh['copyright']) . '</copyright>';
    $o[] = '<generator>tinyecho ' . VERSION . '</generator>';
    if ($eps) $o[] = '<lastBuildDate>' . date(DATE_RSS, (int)$eps[0]['publishAt']) . '</lastBuildDate>';
    $o[] = '<itunes:author>' . x($sh['author']) . '</itunes:author>';
    $o[] = '<itunes:owner><itunes:name>' . x($sh['ownerName'] ?: $sh['author']) . '</itunes:name>' . (!$sh['hideEmail'] && $sh['ownerEmail'] !== '' ? '<itunes:email>' . x($sh['ownerEmail']) . '</itunes:email>' : '') . '</itunes:owner>';
    if ($sh['cover'] !== '') {
        $o[] = '<itunes:image href="' . x(cover_url($sh)) . '"/>';
        $o[] = '<image><url>' . x(cover_url($sh)) . '</url><title>' . x($sh['title']) . '</title><link>' . x($link) . '</link></image>';
    }
    foreach (show_categories($sh) as $c) {
        [$cat, $sub] = split_category($c);
        $o[] = $sub !== '' ? '<itunes:category text="' . x($cat) . '"><itunes:category text="' . x($sub) . '"/></itunes:category>' : '<itunes:category text="' . x($cat) . '"/>';
    }
    $o[] = '<itunes:explicit>' . ($sh['explicit'] ? 'true' : 'false') . '</itunes:explicit>';
    $o[] = '<itunes:type>' . x($sh['type']) . '</itunes:type>';
    if ($sh['newFeedUrl'] !== '') $o[] = '<itunes:new-feed-url>' . x($sh['newFeedUrl']) . '</itunes:new-feed-url>';
    if ($sh['guid'] !== '') $o[] = '<podcast:guid>' . x($sh['guid']) . '</podcast:guid>';
    $o[] = '<podcast:locked' . (!$sh['hideEmail'] && $sh['ownerEmail'] !== '' ? ' owner="' . x($sh['ownerEmail']) . '"' : '') . '>' . ($sh['locked'] ? 'yes' : 'no') . '</podcast:locked>';
    if ($sh['block']) $o[] = '<itunes:block>Yes</itunes:block>';
    if ($sh['complete']) $o[] = '<itunes:complete>Yes</itunes:complete>';
    if ($sh['txt'] !== '') $o[] = '<podcast:txt purpose="verify">' . x($sh['txt']) . '</podcast:txt>';
    foreach ((array)$sh['funding'] as $f) if ($f['url'] !== '') $o[] = '<podcast:funding url="' . x($f['url']) . '">' . x($f['label'] ?: 'Support the show') . '</podcast:funding>';
    foreach ($sh['people'] as $p) if ($p['role'] !== 'guest') $o[] = person_tag($sh, $p);
    foreach ($eps as $e) {
        $o[] = '<item>';
        $o[] = '<title>' . x($e['title']) . '</title>';
        $o[] = '<link>' . x(episode_url($sh, $e)) . '</link>';
        $o[] = '<guid isPermaLink="false">' . x($e['guid']) . '</guid>';
        $o[] = '<pubDate>' . date(DATE_RSS, (int)$e['publishAt']) . '</pubDate>';
        $html = episode_html($e);
        $o[] = '<description>' . cdata($html) . '</description>';
        $o[] = '<content:encoded>' . cdata($html) . '</content:encoded>';
        $o[] = '<enclosure url="' . x(play_url($sh, $e)) . '" length="' . (int)$e['audio']['size'] . '" type="' . x($e['audio']['type']) . '"/>';
        if ($e['image'] !== '') $o[] = '<itunes:image href="' . x(media_url($sh, $e['image'])) . '"/>';
        if (parse_chapters($e['chapters'])) $o[] = '<podcast:chapters url="' . x(show_url($sh) . 'chapters/' . $e['id'] . '.json') . '" type="application/json+chapters"/>';
        if (is_array($e['transcript'])) $o[] = '<podcast:transcript url="' . x(media_url($sh, $e['transcript']['file'])) . '" type="' . x($e['transcript']['type']) . '" language="' . x($sh['language']) . '"/>';
        if ((int)($e['audio']['duration'] ?? 0) > 0) $o[] = '<itunes:duration>' . (int)$e['audio']['duration'] . '</itunes:duration>';
        $o[] = '<itunes:episodeType>' . x($e['kind']) . '</itunes:episodeType>';
        if ($e['number'] !== null) $o[] = '<itunes:episode>' . (int)$e['number'] . '</itunes:episode>';
        if ($e['season'] !== null) $o[] = '<itunes:season>' . (int)$e['season'] . '</itunes:season>';
        $o[] = '<itunes:explicit>' . ($e['explicit'] ? 'true' : 'false') . '</itunes:explicit>';
        if ($e['number'] !== null) $o[] = '<podcast:episode>' . (int)$e['number'] . '</podcast:episode>';
        if ($e['season'] !== null) $o[] = '<podcast:season>' . (int)$e['season'] . '</podcast:season>';
        foreach (episode_people($sh, $e) as $p) $o[] = person_tag($sh, $p);
        $o[] = '</item>';
    }
    $o[] = '</channel>';
    $o[] = '</rss>';
    return implode("\n", $o) . "\n";
}

/** HTML to paste into a website: the newest episodes, or one episode. */
function embed_code(array $sh, ?array $e = null): string {
    $src = show_url($sh) . 'embed' . ($e ? '/' . rawurlencode($e['slug']) : '');
    $title = $e ? $e['title'] . ' · ' . $sh['title'] : $sh['title'];
    return '<iframe src="' . h($src) . '" title="' . h($title) . '" width="100%" height="' . ($e ? 168 : 430) . '" style="border:0;border-radius:14px;max-width:760px" loading="lazy"></iframe>';
}

function episode_json(array $sh, array $e): array {
    return [
        'id' => $e['id'], 'title' => $e['title'], 'slug' => $e['slug'], 'number' => $e['number'], 'season' => $e['season'], 'type' => $e['kind'],
        'published' => date(DATE_ATOM, (int)$e['publishAt']), 'duration' => (int)($e['audio']['duration'] ?? 0),
        'description' => $e['description'], 'descriptionHtml' => text_html($e['description']),
        'audio' => play_url($sh, $e), 'audioType' => $e['audio']['type'], 'audioSize' => (int)$e['audio']['size'],
        'image' => $e['image'] !== '' ? media_url($sh, $e['image']) : cover_url($sh),
        'chapters' => parse_chapters($e['chapters']), 'transcript' => is_array($e['transcript']) ? media_url($sh, $e['transcript']['file']) : null,
        'page' => episode_url($sh, $e), 'embed' => show_url($sh) . 'embed/' . rawurlencode($e['slug']),
        'people' => array_map(fn($p) => person_json($sh, $p), episode_people($sh, $e)), 'youtube' => $e['youtube'], 'youtubeId' => youtube_id($e['youtube']), 'spotify' => $e['spotify'],
    ];
}

function show_json(array $s, array $sh): array {
    return [
        'show' => [
            'title' => $sh['title'], 'author' => $sh['author'], 'summary' => show_summary($sh), 'banner' => banner_url($sh), 'icon' => icon_url($sh),
            'funding' => array_values(array_filter((array)$sh['funding'], fn($f) => $f['url'] !== '')), 'description' => $sh['description'], 'descriptionHtml' => text_html($sh['description']),
            'language' => $sh['language'], 'cover' => cover_url($sh), 'feed' => feed_url($sh), 'page' => show_url($sh), 'website' => $sh['website'],
            'links' => (object)array_filter($sh['links']), 'accent' => $sh['accent'], 'background' => $sh['bg'], 'text' => $sh['fg'], 'font' => $sh['font'],
            'categories' => show_categories($sh), 'follow' => show_url($sh) . 'follow', 'embed' => show_url($sh) . 'embed',
            'people' => array_map(fn($p) => person_json($sh, $p), $sh['people']),
        ],
        'episodes' => array_map(fn($e) => episode_json($sh, $e), show_episodes($s, $sh['id'])),
        'generator' => 'tinyecho ' . VERSION,
    ];
}

/* ---------------- download counting ---------------- */

/** Counts a download once per listener, episode and day. Listeners are a daily-salted hash, never stored as IP. */
function count_download(string $episodeId): void {
    $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD' || preg_match('/bot|crawl|spider|slurp|preview|monitor|uptime|curl|wget|python|feedvalidator/i', $ua)) return;
    $range = (string)($_SERVER['HTTP_RANGE'] ?? '');
    if ($range !== '' && !preg_match('/^bytes=0-/', $range)) return;   // later parts of the same download
    ensure_dir();
    $fh = fopen(DATA_DIR . '/.stats-lock', 'c');
    flock($fh, LOCK_EX);
    try {
        $st = load_stats();
        $day = date('Y-m-d');
        if ($st['seen']['day'] !== $day) $st['seen'] = ['day' => $day, 'salt' => bin2hex(random_bytes(16)), 'keys' => []];
        $key = substr(hash('sha256', $st['seen']['salt'] . '|' . ($_SERVER['REMOTE_ADDR'] ?? '') . '|' . $ua . '|' . $episodeId), 0, 20);
        if (isset($st['seen']['keys'][$key])) return;
        $st['seen']['keys'][$key] = 1;
        $st['days'][$day][$episodeId] = (int)($st['days'][$day][$episodeId] ?? 0) + 1;
        $app = listener_app($ua);
        $st['apps'][$app] = (int)($st['apps'][$app] ?? 0) + 1;
        $dev = listener_device($ua);
        $st['devices'][$dev] = (int)($st['devices'][$dev] ?? 0) + 1;
        $st['hours'][(int)date('G')] = (int)($st['hours'][(int)date('G')] ?? 0) + 1;
        $st['weekdays'][(int)date('N')] = (int)($st['weekdays'][(int)date('N')] ?? 0) + 1;
        // Spotify fetches the file from its own servers, so its location says nothing about listeners
        if ($app !== 'Spotify') {
            require_once __DIR__ . '/geo.php';
            $g = geo_lookup((string)($_SERVER['REMOTE_ADDR'] ?? ''));
            if ($g) {
                $c = &$st['geo'][$g['cc']];
                $c = (is_array($c) ? $c : ['n' => $g['country'], 'c' => 0, 'r' => []]);
                $c['n'] = $g['country']; $c['c']++;
                $r = $g['region'] !== '' ? $g['region'] : '?';
                $c['r'][$r] = (int)($c['r'][$r] ?? 0) + 1;
                unset($c);
            }
        }
        side_save(STATS_FILE, $st);
    } finally {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
}

function listener_app(string $ua): string {
    foreach (['Podcasts/' => 'Apple Podcasts', 'AppleCoreMedia' => 'Apple Podcasts', 'Spotify' => 'Spotify', 'Overcast' => 'Overcast', 'Pocket Casts' => 'Pocket Casts', 'PocketCasts' => 'Pocket Casts',
              'Castro' => 'Castro', 'AntennaPod' => 'AntennaPod', 'Podcast Addict' => 'Podcast Addict', 'PodcastAddict' => 'Podcast Addict', 'Fountain' => 'Fountain', 'Castbox' => 'Castbox',
              'YouTube' => 'YouTube', 'Amazon' => 'Amazon Music', 'Deezer' => 'Deezer', 'Podimo' => 'Podimo'] as $needle => $name)
        if (stripos($ua, $needle) !== false) return $name;
    return preg_match('/Mozilla|Chrome|Safari|Firefox/i', $ua) ? 'Web browser' : 'Other';
}

function listener_device(string $ua): string {
    return match (true) {
        (bool)preg_match('/Alexa|Echo|Sonos|HomePod|CarPlay|Android ?Auto/i', $ua) => 'Speaker or car',
        (bool)preg_match('/watchOS|Apple ?Watch/i', $ua) => 'Apple Watch',
        (bool)preg_match('/iPhone|iPad|iPod|iOS|Castro/i', $ua) => 'iPhone or iPad',
        (bool)preg_match('/Android|AntennaPod|Podcast ?Addict/i', $ua) => 'Android',
        (bool)preg_match('/^Spotify/i', $ua) => 'Spotify servers',
        (bool)preg_match('/Macintosh|Mac OS X|macOS/i', $ua) => 'Mac',
        (bool)preg_match('/CFNetwork|Darwin|AppleCoreMedia/i', $ua) => 'Apple device',
        (bool)preg_match('/Windows/i', $ua) => 'Windows',
        (bool)preg_match('/CrOS|Linux/i', $ua) => 'Linux or ChromeOS',
        default => 'Other',
    };
}

function load_stats(): array {
    return side_load(STATS_FILE, ['days' => [], 'seen' => ['day' => '', 'salt' => '', 'keys' => []], 'apps' => [], 'devices' => [], 'hours' => [], 'weekdays' => [], 'geo' => []]);
}

/** Totals per episode, and per day for the last $days days. */
function stats_summary(array $st, int $days = 30): array {
    $per = []; $daily = [];
    for ($i = $days - 1; $i >= 0; $i--) $daily[date('Y-m-d', strtotime("-$i days"))] = 0;
    foreach ($st['days'] as $day => $eps) foreach ($eps as $id => $n) {
        $per[$id] = ($per[$id] ?? 0) + (int)$n;
        if (isset($daily[$day])) $daily[$day] += (int)$n;
    }
    return ['perEpisode' => $per, 'daily' => $daily, 'apps' => $st['apps'], 'devices' => $st['devices'], 'hours' => $st['hours'], 'weekdays' => $st['weekdays'], 'geo' => $st['geo']];
}

/* ---------------- updates (same mechanism as in slowww) ---------------- */

const UPDATE_SKIP = ['data', 'media', '.github', '.git', '.gitignore', 'README.md', 'LICENSE', 'LICENSE.md', 'LICENSE.txt'];
const RETIRED = [];   // shipped files that a newer version removed; deleted once after updating

function update_repo(array $s): string {
    $r = trim((string)($s['settings']['updateRepo'] ?: DEFAULT_REPO));
    $r = trim((string)preg_replace('~^(https?://)?(www\.)?github\.com/~i', '', $r), '/');
    $r = (string)preg_replace('~\.git$~', '', $r);
    if (!preg_match('~^[\w.-]+/[\w.-]+$~', $r)) throw new RuntimeException('Enter the GitHub repository under Settings → Updates, e.g. yourname/tinyecho.');
    return $r;
}

function gh_request(string $url, array $s, ?string $saveTo = null): array {
    $hdr = ['User-Agent: tinyecho-updater', 'Accept: application/vnd.github+json', 'X-GitHub-Api-Version: 2022-11-28'];
    if ($s['secrets']['gh'] !== '') $hdr[] = 'Authorization: Bearer ' . $s['secrets']['gh'];
    $h = curl_init($url);
    $o = [CURLOPT_HTTPHEADER => $hdr, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5, CURLOPT_TIMEOUT => 120, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_MAXFILESIZE => 30 * 1024 * 1024];
    $fh = null;
    if ($saveTo !== null) { $fh = fopen($saveTo, 'wb'); $o[CURLOPT_FILE] = $fh; } else $o[CURLOPT_RETURNTRANSFER] = true;
    curl_setopt_array($h, $o);
    $body = curl_exec($h);
    $code = (int)curl_getinfo($h, CURLINFO_HTTP_CODE);
    if ($fh) fclose($fh);
    if ($body === false && $code === 0) throw new RuntimeException('Could not reach GitHub.');
    return ['code' => $code, 'body' => is_string($body) ? $body : ''];
}

function check_update(array $s): array {
    $repo = update_repo($s);
    $r = gh_request("https://api.github.com/repos/$repo/releases/latest", $s);
    if ($r['code'] === 404) throw new RuntimeException("No published release found in $repo. Check the name, that the repository is public (or add a GitHub token), and that a release exists that isn't marked as pre-release.");
    $j = json_decode($r['body'], true);
    if ($r['code'] === 429 || ($r['code'] === 403 && stripos((string)($j['message'] ?? ''), 'rate limit') !== false)) throw new RuntimeException('GitHub limits requests without a token. Try again in an hour, or add a GitHub token.');
    if ($r['code'] === 401) throw new RuntimeException('GitHub rejected the token. Check or remove it under Updates.');
    if ($r['code'] !== 200 || !is_array($j) || empty($j['tag_name'])) throw new RuntimeException('GitHub answered with HTTP ' . $r['code'] . (!empty($j['message']) ? ': ' . str_clean($j['message'], 200) : '.'));
    $ver = ltrim((string)$j['tag_name'], 'vV');
    return [
        'repo' => $repo, 'tag' => (string)$j['tag_name'], 'version' => $ver, 'name' => str_clean($j['name'] ?? '', 200),
        'notes' => str_clean($j['body'] ?? '', 6000), 'published' => (string)($j['published_at'] ?? ''), 'url' => (string)($j['html_url'] ?? ''),
        'newer' => version_compare($ver, VERSION, '>'), 'checkedAt' => time(),
    ];
}

/** Relative paths of all program files below $dir (skips data/, media/, dotfiles, docs). */
function app_files(string $dir): array {
    $out = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if (!$f->isFile()) continue;
        $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($dir) + 1));
        $top = explode('/', $rel)[0];
        if (in_array($top, UPDATE_SKIP, true) || str_starts_with($top, '.') || str_ends_with(strtolower($rel), '.md')) continue;
        $out[] = $rel;
    }
    sort($out);
    return $out;
}

function cleanup_retired(array $s): void {
    if (($s['update']['cleaned'] ?? '') === VERSION) return;
    foreach (RETIRED as $rel) {
        $p = __DIR__ . '/' . $rel;
        if (is_link($p)) continue;
        try { if (is_dir($p)) rrmdir($p); elseif (is_file($p)) @unlink($p); } catch (Throwable) {}
    }
    mutate(function (array &$s) { $s['update']['cleaned'] = VERSION; });
}

function rrmdir(string $d): void {
    if (!is_dir($d)) return;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    @rmdir($d);
}

function safe_extract(string $zipFile, string $to): void {
    $zip = new ZipArchive();
    if ($zip->open($zipFile) !== true) throw new RuntimeException('The download is not a valid zip file.');
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $n = (string)$zip->getNameIndex($i);
        if (str_contains($n, '..') || str_starts_with($n, '/') || str_contains($n, '\\') || str_contains($n, ':')) { $zip->close(); throw new RuntimeException('Unsafe path in zip: ' . $n); }
    }
    $zip->extractTo($to);
    $zip->close();
}

/** The folder inside an extracted release that holds lib.php (GitHub wraps everything in "owner-repo-sha/"). */
function release_root(string $dir): string {
    if (is_file("$dir/lib.php")) return $dir;
    foreach (glob("$dir/*", GLOB_ONLYDIR) ?: [] as $d) if (is_file("$d/lib.php")) return $d;
    throw new RuntimeException('lib.php not found in the release. Is index.php at the top level of the repository?');
}

function file_version(string $lib): string {
    return preg_match("/const VERSION = '([^']+)'/", (string)@file_get_contents($lib), $m) ? $m[1] : '';
}

/** Copy files from $root into the app folder: assets first, PHP after, lib.php last; each file written atomically. */
function copy_into_app(string $root, array $files): void {
    usort($files, fn($a, $b) => [str_ends_with($a, '.php'), $a === 'lib.php', $a] <=> [str_ends_with($b, '.php'), $b === 'lib.php', $b]);
    foreach ($files as $f) {
        $dst = __DIR__ . '/' . $f;
        if (!is_dir(dirname($dst)) && !mkdir(dirname($dst), 0755, true)) throw new RuntimeException("Could not create folder for $f.");
        $tmp = $dst . '.new-' . bin2hex(random_bytes(3));
        if (!copy("$root/$f", $tmp) || !rename($tmp, $dst)) { @unlink($tmp); throw new RuntimeException("Could not write $f."); }
        if (str_ends_with($f, '.php') && function_exists('opcache_invalidate')) @opcache_invalidate($dst, true);
    }
}

function check_writable(array $files): void {
    foreach ($files as $f) {
        $t = __DIR__ . '/' . $f;
        $d = dirname($t);
        while (!is_dir($d)) $d = dirname($d);
        if ((is_file($t) && !is_writable($t)) || !is_writable($d)) throw new RuntimeException("PHP isn't allowed to change $f. Make the app folder and its files writable (e.g. 755/644 owned by the web user), or update by hand.");
    }
}

function list_backups(): array {
    $out = [];
    foreach (glob(DATA_DIR . '/backups/*.zip') ?: [] as $f) {
        preg_match('/^v([\w.\-]+?)_(\d{8}-\d{6})(?:-\d+)?\.zip$/', basename($f), $m);
        $out[] = ['name' => basename($f), 'version' => $m[1] ?? '?', 'at' => filemtime($f) ?: 0, 'size' => filesize($f) ?: 0];
    }
    usort($out, fn($a, $b) => $b['at'] <=> $a['at']);
    return $out;
}

function delete_backup(string $name): void {
    if (!in_array($name, array_column(list_backups(), 'name'), true)) throw new RuntimeException('Backup not found.');
    if (!@unlink(DATA_DIR . '/backups/' . $name)) throw new RuntimeException('Could not delete the backup.');
}

function make_backup(): string {
    ensure_dir();
    if (!is_dir(DATA_DIR . '/backups')) mkdir(DATA_DIR . '/backups', 0750, true);
    $ver = file_version(__DIR__ . '/lib.php') ?: VERSION;
    $base = DATA_DIR . '/backups/v' . $ver . '_' . date('Ymd-His');
    $path = $base . '.zip';
    for ($i = 2; is_file($path); $i++) $path = $base . '-' . $i . '.zip';
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) throw new RuntimeException('Could not create a backup in data/backups.');
    foreach (app_files(__DIR__) as $f) $zip->addFile(__DIR__ . '/' . $f, $f);
    $zip->close();
    foreach (array_slice(list_backups(), 5) as $old) @unlink(DATA_DIR . '/backups/' . $old['name']); // keep the newest 5
    return basename($path);
}

/** Validate an extracted release or backup and install it. Returns the installed version. */
function install_tree(string $root, ?string $expect): string {
    foreach (['index.php', 'admin.php', 'lib.php', 'cron.php', 'assets/admin.js', 'assets/admin.css', 'assets/site.css'] as $f)
        if (!is_file("$root/$f")) throw new RuntimeException("The package is missing $f.");
    $ver = file_version("$root/lib.php");
    if ($ver === '') throw new RuntimeException('No version number found in lib.php of the package.');
    if ($expect !== null && $ver !== $expect) throw new RuntimeException("The release is tagged v$expect but its lib.php says $ver. Set VERSION in lib.php to $expect before publishing the release.");
    $files = app_files($root);
    check_writable($files);
    make_backup();
    copy_into_app($root, $files);
    if (function_exists('opcache_reset')) @opcache_reset();
    return $ver;
}

function require_zip(): void {
    if (!class_exists('ZipArchive')) throw new RuntimeException('Your server lacks PHP\'s zip extension. Enable it in your hosting panel, or update by hand.');
}

function install_update(array $s): array {
    require_zip();
    $info = check_update($s);
    ensure_dir();
    $tmp = DATA_DIR . '/tmp-' . bin2hex(random_bytes(4));
    mkdir($tmp, 0750, true);
    try {
        $zipFile = "$tmp/release.zip";
        $r = gh_request('https://api.github.com/repos/' . $info['repo'] . '/zipball/' . rawurlencode($info['tag']), $s, $zipFile);
        if ($r['code'] !== 200 || filesize($zipFile) < 500) throw new RuntimeException('Download from GitHub failed (HTTP ' . $r['code'] . ').');
        safe_extract($zipFile, "$tmp/x");
        $ver = install_tree(release_root("$tmp/x"), $info['version']);
        return ['from' => VERSION, 'to' => $ver];
    } finally {
        rrmdir($tmp);
    }
}

function restore_backup(string $name): array {
    require_zip();
    if (!in_array($name, array_column(list_backups(), 'name'), true)) throw new RuntimeException('Backup not found.');
    $tmp = DATA_DIR . '/tmp-' . bin2hex(random_bytes(4));
    mkdir($tmp, 0750, true);
    try {
        safe_extract(DATA_DIR . '/backups/' . $name, $tmp);
        $ver = install_tree($tmp, null);
        return ['from' => VERSION, 'to' => $ver];
    } finally {
        rrmdir($tmp);
    }
}
