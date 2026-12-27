<?php
/**
 * Bench CMS — cookie consent (UK GDPR / PECR).
 *
 * Settings → Cookies holds a Google Analytics ID and any other code that sets
 * optional cookies. None of it runs until the visitor says yes.
 *
 *  - The banner appears only when the site has something optional to ask about
 *    (an analytics ID, consent code, or a listed analytics/marketing cookie).
 *    It's rendered by PHP at the top of the page, in the normal flow (no overlay,
 *    so it never hides focused content: WCAG 2.4.12), and only to visitors who
 *    haven't chosen yet, so returning visitors get no layout shift.
 *  - Accept and Reject are the same style and equally easy (ICO guidance).
 *  - The choice is kept in one essential cookie, bench_consent
 *    ("analytics=1&marketing=0"), for a year. Offering a new category asks again.
 *  - Google Analytics gets Consent Mode v2 signals. Basic mode (default) doesn't
 *    load Google's script at all until analytics is accepted. Advanced mode loads
 *    it straight away with everything denied (cookieless pings).
 *  - Code in "Analytics code" / "Marketing code" is kept in a <template> and only
 *    run after that category is accepted.
 *  - The cookie page (default /cookies) lists every cookie, grouped by category,
 *    with a form to change the choice. It works with no setup: if no page has that
 *    address, Bench shows a built-in one. If a page does, the list follows its sections.
 *  - Withdrawing consent deletes the category's cookies and reloads the page so
 *    already-running scripts stop.
 *
 * Plugins that set cookies list them with register_cookie().
 */

const BENCH_CONSENT_COOKIE = 'bench_consent';
const BENCH_CONSENT_CATEGORIES = ['analytics', 'marketing'];

/**
 * For plugins: list a cookie on the cookie page.
 * $c: name, provider, purpose, expires, category ('necessary' | 'analytics' | 'marketing').
 * A plugin's analytics or marketing cookie makes the banner appear.
 */
function register_cookie(array $c): void
{
    $c += ['name' => '', 'provider' => '', 'purpose' => '', 'expires' => '', 'category' => 'necessary'];
    if ($c['name'] !== '') {
        $GLOBALS['bench_registry']['cookies'][] = $c;
    }
}

/** The Google tag ID from Settings → Cookies: "G-XXXXXXX" (Analytics 4) or "GTM-XXXXXX" (Tag Manager), else ''. */
function bench_ga_id(): string
{
    $id = strtoupper(trim((string) (site()['ga_id'] ?? '')));
    return preg_match('/^(G|GTM)-[A-Z0-9]{4,15}$/', $id) ? $id : '';
}

function bench_ga_mode(): string
{
    return (site()['ga_consent_mode'] ?? '') === 'advanced' ? 'advanced' : 'basic';
}

/** Address of the cookie page (internal slug), "cookies" by default. */
function bench_cookie_slug(): string
{
    $s = strtolower(trim((string) (site()['cookie_page'] ?? ''), " /"));
    return preg_match('/^[a-z0-9\-]+$/', $s) && $s !== 'home' && $s !== '404' ? $s : 'cookies';
}

function bench_cookie_url(): string
{
    return url(bench_cookie_slug());
}

/**
 * Every cookie this site can set, in display order.
 * Each: name, provider, purpose, expires, category.
 */
