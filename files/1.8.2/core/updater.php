<?php
/**
 * Bench CMS — updates (Admin → Updates)
 *
 * How it works
 *  - Each release is published as a zip plus a small manifest (stable.json) on the
 *    release channel. The manifest is signed (Ed25519) by the release workflow; the
 *    zip's SHA-256 is in the manifest, and every file's SHA-256 is in the zip's
 *    core/bench-files.json. Nothing is installed unless all three check out, so a
 *    hacked download server can't push code to sites.
 *  - Updates replace only the files Bench ships. content/, uploads/, custom/ and
 *    config.php are never touched. Shipped files you changed are backed up first;
 *    a customised .htaccess or web.config is kept and the new one saved next to it
 *    as .htaccess.new / web.config.new.
 *  - Before installing, the files being replaced are backed up. After installing,
 *    the site's home page and admin are loaded; if either fails, the update is
 *    rolled back automatically.
 *  - Works without PHP's sodium and zip extensions, which some hosts (e.g. Fasthosts)
 *    don't offer: signatures are then checked with the bundled pure-PHP Ed25519 code
 *    (core/vendor/sodium_compat), and instead of the zip, only the files that changed
 *    are downloaded one by one from the release channel and checked against the
 *    signed file list.
 *  - Sites check once every 12 hours, after a public page view or during an admin
 *    visit. Where PHP can't carry on after sending a page (plain FastCGI/CGI, Apache
 *    module), the page view asks the site itself to do it in a separate request.
 *  - Fix releases (1.5.0 → 1.5.1) install by themselves unless turned off; bigger
 *    releases wait for someone to click Update.
 *
 * config.php options: 'updates' => false turns all of this off (e.g. for sites
 * deployed from Git). 'update_url' / 'update_public_key' point a site at another
 * release channel (used by the tests).
 */

declare(strict_types=1);

const BENCH_UPDATE_URL = 'https://raw.githubusercontent.com/LobsterDM/bench-releases/main/stable.json';
// Public half of the release signing key (base64). The private half is the
// BENCH_SIGNING_KEY secret in the GitHub repo and never leaves GitHub.
const BENCH_UPDATE_KEY = 'HJaRdQleoaQg05IBW2lTFtt8ZFuddchwlvXhOTioDGo=';
const BENCH_UPDATE_EVERY = 43200; // seconds between checks (12 hours)
const BENCH_UPDATE_BACKUPS = 3;   // previous versions kept for rollback
const BENCH_UPDATE_SPAWN_WAIT = 600;    // least time between background requests; doubles each time one gets no result
const BENCH_UPDATE_TOKEN_TTL = 300;     // how long a background request's token works
const BENCH_UPDATE_RETRY_AFTER = 86400; // wait before retrying a release undone because the server wasn't answering
const BENCH_UPDATE_OVERDUE = 172800;    // a fix release still not installed after this long gets a warning

function bench_updates_dir(): string
{
    return BENCH_CONTENT . '/_updates';
}

function bench_updates_enabled(): bool
{
    return cfg('updates', true) !== false;
}

function bench_update_key(): string
{
    return (string) (cfg('update_public_key') ?: BENCH_UPDATE_KEY);
}

/**
 * Releases carry a second signature, ECDSA P-256 over SHA-256 (stable.json.ecsig), for
 * servers that can't check Ed25519: 32-bit PHP without sodium (some Windows hosting).
 * PHP's OpenSSL extension checks it there. This is the public half, as PEM.
 */
const BENCH_UPDATE_KEY_EC = '-----BEGIN PUBLIC KEY-----
MFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAEjZeree+mudXQcBsiKDJXIf3QldyJ
5PzLQzR/VAOYhdXglnZfVkMhGcIkiAVCdYcada16o2q9WlOKzQVLjDwj5g==
-----END PUBLIC KEY-----';

function bench_update_key_ec(): string
{
    return trim((string) (cfg('update_public_key_ec') ?: BENCH_UPDATE_KEY_EC));
}

/** True when this server checks releases' Ed25519 signature; false when it uses the ECDSA one. */
function bench_update_uses_ed25519(): bool
{
    return function_exists('sodium_crypto_sign_verify_detached') || PHP_INT_SIZE >= 8;
}

function bench_update_url(): string
{
    return (string) (cfg('update_url') ?: BENCH_UPDATE_URL);
}

function bench_update_status(): array
{
    return store_read('_updates/status', []) + ['checked' => 0, 'latest' => null, 'error' => null, 'site_url' => ''];
}

function bench_update_settings(): array
{
    $s = store_read('_updates/settings', []) + ['auto' => 'patch', 'skip' => []];
    // A site deployed with Git should be updated through Git, not behind its back
    if (bench_is_git_checkout()) {
        $s['auto'] = 'off';
    }
    return $s;
}

function bench_is_git_checkout(): bool
{
    return is_dir(BENCH_ROOT . '/.git');
}

function bench_update_log(): array
{
    return store_read('_updates/log', []);
}

function bench_update_log_add(string $event, string $message, array $extra = []): void
{
    $log = bench_update_log();
    array_unshift($log, ['time' => date('c'), 'event' => $event, 'message' => $message] + $extra);
    store_write('_updates/log', array_slice($log, 0, 30), false);
}

/** Downloads the release zip, checks it, and reads every file from it. Returns [list, files]. */
function bench_update_fetch_zip(array $m, string $zipFile): array
{
    $to = $m['version'];
    // 1. Download and check the package against the signed manifest
    [$code, $zipData] = bench_http_get($m['package'], max(1024, (int) $m['size'] + 1024), 120);
    if ($code !== 200) {
        throw new RuntimeException("The update package couldn't be downloaded (HTTP $code).");
    }
    if (strlen($zipData) !== $m['size'] || !hash_equals($m['sha256'], hash('sha256', $zipData))) {
        throw new RuntimeException('The downloaded package doesn\'t match the signed release, so it wasn\'t installed.');
    }
    file_put_contents($zipFile, $zipData);
    unset($zipData);

    // 2. Read every file and check it against the package's file list
    $zip = new ZipArchive();
    if ($zip->open($zipFile) !== true) {
        throw new RuntimeException('The update package couldn\'t be opened.');
    }
    $list = json_decode((string) $zip->getFromName('core/bench-files.json'), true);
    if (!is_array($list['files'] ?? null) || ($list['version'] ?? '') !== $to) {
        throw new RuntimeException('The update package has no valid file list.');
    }
    $new = $list['files'];
    $files = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = (string) $zip->getNameIndex($i);
        if (substr($name, -1) === '/') {
            continue;
        }
        if ($name === 'core/bench-files.json') {
            continue;
        }
        if (!bench_update_path_ok($name) || !isset($new[$name])) {
            throw new RuntimeException('The update package contains an unexpected file: ' . $name);
        }
        $data = $zip->getFromIndex($i);
        if ($data === false || !hash_equals((string) $new[$name], hash('sha256', $data))) {
            throw new RuntimeException('A file in the update package is damaged: ' . $name);
        }
        $files[$name] = $data;
    }
    $zip->close();
    if (count($files) !== count($new)) {
        throw new RuntimeException('The update package is missing files.');
    }
    $files['core/bench-files.json'] = json_encode($list, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    return [$list, $files];
}

