<?php
declare(strict_types=1);
if (!defined('TE')) { http_response_code(404); exit; }

/* Country and region of a listener, looked up in the free DB-IP City Lite database
 * (CC BY 4.0, https://db-ip.com). The IP address is only used for the lookup and never stored.
 * A small MaxMind DB (MMDB) reader, so no extension or library is needed. */

const GEO_DIR = DATA_DIR . '/geo';
const GEO_FILE = GEO_DIR . '/city.mmdb';

final class Mmdb {
    private $fh;
    private int $nodes;
    private int $rec;
    private int $treeSize;
    private int $ipv4Start = -1;
    private int $ipVersion;
    public array $meta;

    public function __construct(string $file) {
        $this->fh = @fopen($file, 'rb');
        if (!$this->fh) throw new RuntimeException('Location database not found.');
        $size = (int)filesize($file);
        $tailLen = min($size, 128 * 1024);
        fseek($this->fh, $size - $tailLen);
        $tail = (string)fread($this->fh, $tailLen);
        $pos = strrpos($tail, "\xAB\xCD\xEFMaxMind.com");
        if ($pos === false) throw new RuntimeException('Not a valid location database.');
        $metaStart = $size - $tailLen + $pos + 14;
        [$this->meta] = $this->decode($metaStart, $metaStart);
        $this->nodes = (int)$this->meta['node_count'];
        $this->rec = (int)$this->meta['record_size'];
        $this->ipVersion = (int)$this->meta['ip_version'];
        if (!in_array($this->rec, [24, 28, 32], true)) throw new RuntimeException('Unsupported location database.');
        $this->treeSize = intdiv($this->rec * 2, 8) * $this->nodes;
    }

    public function __destruct() { if ($this->fh) fclose($this->fh); }

    private function read(int $off, int $len): string {
        fseek($this->fh, $off);
        $b = (string)fread($this->fh, $len);
        if (strlen($b) !== $len) throw new RuntimeException('The location database is damaged.');
        return $b;
    }

    private function record(int $node, int $bit): int {
        $bytes = intdiv($this->rec * 2, 8);
        $b = $this->read($node * $bytes, $bytes);
        if ($this->rec === 24) return unpack('N', "\0" . substr($b, $bit * 3, 3))[1];
        if ($this->rec === 32) return unpack('N', substr($b, $bit * 4, 4))[1];
        $mid = ord($b[3]);
        return $bit === 0 ? (($mid & 0xF0) << 20) | unpack('N', "\0" . substr($b, 0, 3))[1]
                          : (($mid & 0x0F) << 24) | unpack('N', "\0" . substr($b, 4, 3))[1];
    }

    /** The data record for an IP address, or null. */
    public function get(string $ip): ?array {
        $packed = @inet_pton($ip);
        if ($packed === false) return null;
        $bits = strlen($packed) * 8;
        $node = 0;
        if ($bits === 32 && $this->ipVersion === 6) {
            if ($this->ipv4Start < 0) { $n = 0; for ($i = 0; $i < 96 && $n < $this->nodes; $i++) $n = $this->record($n, 0); $this->ipv4Start = $n; }
            $node = $this->ipv4Start;
        }
        for ($i = 0; $i < $bits && $node < $this->nodes; $i++) {
            $bit = (ord($packed[$i >> 3]) >> (7 - ($i & 7))) & 1;
            $node = $this->record($node, $bit);
        }
        if ($node <= $this->nodes) return null;
        $dataStart = $this->treeSize + 16;
        $off = $dataStart + ($node - $this->nodes - 16);
        [$val] = $this->decode($off, $dataStart);
        return is_array($val) ? $val : null;
    }