function bench_cookies(): array
{
    $site = site();
    $me = (string) ($site['business_name'] ?? '');
    $out = [];
    $optional = bench_consent_categories_from_settings();
    if ($optional) {
        $out[] = ['name' => BENCH_CONSENT_COOKIE, 'provider' => $me, 'category' => 'necessary',
            'purpose' => t('Remembers your cookie choices'), 'expires' => t('1 year')];
    }
    $out[] = ['name' => bench_session_name(), 'provider' => $me, 'category' => 'necessary',
        'purpose' => t('Keeps site editors signed in. Only set if you sign in to edit this website.'), 'expires' => t('When you close your browser')];

    $ga = bench_ga_id();
    if ($ga !== '') {
        $out[] = ['name' => '_ga', 'provider' => 'Google Analytics', 'category' => 'analytics',
            'purpose' => t('Counts visitors by giving each browser a random ID'), 'expires' => t('2 years')];
        $out[] = ['name' => strpos($ga, 'G-') === 0 ? '_ga_' . substr($ga, 2) : '_ga_*', 'provider' => 'Google Analytics', 'category' => 'analytics',
            'purpose' => t('Remembers your visit, so pages you look at are counted together'), 'expires' => t('2 years')];
    }
    foreach ($GLOBALS['bench_registry']['cookies'] ?? [] as $c) {
        $out[] = $c;
    }
    foreach ((array) ($site['cookie_list'] ?? []) as $c) {
        if (!is_array($c) || trim((string) ($c['name'] ?? '')) === '') {
            continue;
        }
        $out[] = [
            'name'     => trim((string) $c['name']),
            'provider' => trim((string) ($c['provider'] ?? '')),
            'purpose'  => trim((string) ($c['purpose'] ?? '')),
            'expires'  => trim((string) ($c['expires'] ?? '')),
            'category' => in_array($c['category'] ?? '', BENCH_CONSENT_CATEGORIES, true) ? $c['category'] : 'necessary',
        ];
    }
    return $out;
}

/** Optional categories the site uses (ignoring the cookie list's own rows, to avoid recursion). */
function bench_consent_categories_from_settings(): array
{
    $site = site();
    $cats = [];
    $has = fn(string $k) => trim((string) ($site[$k] ?? '')) !== '';
    if (bench_ga_id() !== '' || $has('analytics_code')) {
        $cats['analytics'] = true;
    }
    if ($has('marketing_code') || (bench_ga_id() !== '' && !empty($site['ga_ads']))) {
        $cats['marketing'] = true;
    }
    $rows = array_merge($GLOBALS['bench_registry']['cookies'] ?? [], (array) ($site['cookie_list'] ?? []));
    foreach ($rows as $c) {
        $cat = is_array($c) ? ($c['category'] ?? '') : '';
        if (in_array($cat, BENCH_CONSENT_CATEGORIES, true) && trim((string) ($c['name'] ?? '')) !== '') {
            $cats[$cat] = true;
        }
    }
    return array_values(array_filter(BENCH_CONSENT_CATEGORIES, fn($c) => isset($cats[$c])));
}

/** Categories the visitor is asked about: [] means the site sets only essential cookies (no banner). */
function bench_consent_categories(): array
{
    static $cache = null;
    return $cache ??= bench_consent_categories_from_settings();
}

/**
 * The visitor's saved choice: ['analytics' => bool, …] covering every offered
 * category, or null if they haven't chosen (or a category has been added since).
 */
function bench_consent_choice(): ?array
{
    $raw = $_COOKIE[BENCH_CONSENT_COOKIE] ?? null;
    if (!is_string($raw) || strlen($raw) > 200) {
        return null;
    }
    parse_str($raw, $vals);
    $out = [];
    foreach (bench_consent_categories() as $cat) {
        if (!isset($vals[$cat]) || !in_array($vals[$cat], ['0', '1'], true)) {
            return null;
        }
        $out[$cat] = $vals[$cat] === '1';
    }
    return $out;
}

function bench_consent_label(string $cat): string
{
    return ['necessary' => t('Essential cookies'), 'analytics' => t('Analytics cookies'), 'marketing' => t('Marketing cookies')][$cat] ?? $cat;
}

function bench_consent_describe(string $cat): string
{
    return [
        'necessary' => t('These make the website work. They’re always on.'),
        'analytics' => t('These tell us how people use the website, such as which pages are visited, so we can improve it. The information is anonymous.'),
        'marketing' => t('These help us measure our advertising and show you relevant adverts on other websites.'),
    ][$cat] ?? '';
}