/**
 * The no-zip way to get a release: downloads the signed file list, then each file
 * that differs from what's installed, from the release channel's unpacked copy
 * ($m['files']). Every file is checked against the list, whose SHA-256 is in the
 * signed manifest. Files already identical are read from disk. Returns [list, files].
 */
function bench_update_fetch_files(array $m): array
{
    $base = (string) ($m['files'] ?? '');
    $listHash = (string) ($m['file_list_sha256'] ?? '');
    if (!preg_match('#^https?://#', $base) || !preg_match('/^[a-f0-9]{64}$/', $listHash)) {
        throw new RuntimeException("This release can only be installed with PHP's zip extension, which this server doesn't have. Upload it by FTP instead.");
    }
    $base = rtrim($base, '/');
    $url = fn(string $rel) => $base . '/' . implode('/', array_map('rawurlencode', explode('/', $rel)));
    [$code, $json] = bench_http_get($url('core/bench-files.json'), 1024 * 1024, 30);
    if ($code !== 200) {
        throw new RuntimeException("The release's file list couldn't be downloaded (HTTP $code).");
    }
    if (!hash_equals($listHash, hash('sha256', $json))) {
        throw new RuntimeException('The downloaded file list doesn\'t match the signed release, so nothing was installed.');
    }
    $list = json_decode($json, true);
    if (!is_array($list['files'] ?? null) || ($list['version'] ?? '') !== $m['version']) {
        throw new RuntimeException('The release has no valid file list.');
    }
    $files = [];
    foreach ($list['files'] as $rel => $hash) {
        $rel = (string) $rel;
        if (!bench_update_path_ok($rel) || $rel === 'core/bench-files.json' || !preg_match('/^[a-f0-9]{64}$/', (string) $hash)) {
            throw new RuntimeException('The release lists an unexpected file: ' . $rel);
        }
        $target = BENCH_ROOT . '/' . $rel;
        if (is_file($target) && hash_equals($hash, (string) hash_file('sha256', $target))) {
            $files[$rel] = (string) file_get_contents($target); // already up to date
            continue;
        }
        [$code, $data] = bench_http_get($url($rel), 20 * 1024 * 1024, 60);
        if ($code !== 200) {
            throw new RuntimeException("$rel couldn't be downloaded (HTTP $code), so nothing was installed.");
        }
        if (!hash_equals($hash, hash('sha256', $data))) {
            throw new RuntimeException("$rel doesn't match the signed release, so nothing was installed.");
        }
        $files[$rel] = $data;
    }
    $files['core/bench-files.json'] = $json;
    return [$list, $files];
}

/** Things that would stop an update from working on this server. */
function bench_update_problems(bool $checkWritable = true): array
{
    $p = [];
    if (!bench_updates_enabled()) {
        $p[] = "Updates are turned off in config.php ('updates' => false).";
    }
    if (bench_update_key() === '' || strlen((string) base64_decode(bench_update_key(), true)) !== 32) {
        $p[] = "This copy of Bench has no release signing key, so it can't check updates are genuine.";
    }
    if (!bench_update_uses_ed25519()) {
        // 32-bit PHP without sodium checks the ECDSA signature with OpenSSL
        if (!function_exists('openssl_verify')) {
            $p[] = "This server runs 32-bit PHP without the sodium or OpenSSL extensions, so it can't check updates are genuine. Ask your host to enable PHP's OpenSSL extension.";
        } elseif (bench_update_key_ec() === '') {
            $p[] = 'This server runs 32-bit PHP without the sodium extension, and this copy of Bench has no second release key for that. Upload the latest Bench by FTP.';
        }
    } elseif (!function_exists('sodium_crypto_sign_verify_detached') && !is_file(BENCH_SODIUM_COMPAT . '/src/Core/Ed25519.php')) {
        $p[] = "PHP's sodium extension is missing and Bench's built-in replacement (core/vendor/sodium_compat) isn't there, so updates can't be checked. Upload Bench again by FTP.";
    }
    if (!function_exists('curl_init') && !ini_get('allow_url_fopen')) {
        $p[] = 'PHP can\'t make web requests on this server (no curl, allow_url_fopen off), so it can\'t download updates.';
    }
    if ($checkWritable) {
        $bad = [];
        foreach (['', 'core', 'admin', 'assets', 'themes', 'plugins'] as $d) {
            $path = BENCH_ROOT . ($d === '' ? '' : '/' . $d);
            if (is_dir($path) && !is_writable($path)) {
                $bad[] = $d ?: 'the main Bench folder';
            }
        }
        if ($bad) {
            $p[] = 'PHP can\'t write to ' . implode(', ', $bad) . ', so it can\'t replace Bench\'s files. Updates can still be installed by uploading the new version by FTP.';
        }
    }
    return $p;
}

/* ------------------------------------------------------------------ *
 * Release channel
 * ------------------------------------------------------------------ */