    /** Decodes one value at $off. Returns [value, offset after it]. */
    private function decode(int $off, int $base): array {
        $ctrl = ord($this->read($off++, 1));
        $type = $ctrl >> 5;
        if ($type === 1) {   // pointer
            $ss = ($ctrl >> 3) & 3; $v = $ctrl & 7;
            $p = match ($ss) {
                0 => ($v << 8) | ord($this->read($off, 1)),
                1 => (($v << 16) | unpack('n', $this->read($off, 2))[1]) + 2048,
                2 => (($v << 24) | unpack('N', "\0" . $this->read($off, 3))[1]) + 526336,
                default => unpack('N', $this->read($off, 4))[1],
            };
            [$val] = $this->decode($base + $p, $base);
            return [$val, $off + $ss + 1];
        }
        if ($type === 0) $type = 7 + ord($this->read($off++, 1));
        $size = $ctrl & 0x1F;
        if ($size >= 29) {
            $n = $size - 28;
            $x = unpack('N', str_pad($this->read($off, $n), 4, "\0", STR_PAD_LEFT))[1];
            $off += $n;
            $size = match ($n) { 1 => 29 + $x, 2 => 285 + $x, default => 65821 + $x };
        }
        switch ($type) {
            case 2: return [$size ? $this->read($off, $size) : '', $off + $size];
            case 3: return [unpack('E', $this->read($off, 8))[1], $off + 8];
            case 4: return [$size ? $this->read($off, $size) : '', $off + $size];
            case 5: case 6: case 9: case 10:
                $v = 0;
                if ($size) foreach (str_split($this->read($off, $size)) as $c) $v = $v * 256 + ord($c);
                return [$v, $off + $size];
            case 8:
                $v = $size ? unpack('N', str_pad($this->read($off, $size), 4, "\0", STR_PAD_LEFT))[1] : 0;
                if ($v >= 0x80000000) $v -= 0x100000000;
                return [$v, $off + $size];
            case 7:
                $m = [];
                for ($i = 0; $i < $size; $i++) { [$k, $off] = $this->decode($off, $base); [$v, $off] = $this->decode($off, $base); $m[(string)$k] = $v; }
                return [$m, $off];
            case 11:
                $a = [];
                for ($i = 0; $i < $size; $i++) { [$v, $off] = $this->decode($off, $base); $a[] = $v; }
                return [$a, $off];
            case 14: return [$size !== 0, $off];
            case 15: return [unpack('G', $this->read($off, 4))[1], $off + 4];
            default: throw new RuntimeException('Unknown data in the location database.');
        }
    }
}

function geo_ready(): bool { return is_file(GEO_FILE); }

/** ['cc' => 'DE', 'country' => 'Germany', 'region' => 'Berlin'] or null. */
function geo_lookup(string $ip): ?array {
    static $db = null;
    if (!geo_ready() || $ip === '') return null;
    try {
        $db ??= new Mmdb(GEO_FILE);
        $r = $db->get($ip);
    } catch (Throwable) { return null; }
    $cc = (string)($r['country']['iso_code'] ?? '');
    if (!preg_match('/^[A-Z]{2}$/', $cc)) return null;
    return ['cc' => $cc, 'country' => (string)($r['country']['names']['en'] ?? $cc), 'region' => (string)($r['subdivisions'][0]['names']['en'] ?? '')];
}

/** Downloads this month's database (or last month's, early in a month) and replaces the old one. */
function geo_update(): string {
    if (!function_exists('gzopen')) throw new RuntimeException('Your server lacks PHP\'s zlib extension.');
    if (!is_dir(GEO_DIR)) mkdir(GEO_DIR, 0750, true);
    @set_time_limit(600);
    $gz = GEO_DIR . '/download.gz';
    $got = '';
    foreach ([date('Y-m'), date('Y-m', strtotime('first day of last month'))] as $month) {
        $h = curl_init("https://download.db-ip.com/free/dbip-city-lite-$month.mmdb.gz");
        $fh = fopen($gz, 'wb');
        curl_setopt_array($h, [CURLOPT_FILE => $fh, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 500, CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_USERAGENT => 'tinyecho/' . VERSION, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS]);
        $ok = curl_exec($h);
        $code = (int)curl_getinfo($h, CURLINFO_HTTP_CODE);
        fclose($fh);
        if ($ok && $code === 200 && filesize($gz) > 1000000) { $got = $month; break; }
    }
    if ($got === '') { @unlink($gz); throw new RuntimeException('Could not download the location database from db-ip.com. Try again later.'); }
    $tmp = GEO_DIR . '/city.mmdb.new';
    $in = gzopen($gz, 'rb'); $out = fopen($tmp, 'wb');
    while (!gzeof($in)) { $chunk = gzread($in, 1 << 20); if ($chunk === false || fwrite($out, $chunk) === false) break; }
    gzclose($in); fclose($out); @unlink($gz);
    try { $test = new Mmdb($tmp); $test->get('8.8.8.8'); unset($test); }
    catch (Throwable $e) { @unlink($tmp); throw new RuntimeException('The downloaded location database is damaged. Try again later.'); }
    rename($tmp, GEO_FILE);
    return $got;
}

function geo_remove(): void {
    @unlink(GEO_FILE);
}

/** Flag emoji for a country code. */
function flag(string $cc): string {
    if (!preg_match('/^[A-Z]{2}$/', $cc)) return '';
    return mb_chr(0x1F1E6 + ord($cc[0]) - 65) . mb_chr(0x1F1E6 + ord($cc[1]) - 65);
}
