<?php
declare(strict_types=1);

// Built-in PHP server (php -S host:port index.php): hand real files to the server, but never data/.
if (PHP_SAPI === 'cli-server') {
    $p = (string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    if (preg_match('~^/data(/|$)~', $p)) { http_response_code(404); exit; }
    if ($p !== '/' && $p !== '/index.php' && is_file(__DIR__ . $p)) return false;
    $_SERVER['SCRIPT_NAME'] = '/index.php';   // the built-in server guesses a script name from addresses with a dot in them
}

define('TE', 1);
require __DIR__ . '/lib.php';
ini_set('display_errors', '0');

$s = load_state();
$path = isset($_GET['p']) ? (string)$_GET['p'] : (string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$bp = base_path();
if (!isset($_GET['p']) && str_starts_with($path, $bp)) $path = substr($path, strlen($bp));
$path = ltrim(rawurldecode($path), '/');
$parts = $path === '' ? [] : explode('/', $path);

function not_found(string $msg = 'Nothing here.'): never {
    http_response_code(404);
    page_head('Not found', null);
    echo '<main class="wrap narrow"><h1>Not found</h1><p class="muted">' . h($msg) . '</p><p><a href="' . h(base_path()) . '">Back to the start</a></p></main>';
    page_foot();
    exit;
}

function page_head(string $title, ?array $sh, string $extra = ''): void {
    $accent = $sh ? clean_color($sh['accent'], '#3D5AFE') : '#3D5AFE';
    $v = fn($f) => base_path() . $f . '?v=' . @filemtime(__DIR__ . '/' . $f);
    header('Content-Type: text/html; charset=utf-8');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    echo '<!DOCTYPE html><html lang="' . h($sh['language'] ?? 'en') . '"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">'
        . '<title>' . h($title) . '</title>'
        . '<link rel="stylesheet" href="' . h($v('assets/site.css')) . '">'
        . '<style>:root{--accent:' . $accent . '}</style>'
        . ($sh ? '<link rel="alternate" type="application/rss+xml" title="' . h($sh['title']) . '" href="' . h(feed_url($sh)) . '">' : '')
        . ($sh && $sh['cover'] ? '<link rel="icon" href="' . h(cover_url($sh)) . '">' : '')
        . $extra . '</head><body>';
}

function page_foot(): void {
    echo '<footer class="wrap foot"><span>Published with tinyecho</span></footer></body></html>';
}

function listen_links(array $sh): string {
    $l = [];
    $names = ['apple' => 'Apple Podcasts', 'spotify' => 'Spotify', 'youtube' => 'YouTube'];
    foreach ($names as $k => $n) if ($sh['links'][$k] !== '') $l[] = '<a class="chip" href="' . h($sh['links'][$k]) . '">' . $n . '</a>';
    $l[] = '<button class="chip" type="button" data-copy="' . h(feed_url($sh)) . '">Copy RSS feed</button>';
    return '<div class="chips">' . implode('', $l) . '</div>';
}

function copy_script(): string {
    return '<script>document.addEventListener("click",e=>{const b=e.target.closest("[data-copy]");if(!b)return;const t=document.createElement("textarea");t.value=b.dataset.copy;document.body.append(t);t.select();try{document.execCommand("copy");b.textContent="Copied"}catch(_){prompt("Copy this link:",b.dataset.copy)}t.remove()})</script>';
}

/* ---------- start page ---------- */
if (!$parts) {
    if ($path === '' && !is_file(STATE_FILE)) { header('Location: ' . base_path() . 'admin.php'); exit; }
    $title = $s['settings']['siteTitle'] ?: 'Podcasts';
    page_head($title, null);
    echo '<main class="wrap"><header class="site"><h1>' . h($title) . '</h1></header>';
    if ($s['settings']['listShows']) {
        $shows = array_filter($s['shows'], fn($sh) => show_episodes($s, $sh['id']) !== []);
        echo '<ul class="shows">';
        foreach ($shows as $sh) {
            echo '<li><a href="' . h(show_url($sh)) . '">'
                . ($sh['cover'] ? '<img src="' . h(cover_url($sh)) . '" alt="" loading="lazy">' : '<span class="nocover"></span>')
                . '<b>' . h($sh['title']) . '</b><span class="muted">' . h($sh['author']) . '</span></a></li>';
        }
        echo '</ul>';
        if (!$shows) echo '<p class="muted">Nothing published yet.</p>';
    }
    echo '</main>';
    page_foot();
    exit;
}

if ($parts[0] === 'admin') { header('Location: ' . base_path() . 'admin.php'); exit; }

$sh = show_by_slug($s, $parts[0]);
if (!$sh) not_found();
if (count($parts) === 1) { header('Location: ' . show_url($sh), true, 301); exit; }
$sub = $parts[1];

/* ---------- feed ---------- */
if ($sub === 'feed' && count($parts) === 2) {
    $xml = build_feed($s, $sh);
    $etag = '"' . md5($xml) . '"';
    header('Content-Type: application/xml; charset=utf-8');
    header('Cache-Control: public, max-age=300');
    header('ETag: ' . $etag);
    header('Access-Control-Allow-Origin: *');
    if (trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) { http_response_code(304); exit; }
    echo $xml;
    exit;
}

/* ---------- episode list for your own website ---------- */
if ($sub === 'episodes.json' && count($parts) === 2) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: public, max-age=300');
    header('Access-Control-Allow-Origin: *');
    echo json_encode(show_json($s, $sh), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    exit;
}

/* ---------- counted download → the file ---------- */
if ($sub === 'play' && count($parts) === 3 && preg_match('/^([a-f0-9]{8,32})\.(mp3|m4a)$/', $parts[2], $m)) {
    $e = $s['episodes'][$m[1]] ?? null;
    if (!$e || $e['show'] !== $sh['id'] || !is_live($e)) not_found('This episode is not available.');
    try { count_download($e['id']); } catch (Throwable) {}
    header('Cache-Control: no-store');
    header('Location: ' . media_url($sh, $e['audio']['file']), true, 302);
    exit;
}

/* ---------- show page ---------- */
if ($sub === '' && count($parts) === 2) {
    $eps = show_episodes($s, $sh['id']);
    page_head($sh['title'], $sh, '<meta name="description" content="' . h(mb_substr($sh['description'], 0, 160)) . '">'
        . ($sh['cover'] ? '<meta property="og:image" content="' . h(cover_url($sh)) . '">' : '') . '<meta property="og:title" content="' . h($sh['title']) . '">');
    echo '<main class="wrap">';
    echo '<header class="show">' . ($sh['cover'] ? '<img class="cover" src="' . h(cover_url($sh)) . '" alt="">' : '')
        . '<div><h1>' . h($sh['title']) . '</h1><p class="muted">' . h($sh['author']) . '</p><div class="desc">' . text_html($sh['description']) . '</div>' . listen_links($sh) . '</div></header>';
    echo '<section class="eps">';
    if (!$eps) echo '<p class="muted">The first episode is on its way.</p>';
    foreach ($eps as $e) {
        echo '<article class="ep"><a class="ep-title" href="' . h(episode_url($sh, $e)) . '"><h2>' . h($e['title']) . '</h2></a>'
            . '<p class="meta">' . ep_meta($e) . '</p>'
            . '<p class="teaser">' . h(mb_strimwidth(preg_replace('/\s+/', ' ', $e['description']), 0, 220, '…')) . '</p>'
            . '<audio controls preload="none" src="' . h(play_url($sh, $e)) . '"></audio></article>';
    }
    echo '</section></main>' . copy_script();
    page_foot();
    exit;
}

function ep_meta(array $e): string {
    $bits = [];
    if ($e['kind'] === 'trailer') $bits[] = 'Trailer';
    elseif ($e['kind'] === 'bonus') $bits[] = 'Bonus';
    if ($e['number'] !== null) $bits[] = ($e['season'] !== null ? 'S' . (int)$e['season'] . ' · ' : '') . 'Episode ' . (int)$e['number'];
    $bits[] = date('j M Y', (int)$e['publishAt']);
    if ((int)($e['audio']['duration'] ?? 0) > 0) $bits[] = max(1, (int)round($e['audio']['duration'] / 60)) . ' min';
    return h(implode(' · ', $bits));
}

/* ---------- episode page ---------- */
if (count($parts) === 2) {
    $e = episode_by_slug($s, $sh['id'], $sub);
    if (!$e || !is_live($e)) not_found('This episode is not available.');
    page_head($e['title'] . ' · ' . $sh['title'], $sh, '<meta name="description" content="' . h(mb_substr($e['description'], 0, 160)) . '">'
        . '<meta property="og:title" content="' . h($e['title']) . '">' . ($sh['cover'] ? '<meta property="og:image" content="' . h(cover_url($sh)) . '">' : ''));
    $yt = youtube_id($e['youtube']);
    echo '<main class="wrap narrow"><p class="back"><a href="' . h(show_url($sh)) . '">← ' . h($sh['title']) . '</a></p>'
        . '<article class="episode"><h1>' . h($e['title']) . '</h1><p class="meta">' . ep_meta($e) . '</p>'
        . ($yt ? '<div class="video"><iframe src="https://www.youtube-nocookie.com/embed/' . h($yt) . '" title="' . h($e['title']) . '" loading="lazy" allow="encrypted-media; picture-in-picture; fullscreen" referrerpolicy="strict-origin-when-cross-origin" allowfullscreen></iframe></div>' : '')
        . '<audio controls preload="none" src="' . h(play_url($sh, $e)) . '"></audio>'
        . '<div class="desc">' . episode_html($e) . '</div>'
        . listen_links($sh) . '</article></main>' . copy_script();
    page_foot();
    exit;
}

not_found();