/** GET a URL. https only (plain http allowed for localhost, for testing). Returns [status, body]. */
function bench_http_get(string $url, int $maxBytes = 50 * 1024 * 1024, int $timeout = 20): array
{
    $host = (string) parse_url($url, PHP_URL_HOST);
    $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
    if (!($scheme === 'https' || ($scheme === 'http' && in_array($host, ['localhost', '127.0.0.1', '::1'], true)))) {
        throw new RuntimeException('Refusing to download from a non-HTTPS address: ' . $url);
    }
    // Older PHP may send "HTTPS://…" in plain text (CVE-2026-128064): always use lower case
    $url = $scheme . substr($url, strpos($url, ':'));
    $ua = 'Bench/' . BENCH_VERSION . ' (+updates)';
    // Some servers (notably Windows/IIS hosting such as Fasthosts) have no list of trusted
    // certificate authorities, so every HTTPS download fails with "unable to get local
    // issuer certificate". Bench then retries with its own copy of the Mozilla list.
    // Certificates are still checked; only where the list of trusted authorities comes from changes.
    $bundle = is_file(BENCH_CA_BUNDLE) ? BENCH_CA_BUNDLE : null;
    if (function_exists('curl_init')) {
        $fetch = function (?string $cainfo) use ($url, $maxBytes, $timeout, $ua): array {
            $ch = curl_init($url);
            $body = '';
            $opts = [
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 5,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
                CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_USERAGENT => $ua,
                CURLOPT_HTTPHEADER => ['Cache-Control: no-cache'],
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (&$body, $maxBytes) {
                    $body .= $chunk;
                    return strlen($body) > $maxBytes ? 0 : strlen($chunk);
                },
            ];
            if ($cainfo !== null) {
                $opts[CURLOPT_CAINFO] = $cainfo;
            }
            curl_setopt_array($ch, $opts);
            $ok = curl_exec($ch);
            $res = [$ok !== false, (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $body, curl_errno($ch), curl_error($ch)];
            curl_close($ch);
            return $res;
        };
        [$ok, $status, $body, $errno, $err] = $fetch(null);
        // 60: certificate couldn't be verified; 77: the server's configured CA file is missing
        if (!$ok && $bundle !== null && (in_array($errno, [60, 77], true) || stripos($err, 'certificate') !== false)) {
            [$ok, $status, $body, $errno, $err] = $fetch($bundle);
        }
        if (!$ok) {
            throw new RuntimeException(strlen($body) > $maxBytes ? 'Download is larger than expected.' : 'Couldn\'t connect: ' . $err);
        }
        return [$status, $body];
    }
    // Without curl, PHP's own HTTP client would follow a redirect to http://, so redirects
    // are followed here instead: at most 5, each to https:// on the same host or GitHub.
    $get = function (?string $cafile) use ($url, $maxBytes, $timeout, $ua) {
        $ssl = ['verify_peer' => true, 'verify_peer_name' => true];
        if ($cafile !== null) {
            $ssl['cafile'] = $cafile;
        }
        $ctx = stream_context_create(['http' => ['timeout' => $timeout, 'user_agent' => $ua, 'ignore_errors' => true, 'follow_location' => 0, 'max_redirects' => 1], 'ssl' => $ssl]);
        $current = $url;
        for ($hops = 0; ; $hops++) {
            $http_response_header = [];
            $body = @file_get_contents($current, false, $ctx, 0, $maxBytes + 1);
            $headers = $http_response_header;
            if ($body === false) {
                return [false, $headers];
            }
            $status = 0;
            $location = null;
            foreach ($headers as $hdr) {
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $hdr, $m)) {
                    $status = (int) $m[1];
                    $location = null;
                } elseif (preg_match('/^Location:\s*(\S+)/i', $hdr, $m)) {
                    $location = $m[1];
                }
            }
            if (!in_array($status, [301, 302, 303, 307, 308], true) || $location === null) {
                return [$body, $headers];
            }
            if ($hops >= 5) {
                throw new RuntimeException('Too many redirects downloading ' . $url . '.');
            }
            $current = bench_http_redirect_target($current, $location, $url);
        }
    };
    [$body, $headers] = $get(null);
    if ($body === false && $bundle !== null) {
        [$body, $headers] = $get($bundle);
    }
    if ($body === false) {
        throw new RuntimeException('Couldn\'t connect to ' . $host . '.');
    }
    if (strlen($body) > $maxBytes) {
        throw new RuntimeException('Download is larger than expected.');
    }
    $status = 0;
    foreach ($headers as $hdr) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $hdr, $m)) {
            $status = (int) $m[1]; // last one wins (after redirects)
        }
    }
    return [$status, $body];
}

/**
 * Where a redirect from $from to $location may go, or an exception. Only https://
 * (plain http only between local test addresses), and only to the host first asked
 * for, github.com or *.githubusercontent.com (where GitHub serves release files).
 */
function bench_http_redirect_target(string $from, string $location, string $original): string
{
    $f = parse_url($from);
    if (strncmp($location, '//', 2) === 0) {
        $location = $f['scheme'] . ':' . $location;
    } elseif (isset($location[0]) && $location[0] === '/') {
        $location = $f['scheme'] . '://' . $f['host'] . (isset($f['port']) ? ':' . $f['port'] : '') . $location;
    }
    $to = parse_url($location);
    $scheme = strtolower((string) ($to['scheme'] ?? ''));
    $host = strtolower((string) ($to['host'] ?? ''));
    $origHost = strtolower((string) parse_url($original, PHP_URL_HOST));
    $local = ['localhost', '127.0.0.1', '::1', '[::1]'];
    $schemeOk = $scheme === 'https'
        || ($scheme === 'http' && in_array($host, $local, true) && in_array($origHost, $local, true));
    $hostOk = $host !== '' && ($host === $origHost || $host === 'github.com'
        || substr($host, -strlen('.githubusercontent.com')) === '.githubusercontent.com');
    if (!$schemeOk || !$hostOk || isset($to['user']) || isset($to['pass'])) {
        throw new RuntimeException('Refusing to follow a redirect to ' . substr($location, 0, 200));
    }
    return $scheme . substr($location, strpos($location, ':'));
}

/** Mozilla's list of trusted certificate authorities (from certifi), used when the server has none. */
const BENCH_CA_BUNDLE = __DIR__ . '/vendor/cacert/cacert.pem';

const BENCH_SODIUM_COMPAT = __DIR__ . '/vendor/sodium_compat';

/**
 * Ed25519 signature check. Uses PHP's sodium extension when it's there, otherwise
 * the bundled pure-PHP implementation from paragonie/sodium_compat (the same code
 * WordPress ships for this), which is slower but gives the same answer.
 */
function bench_ed25519_verify(string $sig, string $message, string $publicKey): bool
{
    if (strlen($sig) !== 64 || strlen($publicKey) !== 32) {
        return false;
    }
    if (function_exists('sodium_crypto_sign_verify_detached')) {
        return sodium_crypto_sign_verify_detached($sig, $message, $publicKey);
    }
    static $loaded = false;
    if (!$loaded) {
        spl_autoload_register(function (string $class): void {
            if (strpos($class, 'ParagonIE_Sodium_') !== 0) {
                return;
            }
            $f = BENCH_SODIUM_COMPAT . '/src/' . str_replace('_', '/', substr($class, 17)) . '.php';
            if (is_file($f)) {
                require_once $f;
            }
        });
        $loaded = true;
    }
    if (PHP_INT_SIZE < 8) {
        // sodium_compat's 32-bit code rejects some genuine signatures, so it's never used:
        // 32-bit sites check the release's second (ECDSA) signature with OpenSSL instead.
        throw new RuntimeException('Ed25519 needs 64-bit PHP or the sodium extension.');
    }
    if (!class_exists('ParagonIE_Sodium_Core_Ed25519')) {
        throw new RuntimeException("PHP's sodium extension is missing and Bench's built-in replacement isn't there.");
    }
    try {
        return ParagonIE_Sodium_Core_Ed25519::verify_detached($sig, $message, $publicKey);
    } catch (Throwable $e) {
        return false; // malformed signature or key
    }
}