/* ------------------------------------------------------------------ *
 * Page output (called from bench_head(), bench_body_open(), bench_footer())
 * ------------------------------------------------------------------ */

/**
 * True if a cookie named $name (a trailing * means "starting with") may be deleted
 * when a visitor says no: a real cookie name, not empty and never one of Bench's
 * own cookies, so a "*" or "bench*" row in Other cookies can't delete the visitor's
 * choice (which would bring the banner back on every page) or the editor's session.
 */
function bench_consent_deletable(string $name): bool
{
    $prefix = substr($name, -1) === '*';
    $stem = $prefix ? substr($name, 0, -1) : $name;
    if ($stem === '' || !preg_match('/^[!#$%&\'+\-.^_`|~0-9A-Za-z]+$/', $stem)) {
        return false;
    }
    foreach ([BENCH_CONSENT_COOKIE, bench_session_name(), (string) cfg('session_name', 'bench_admin'), '__Host-' . cfg('session_name', 'bench_admin')] as $own) {
        if ($prefix ? strpos($own, $stem) === 0 : $own === $stem) {
            return false;
        }
    }
    return true;
}

/** Inline in <head>: Consent Mode defaults and the loader. Runs before any analytics code. */
function bench_consent_head(): string
{
    $cats = bench_consent_categories();
    $css = '<style>' . trim((string) @file_get_contents(BENCH_ROOT . '/assets/consent.css')) . "</style>\n";
    if (!$cats) {
        return in_array($GLOBALS['bench_route'] ?? '', [bench_cookie_slug(), bench_privacy_slug()], true) ? $css : ''; // the cookie and privacy pages' styles
    }
    $https = bench_is_https();
    $prefixes = [];
    $names = [];
    foreach (bench_cookies() as $c) {
        if ($c['category'] === 'necessary' || !bench_consent_deletable((string) $c['name'])) {
            continue;
        }
        $n = $c['name'];
        if (substr($n, -1) === '*') {
            $prefixes[$c['category']][] = substr($n, 0, -1);
        } else {
            $names[$c['category']][] = $n;
        }
    }
    if (bench_ga_id() !== '') {
        $prefixes['analytics'][] = '_ga'; // _ga, _ga_<id>, _gid, _gat…
    }
    $cfg = [
        'cookie' => BENCH_CONSENT_COOKIE,
        'path'   => base_path() . '/',
        'secure' => $https,
        'cats'   => $cats,
        'ga'     => bench_ga_id(),
        'mode'   => bench_ga_mode(),
        'ads'    => !empty(site()['ga_ads']),
        'names'  => $names,
        'prefix' => $prefixes,
    ];
    $js = (string) @file_get_contents(BENCH_ROOT . '/assets/consent-head.js');
    return '<script>window.BENCH_CONSENT=' . json_encode($cfg, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) . ";\n" . trim($js) . "</script>\n"
        . $css
        // Without JavaScript no optional cookies are ever set, so there's nothing to ask
        . '<noscript><style>.bench-cookies,.bench-consent-form{display:none!important}</style></noscript>' . "\n";
}

/**
 * The banner. Themes call bench_body_open() straight after the skip link; for
 * themes that don't (older custom themes), bench_footer() prints it and moves it up.
 */
function bench_body_open(): string
{
    $GLOBALS['bench_body_opened'] = true;
    return bench_consent_banner();
}

