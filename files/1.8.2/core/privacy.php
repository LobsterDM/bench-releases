<?php
/**
 * Bench CMS — the privacy notice (UK GDPR articles 13 and 14).
 *
 * /privacy (Settings → Privacy → Privacy page address) writes itself from the
 * site's settings, so it stays accurate when features change: the contact form
 * service, Google Analytics and other consent code, Google Fonts (from the
 * theme), the Google Maps embed, Cloudflare (detected from the request) and the
 * host. Owners fill in who they are, an optional ICO number and how long they
 * keep enquiries, and can add their own sections.
 *
 * If a page already has the privacy page's address, Bench shows that page as it
 * is: it's the owner's own policy, so nothing is added to it.
 *
 * This is a starting point, not legal advice; the admin help says so.
 */

function bench_privacy_slug(): string
{
    $s = strtolower(trim((string) (site()['privacy_page'] ?? ''), " /"));
    return preg_match('/^[a-z0-9\-]+$/', $s) && !in_array($s, ['home', '404', bench_cookie_slug()], true) ? $s : 'privacy';
}

function bench_privacy_url(): string
{
    return url(bench_privacy_slug());
}

/** A "Privacy" link for theme footers. */
function bench_privacy_link(string $class = ''): string
{
    return '<a href="' . e(bench_privacy_url()) . '"' . ($class !== '' ? ' class="' . e($class) . '"' : '') . '>' . e(t('Privacy')) . '</a>';
}

/** Does the active theme load Google Fonts? */
function bench_theme_uses_google_fonts(): bool
{
    foreach (['layout.php', 'assets/style.css'] as $f) {
        $path = theme_file($f);
        if (is_file($path) && stripos((string) file_get_contents($path), 'fonts.googleapis.com') !== false) {
            return true;
        }
    }
    return false;
}

/** Does any published page show the Google Maps embed? */
function bench_site_shows_map(): bool
{
    foreach (pages_all() as $p) {
        if (empty($p['published'])) {
            continue;
        }
        foreach ((array) ($p['blocks'] ?? []) as $b) {
            if (($b['type'] ?? '') === 'contact' && !empty($b['show_map'])) {
                return true;
            }
        }
    }
    return false;
}

/** Is this request coming through Cloudflare? */
function bench_behind_cloudflare(): bool
{
    return !empty($_SERVER['HTTP_CF_RAY']) || !empty($_SERVER['HTTP_CF_CONNECTING_IP']);
}

/** The built-in privacy page (when no page has its address). */
function bench_privacy_page_default(): array
{
    return [
        'slug'      => bench_privacy_slug(),
        'title'     => t('Privacy notice'),
        'published' => true,
        'blocks'    => [[
            'type'       => 'hero',
            'size'       => 'small',
            'heading'    => t('Privacy notice'),
            'subheading' => t('How we collect, use and protect your personal information.'),
        ]],
    ];
}