/** Checks a manifest's signature and shape. Returns the manifest or throws. */
function bench_update_verify_manifest(string $json, string $sigB64, string $ecSigB64 = ''): array
{
    $unsigned = 'The update information isn\'t signed by the Bench release key, so it was ignored.';
    if (bench_update_uses_ed25519()) {
        $key = base64_decode(bench_update_key(), true);
        $sig = base64_decode(trim($sigB64), true);
        if ($key === false || strlen($key) !== 32) {
            throw new RuntimeException('No release signing key is set up in this copy of Bench.');
        }
        if ($sig === false || strlen($sig) !== 64 || !bench_ed25519_verify($sig, $json, $key)) {
            throw new RuntimeException($unsigned);
        }
    } else {
        // 32-bit PHP without sodium: the ECDSA signature, checked by OpenSSL
        $pem = bench_update_key_ec();
        if ($pem === '') {
            throw new RuntimeException('This server runs 32-bit PHP without the sodium extension, and this copy of Bench has no second release key for that. Upload the latest Bench by FTP.');
        }
        if (!function_exists('openssl_verify')) {
            throw new RuntimeException("This server runs 32-bit PHP without the sodium or OpenSSL extensions, so it can't check updates are genuine. Ask your host to enable PHP's OpenSSL extension.");
        }
        $sig = base64_decode(trim($ecSigB64), true);
        if ($ecSigB64 === '' || $sig === false) {
            throw new RuntimeException('This release has no signature this server can check (32-bit PHP needs the ECDSA one). Upload the latest Bench by FTP.');
        }
        if (@openssl_verify($json, $sig, $pem, OPENSSL_ALGO_SHA256) !== 1) {
            throw new RuntimeException($unsigned);
        }
    }
    $m = json_decode($json, true);
    if (!is_array($m)
        || !preg_match('/^\d+\.\d+\.\d+$/', (string) ($m['version'] ?? ''))
        || !preg_match('/^[a-f0-9]{64}$/', (string) ($m['sha256'] ?? ''))
        || !is_int($m['size'] ?? null)
        || !preg_match('#^https?://#', (string) ($m['package'] ?? ''))) {
        throw new RuntimeException('The update information is in an unexpected format.');
    }
    return $m;
}

/** Fetches the release channel at most every 12 hours (or now, with $force). */
function bench_update_check(bool $force = false): array
{
    $st = bench_update_status();
    if (!$force && time() - (int) $st['checked'] < BENCH_UPDATE_EVERY) {
        return $st;
    }
    $st['checked'] = time();
    try {
        if ($p = array_filter(bench_update_problems(false), fn($x) => strpos($x, 'zip') === false)) {
            throw new RuntimeException(reset($p));
        }
        $url = bench_update_url();
        [$code, $json] = bench_http_get($url, 256 * 1024, 10);
        if ($code !== 200) {
            throw new RuntimeException("The release channel answered with HTTP $code.");
        }
        [$code, $sig] = bench_http_get($url . '.sig', 4096, 10);
        if ($code !== 200) {
            throw new RuntimeException("The update signature couldn't be downloaded (HTTP $code).");
        }
        $ecSig = '';
        if (!bench_update_uses_ed25519()) {
            [$code, $ecSig] = bench_http_get($url . '.ecsig', 4096, 10);
            $ecSig = $code === 200 ? trim($ecSig) : '';
        }
        $st['latest'] = bench_update_verify_manifest($json, $sig, $ecSig);
        $st['latest_json'] = $json;
        $st['latest_sig'] = trim($sig);
        $st['latest_ecsig'] = $ecSig;
        $st['error'] = null;
    } catch (Throwable $e) {
        $st['error'] = $e->getMessage();
    }
    store_write('_updates/status', $st, false);
    return $st;
}

/** The newer release this site can install, or null. Re-verifies the stored manifest. */
function bench_update_available(?array $st = null): ?array
{
    $st = $st ?? bench_update_status();
    if (empty($st['latest_json']) || empty($st['latest_sig'])) {
        return null;
    }
    try {
        $m = bench_update_verify_manifest($st['latest_json'], $st['latest_sig'], (string) ($st['latest_ecsig'] ?? ''));
    } catch (Throwable $e) {
        return null;
    }
    if (!version_compare($m['version'], BENCH_VERSION, '>')) {
        return null;
    }
    $m['blocked'] = '';
    if (!empty($m['requires_php']) && version_compare(PHP_VERSION, (string) $m['requires_php'], '<')) {
        $m['blocked'] = 'Bench ' . $m['version'] . ' needs PHP ' . $m['requires_php'] . ' or newer (this server has ' . PHP_VERSION . '). Ask your host to update PHP.';
    } elseif (!empty($m['requires_bench']) && version_compare(BENCH_VERSION, (string) $m['requires_bench'], '<')) {
        $m['blocked'] = 'Bench ' . $m['version'] . ' can only be installed over Bench ' . $m['requires_bench'] . ' or newer. Install that by FTP first.';
    }
    return $m;
}

/** A fix release: same major.minor, higher patch (1.5.0 → 1.5.3). */
function bench_update_is_patch(string $from, string $to): bool
{
    $a = explode('.', $from);
    $b = explode('.', $to);
    return count($a) === 3 && count($b) === 3 && $a[0] === $b[0] && $a[1] === $b[1] && version_compare($to, $from, '>');
}

/** The address this site is served from, remembered from admin visits (used for the post-update check). */
function bench_update_remember_site_url(): void
{
    if (PHP_SAPI === 'cli' || empty($_SERVER['HTTP_HOST'])) {
        return;
    }
    $https = bench_is_https();
    $url = ($https ? 'https://' : 'http://') . $_SERVER['HTTP_HOST'] . base_path();
    $st = bench_update_status();
    if (($st['site_url'] ?? '') !== $url && preg_match('#^https?://[A-Za-z0-9.\-:\[\]]+(/[A-Za-z0-9._~\-/]*)?$#', $url)) {
        $st['site_url'] = $url;
        store_write('_updates/status', $st, false);
    }
}

/**
 * Runs after a public page: when a check is due, looks for updates and installs fix
 * releases if automatic updates are on. PHP-FPM and LiteSpeed can finish the page first
 * and carry on; elsewhere the work is handed to a separate request (bench_update_spawn).
 */