function bench_consent_banner(): string
{
    $cats = bench_consent_categories();
    if (!$cats || bench_consent_choice() !== null || ($GLOBALS['bench_route'] ?? '') === bench_cookie_slug()) {
        return ''; // nothing to ask, already chosen, or on the cookie page (which has the full form)
    }
    $name = (string) site()['business_name'];
    $only = count($cats) === 1 ? $cats[0] : '';
    $why = [];
    if (in_array('analytics', $cats, true)) {
        $why[] = t('We’d like to set additional cookies to understand how you use this website, so we can improve it.');
    }
    if (in_array('marketing', $cats, true)) {
        $why[] = in_array('analytics', $cats, true)
            ? t('We’d also like to set cookies to measure our advertising.')
            : t('We’d like to set additional cookies to measure our advertising.');
    }
    $accept = $only === 'analytics' ? t('Accept analytics cookies') : t('Accept additional cookies');
    $reject = $only === 'analytics' ? t('Reject analytics cookies') : t('Reject additional cookies');
    $done = fn(string $msg) => '<p>' . $msg . ' ' . t('You can <a href="%s">change your cookie settings</a> at any time.', e(bench_cookie_url())) . '</p>';
    $title = t('Cookies on %s', $name);

    return '<div class="bench-cookies" role="region" aria-label="' . e($title) . '" data-bench-cookies>'
        . '<div class="container bench-cookies__inner">'
        . '<div class="bench-cookies__msg" data-bench-cookies-ask>'
        . '<h2 class="bench-cookies__title">' . e($title) . '</h2>'
        . '<p>' . e(t('We use some essential cookies to make this website work.')) . '</p>'
        . '<p>' . e(implode(' ', $why)) . '</p>'
        . '<div class="bench-cookies__actions">'
        . '<button type="button" class="btn btn--accent" data-bench-consent="accept">' . e($accept) . '</button>'
        . '<button type="button" class="btn btn--accent" data-bench-consent="reject">' . e($reject) . '</button>'
        . '<a class="bench-cookies__link" href="' . e(bench_cookie_url()) . '">' . e(t('View cookies')) . '</a>'
        . '</div></div>'
        . '<div class="bench-cookies__msg" data-bench-cookies-done="accept" tabindex="-1" hidden>' . $done(e($only === 'analytics' ? t('You’ve accepted analytics cookies.') : t('You’ve accepted additional cookies.'))) . '</div>'
        . '<div class="bench-cookies__msg" data-bench-cookies-done="reject" tabindex="-1" hidden>' . $done(e($only === 'analytics' ? t('You’ve rejected analytics cookies.') : t('You’ve rejected additional cookies.'))) . '</div>'
        . '<div class="bench-cookies__actions" data-bench-cookies-hide hidden><button type="button" class="btn btn--accent" data-bench-consent="hide">' . e(t('Hide cookie message')) . '</button></div>'
        . '</div></div>' . "\n";
}

/** Before </body>: consent-gated code, the banner fallback, and the banner/settings script. */
function bench_consent_footer(): string
{
    $cats = bench_consent_categories();
    if (!$cats) {
        return '';
    }
    $site = site();
    $out = '';
    foreach (['analytics' => 'analytics_code', 'marketing' => 'marketing_code'] as $cat => $key) {
        $code = trim((string) ($site[$key] ?? ''));
        if ($code !== '') {
            // Inert until the visitor accepts: a <template>'s scripts don't run
            $out .= '<template data-bench-consent-code="' . $cat . '">' . $code . "</template>\n";
        }
    }
    if (empty($GLOBALS['bench_body_opened']) && ($banner = bench_consent_banner()) !== '') {
        // Theme without bench_body_open(): print here, move to the top of the page
        $out .= $banner . '<script>(function(b,s){if(!b)return;s=document.querySelector(".skip-link");s&&s.parentNode===document.body?s.after(b):document.body.prepend(b)})(document.querySelector("[data-bench-cookies]"))</script>' . "\n";
    }
    $js = BENCH_ROOT . '/assets/consent.js';
    $out .= '<script src="' . e(base_path()) . '/assets/consent.js?v=' . (is_file($js) ? filemtime($js) : 1) . '" defer></script>' . "\n";
    return $out;
}

/** A "Cookies" link for theme footers ('' never: every site has a cookie page). */
function bench_cookie_link(string $class = ''): string
{
    return '<a href="' . e(bench_cookie_url()) . '"' . ($class !== '' ? ' class="' . e($class) . '"' : '') . '>' . e(t('Cookies')) . '</a>';
}

