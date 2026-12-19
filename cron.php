<?php
declare(strict_types=1);
define('TE', 1);
require __DIR__ . '/lib.php';

// Optional. Run from the command line (php cron.php) or via URL: cron.php?key=YOUR_CRON_KEY (shown in Settings).
// Scheduled episodes don't need it: they appear on their own when their time comes.
ini_set('display_errors', '0');
header('Content-Type: text/plain; charset=utf-8');
$s = load_state();
if (PHP_SAPI !== 'cli' && !hash_equals($s['auth']['cron'], (string)($_GET['key'] ?? ''))) { http_response_code(403); exit("Forbidden\n"); }
set_time_limit(300);
cleanup_retired($s);

$log = ['uploads: ' . clean_uploads() . ' removed'];
// scheduled episodes that went live: tell WebSub and the Podcast Index
$log[] = 'pings: ' . count(ping_due(load_state()));
// the location database comes out once a month; refresh it a few days in
require_once __DIR__ . '/geo.php';
if (geo_ready() && ($s['geo']['month'] ?? '') !== date('Y-m') && (int)date('j') >= 3) {
    try {
        $month = geo_update();
        mutate(function (array &$x) use ($month) { $x['geo'] = ['month' => $month, 'at' => time(), 'error' => '']; });
        $log[] = "locations: updated to $month";
    } catch (Throwable $e) {
        mutate(function (array &$x) use ($e) { $x['geo']['error'] = $e->getMessage(); });
        $log[] = 'locations error: ' . $e->getMessage();
    }
}
try {
    $s = load_state();
    if (!empty($s['settings']['autoUpdate']) && time() - (int)$s['update']['checkedAt'] > 20 * 3600) {
        $info = check_update($s);
        mutate(function (array &$x) use ($info) { $x['update']['checkedAt'] = time(); $x['update']['latest'] = $info; });
        if ($info['newer']) {
            $res = install_update(load_state());
            mutate(function (array &$x) use ($res) { $x['update']['log'][] = ['from' => $res['from'], 'to' => $res['to'], 'at' => time(), 'how' => 'auto']; $x['update']['log'] = array_slice($x['update']['log'], -20); if (is_array($x['update']['latest'])) $x['update']['latest']['newer'] = false; });
            $log[] = 'update: installed v' . $res['to'];
        } else $log[] = 'update: up to date';
    }
} catch (Throwable $e) {
    $log[] = 'update error: ' . $e->getMessage();
}
echo date('c') . ' ' . implode(' | ', $log) . "\n";