function bench_updates_tick(): void
{
    if (!bench_updates_enabled() || time() - (int) bench_update_status()['checked'] < BENCH_UPDATE_EVERY) {
        return;
    }
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    } elseif (function_exists('litespeed_finish_request')) {
        litespeed_finish_request();
    } else {
        bench_update_spawn();
        return;
    }
    try {
        bench_update_auto(bench_update_check());
    } catch (Throwable $e) {
        // never break the site over an update check
    }
}

/** This site's own address: config.php's update_site_url, or the one remembered from admin visits. */
function bench_update_site_base(): string
{
    return rtrim((string) (cfg('update_site_url') ?: bench_update_status()['site_url']), '/');
}

/** Signs a background update request. The key is made on first use and never leaves content/_auth. */
function bench_update_token(int $time): string
{
    $key = (string) (store_read('_auth/updates', [])['secret'] ?? '');
    if (!preg_match('/^[a-f0-9]{64}$/', $key)) {
        $key = bin2hex(random_bytes(32));
        if (!store_write('_auth/updates', ['secret' => $key], false)) {
            throw new RuntimeException('Couldn\'t save the key for background updates.');
        }
    }
    return $time . '.' . hash_hmac('sha256', 'bench-update-tick|' . $time, (string) hex2bin($key));
}

function bench_update_token_ok($token): bool
{
    if (!is_string($token) || !preg_match('/^(\d{10})\.[a-f0-9]{64}$/', $token, $m)) {
        return false;
    }
    $age = time() - (int) $m[1];
    return $age >= -60 && $age <= BENCH_UPDATE_TOKEN_TTL && hash_equals(bench_update_token((int) $m[1]), $token);
}

/**
 * Asks this site, in a separate request, to run the update check that's due, without
 * waiting for it to finish (like WordPress's spawn_cron). For servers where PHP can't
 * finish the page first. The visitor's page has already been sent; the connection stays
 * open for up to about 1.5 seconds more, at most once per due check when it works. If the
 * server can't reach itself, the wait between tries doubles, up to 12 hours.
 * Only ever goes to the address remembered from admin visits, never to one a visitor sent.
 */
function bench_update_spawn(): bool
{
    $base = bench_update_site_base();
    if (!preg_match('#^https?://#', $base)) {
        return false;
    }
    $f = bench_updates_dir() . '/spawned'; // its date is the last try, its content the number of tries
    if (is_file($f)) {
        $tries = max(1, (int) @file_get_contents($f));
        if (time() - (int) filemtime($f) < min(BENCH_UPDATE_EVERY, BENCH_UPDATE_SPAWN_WAIT * 2 ** min($tries - 1, 10))) {
            return false;
        }
    } else {
        $tries = 0;
        if (!is_dir(bench_updates_dir())) {
            @mkdir(bench_updates_dir(), 0755, true);
        }
    }
    try {
        // If the try can't be recorded, don't make it: it would slow down every page view
        if (@file_put_contents($f, (string) ($tries + 1), LOCK_EX) === false) {
            return false;
        }
        $data = http_build_query(['token' => bench_update_token(time())]);
        while (ob_get_level() > 0 && @ob_end_flush()) {
            // send the page before spending any time on this
        }
        flush();
        $url = $base . '/admin/api.php?action=update_tick';
        $ua = 'Bench/' . BENCH_VERSION . ' (+updates)';
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $data, CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false, CURLOPT_NOSIGNAL => true, CURLOPT_CONNECTTIMEOUT_MS => 1000, CURLOPT_TIMEOUT_MS => 1500,
                CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0, CURLOPT_USERAGENT => $ua]);
            curl_exec($ch);
            curl_close($ch);
        } else {
            @file_get_contents($url, false, stream_context_create([
                'http' => ['method' => 'POST', 'header' => 'Content-Type: application/x-www-form-urlencoded', 'content' => $data,
                    'timeout' => 1.0, 'user_agent' => $ua, 'follow_location' => 0, 'ignore_errors' => true],
                'ssl' => ['verify_peer' => false, 'verify_peer_name' => false],
            ]));
        }
        return true;
    } catch (Throwable $e) {
        return false; // never break the site over an update check
    }
}

/**
 * The other end of bench_update_spawn(): admin/api.php?action=update_tick. Needs no login,
 * only a token this site signed in the last few minutes, and does nothing unless a check is due.
 * Prints nothing until it's finished, so a server can't stop it because the caller has gone.
 */
function bench_update_tick_request(): void
{
    header('Cache-Control: no-store');
    header('Content-Type: application/json');
    header('X-Content-Type-Options: nosniff');
    $reply = function (int $code, array $data): void {
        http_response_code($code);
        echo json_encode($data);
    };
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        $reply(405, ['error' => 'POST only']);
        return;
    }
    if (!bench_update_token_ok($_POST['token'] ?? null)) {
        $reply(403, ['error' => 'Not allowed']);
        return;
    }
    if (!bench_updates_enabled() || time() - (int) bench_update_status()['checked'] < BENCH_UPDATE_EVERY) {
        $reply(200, ['ok' => true, 'due' => false]);
        return;
    }
    ignore_user_abort(true);
    @set_time_limit(300);
    try {
        $st = bench_update_check();
        @unlink(bench_updates_dir() . '/spawned'); // it works here, so forget earlier tries
        bench_update_auto($st);
    } catch (Throwable $e) {
        // the next check tries again
    }
    $reply(200, ['ok' => true, 'due' => true]);
}

/** Installs the available release if it's a fix release and automatic updates are on. */
function bench_update_auto(array $st): ?array
{
    $m = bench_update_available($st);
    $set = bench_update_settings();
    if (!$m || $m['blocked'] || $set['auto'] !== 'patch' || !bench_update_is_patch(BENCH_VERSION, $m['version'])
        || in_array($m['version'], (array) $set['skip'], true) || !empty($m['manual_only']) || bench_update_problems()) {
        return null;
    }
    if (time() - (int) ($set['retry'][$m['version']] ?? 0) < BENCH_UPDATE_RETRY_AFTER) {
        return null; // undone recently because the server wasn't answering: try again tomorrow
    }
    return bench_update_install($m, 'automatic');
}

/**
 * Why a fix release that came out over 48 hours ago isn't on this site yet, in words for
 * the admin, or '' if nothing's overdue. $m is from bench_update_available().
 */