/* ------------------------------------------------------------------ *
 * The cookie page
 * ------------------------------------------------------------------ */

/** Built-in cookie page, used when no page has the cookie page's address. */
function bench_cookie_page_default(): array
{
    return [
        'slug'      => bench_cookie_slug(),
        'title'     => t('Cookies'),
        'published' => true,
        'blocks'    => [[
            'type'       => 'hero',
            'size'       => 'small',
            'heading'    => t('Cookies'),
            'subheading' => t('Cookies are small files saved on your phone, tablet or computer when you visit a website.'),
        ]],
    ];
}

/** The cookie settings form and the list of cookies, for the end of the cookie page. */
function bench_cookie_details(): string
{
    $site = site();
    $cats = bench_consent_categories();
    $choice = bench_consent_choice() ?? [];
    $cookies = bench_cookies();
    $h = '<section class="block block--cookies bench-cookie-page" id="cookie-details"><div class="container narrow">';
    $intro = trim((string) ($site['cookie_intro'] ?? ''));
    if ($intro !== '') {
        $h .= '<div class="prose"><p>' . nl2br(e($intro)) . '</p></div>';
    }

    if ($cats) {
        $h .= '<h2 id="cookie-settings">' . e(t('Cookie settings')) . '</h2>'
            . '<p>' . e(t('We won’t set optional cookies unless you choose to allow them. You can change your mind at any time.')) . '</p>'
            . '<noscript><p>' . e(t('This website only sets optional cookies when JavaScript is on, so none are set at the moment.')) . '</p></noscript>'
            . '<form class="bench-consent-form" data-bench-consent-form novalidate>';
        foreach ($cats as $cat) {
            $id = 'bench-consent-' . $cat;
            $on = !empty($choice[$cat]);
            $h .= '<fieldset class="bench-consent-form__group" aria-describedby="' . $id . '-hint">'
                . '<legend>' . e(bench_consent_label($cat)) . '</legend>'
                . '<p id="' . $id . '-hint">' . e(bench_consent_describe($cat)) . '</p>'
                . '<div class="bench-consent-form__options">'
                . '<label><input type="radio" name="' . $cat . '" value="1"' . ($on ? ' checked' : '') . '> ' . e($cat === 'analytics' ? t('Use analytics cookies') : t('Use marketing cookies')) . '</label>'
                . '<label><input type="radio" name="' . $cat . '" value="0"' . (!$on ? ' checked' : '') . '> ' . e($cat === 'analytics' ? t('Do not use analytics cookies') : t('Do not use marketing cookies')) . '</label>'
                . '</div></fieldset>';
        }
        $h .= '<button type="submit" class="btn btn--accent">' . e(t('Save cookie settings')) . '</button>'
            . '<p class="bench-consent-form__status" role="status" data-bench-consent-status data-saved="' . e(t('Your cookie settings have been saved.')) . '"></p>'
            . '</form>';
    } else {
        $h .= '<p>' . e(t('This website only uses essential cookies. It doesn’t use cookies for analytics or advertising.')) . '</p>';
    }

    foreach (array_merge(['necessary'], $cats) as $cat) {
        $rows = array_values(array_filter($cookies, fn($c) => $c['category'] === $cat));
        if (!$rows) {
            continue;
        }
        $hid = 'cookies-' . $cat;
        $h .= '<h2 id="' . $hid . '">' . e(bench_consent_label($cat)) . '</h2>'
            . '<p>' . e(bench_consent_describe($cat)) . '</p>'
            . '<ul class="bench-cookie-list" aria-labelledby="' . $hid . '">';
        foreach ($rows as $c) {
            $h .= '<li><dl class="bench-cookie">'
                . '<div><dt>' . e(t('Name')) . '</dt><dd><code>' . e($c['name']) . '</code></dd></div>'
                . ($c['provider'] !== '' ? '<div><dt>' . e(t('Set by')) . '</dt><dd>' . e($c['provider']) . '</dd></div>' : '')
                . ($c['purpose'] !== '' ? '<div><dt>' . e(t('Purpose')) . '</dt><dd>' . e($c['purpose']) . '</dd></div>' : '')
                . ($c['expires'] !== '' ? '<div><dt>' . e(t('Expires')) . '</dt><dd>' . e($c['expires']) . '</dd></div>' : '')
                . '</dl></li>';
        }
        $h .= '</ul>';
    }
    if (function_exists('bench_site_shows_map') && bench_site_shows_map()) {
        $h .= '<h2 id="cookies-maps">' . e(t('Google Maps')) . '</h2>'
            . '<p>' . e(t('Our map comes from Google Maps. It only loads if you choose to show it, and Google may then set its own cookies.')) . '</p>';
    }
    $h .= '<p>' . t('Read our <a href="%s">privacy notice</a> to find out how we use personal information.', e(bench_privacy_url())) . '</p>';
    return $h . '</div></section>' . "\n";
}

