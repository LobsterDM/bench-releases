<?php
/**
 * Bench CMS — security checks shown in Admin → Security.
 *
 * Bench can't patch PHP itself, but it can tell the site owner when the server
 * is running a PHP version with known critical bugs, when risky settings are on,
 * and when PHP files turn up where they shouldn't (a sign of a web shell).
 *
 * To add a new advisory, add an entry to bench_php_advisories(): the minimum
 * fixed version for each supported branch. When the PHP project announces the
 * end-of-life date for a new branch, add it to bench_php_eol().
 */

function bench_php_advisories(): array
{
    return [
        'php2shell' => [
            'name'     => 'PHP2Shell (CVE-2026-109618, CVE-2026-109619)',
            'date'     => '2026-10-21',
            'severity' => 'Critical — remote code execution, no login needed',
            'fixed'    => ['8.2' => '8.2.35', '8.3' => '8.3.36', '8.4' => '8.4.27', '8.5' => '8.5.12'],
            'url'      => 'https://www.php.net/archive/2026.php',
        ],
        'php-2026-11' => [
            'name'     => 'PHP security release of 19 Nov 2026 (PHPAfterShell CVE-2026-126714, CVE-2026-129481, CVE-2026-129289 and 4 more critical bugs)',
            'date'     => '2026-11-19',
            'severity' => 'Critical — remote code execution through PHP sessions and PHP-FPM, no login needed',
            'fixed'    => ['8.2' => '8.2.36', '8.3' => '8.3.37', '8.4' => '8.4.28', '8.5' => '8.5.13'],
            'url'      => 'https://www.php.net/archive/2026.php',
        ],
        'php-2026-12' => [
            'name'     => 'PHP security release of 17 Dec 2026 (Apache module CVE-2026-151113 and CVE-2026-150630, escapeshellcmd()/mail() CVE-2026-128988, OPcache JIT, mysqlnd, and 10 more)',
            'date'     => '2026-12-17',
            'severity' => 'Critical — memory corruption leading to code execution, mainly where PHP runs as an Apache module (mod_php)',
            'fixed'    => ['8.2' => '8.2.37', '8.3' => '8.3.38', '8.4' => '8.4.29', '8.5' => '8.5.14', '8.6' => '8.6.1'],
            'url'      => 'https://www.php.net/archive/2026.php',
        ],
    ];
}

/**
 * The last day each PHP branch gets security fixes from the PHP project
 * (https://www.php.net/supported-versions.php). A branch older than the first
 * one listed is treated as out of support; one newer than the last is fine.
 */
function bench_php_eol(): array
{
    return [
        '8.1' => '2025-12-31',
        '8.2' => '2026-12-31',
        '8.3' => '2027-12-31',
        '8.4' => '2028-12-31',
        '8.5' => '2029-12-31',
        '8.6' => '2030-12-31',
    ];
}

/** True if PHP $branch (e.g. "8.2") no longer gets security fixes on $today (Y-m-d). */
function bench_php_branch_eol(string $branch, string $today): bool
{
    $table = bench_php_eol();
    if (isset($table[$branch])) {
        return $today > $table[$branch];
    }
    return version_compare($branch, (string) array_key_first($table), '<');
}

/** Branch to suggest moving to: the oldest one with at least a year of fixes left. */
function bench_php_recommended_branch(string $today): string
{
    $yearOn = date('Y-m-d', strtotime($today . ' +1 year'));
    foreach (bench_php_eol() as $branch => $end) {
        if ($end >= $yearOn) {
            return (string) $branch;
        }
    }
    return (string) array_key_last(bench_php_eol());
}

/**
 * Version without distro suffixes: "8.3.6-1ubuntu" → "8.3.6". Release-candidate
 * and other pre-release markers are kept ("8.4.29RC1"), so version_compare()
 * treats them as older than the release they lead up to.
 */
function bench_php_version(?string $raw = null): string
{
    return preg_replace('/[-+~].*$/', '', $raw ?? PHP_VERSION);
}

/**
 * Each finding: ['id', 'level' => critical|warn|ok, 'title', 'detail', 'ack' => bool]
 * Admins can acknowledge an advisory (after the host confirms a backported fix)
 * by listing its id in config.php → 'security_acknowledged'.
 */