function bench_update_overdue(?array $m): string
{
    $released = $m ? strtotime((string) ($m['released'] ?? '')) : false;
    if (!$released || time() - $released < BENCH_UPDATE_OVERDUE || !bench_updates_enabled() || bench_is_git_checkout()
        || $m['blocked'] || !bench_update_is_patch(BENCH_VERSION, $m['version'])) {
        return '';
    }
    $set = bench_update_settings();
    if ($p = bench_update_problems()) {
        return reset($p);
    }
    if ($set['auto'] !== 'patch') {
        return 'Automatic updates are turned off on this site.';
    }
    if (in_array($m['version'], (array) $set['skip'], true)) {
        return 'It was undone on this site before, so it won\'t install by itself.';
    }
    if (!empty($m['manual_only'])) {
        return 'This one has to be installed by hand.';
    }
    foreach (bench_update_log() as $l) {
        if (($l['to'] ?? '') === $m['version'] && in_array($l['event'] ?? '', ['failed', 'rolled-back'], true)) {
            return (string) $l['message'];
        }
    }
    return 'It hasn\'t been able to install by itself.';
}

/** Update status for Claude's get_site (signed-in connections only). No addresses or keys. */
function bench_update_summary(): array
{
    $st = bench_update_status();
    $m = bench_updates_enabled() ? bench_update_available($st) : null;
    $last = bench_update_log()[0] ?? null;
    $clean = fn(string $s) => (string) preg_replace('#https?://\S+#i', '(address)', $s);
    return [
        'automatic'  => bench_updates_enabled() && bench_update_settings()['auto'] === 'patch',
        'available'  => $m['version'] ?? null,
        'overdue'    => ($why = bench_update_overdue($m)) !== '' ? $clean($why) : null,
        'last_check' => $st['checked'] ? date('c', (int) $st['checked']) : null,
        'last_error' => $st['error'] ? $clean((string) $st['error']) : null,
        'last_event' => $last ? ['time' => $last['time'] ?? '', 'event' => $last['event'] ?? '', 'from' => $last['from'] ?? '', 'to' => $last['to'] ?? '', 'by' => $last['by'] ?? ''] : null,
    ];
}

/* ------------------------------------------------------------------ *
 * Installing
 * ------------------------------------------------------------------ */

/** Paths an update may write. Never content/, uploads/, custom/ or config.php. */
function bench_update_path_ok(string $rel): bool
{
    if ($rel === '' || $rel[0] === '/' || strpos($rel, '\\') !== false || strpos($rel, "\0") !== false
        || !preg_match('#^[A-Za-z0-9._\-/ ]+$#', $rel)) {
        return false;
    }
    foreach (explode('/', $rel) as $seg) {
        if ($seg === '' || $seg === '.' || $seg === '..' || ($seg[0] === '.' && $rel !== '.htaccess')) {
            return false;
        }
    }
    return !preg_match('#^(content|uploads|custom)(/|$)#', $rel) && $rel !== 'config.php';
}

/** The file list (path => sha256) of the installed release, if it was installed from a package. */
function bench_installed_files(): array
{
    $f = BENCH_CORE . '/bench-files.json';
    $j = is_file($f) ? json_decode((string) file_get_contents($f), true) : null;
    return is_array($j['files'] ?? null) ? $j['files'] : [];
}

function bench_rrmdir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($dir);
}

/** Writes a file atomically (temp file + rename). */
function bench_put_file(string $target, string $data): void
{
    $dir = dirname($target);
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        throw new RuntimeException('Couldn\'t create folder ' . bench_rel($dir));
    }
    $tmp = $target . '.bench-' . bin2hex(random_bytes(3)) . '.tmp';
    if (@file_put_contents($tmp, $data) !== strlen($data)) {
        @unlink($tmp);
        throw new RuntimeException('Couldn\'t write ' . bench_rel($target));
    }
    @chmod($tmp, 0644);
    if (!@rename($tmp, $target)) {
        @unlink($tmp);
        throw new RuntimeException('Couldn\'t replace ' . bench_rel($target));
    }
    if (function_exists('opcache_invalidate') && substr($target, -4) === '.php') {
        @opcache_invalidate($target, true);
    }
}

function bench_rel(string $path): string
{
    return ltrim(substr($path, strlen(BENCH_ROOT)), '/') ?: '.';
}

function bench_maintenance(bool $on): void
{
    $f = bench_updates_dir() . '/maintenance';
    $on ? @touch($f) : @unlink($f);
}

/** Called first thing by index.php: a short "back in a minute" while files are swapped. */
function bench_maintenance_check(): void
{
    $f = BENCH_CONTENT . '/_updates/maintenance';
    if (is_file($f) && time() - (int) filemtime($f) < 300) {
        http_response_code(503);
        header('Retry-After: 30');
        header('Content-Type: text/html; charset=utf-8');
        exit('<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Back in a moment</title>'
            . '<main style="font:1.125rem/1.6 system-ui,sans-serif;max-width:32rem;margin:15vh auto;padding:0 16px;color:#1a1a1a">'
            . '<h1>Back in a moment</h1><p>This website is being updated. Please try again in a minute.</p></main></html>');
    }
}

/**
 * Downloads, verifies and installs a release. $m is a verified manifest from
 * bench_update_available(). Returns ['ok' => bool, 'message' => string, ...].
 */
