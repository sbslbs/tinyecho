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

/* ---------- page parts ---------- */

function asset(string $f): string { return base_path() . $f . '?v=' . @filemtime(__DIR__ . '/' . $f); }

function not_found(string $msg = 'Nothing here.'): never {
    http_response_code(404);
    page_head('Not found', null);
    echo '<main class="wrap narrow"><h1>Not found</h1><p class="muted">' . h($msg) . '</p><p><a href="' . h(base_path()) . '">Back to the start</a></p></main>';
    page_foot();
    exit;
}

function page_head(string $title, ?array $sh, string $extra = '', string $bodyClass = ''): void {
    header('Content-Type: text/html; charset=utf-8');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    echo '<!DOCTYPE html><html lang="' . h($sh['language'] ?? 'en') . '"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">'
        . '<title>' . h($title) . '</title>'
        . '<link rel="stylesheet" href="' . h(asset('assets/site.css')) . '">'
        . '<style>' . theme_css($sh) . '</style>'
        . ($sh ? '<link rel="alternate" type="application/rss+xml" title="' . h($sh['title']) . '" href="' . h(feed_url($sh)) . '">' : '')
        . page_icons($sh)
        . $extra . '</head><body' . ($bodyClass ? ' class="' . $bodyClass . '"' : '') . '>';
}

function page_icons(?array $sh): string {
    global $s;
    $icon = $sh ? icon_url($sh) : site_icon_url($s);
    return $icon !== '' ? '<link rel="icon" href="' . h($icon) . '"><link rel="apple-touch-icon" href="' . h($icon) . '">' : '';
}

