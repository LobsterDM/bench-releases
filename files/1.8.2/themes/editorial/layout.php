<?php
/**
 * Editorial theme — page layout.
 * Available: $site, $page, $nav, $content (rendered sections), $title, $description
 * Fixed wording goes through t() so it follows the page's language (core/lang/).
 *
 * Lightweight by design: system fonts (no web font downloads) and one stylesheet.
 * With the Blog plugin on, a "Topics" bar under the header links to each blog category.
 * The last menu item is drawn as a button (e.g. "Book a consultation").
 */
$current = $page['slug'] ?? '';
$langLinks = bench_language_switcher(); // empty unless the site has a second language
$notice = $site['announcement'] || $site['hours'];
$year = date('Y');

// Blog categories for the topics bar and footer (only when the Blog plugin is on)
$topics = function_exists('blog_categories') && function_exists('blog_category_url') ? blog_categories() : [];
$onBlog = $topics && function_exists('blog_route') && $current === blog_route();
$activeTopic = $onBlog && isset($_GET['category']) && is_string($_GET['category']) ? strtolower(trim($_GET['category'])) : '';
$lastNav = count($nav) > 2 ? count($nav) - 1 : -1; // a short menu keeps every item as a plain link

// Published pages left out of the menu (policies, guides…) are listed in the footer
$hasContact = $site['phone'] || $site['email'] || $site['address'] || $site['hours'];
$morePages = array_values(array_filter(pages_all(false), fn($p) => empty($p['in_nav']) && $p['slug'] !== 'home'));
?>
<!doctype html>
<html lang="<?= e(bench_html_lang()) ?>">
<head>
<?= bench_head($title, $description) ?>
<link rel="stylesheet" href="<?= e(theme_url('assets/style.css')) ?>">
<?= custom_css() ?></head>
<body class="page-<?= e($current) ?>">
<a class="skip-link" href="#main"><?= e(t('Skip to content')) ?></a>
<?= bench_body_open() /* cookie banner, when the site needs one */ ?>

<?php if ($notice || $langLinks): ?>
<div class="announce"<?= $notice ? ' role="region" aria-label="' . e(t('Notice')) . '"' : '' ?>>
  <div class="container announce__inner">
    <?php if ($notice): ?>
    <span><?= e($site['announcement'] ?: $site['hours']) ?></span>
    <?php if ($site['hours'] && $site['announcement']): ?><span class="announce__hours"><?= icon('clock') ?> <?= e($site['hours']) ?></span><?php endif; ?>
    <?php endif; ?>
    <?php if ($langLinks): ?><nav class="announce__lang" aria-label="<?= e(t('Language')) ?>"><?= $langLinks ?></nav><?php endif; ?>
  </div>
</div>
<?php endif; ?>

<header class="site-header" data-sticky-header>
  <div class="container site-header__inner">
    <a class="logo" href="<?= e(url()) ?>">
      <?php if ($site['logo']): ?>
        <img src="<?= e(media_url($site['logo'])) ?>"<?= media_dims($site['logo']) ?> alt="<?= e($site['business_name']) ?> – <?= e(t('home page')) ?>">
      <?php else: ?>
        <?php if ($site['logo_icon']): ?><span class="logo__mark"><?= icon($site['logo_icon']) ?></span><?php endif; ?>
        <span class="logo__text"><strong><?= e($site['business_name']) ?><span class="sr-only"> – <?= e(t('home page')) ?></span></strong><?php if ($site['tagline']): ?><small><?= e($site['tagline']) ?></small><?php endif; ?></span>
      <?php endif; ?>
    </a>

    <button class="nav-toggle" type="button" aria-controls="site-nav" aria-expanded="false" data-nav-toggle><span></span><span class="sr-only"><?= e(t('Menu')) ?></span></button>

    <nav class="site-nav" id="site-nav" aria-label="<?= e(t('Main')) ?>">
      <ul>
        <?php foreach ($nav as $i => $item): ?>
          <li<?= $i === $lastNav ? ' class="site-nav__cta"' : '' ?>><a href="<?= e($item['url']) ?>"<?= $item['slug'] === $current ? ' aria-current="page"' : '' ?>><?= e($item['label']) ?></a></li>
        <?php endforeach; ?>
      </ul>
      <?php if ($topics): /* phones: the topics live in the menu instead of a bar */ ?>
      <div class="site-nav__topics">
        <h2 class="site-nav__topics-title" id="menu-topics"><?= e(t('Topics')) ?></h2>
        <ul aria-labelledby="menu-topics">
          <?php foreach ($topics as $cat): ?>
            <li><a href="<?= e(blog_category_url($cat)) ?>"<?= $activeTopic === slugify($cat) ? ' aria-current="page"' : '' ?>><?= e(blog_category_label($cat)) ?></a></li>
          <?php endforeach; ?>
        </ul>
      </div>
      <?php endif; ?>
    </nav>

    <?php if ($site['phone']): ?>
      <a class="header-call" href="<?= e(tel_link($site['phone'])) ?>"><?= icon('phone') ?><span><?= e($site['phone']) ?></span></a>
    <?php endif; ?>
  </div>
</header>