function bench_update_install(array $m, string $by = 'admin'): array
{
    @set_time_limit(300);
    ignore_user_abort(true);
    $dir = bench_updates_dir();
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    $lock = fopen($dir . '/lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        return ['ok' => false, 'message' => 'Another update is already running. Try again in a few minutes.'];
    }
    $from = BENCH_VERSION;
    $to = $m['version'];
    $zipFile = $dir . '/download.zip';
    $backup = null;
    $applied = false;
    try {
        if ($p = bench_update_problems()) {
            throw new RuntimeException(implode(' ', $p));
        }
        if (!empty($m['blocked'])) {
            throw new RuntimeException($m['blocked']);
        }

        // 1–2. Get the release's files and check every one against the signed manifest
        [$list, $files] = class_exists('ZipArchive')
            ? bench_update_fetch_zip($m, $zipFile)
            : bench_update_fetch_files($m); // no zip extension: changed files one by one
        $new = $list['files'];

        // 3. Work out what changes: modified files, a customised .htaccess, files to remove
        $old = bench_installed_files();
        $plan = ['write' => [], 'delete' => [], 'modified' => [], 'kept' => [], 'notes' => []];
        foreach ($files as $rel => $data) {
            $target = BENCH_ROOT . '/' . $rel;
            $cur = is_file($target) ? hash_file('sha256', $target) : null;
            if ($cur !== null && $cur === hash('sha256', $data)) {
                continue; // already identical
            }
            $changedLocally = $cur !== null && isset($old[$rel]) && $cur !== $old[$rel];
            if (($rel === '.htaccess' || $rel === 'web.config') && $cur !== null && (!isset($old[$rel]) || $changedLocally)) {
                $plan['write']["$rel.new"] = $data;
                $plan['notes'][] = "Your $rel has been customised, so it was kept. The new version is saved next to it as $rel.new — compare the two and copy across any new rules.";
                continue;
            }
            if ($changedLocally && $rel !== 'core/bench-files.json') {
                $plan['modified'][] = $rel;
            }
            $plan['write'][$rel] = $data;
        }
        foreach ($old as $rel => $hash) {
            if (!isset($files[$rel]) && bench_update_path_ok($rel) && is_file(BENCH_ROOT . '/' . $rel)) {
                if (hash_file('sha256', BENCH_ROOT . '/' . $rel) === $hash) {
                    $plan['delete'][] = $rel;
                } else {
                    $plan['kept'][] = $rel;
                }
            }
        }

        // 4. Make sure everything can be written before touching anything
        $cant = [];
        foreach (array_merge(array_keys($plan['write']), $plan['delete']) as $rel) {
            $t = BENCH_ROOT . '/' . $rel;
            $d = dirname($t);
            while (!is_dir($d)) {
                $d = dirname($d);
            }
            if ((is_file($t) && !is_writable($t)) || !is_writable($d)) {
                $cant[] = $rel;
            }
        }
        if ($cant) {
            throw new RuntimeException('PHP can\'t write to these files, so nothing was changed: ' . implode(', ', array_slice($cant, 0, 8)) . (count($cant) > 8 ? ' …' : ''));
        }

        // 5. Back up what's about to change
        $backup = $dir . '/backups/' . $from . '-' . date('Ymd-His');
        $record = ['from' => $from, 'to' => $to, 'time' => date('c'), 'saved' => [], 'added' => [], 'hashes' => []];
        foreach (array_merge(array_keys($plan['write']), $plan['delete']) as $rel) {
            $t = BENCH_ROOT . '/' . $rel;
            if (is_file($t)) {
                $dest = $backup . '/files/' . $rel;
                if (!is_dir(dirname($dest))) {
                    mkdir(dirname($dest), 0755, true);
                }
                if (!copy($t, $dest)) {
                    throw new RuntimeException('Couldn\'t back up ' . $rel . ', so nothing was changed.');
                }
                $record['saved'][] = $rel;
                $record['hashes'][$rel] = hash_file('sha256', $dest);   // lets Admin → Security tell these copies from planted files
            } else {
                $record['added'][] = $rel;
            }
        }
        bench_put_file($backup . '/backup.json', json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        // 6. Swap the files in (core/bench-files.json last, so a failure part-way is rolled back cleanly)
        bench_maintenance(true);
        $applied = true;
        $listJson = $plan['write']['core/bench-files.json'] ?? null;
        unset($plan['write']['core/bench-files.json']);
        foreach ($plan['write'] as $rel => $data) {
            bench_put_file(BENCH_ROOT . '/' . $rel, $data);
        }
        foreach ($plan['delete'] as $rel) {
            @unlink(BENCH_ROOT . '/' . $rel);
        }
        if ($listJson !== null) {
            bench_put_file(BENCH_CORE . '/bench-files.json', $listJson);
        }
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
        bench_maintenance(false);

        // 7. Check the site still works; if not, put the old version back
        $health = bench_update_health();
        if ($health['ok'] === false) {
            bench_update_restore($backup);
            bench_rrmdir($backup);
            // A server that wasn't answering may not be the release's fault: try it once more tomorrow
            $again = !empty($health['unsure']) && bench_update_retry_later($to);
            if (!$again) {
                bench_update_skip($to);
            }
            $msg = "Bench $to was installed but the site stopped working ({$health['detail']}), so Bench $from was put back automatically. Nothing else changed."
                . ($again ? ' This may have been a temporary server problem, so an automatic update will try it once more after a day.' : '');
            bench_update_log_add('rolled-back', $msg, ['by' => $by, 'from' => $from, 'to' => $to]);
            return ['ok' => false, 'message' => $msg, 'rolled_back' => true];
        }

        $notes = $plan['notes'];
        if ($plan['modified']) {
            $notes[] = 'These Bench files had been edited on this server and were replaced (your versions are in the update backup — use custom/ for changes that should survive updates): ' . implode(', ', $plan['modified']);
        }
        if ($plan['kept']) {
            $notes[] = 'These files are no longer part of Bench but had been edited, so they were left in place: ' . implode(', ', $plan['kept']);
        }
        if ($health['ok'] === null) {
            $notes[] = 'Bench couldn\'t load the site to check it after updating (' . $health['detail'] . '). Have a quick look at the website to make sure it\'s fine.';
        }
        $msg = "Updated Bench from $from to $to.";
        bench_update_log_add('updated', $msg, ['by' => $by, 'from' => $from, 'to' => $to, 'notes' => $notes, 'changed' => count($plan['write']) + count($plan['delete'])]);
        bench_update_prune();
        return ['ok' => true, 'message' => $msg, 'notes' => $notes, 'from' => $from, 'to' => $to];
    } catch (Throwable $e) {
        if ($applied && $backup) {
            bench_update_restore($backup);
        }
        if ($backup) {
            bench_rrmdir($backup);
        }
        bench_maintenance(false);
        $msg = 'Update to Bench ' . $to . ' failed: ' . $e->getMessage() . ($applied ? ' The previous version was put back.' : '');
        bench_update_log_add('failed', $msg, ['by' => $by, 'from' => $from, 'to' => $to]);
        return ['ok' => false, 'message' => $msg];
    } finally {
        @unlink($zipFile);
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/**
 * What a page loaded after an update says about the site: 'ok', 'broken' (Bench itself
 * failed) or 'unsure' (a 502–504 or Cloudflare 52x: something in front of Bench answered,
 * which can be a passing problem or PHP crashing).
 */
function bench_update_judge(int $code, string $body, string $marker): string
{
    if (preg_match('#<b>(Fatal|Parse) error</b>|PHP (Fatal|Parse) error#', $body)) {
        return 'broken';
    }
    if (in_array($code, [502, 503, 504], true) || ($code >= 520 && $code <= 530)) {
        return 'unsure';
    }
    return $code >= 500 || ($code === 200 && strpos($body, $marker) === false) ? 'broken' : 'ok';
}

/**
 * Loads the home page and the admin login after an update.
 * ok: true = fine, false = broken (roll back), null = couldn't check.
 * A gateway error is tried again twice; if it stays, ok is false with unsure = true.
 */
function bench_update_health(): array
{
    $base = bench_update_site_base();
    if ($base === '') {
        return ['ok' => null, 'detail' => 'the site\'s address isn\'t known yet'];
    }
    foreach (['/' => '</html>', '/admin/' => 'Bench'] as $path => $marker) {
        foreach ([0, 3, 6] as $wait) {
            sleep($wait);
            try {
                $url = $base . $path . '?bench-health=' . time();
                [$code, $body] = bench_http_get_loopback($url);
            } catch (Throwable $e) {
                return ['ok' => null, 'detail' => $e->getMessage()];
            }
            $is = bench_update_judge($code, $body, $marker);
            if ($is !== 'unsure') {
                break;
            }
        }
        if ($is !== 'ok') {
            return ['ok' => false, 'unsure' => $is === 'unsure', 'detail' => ($path === '/' ? 'home page' : 'admin') . " returned HTTP $code"];
        }
    }
    return ['ok' => true, 'detail' => ''];
}

/** Like bench_http_get, but for the site itself (allows http and self-signed certificates). */
function bench_http_get_loopback(string $url): array
{
    if (!preg_match('#^https?://#', $url)) {
        throw new RuntimeException('bad address');
    }
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3,
            CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 20, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_USERAGENT => 'Bench/' . BENCH_VERSION . ' (+health-check)']);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($body === false || $code === 0) {
            throw new RuntimeException('couldn\'t connect to the site: ' . $err);
        }
        return [$code, (string) $body];
    }
    $ctx = stream_context_create(['http' => ['timeout' => 20, 'ignore_errors' => true], 'ssl' => ['verify_peer' => false, 'verify_peer_name' => false]]);
    $body = @file_get_contents($url, false, $ctx);
    if ($body === false) {
        throw new RuntimeException('couldn\'t connect to the site');
    }
    $code = 0;
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $mm)) {
            $code = (int) $mm[1];
        }
    }
    return [$code, $body];
}