/** Structured data, so search engines understand the show and its episodes. */
function json_ld(array $d): string {
    return '<script type="application/ld+json">' . str_replace('</', '<\/', json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '</script>';
}

function funding_chips(array $sh): string {
    $o = '';
    foreach ((array)$sh['funding'] as $f) if ($f['url'] !== '') $o .= '<a class="chip fund" href="' . h($f['url']) . '" rel="noopener">' . h($f['label'] ?: 'Support the show') . '</a>';
    return $o;
}

function page_foot(bool $player = false): void {
    if ($player) echo '<script src="' . h(asset('assets/player.js')) . '"></script>';
    echo '<footer class="wrap foot"><span>Published with tinyecho</span></footer>' . copy_script() . '</body></html>';
}

function meta_tags(array $sh, string $title, string $desc, string $image = ''): string {
    $desc = text_plain($desc, 200);
    $image = $image ?: (banner_url($sh) ?: cover_url($sh));
    return '<meta name="description" content="' . h(mb_strimwidth($desc, 0, 160, '…')) . '">'
        . '<meta property="og:title" content="' . h($title) . '"><meta property="og:description" content="' . h($desc) . '"><meta property="og:site_name" content="' . h($sh['title']) . '">'
        . ($image ? '<meta property="og:image" content="' . h($image) . '"><meta name="twitter:card" content="' . (banner_url($sh) && $image === banner_url($sh) ? 'summary_large_image' : 'summary') . '">' : '');
}

function copy_script(): string {
    return '<script>document.addEventListener("click",e=>{const b=e.target.closest("[data-copy]");if(!b)return;const t=document.createElement("textarea");t.value=b.dataset.copy;t.style.position="fixed";t.style.opacity="0";document.body.append(t);t.select();let ok=false;try{ok=document.execCommand("copy")}catch(_){}t.remove();if(!ok){prompt("Copy this link:",b.dataset.copy);return}const w=b.textContent;b.textContent="Copied";setTimeout(()=>b.textContent=w,1500)})</script>';
}

const ICON_PLAY = '<svg class="i-play" viewBox="0 0 24 24" aria-hidden="true"><path d="M8 5.5v13l10.5-6.5z"/></svg><svg class="i-pause" viewBox="0 0 24 24" aria-hidden="true"><path d="M7 5h3.5v14H7zM13.5 5H17v14h-3.5z"/></svg>';

function ep_meta(array $e, bool $long = true): string {
    $bits = [];
    if ($e['kind'] === 'trailer') $bits[] = 'Trailer';
    elseif ($e['kind'] === 'bonus') $bits[] = 'Bonus';
    if ($long && $e['number'] !== null) $bits[] = ($e['season'] !== null ? 'S' . (int)$e['season'] . ' · ' : '') . 'Episode ' . (int)$e['number'];
    $bits[] = date('j M Y', (int)$e['publishAt']);
    if ((int)($e['audio']['duration'] ?? 0) > 0) $bits[] = max(1, (int)round($e['audio']['duration'] / 60)) . ' min';
    return implode(' · ', $bits);
}

/** A play button that the shared player picks up. */
/** What the shared player needs to know about an episode, as data attributes. */
function play_data(array $sh, array $e): string {
    $ch = array_map(fn($c) => [$c['start'], $c['title']], parse_chapters($e['chapters']));
    return 'data-src="' . h(play_url($sh, $e)) . '" data-title="' . h($e['title']) . '" data-meta="' . h(ep_meta($e, false)) . '" data-dur="' . (int)($e['audio']['duration'] ?? 0) . '"'
        . ($ch ? ' data-chapters="' . h(json_encode($ch, JSON_UNESCAPED_UNICODE)) . '"' : '');
}

function play_button(array $sh, array $e, string $class = 'play'): string {
    return '<button type="button" class="' . $class . '" ' . play_data($sh, $e) . ' aria-label="Play ' . h($e['title']) . '">' . ICON_PLAY . '</button>';
}

function player_bar(string $class, bool $preselect = false): string {
    $prev = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 5h2v14H6zM19 5.5v13L9.5 12z"/></svg>';
    $next = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M16 5h2v14h-2zM5 5.5v13L14.5 12z"/></svg>';
    return '<div class="player ' . $class . '" data-player' . ($preselect ? ' data-preselect' : ' hidden') . '>'
        . '<button type="button" class="play big" data-toggle aria-label="Play or pause">' . ICON_PLAY . '</button>'
        . '<div class="pl-body"><div class="pl-title" data-title></div><div class="pl-ch" data-chapter hidden></div>'
        . '<div class="pl-track"><input type="range" min="0" max="0" step="1" value="0" data-seek aria-label="Position"><div class="pl-marks" data-marks aria-hidden="true"></div></div>'
        . '<div class="pl-row"><span data-time>0:00</span><span class="pl-skip">'
        . '<button type="button" class="pl-chap" data-chap="-1" aria-label="Previous chapter" hidden>' . $prev . '</button>'
        . '<button type="button" data-skip="-15" aria-label="Back 15 seconds">−15</button><button type="button" data-skip="30" aria-label="Forward 30 seconds">+30</button>'
        . '<button type="button" class="pl-chap" data-chap="1" aria-label="Next chapter" hidden>' . $next . '</button></span></div></div></div>';
}

/** Buttons for podcast apps. Apple, Spotify and YouTube when the show has links; the rest subscribe straight from the feed. */
function app_links(array $sh): array {
    $feed = feed_url($sh);
    $bare = (string)preg_replace('~^https?://~', '', $feed);
    $l = [];
    $l['Apple Podcasts'] = $sh['links']['apple'] ?: 'podcast://' . $bare;
    if ($sh['links']['spotify']) $l['Spotify'] = $sh['links']['spotify'];
    if ($sh['links']['youtube']) $l['YouTube'] = $sh['links']['youtube'];
    $l['Overcast'] = 'overcast://x-callback-url/add?url=' . rawurlencode($feed);
    $l['Pocket Casts'] = 'pktc://subscribe/' . $bare;
    $l['AntennaPod'] = 'https://antennapod.org/deeplink/subscribe?url=' . rawurlencode($feed) . '&title=' . rawurlencode($sh['title']);
    return $l;
}

function person_cards(array $sh, array $people): string {
    if (!$people) return '';
    $o = '<ul class="people">';
    foreach ($people as $p) {
        $img = person_img($sh, $p);
        $inner = ($img ? '<img src="' . h($img) . '" alt="" loading="lazy">' : '<span class="avatar">' . h(mb_strtoupper(mb_substr($p['name'], 0, 1))) . '</span>')
            . '<b>' . h($p['name']) . '</b><span class="muted">' . h(PERSON_ROLES[$p['role']][0] ?? '') . '</span>';
        $o .= '<li>' . ($p['href'] ? '<a href="' . h($p['href']) . '" rel="noopener">' . $inner . '</a>' : '<div>' . $inner . '</div>') . '</li>';
    }
    return $o . '</ul>';
}

/* ---------- start page ---------- */
if (!$parts) {
    if (!is_file(STATE_FILE)) { header('Location: ' . base_path() . 'admin.php'); exit; }
    $title = $s['settings']['siteTitle'] ?: 'Podcasts';
    page_head($title, null, $s['settings']['siteDescription'] !== '' ? '<meta name="description" content="' . h(text_plain($s['settings']['siteDescription'], 160)) . '">' : '');
    echo '<main class="wrap"><header class="site">' . (site_icon_url($s) ? '<img class="site-icon" src="' . h(site_icon_url($s)) . '" alt="">' : '') . '<h1>' . h($title) . '</h1>'
        . ($s['settings']['siteDescription'] !== '' ? '<div class="desc">' . text_html($s['settings']['siteDescription']) . '</div>' : '') . '</header>';
    if ($s['settings']['listShows']) {
        $shows = array_filter($s['shows'], fn($sh) => show_episodes($s, $sh['id']) !== []);
        echo '<ul class="shows">';
        foreach ($shows as $sh) {
            echo '<li><a href="' . h(show_url($sh)) . '">'
                . ($sh['cover'] ? '<img src="' . h(cover_url($sh)) . '" alt="" loading="lazy">' : '<span class="nocover"></span>')
                . '<b>' . h($sh['title']) . '</b><span class="muted">' . h($sh['author']) . '</span><span class="sum">' . h(show_summary($sh)) . '</span></a></li>';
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
    if ($sh['redirect'] && $sh['newFeedUrl'] !== '') { header('Location: ' . $sh['newFeedUrl'], true, 301); exit; }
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

/* ---------- chapters (Podcasting 2.0 JSON) ---------- */
if ($sub === 'chapters' && count($parts) === 3 && preg_match('/^([a-f0-9]{8,32})\.json$/', $parts[2], $m)) {
    $e = $s['episodes'][$m[1]] ?? null;
    if (!$e || $e['show'] !== $sh['id'] || !is_live($e)) not_found('This episode is not available.');
    header('Content-Type: application/json+chapters; charset=utf-8');
    header('Access-Control-Allow-Origin: *');
    header('Cache-Control: public, max-age=300');
    echo json_encode(chapters_json($e), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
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

$eps = show_episodes($s, $sh['id']);

/* ---------- embedded player (for other websites) ---------- */
if ($sub === 'embed' && count($parts) <= 3) {
    $one = isset($parts[2]) && $parts[2] !== '' ? episode_by_slug($s, $sh['id'], $parts[2]) : null;
    if (isset($parts[2]) && $parts[2] !== '' && (!$one || !is_live($one))) not_found('This episode is not available.');
    $list = $one ? [$one] : array_slice($eps, 0, 50);
    header('Content-Security-Policy: frame-ancestors *');
    page_head($sh['title'], $sh, '<meta name="robots" content="noindex">', 'embed' . ($one ? ' single' : ''));
    $first = $list[0] ?? null;
    echo '<div class="em-top">' . ($sh['cover'] ? '<a href="' . h($one ? episode_url($sh, $one) : show_url($sh)) . '" target="_blank" rel="noopener"><img class="em-cover" src="' . h(cover_url($sh)) . '" alt=""></a>' : '')
        . '<div class="em-main"><a class="em-show" href="' . h(show_url($sh)) . '" target="_blank" rel="noopener">' . h($sh['title']) . '</a>';
    if ($first) echo player_bar('em-player', true);
    else echo '<p class="muted">The first episode is on its way.</p>';
    echo '</div></div>';
    if (!$one && count($list) > 1) {
        echo '<ol class="em-list">';
        foreach ($list as $e) echo '<li><button type="button" ' . play_data($sh, $e) . '>'
            . '<span class="em-t">' . h($e['title']) . '</span><span class="em-d">' . h(((int)($e['audio']['duration'] ?? 0)) ? fmt_dur((int)$e['audio']['duration']) : '') . '</span></button></li>';
        echo '</ol>';
    } elseif ($first) {
        echo '<span hidden>' . play_button($sh, $first) . '</span>';
    }
    echo '<a class="em-follow" href="' . h(show_url($sh)) . 'follow" target="_blank" rel="noopener">Follow</a>';
    echo '<script src="' . h(asset('assets/player.js')) . '"></script></body></html>';
    exit;
}

/* ---------- follow page ---------- */
if ($sub === 'follow' && count($parts) === 2) {
    page_head('Follow ' . $sh['title'], $sh, meta_tags($sh, $sh['title'], show_summary($sh)), 'follow');
    echo '<main class="wrap narrow"><div class="fw">' . ($sh['cover'] ? '<img class="fw-cover" src="' . h(cover_url($sh)) . '" alt="">' : '')
        . '<h1>' . h($sh['title']) . '</h1><p class="muted">' . h($sh['author']) . '</p>' . '<p class="fw-sum">' . h(show_summary($sh)) . '</p>'
        . '<h2>Follow in your podcast app</h2><div class="fw-apps">';
    foreach (app_links($sh) as $name => $url) echo '<a class="fw-app" href="' . h($url) . '" rel="noopener">' . h($name) . '</a>';
    echo '</div><h3>Or add it by address</h3><div class="fw-feed"><code>' . h(feed_url($sh)) . '</code><button type="button" class="chip" data-copy="' . h(feed_url($sh)) . '">Copy</button></div>'
        . '<p class="muted small">Paste it into any podcast app under "Add by URL".</p>'
        . '<p class="fw-back"><a href="' . h(show_url($sh)) . '">Listen here instead →</a></p></div></main>';
    page_foot();
    exit;
}

/* ---------- show page ---------- */
if ($sub === '' && count($parts) === 2) {
    $ld = ['@context' => 'https://schema.org', '@type' => 'PodcastSeries', 'name' => $sh['title'], 'description' => text_plain($sh['description']), 'url' => show_url($sh),
        'webFeed' => feed_url($sh), 'image' => cover_url($sh), 'inLanguage' => $sh['language'], 'author' => ['@type' => 'Person', 'name' => $sh['author']]];
    page_head($sh['title'], $sh, meta_tags($sh, $sh['title'], show_summary($sh)) . json_ld($ld), 'show-page');
    echo '<main class="wrap">';
    if ($sh['banner']) echo '<div class="banner" style="background-image:url(\'' . h(banner_url($sh)) . '\')" role="img" aria-label=""></div>';
    echo '<header class="show' . ($sh['banner'] ? ' with-banner' : '') . '">' . ($sh['cover'] ? '<img class="cover" src="' . h(cover_url($sh)) . '" alt="">' : '')
        . '<div class="show-text"><h1>' . h($sh['title']) . '</h1><p class="muted">' . h($sh['author']) . '</p>' . ($sh['summary'] !== '' ? '<p class="sum">' . h($sh['summary']) . '</p>' : '')
        . '<div class="actions"><a class="btn primary" href="' . h(show_url($sh)) . 'follow">Follow</a>'
        . ($eps ? '<button type="button" class="btn" data-play-latest>' . ICON_PLAY . ' Newest episode</button>' : '') . '</div></div></header>';
    echo '<div class="tabs" role="tablist"><button type="button" role="tab" aria-selected="true" aria-controls="t-eps" id="b-eps">Episodes</button><button type="button" role="tab" aria-selected="false" aria-controls="t-about" id="b-about">About</button></div>';
    echo '<section class="eps" id="t-eps" role="tabpanel" aria-labelledby="b-eps">';
    if (!$eps) echo '<p class="muted">The first episode is on its way.</p>';
    foreach ($eps as $e) {
        echo '<article class="ep">' . play_button($sh, $e) . '<div class="ep-body"><a class="ep-title" href="' . h(episode_url($sh, $e)) . '"><h2>' . h($e['title']) . '</h2></a>'
            . '<p class="meta">' . h(ep_meta($e)) . (youtube_id($e['youtube']) ? ' · <span class="badge">Video</span>' : '') . '</p>'
            . '<p class="teaser">' . h(text_plain($e['description'], 220)) . '</p></div></article>';
    }
    echo '</section>';
    echo '<section class="about" id="t-about" role="tabpanel" aria-labelledby="b-about" hidden><div class="desc">' . text_html($sh['description']) . '</div>';
    if ($sh['people']) echo '<h3>People</h3>' . person_cards($sh, $sh['people']);
    $cats = array_map(fn($c) => str_replace(' > ', ' › ', $c), show_categories($sh));
    echo '<h3>Listen</h3><div class="chips">';
    foreach (['apple' => 'Apple Podcasts', 'spotify' => 'Spotify', 'youtube' => 'YouTube'] as $k => $n) if ($sh['links'][$k]) echo '<a class="chip" href="' . h($sh['links'][$k]) . '">' . $n . '</a>';
    echo '<a class="chip" href="' . h(show_url($sh)) . 'follow">Other apps</a><button class="chip" type="button" data-copy="' . h(feed_url($sh)) . '">Copy RSS feed</button></div>';
    if (funding_chips($sh)) echo '<h3>Support</h3><div class="chips">' . funding_chips($sh) . '</div>';
    echo '<dl class="facts"><dt>Category</dt><dd>' . h(implode(', ', $cats)) . '</dd><dt>Episodes</dt><dd>' . count($eps) . '</dd>'
        . ($sh['website'] ? '<dt>Website</dt><dd><a href="' . h($sh['website']) . '">' . h(preg_replace('~^https?://(www\.)?~', '', rtrim($sh['website'], '/'))) . '</a></dd>' : '')
        . ($sh['copyright'] ? '<dt>Copyright</dt><dd>' . h($sh['copyright']) . '</dd>' : '') . '</dl></section>';
    echo '</main>' . player_bar('dock');
    echo '<script>(()=>{const t=[...document.querySelectorAll(".tabs [role=tab]")];const show=id=>{t.forEach(b=>{const on=b.getAttribute("aria-controls")===id;b.setAttribute("aria-selected",on);document.getElementById(b.getAttribute("aria-controls")).hidden=!on})};t.forEach(b=>b.addEventListener("click",()=>{show(b.getAttribute("aria-controls"));history.replaceState(null,"",b.id==="b-about"?"#about":location.pathname)}));if(location.hash==="#about")show("t-about");const l=document.querySelector("[data-play-latest]");if(l)l.addEventListener("click",()=>document.querySelector(".eps [data-src]").click())})()</script>';
    page_foot(true);
    exit;
}

/* ---------- episode page ---------- */
if (count($parts) === 2) {
    $e = episode_by_slug($s, $sh['id'], $sub);
    if (!$e || !is_live($e)) not_found('This episode is not available.');
    $img = $e['image'] !== '' ? media_url($sh, $e['image']) : '';
    $ld = ['@context' => 'https://schema.org', '@type' => 'PodcastEpisode', 'name' => $e['title'], 'url' => episode_url($sh, $e), 'datePublished' => date('c', (int)$e['publishAt']),
        'description' => text_plain($e['description']), 'image' => $img ?: cover_url($sh), 'associatedMedia' => ['@type' => 'MediaObject', 'contentUrl' => play_url($sh, $e)],
        'partOfSeries' => ['@type' => 'PodcastSeries', 'name' => $sh['title'], 'url' => show_url($sh)]];
    if ((int)($e['audio']['duration'] ?? 0) > 0) $ld['timeRequired'] = 'PT' . (int)$e['audio']['duration'] . 'S';
    page_head($e['title'] . ' · ' . $sh['title'], $sh, meta_tags($sh, $e['title'], $e['description'], $img) . json_ld($ld), 'episode-page');
    $chapters = parse_chapters($e['chapters']);
    $tr = transcript_paragraphs($sh, $e);
    $yt = youtube_id($e['youtube']);
    $people = episode_people($sh, $e) ?: array_values(array_filter($sh['people'], fn($p) => $p['role'] !== 'guest'));
    echo '<main class="wrap narrow"><p class="back"><a href="' . h(show_url($sh)) . '">← ' . h($sh['title']) . '</a></p>'
        . '<article class="episode">' . ($img ? '<img class="ep-image" src="' . h($img) . '" alt="">' : '') . '<h1>' . h($e['title']) . '</h1><p class="meta">' . h(ep_meta($e)) . '</p>'
        . ($yt ? '<div class="video"><iframe src="https://www.youtube-nocookie.com/embed/' . h($yt) . '" title="' . h($e['title']) . '" loading="lazy" allow="encrypted-media; picture-in-picture; fullscreen" referrerpolicy="strict-origin-when-cross-origin" allowfullscreen></iframe></div>' : '')
        . player_bar('inline', true) . '<span hidden>' . play_button($sh, $e) . '</span>'
        . ($chapters ? '<h3>Chapters</h3><ol class="chapters">' . implode('', array_map(fn($c) => '<li><button type="button" data-at="' . (int)$c['start'] . '"><span class="t">' . fmt_dur($c['start']) . '</span>' . h($c['title']) . '</button>' . ($c['url'] ? ' <a href="' . h($c['url']) . '" rel="noopener" aria-label="Link for ' . h($c['title']) . '">↗</a>' : '') . '</li>', $chapters)) . '</ol>' : '')
        . '<div class="desc">' . text_html($e['description']) . ($e['youtube'] || $e['spotify'] ? '<p>' . implode(' · ', array_filter([$e['youtube'] ? '<a href="' . h($e['youtube']) . '">Watch on YouTube</a>' : '', $e['spotify'] ? '<a href="' . h($e['spotify']) . '">Watch on Spotify</a>' : ''])) . '</p>' : '') . '</div>'
        . ($tr ? '<details class="transcript"><summary>Transcript</summary>' . implode('', array_map(fn($p) => '<p><button type="button" class="t" data-at="' . $p['t'] . '">' . fmt_dur($p['t']) . '</button><span>' . ($p['speaker'] !== '' ? '<b>' . h($p['speaker']) . '</b> ' : '') . h($p['text']) . '</span></p>', $tr)) . '</details>' : '')
        . ($people ? '<h3>People</h3>' . person_cards($sh, $people) : '')
        . '<div class="actions"><a class="btn primary" href="' . h(show_url($sh)) . 'follow">Follow ' . h($sh['title']) . '</a>' . str_replace('chip fund', 'btn', funding_chips($sh)) . '</div></article></main>';
    page_foot(true);
    exit;
}

not_found();