function bench_php_findings(?string $version = null, ?string $today = null): array
{
    $v = $version ?? bench_php_version();
    $today = $today ?? date('Y-m-d');
    $branch = implode('.', array_slice(explode('.', $v), 0, 2));
    $acked = (array) cfg('security_acknowledged', []);
    $out = [];

    if (bench_php_branch_eol($branch, $today)) {
        $end = bench_php_eol()[$branch] ?? null;
        $out[] = [
            'id' => 'php-eol', 'level' => 'critical', 'ack' => in_array('php-eol', $acked, true),
            'title' => "PHP $v is no longer supported",
            'detail' => "PHP $branch gets no security fixes from the PHP project" . ($end ? ' since ' . date('j F Y', strtotime($end)) : '')
                . ', so new security holes in PHP itself will stay open. Ask your host to move the site to PHP '
                . bench_php_recommended_branch($today) . ' or newer — Bench works on 8.0 and up.',
        ];
    }
    foreach (bench_php_advisories() as $id => $a) {
        $fixed = $a['fixed'][$branch] ?? null;
        if ($fixed === null || version_compare($v, $fixed, '>=')) {
            continue;
        }
        $out[] = [
            'id' => $id, 'level' => 'critical', 'ack' => in_array($id, $acked, true),
            'title' => "PHP $v is older than the fix for " . $a['name'],
            'detail' => $a['severity'] . ". Fixed in PHP $fixed ({$a['date']}). Ask your host to update PHP and restart it. "
                . "Some Linux distributions and control panels (Ubuntu, Debian, AlmaLinux/RHEL, CloudLinux) backport fixes without changing the version number — "
                . "if your host confirms the fix is installed, add '$id' to 'security_acknowledged' in config.php to hide this warning.",
            'url' => $a['url'],
        ];
    }
    return $out;
}

/** How PHP runs on this server, in words: "Apache module (mod_php)", "PHP-FPM"… */
function bench_php_sapi_label(string $sapi = PHP_SAPI): string
{
    return ['apache2handler' => 'Apache module (mod_php)', 'fpm-fcgi' => 'PHP-FPM', 'cgi-fcgi' => 'FastCGI', 'litespeed' => 'LiteSpeed',
        'frankenphp' => 'FrankenPHP', 'cli-server' => 'PHP built-in server (development only)', 'cli' => 'command line'][$sapi] ?? $sapi;
}

/**
 * This server's PHP, as Admin → Security sees it, for the Claude connector's
 * get_site (only ever shown to a signed-in connection, never on public pages),
 * so the person looking after several sites can ask Claude which hosts need
 * chasing. Warnings an admin has acknowledged (security_acknowledged) are listed
 * but don't count against up_to_date.
 */
function bench_php_status(?string $version = null, ?string $today = null, string $sapi = PHP_SAPI): array
{
    $v = $version ?? bench_php_version();
    $today = $today ?? date('Y-m-d');
    $branch = implode('.', array_slice(explode('.', $v), 0, 2));
    $findings = bench_php_findings($v, $today);
    $dates = array_column(bench_php_advisories(), 'date');
    return [
        'version'          => $version ?? PHP_VERSION,
        'runs_as'          => bench_php_sapi_label($sapi),
        'up_to_date'       => !array_filter($findings, fn($f) => !$f['ack']),
        'warnings'         => array_map(fn($f) => ['id' => $f['id'], 'title' => $f['title'], 'acknowledged' => $f['ack']], $findings),
        'supported_until'  => bench_php_eol()[$branch] ?? null,
        'advisories_up_to' => $dates ? max($dates) : null,
    ];
}

/** Cheap check used for the admin-wide banner. */
function bench_security_alert(): ?array
{
    foreach (bench_php_findings() as $f) {
        if ($f['level'] === 'critical' && !$f['ack']) {
            return $f;
        }
    }
    return null;
}