/** Puts back the files saved in an update backup. */
function bench_update_restore(string $backup): bool
{
    $rec = json_decode((string) @file_get_contents($backup . '/backup.json'), true);
    if (!is_array($rec)) {
        return false;
    }
    bench_maintenance(true);
    foreach ((array) $rec['saved'] as $rel) {
        if (bench_update_path_ok($rel) || $rel === '.htaccess.new' || $rel === 'web.config.new') {
            $src = $backup . '/files/' . $rel;
            if (is_file($src)) {
                bench_put_file(BENCH_ROOT . '/' . $rel, (string) file_get_contents($src));
            }
        }
    }
    foreach ((array) $rec['added'] as $rel) {
        if (bench_update_path_ok($rel) || $rel === '.htaccess.new' || $rel === 'web.config.new') {
            @unlink(BENCH_ROOT . '/' . $rel);
        }
    }
    if (function_exists('opcache_reset')) {
        @opcache_reset();
    }
    bench_maintenance(false);
    return true;
}

/** Don't auto-install this version again (after a rollback). It can still be installed by hand. */
function bench_update_skip(string $version): void
{
    $s = store_read('_updates/settings', []) + ['auto' => 'patch', 'skip' => []];
    $s['skip'] = array_values(array_unique(array_merge((array) $s['skip'], [$version])));
    store_write('_updates/settings', $s, false);
}

/** Lets a release be tried automatically once more, a day from now. False if it already had that second chance. */
function bench_update_retry_later(string $version): bool
{
    $s = store_read('_updates/settings', []) + ['auto' => 'patch', 'skip' => []];
    if (isset($s['retry'][$version])) {
        return false;
    }
    $s['retry'] = [$version => time()]; // only the newest release matters
    return store_write('_updates/settings', $s, false);
}

/** Update backups, newest first: [id, from, to, time]. */
function bench_update_backups(): array
{
    $out = [];
    foreach (glob(bench_updates_dir() . '/backups/*/backup.json') ?: [] as $f) {
        $r = json_decode((string) file_get_contents($f), true);
        if (is_array($r)) {
            $out[] = ['id' => basename(dirname($f)), 'from' => $r['from'] ?? '?', 'to' => $r['to'] ?? '?', 'time' => $r['time'] ?? ''];
        }
    }
    usort($out, fn($a, $b) => strcmp($b['time'], $a['time']));
    return $out;
}

function bench_update_prune(): void
{
    foreach (array_slice(bench_update_backups(), BENCH_UPDATE_BACKUPS) as $b) {
        bench_rrmdir(bench_updates_dir() . '/backups/' . $b['id']);
    }
}

/** Admin → Updates → "Go back to …": restores the most recent update backup. */
function bench_update_rollback(string $id): array
{
    $all = bench_update_backups();
    if (!$all || $all[0]['id'] !== $id || !preg_match('/^[0-9.]+-\d{8}-\d{6}$/', $id)) {
        return ['ok' => false, 'message' => 'Only the most recent update can be undone.'];
    }
    $b = $all[0];
    if ($b['to'] !== BENCH_VERSION) {
        return ['ok' => false, 'message' => "That backup is from the update to {$b['to']}, but this site is on " . BENCH_VERSION . '.'];
    }
    $dir = bench_updates_dir() . '/backups/' . $id;
    if (!bench_update_restore($dir)) {
        return ['ok' => false, 'message' => 'The backup couldn\'t be read.'];
    }
    bench_update_skip($b['to']);
    bench_rrmdir($dir);
    $msg = "Went back from Bench {$b['to']} to {$b['from']}. Automatic updates will skip {$b['to']}.";
    bench_update_log_add('rolled-back', $msg, ['by' => 'admin', 'from' => $b['to'], 'to' => $b['from']]);
    return ['ok' => true, 'message' => $msg];
}

/** Everything Admin → Updates shows. */
function bench_updates_view_data(): array
{
    $st = bench_update_status();
    $m = bench_updates_enabled() ? bench_update_available($st) : null;
    $set = bench_update_settings();
    $backups = bench_update_backups();
    $last = $backups[0] ?? null;
    return [
        'version'   => BENCH_VERSION,
        'enabled'   => bench_updates_enabled(),
        'problems'  => bench_update_problems(),
        'git'       => bench_is_git_checkout(),
        'checked'   => (int) $st['checked'],
        'error'     => $st['error'],
        'available' => $m ? [
            'version'  => $m['version'],
            'released' => $m['released'] ?? '',
            'notes'    => (string) ($m['notes'] ?? ''),
            'blocked'  => $m['blocked'],
            'patch'    => bench_update_is_patch(BENCH_VERSION, $m['version']),
            'skipped'  => in_array($m['version'], (array) $set['skip'], true),
        ] : null,
        'auto'      => $set['auto'],
        'log'       => array_slice(bench_update_log(), 0, 10),
        'undo'      => $last && $last['to'] === BENCH_VERSION ? $last : null,
    ];
}