<?php if ($topics): ?>
<nav class="topics" aria-label="<?= e(t('Blog topics')) ?>">
  <div class="container topics__inner">
    <span class="topics__label" aria-hidden="true"><?= e(t('Topics')) ?></span>
    <ul>
      <?php foreach ($topics as $cat): ?>
        <li><a href="<?= e(blog_category_url($cat)) ?>"<?= $activeTopic === slugify($cat) ? ' aria-current="page"' : '' ?>><?= e(blog_category_label($cat)) ?></a></li>
      <?php endforeach; ?>
    </ul>
  </div>
</nav>
<?php endif; ?>

<main id="main" tabindex="-1">
<?php if (stripos($content, '<h1') === false): /* e.g. a home page that starts with a list of posts: every page still gets a main heading */ ?>
<h1 class="sr-only"><?= e($current === 'home' || $current === '' ? $site['business_name'] : ($page['title'] ?? $title)) ?></h1>
<?php endif; ?>
<?= $content ?>
</main>

<footer class="site-footer">
  <div class="container footer-grid footer-grid--<?= 2 + ($morePages ? 1 : 0) + ($topics ? 1 : 0) + ($hasContact ? 1 : 0) ?>">
    <div class="footer-about">
      <p class="footer-logo"><?= e($site['business_name']) ?></p>
      <?php if ($site['tagline']): ?><p class="footer-tagline"><?= e($site['tagline']) ?></p><?php endif; ?>
      <?php if ($site['footer_text']): ?><p><?= nl2br(e($site['footer_text'])) ?></p><?php endif; ?>
      <?php if ($site['facebook'] || $site['instagram']): ?>
        <p class="social">
          <?php if ($site['facebook']): ?><a href="<?= e($site['facebook']) ?>" rel="noopener">Facebook<span class="sr-only"> (<?= e($site['business_name']) ?>)</span></a><?php endif; ?>
          <?php if ($site['instagram']): ?><a href="<?= e($site['instagram']) ?>" rel="noopener">Instagram<span class="sr-only"> (<?= e($site['business_name']) ?>)</span></a><?php endif; ?>
        </p>
      <?php endif; ?>
    </div>
    <nav aria-labelledby="footer-pages">
      <h2 class="footer-title" id="footer-pages"><?= e(t('Pages')) ?></h2>
      <ul class="footer-links">
        <?php foreach ($nav as $item): ?><li><a href="<?= e($item['url']) ?>"<?= $item['slug'] === $current ? ' aria-current="page"' : '' ?>><?= e($item['label']) ?></a></li><?php endforeach; ?>
      </ul>
    </nav>
    <?php if ($morePages): ?>
    <nav aria-labelledby="footer-more">
      <h2 class="footer-title" id="footer-more"><?= e(t('More')) ?></h2>
      <ul class="footer-links">
        <?php foreach ($morePages as $p): ?><li><a href="<?= e(url($p['slug'])) ?>"<?= $p['slug'] === $current ? ' aria-current="page"' : '' ?>><?= e($p['nav_label'] ?: $p['title']) ?></a></li><?php endforeach; ?>
      </ul>
    </nav>
    <?php endif; ?>
    <?php if ($topics): ?>
    <nav aria-labelledby="footer-topics">
      <h2 class="footer-title" id="footer-topics"><?= e(t('Topics')) ?></h2>
      <ul class="footer-links">
        <?php foreach ($topics as $cat): ?><li><a href="<?= e(blog_category_url($cat)) ?>"><?= e(blog_category_label($cat)) ?></a></li><?php endforeach; ?>
      </ul>
    </nav>
    <?php endif; ?>
    <?php if ($hasContact): ?>
    <div>
      <h2 class="footer-title"><?= e(t('Contact')) ?></h2>
      <ul class="footer-contact">
        <?php if ($site['phone']): ?><li><?= icon('phone') ?><a href="<?= e(tel_link($site['phone'])) ?>"><?= e($site['phone']) ?></a></li><?php endif; ?>
        <?php if ($site['email']): ?><li><?= icon('mail') ?><a href="mailto:<?= e($site['email']) ?>"><?= e($site['email']) ?></a></li><?php endif; ?>
        <?php if ($site['address']): ?><li><?= icon('pin') ?><span><?= nl2br(e($site['address'])) ?></span></li><?php endif; ?>
        <?php if ($site['hours']): ?><li><?= icon('clock') ?><span><?= e($site['hours']) ?></span></li><?php endif; ?>
      </ul>
    </div>
    <?php endif; ?>
  </div>
  <div class="container footer-bottom">
    <span>&copy; <?= $year ?> <?= e($site['business_name']) ?></span>
    <span class="footer-bottom__links"><?= bench_privacy_link() ?> <?= bench_cookie_link() ?> <a href="<?= e(base_path()) ?>/admin/"><?= e(t('Admin')) ?><span class="sr-only"> (<?= e(t('site editors')) ?>)</span></a></span>
  </div>
  <?php if ($site['phone']): ?>
    <a class="mobile-call" href="<?= e(tel_link($site['phone'])) ?>"><?= icon('phone') ?> <?= e(t('Call %s', $site['phone'])) ?></a>
  <?php endif; ?>
</footer>

<?= bench_footer($page) ?>
</body>
</html>