/** Full report for Admin → Security (scans files, so only run on that screen). */
function bench_security_report(): array
{
    $items = bench_php_findings();
    if (!array_filter($items, fn($f) => !$f['ack'])) {
        $items[] = ['id' => 'php-ok', 'level' => 'ok', 'title' => 'PHP ' . bench_php_version() . ' has the known security fixes',
            'detail' => 'Checked against the advisories Bench knows about. Keep Bench updated so this list stays current.'];
    }

    $sapi = PHP_SAPI;
    $sapiName = bench_php_sapi_label($sapi);
    $items[] = ['id' => 'sapi', 'level' => 'info', 'title' => 'PHP runs as: ' . $sapiName,
        'detail' => $sapi === 'apache2handler'
            ? 'This setup was the most exposed to PHP2Shell. Bench\'s .htaccess applies safer PHP settings automatically here.'
            : 'PHP settings in .htaccess don\'t apply to this setup, so safer settings need to go in php.ini or the host\'s PHP options (see README → Security).'];

    $hard = getenv('BENCH_HARDENING') ?: ($_SERVER['BENCH_HARDENING'] ?? $_SERVER['REDIRECT_BENCH_HARDENING'] ?? '');
    if (stripos((string) ($_SERVER['SERVER_SOFTWARE'] ?? ''), 'Microsoft-IIS') !== false) {
        // IIS (Windows hosting) ignores .htaccess and uses web.config. Short links working
        // proves IIS is reading web.config's rewrite rules, which include the protections.
        $iisOk = is_file(BENCH_ROOT . '/web.config') && is_file(BENCH_CONTENT . '/_rewrite_ok');
        $items[] = $iisOk
            ? ['id' => 'htaccess', 'level' => 'ok', 'title' => 'Server rules from web.config are active',
                'detail' => 'This is a Windows (IIS) server. Public pages refuse form posts and uploads, so PHP never has to read incoming data outside the admin. Internal folders are blocked.']
            : ['id' => 'htaccess', 'level' => 'warn', 'title' => 'Bench\'s web.config rules don\'t seem to be active',
                'detail' => 'This is a Windows (IIS) server, which ignores .htaccess and uses web.config instead. Upload Bench\'s web.config to the site folder; it needs IIS\'s URL Rewrite module (see README → IIS).'];
    } else $items[] = $hard
        ? ['id' => 'htaccess', 'level' => 'ok', 'title' => 'Server rules from .htaccess are active',
            'detail' => 'Public pages refuse form posts and uploads, so PHP never has to read incoming data outside the admin. Internal folders are blocked.']
        : ['id' => 'htaccess', 'level' => 'warn', 'title' => 'Bench\'s .htaccess rules don\'t seem to be active',
            'detail' => 'They block posts and uploads to public pages and protect internal folders. The .htaccess file may not have been uploaded (it\'s hidden on most computers), the host may ignore it, or the server runs nginx — see README → Security for the equivalent rules.'];

    $ini = [
        ['session.upload_progress.enabled', false, 'Session upload progress is off', 'Session upload progress is on', 'Bench doesn\'t use it, and it was one route into PHP2Shell. Turn it off in php.ini or the host\'s PHP options (.user.ini and ini_set() are too late).'],
        ['display_errors', false, 'Errors are hidden from visitors', 'PHP shows errors to visitors', 'Error messages can reveal file paths and versions. Turn display_errors off on live sites.'],
        ['allow_url_include', false, 'Remote file includes are off', 'allow_url_include is on', 'This lets PHP run code from other websites. It should always be off.'],
        ['expose_php', false, 'PHP doesn\'t announce its version', 'PHP announces its version in headers', 'Mass scanners use this to find unpatched servers. Turn expose_php off in php.ini (Bench also removes the header where it can).'],
    ];
    foreach ($ini as [$key, $want, $good, $bad, $why]) {
        $on = filter_var(ini_get($key), FILTER_VALIDATE_BOOLEAN);
        $items[] = $on === $want
            ? ['id' => $key, 'level' => 'ok', 'title' => $good, 'detail' => "$key = " . ($on ? 'On' : 'Off')]
            : ['id' => $key, 'level' => $key === 'expose_php' ? 'info' : 'warn', 'title' => $bad, 'detail' => $why];
    }

    $https = bench_is_https();
    $items[] = $https
        ? ['id' => 'https', 'level' => 'ok', 'title' => 'The admin is using HTTPS', 'detail' => 'Logins and session cookies are encrypted.']
        : ['id' => 'https', 'level' => 'warn', 'title' => 'The admin isn\'t using HTTPS', 'detail' => 'Passwords and the login cookie travel unencrypted. Turn on SSL with the host (usually free) and use https:// links.'];

    $suspects = bench_suspicious_files();
    $items[] = $suspects
        ? ['id' => 'files', 'level' => 'critical', 'title' => count($suspects) . ' unexpected PHP file' . (count($suspects) === 1 ? '' : 's') . ' found',
            'detail' => 'PHP files in places Bench never puts them are often web shells left by an attacker. Check these with your host before deleting anything, and change the admin password afterwards.',
            'files' => $suspects]
        : ['id' => 'files', 'level' => 'ok', 'title' => 'No unexpected PHP files found',
            'detail' => 'Checked the site folder, uploads/ and content/ for PHP files that Bench didn\'t put there.'];

    $items[] = bench_consent_security_item();

    $writable = array_values(array_filter(['core', 'admin', 'index.php', 'themes', 'plugins'], fn($p) => is_writable(BENCH_ROOT . '/' . $p)));
    $items[] = $writable
        ? ['id' => 'perms', 'level' => 'info', 'title' => 'Code files can be changed by PHP',
            'detail' => 'Only content/ and uploads/ need to be writable. If your host allows it, make the rest read-only for the web server (common on shared hosting, so not an error): ' . implode(', ', $writable) . '.']
        : ['id' => 'perms', 'level' => 'ok', 'title' => 'Code files are read-only for PHP', 'detail' => 'An attacker who gets in through PHP can\'t easily alter Bench\'s code.'];

    return $items;
}