/** The generated privacy notice. */
function bench_privacy_details(): string
{
    $site = site();
    $name = trim((string) ($site['privacy_owner'] ?? '')) ?: (string) $site['business_name'];
    $email = trim((string) ($site['privacy_email'] ?? '')) ?: trim((string) ($site['email'] ?? ''));
    $mail = $email !== '' ? '<a href="mailto:' . e($email) . '">' . e($email) . '</a>' : '';
    $phone = trim((string) ($site['phone'] ?? ''));
    $address = trim((string) ($site['address'] ?? ''));
    $host = trim((string) ($site['privacy_host'] ?? ''));
    $keep = trim((string) ($site['privacy_retention'] ?? '')) ?: t('2 years');
    $provider = (string) ($site['form_provider'] ?? 'none');
    $cats = bench_consent_categories();
    $ga = bench_ga_id();
    $p = fn(string $s) => '<p>' . $s . '</p>';
    $h2 = fn(string $s) => '<h2>' . e($s) . '</h2>';
    $out = [];

    // Who we are
    $who = $p(e(t('%s runs this website. We’re responsible for the personal information you give us through it (we’re the “controller” under UK data protection law).', $name)));
    $contact = [];
    if ($address !== '') {
        $contact[] = '<li>' . e(t('Post:')) . ' ' . e(str_replace("\n", ', ', $address)) . '</li>';
    }
    if ($mail !== '') {
        $contact[] = '<li>' . e(t('Email:')) . ' ' . $mail . '</li>';
    }
    if ($phone !== '') {
        $contact[] = '<li>' . e(t('Phone:')) . ' <a href="' . e(tel_link($phone)) . '">' . e($phone) . '</a></li>';
    }
    if ($contact) {
        $who .= $p(e(t('To ask about your information, contact us:'))) . '<ul>' . implode('', $contact) . '</ul>';
    }
    if (($ico = trim((string) ($site['privacy_ico'] ?? ''))) !== '') {
        $who .= $p(e(t('We’re registered with the Information Commissioner’s Office (ICO), registration number %s.', $ico)));
    }
    $out[] = $h2(t('Who we are')) . $who;

    // What we collect and why
    $what = [];
    $services = [];
    if ($provider !== 'none') {
        $svc = ['web3forms' => 'Web3Forms', 'formspree' => 'Formspree', 'basin' => 'Basin'][$provider] ?? '';
        $what[] = '<h3>' . e(t('When you contact us')) . '</h3>'
            . $p(e(t('When you use the form on this website, we collect your name and email address, and anything else you choose to give us, such as your phone number, postcode and message.')))
            . $p(e($svc !== ''
                ? t('The form is sent through %s, a form service that passes your message to us by email.', $svc)
                : t('The form is handled by a third-party form service, which passes your message to us.')))
            . $p(e(t('We use your details to reply to you and to provide what you’ve asked for. We do this because you’ve asked us to, before any contract (or under it, if you’re a customer), and because it’s in our legitimate interests to answer enquiries. If you email or phone us, we use your details in the same way.')));
        $services[] = $svc !== '' ? $svc : t('our form service');
    } else {
        $what[] = '<h3>' . e(t('When you contact us')) . '</h3>'
            . $p(e(t('If you email or phone us, we use your details to reply to you and to provide what you’ve asked for. We do this because you’ve asked us to, and because it’s in our legitimate interests to answer enquiries.')));
    }
    $visit = $p(e($host !== ''
        ? t('Like most websites, our hosting provider, %s, keeps short-term records of visits, including your IP address and the browser you use. These keep the website secure and working, which is in our legitimate interests.', $host)
        : t('Like most websites, our hosting provider keeps short-term records of visits, including your IP address and the browser you use. These keep the website secure and working, which is in our legitimate interests.')));
    if ($host !== '') {
        $services[] = $host;
    }
    if (bench_behind_cloudflare()) {
        $visit .= $p(e(t('We use Cloudflare to deliver this website quickly and protect it from attacks. Cloudflare handles your IP address to do this.')));
        $services[] = 'Cloudflare';
    }
    if (bench_theme_uses_google_fonts()) {
        $visit .= $p(e(t('This website’s fonts come from Google Fonts. To show them, your browser connects to Google, which shares your IP address with Google. Google Fonts doesn’t set cookies.')));
        $services[] = 'Google';
    }
    if (bench_site_shows_map()) {
        $visit .= $p(e(t('Our map comes from Google Maps. It only loads if you choose to show it. Google then receives your IP address and may set cookies, under Google’s own privacy policy.')));
        $services[] = 'Google';
    }
    $what[] = '<h3>' . e(t('When you visit this website')) . '</h3>' . $visit;
    if ($cats) {
        $tools = [];
        if ($ga !== '') {
            $tools[] = strpos($ga, 'GTM-') === 0 ? 'Google Tag Manager' : 'Google Analytics';
            $services[] = 'Google';
        }
        $use = in_array('analytics', $cats, true) ? t('With your permission, we use analytics cookies to see how people use this website, so we can improve it.') : '';
        if (in_array('marketing', $cats, true)) {
            $use .= ($use !== '' ? ' ' : '') . t('With your permission, we also use marketing cookies to measure our advertising.');
        }
        $what[] = '<h3>' . e(t('Analytics and advertising')) . '</h3>'
            . $p(e($use . ($tools ? ' ' . t('We use %s.', implode(', ', $tools)) : '')))
            . $p(e(t('These only run if you accept them, and you can change your mind at any time.')) . ' ' . t('See <a href="%s">cookies</a> for the full list and your settings.', e(bench_cookie_url())));
    }
    if (($extra = trim((string) ($site['privacy_extra'] ?? ''))) !== '') {
        $what[] = '<h3>' . e(t('Other ways we use your information')) . '</h3>' . $p(nl2br(e($extra)));
    }
    $out[] = $h2(t('What we collect and why')) . implode('', $what);

    // Sharing
    $services = array_values(array_unique($services));
    $share = $p(e(t('We never sell your personal information.')) . ' ' . e($services
        ? t('We only share it with the services that help us run this website (%s), and when the law requires us to.', implode(', ', $services))
        : t('We only share it when the law requires us to.')));
    if ($services) {
        $share .= $p(e(t('Some of these services may handle your information outside the UK. When they do, they must protect it with the safeguards UK data protection law requires.')));
    }
    $out[] = $h2(t('Who we share it with')) . $share;

    // Retention
    $keepTxt = $p(e(t('We keep enquiries only as long as we need them, and no longer than %s, unless you become a customer and we need to keep records for longer (for example, for tax).', $keep)));
    $keepTxt .= $p(e(t('Website visit records are kept for a short time by our hosting provider.')));
    $out[] = $h2(t('How long we keep it')) . $keepTxt;

    // Rights
    $rights = $p(e(t('You have the right to:')))
        . '<ul>'
        . '<li>' . e(t('see the personal information we hold about you')) . '</li>'
        . '<li>' . e(t('have it corrected if it’s wrong')) . '</li>'
        . '<li>' . e(t('have it deleted')) . '</li>'
        . '<li>' . e(t('object to us using it, or ask us to limit how we use it')) . '</li>'
        . '<li>' . e(t('ask for a copy to give to someone else')) . '</li>'
        . '<li>' . e(t('withdraw your permission at any time, where we rely on it')) . '</li>'
        . '</ul>'
        . $p(e(t('To use any of these rights, contact us using the details above. It’s free, and we’ll reply within one month.')));
    $out[] = $h2(t('Your rights')) . $rights;

    // Complaints
    $out[] = $h2(t('Complaints'))
        . $p(e(t('If you’re unhappy with how we’ve handled your information, please tell us first so we can put it right.')))
        . $p(t('You can also complain to the Information Commissioner’s Office (ICO): <a href="https://ico.org.uk/make-a-complaint/">ico.org.uk/make-a-complaint</a> or 0303 123 1113.'));

    // Changes
    $changes = $p(e(t('We’ll update this notice if the way we use your information changes.')));
    if (($upd = trim((string) ($site['privacy_updated'] ?? ''))) !== '') {
        $changes .= $p(e(t('Last updated: %s', $upd)));
    }
    $out[] = $h2(t('Changes to this notice')) . $changes;

    return '<section class="block block--privacy bench-privacy-page"><div class="container narrow prose">' . implode('', $out) . "</div></section>\n";
}

/** Short note for contact forms, before the Send button. */
function bench_privacy_form_note(): string
{
    return '<p class="form__privacy">' . t('We’ll only use your details to reply to you. Read our <a href="%s">privacy notice</a>.', e(bench_privacy_url())) . '</p>';
}

/**
 * The pages Bench provides itself (cookie and privacy pages). Returns the page
 * and the HTML to add after its sections, or null if $slug isn't one of them.
 */
function bench_builtin_page(string $slug, ?array $page): ?array
{
    if ($slug === bench_cookie_slug()) {
        return [$page ?: bench_cookie_page_default(), bench_cookie_details()];
    }
    if ($slug === bench_privacy_slug()) {
        return $page ? null : [bench_privacy_page_default(), bench_privacy_details()]; // a page there is the owner's own policy
    }
    return null;
}