/* ------------------------------------------------------------------ *
 * Admin → Security: optional-cookie code outside Settings → Cookies
 * ------------------------------------------------------------------ */

/** Places where tracking code is set to run before visitors agree. Each: [where, what]. */
function bench_consent_ungated(): array
{
    $patterns = [
        'Google Analytics / Google tag' => '#googletagmanager\.com|google-analytics\.com|gtag\(#i',
        'Meta (Facebook) Pixel'         => '#connect\.facebook\.net|fbq\(#i',
        'Hotjar'                        => '#hotjar\.com#i',
        'Microsoft Clarity'             => '#clarity\.ms#i',
        'LinkedIn Insight'              => '#snap\.licdn\.com#i',
        'TikTok Pixel'                  => '#analytics\.tiktok\.com#i',
        'YouTube video (use youtube-nocookie.com)' => '#youtube\.com/embed#i',
    ];
    $found = [];
    $scan = function (string $where, string $code) use ($patterns, &$found) {
        foreach ($patterns as $what => $re) {
            if (preg_match($re, $code)) {
                $found[] = [$where, $what];
            }
        }
    };
    $site = store_read('site', []);
    $scan('Settings → SEO → Extra <head> code', (string) ($site['head_code'] ?? ''));
    $scan('Settings → Contact form → Embed code', (string) ($site['form_embed'] ?? ''));
    foreach (pages_all() as $p) {
        foreach ((array) ($p['blocks'] ?? []) as $b) {
            if (($b['type'] ?? '') === 'html') {
                $scan('Page "' . ($p['title'] ?? $p['slug'] ?? '') . '" → HTML section', (string) ($b['code'] ?? ''));
            }
        }
    }
    return $found;
}

function bench_consent_security_item(): array
{
    $found = bench_consent_ungated();
    if (!$found) {
        return ['id' => 'cookies', 'level' => 'ok', 'title' => 'No tracking code runs before visitors agree',
            'detail' => 'Analytics and marketing code in Settings → Cookies waits for the visitor to accept. Checked the <head> code, form embed and HTML sections for common trackers.'];
    }
    $ga = '';
    if (preg_match('#gtag/js\?id=((?:G|GTM)-[A-Z0-9]+)|[\'"]((?:G|GTM)-[A-Z0-9]{4,})[\'"]#', (string) (store_read('site', [])['head_code'] ?? ''), $m)) {
        $ga = ' To fix Google Analytics: put ' . ($m[1] ?: $m[2]) . ' in Settings → Cookies → Google Analytics ID, then delete the Google tag from Extra <head> code.';
    }
    return ['id' => 'cookies', 'level' => 'warn', 'title' => 'Tracking code may set cookies before visitors agree',
        'detail' => 'UK law (PECR) needs consent before analytics or advertising cookies are set. Move this code into Settings → Cookies (Analytics code or Marketing code) so it waits for the visitor to accept.' . $ga,
        'files' => array_map(fn($f) => $f[0] . ': ' . $f[1], $found)];
}