/**
 * PHP files where Bench never creates them: extra PHP in the site root, any
 * script in uploads/, and content files missing Bench's guard line.
 */
function bench_suspicious_files(int $max = 50): array
{
    $found = [];
    $expectedRoot = ['index.php', 'config.php', 'router.php'];
    foreach (glob(BENCH_ROOT . '/*.{php,phtml,phar,php5,php7,php8,inc}', GLOB_BRACE) ?: [] as $f) {
        if (!in_array(basename($f), $expectedRoot, true)) {
            $found[] = basename($f);
        }
    }
    $scan = function (string $dir, callable $test) use (&$found, $max) {
        if (!is_dir($dir)) {
            return;
        }
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if (count($found) >= $max) {
                return;
            }
            if ($f->isFile() && $test($f)) {
                $found[] = substr($f->getPathname(), strlen(BENCH_ROOT) + 1);
            }
        }
    };
    $scriptExt = '/\.(php\d?|phtml|phar|inc|cgi|pl|py|sh|asp|aspx|jsp|htaccess|user\.ini)$/i';
    $scan(BENCH_UPLOADS, fn($f) => preg_match($scriptExt, $f->getFilename())
        && !($f->getFilename() === '.htaccess' && dirname($f->getPathname()) === BENCH_UPLOADS));
    $backups = [];
    $scan(BENCH_CONTENT, function ($f) use (&$backups) {
        $name = $f->getFilename();
        if (bench_update_backup_file_ok($f->getPathname(), $backups)) {
            return false;
        }
        if ($name === '.htaccess' && dirname($f->getPathname()) === BENCH_CONTENT) {
            return false;
        }
        if (preg_match('/\.(phtml|phar|php\d|inc|htaccess|user\.ini)$/i', $name)) {
            return true;
        }
        if (substr($name, -4) !== '.php') {
            return false;
        }
        $fh = @fopen($f->getPathname(), 'rb');
        $head = $fh ? (string) fread($fh, strlen(BENCH_GUARD)) : '';
        $fh && fclose($fh);
        return $head !== BENCH_GUARD;
    });
    return $found;
}

/**
 * True if $path is a copy the updater made of one of Bench's own files before
 * an update (content/_updates/backups/<from>-<date>-<time>/files/<path>), and
 * it is byte-for-byte the file it claims to be. The expected hash comes from the
 * backup's own record (backups made from 1.7.1 on) or from the file list of the
 * release it was backed up from, saved in the same backup. Anything else in
 * that folder, or a copy that's been changed since, is still reported.
 */
function bench_update_backup_file_ok(string $path, array &$cache = []): bool
{
    $base = BENCH_CONTENT . '/_updates/backups/';
    $path = str_replace('\\', '/', $path);
    $base = str_replace('\\', '/', $base);
    if (strncmp($path, $base, strlen($base)) !== 0
        || !preg_match('#^([0-9.]+-\d{8}-\d{6})/files/(.+)$#', substr($path, strlen($base)), $m)) {
        return false;
    }
    [, $id, $rel] = $m;
    if (!bench_update_path_ok($rel)) {
        return false;
    }
    if (!isset($cache[$id])) {
        $rec = json_decode((string) @file_get_contents($base . $id . '/backup.json'), true);
        $list = json_decode((string) @file_get_contents($base . $id . '/files/core/bench-files.json'), true);
        $cache[$id] = [
            'saved'  => is_array($rec) ? array_flip(array_filter((array) ($rec['saved'] ?? []), 'is_string')) : [],
            'hashes' => (array) ($rec['hashes'] ?? []) + (array) ($list['files'] ?? []),
        ];
    }
    $want = $cache[$id]['hashes'][$rel] ?? null;
    return isset($cache[$id]['saved'][$rel])
        && is_string($want) && preg_match('/^[a-f0-9]{64}$/', $want)
        && hash_equals($want, (string) @hash_file('sha256', $path));
}
