<?php
require_once __DIR__ . '/partials/archive_helpers.php';
global $appSettings, $pdo;
$pageTitle = SITE_TITLE;
$currentMenu = 'home';
$bodyClass = 'archive-ui';
$ts = static fn(string $key, string $fallback = '') => $appSettings['theme_studio_' . $key] ?? $fallback;
$showStats = $ts('show_stats', '1') === '1';
$hideHeaderSearch = $ts('show_search', '1') !== '1';
$heroStyle = $ts('hero_style', 'split');
$gridCols = max(2, min(4, (int) $ts('grid_cols', '4')));
$heroImage = $ts('hero_image');
$heroImgUrl = $heroImage && is_file(dirname(__DIR__, 2) . '/uploads/branding/' . $heroImage)
    ? SITE_URL . '/uploads/branding/' . rawurlencode($heroImage)
    : SITE_URL . '/themes/custom/assets/archive-hero.webp';
$heroTitle = $ts('hero_title') ?: 'A Personal Archive of Stamps, Notes, Coins and More';
$heroTagline = $ts('hero_tagline') ?: 'Explore a curated collection of postal cancellations, commemorative stamps, bank notes, coins and special releases from India and around the world.';

// Discovery and totals only include public items.
$orderClause = AppConfig::get('media_has_is_primary', '0') === '1' ? 'm.is_primary DESC, m.upload_date ASC' : 'm.upload_date ASC';
$homeCategories = $pdo->query("
    SELECT c.id, c.name, c.image_path, COUNT(i.id) AS item_count,
        (SELECT m.file_path FROM media m
         INNER JOIN items ci ON ci.id = m.item_id AND ci.is_visible = 1
         INNER JOIN item_category cic ON cic.item_id = ci.id
         WHERE cic.category_id = c.id AND m.media_type = 'image'
         ORDER BY {$orderClause} LIMIT 1) AS sample_image
    FROM categories c
    LEFT JOIN item_category ic ON ic.category_id = c.id
    LEFT JOIN items i ON i.id = ic.item_id AND i.is_visible = 1
    GROUP BY c.id, c.name, c.image_path
    ORDER BY c.id ASC
")->fetchAll(PDO::FETCH_ASSOC);
$collectionStats = ['total_items' => 0, 'with_images' => 0, 'latest_year' => null];
if ($showStats) {
    $collectionStats = $pdo->query("
        SELECT COUNT(*) AS total_items,
            COALESCE(SUM(EXISTS(SELECT 1 FROM media m WHERE m.item_id = i.id AND m.media_type = 'image')), 0) AS with_images,
            MAX(i.year_start) AS latest_year
        FROM items i WHERE i.is_visible = 1
    ")->fetch(PDO::FETCH_ASSOC);
}
require_once ThemeManager::getHeader();
$continueItem = $featuredItems[0] ?? null;
$atlasActive = in_array('postmark_atlas', json_decode($appSettings['active_modules'] ?? '[]', true) ?: [], true);
?>

<main class="archive-page archive-home">
    <section class="archive-hero archive-hero--<?= htmlspecialchars(in_array($heroStyle, ['split', 'centered', 'minimal'], true) ? $heroStyle : 'split') ?>" aria-labelledby="archive-title">
        <img class="archive-hero-image" src="<?= htmlspecialchars($heroImgUrl) ?>" alt="" width="2061" height="763" fetchpriority="high">
        <div class="archive-hero-content">
            <h1 id="archive-title"<?= $ts('hero_text_color') ? ' style="color:' . htmlspecialchars($ts('hero_text_color')) . '"' : '' ?>><?= htmlspecialchars($heroTitle) ?></h1>
            <p class="archive-hero-description"<?= $ts('hero_tagline_color') ? ' style="color:' . htmlspecialchars($ts('hero_tagline_color')) . '"' : '' ?>><?= htmlspecialchars($heroTagline) ?></p>
            <div class="archive-hero-actions">
                <a class="archive-cta" href="<?= SITE_URL ?>/search.php">Explore the Collection <?= archiveUiIcon('arrow-right') ?></a>
                <?php if ($atlasActive): ?><a class="archive-cta archive-cta--outline" href="<?= SITE_URL ?>/atlas.php"><?= archiveUiIcon('map') ?> Open the Atlas</a><?php endif; ?>
            </div>
        </div>
    </section>

    <?php if ($showStats || $continueItem): ?>
    <section class="archive-overview archive-panel" aria-label="Collection overview">
        <?php if ($showStats): ?>
        <dl class="archive-stats">
            <div><dt>Items</dt><dd><?= number_format((int) $collectionStats['total_items']) ?></dd></div>
            <div><dt>With images</dt><dd><?= number_format((int) $collectionStats['with_images']) ?></dd></div>
            <div><dt>Categories</dt><dd><?= number_format(count($homeCategories)) ?></dd></div>
            <div><dt>Latest year</dt><dd><?= htmlspecialchars($collectionStats['latest_year'] ?? 'N/A') ?></dd></div>
        </dl>
        <?php endif; ?>
        <?php if ($continueItem): ?>
        <a class="archive-continue" data-archive-continue href="<?= SITE_URL ?>/item/<?= (int) $continueItem['id'] ?>">
            <?php if (!empty($continueItem['file_path'])): ?>
            <img data-continue-image src="<?= htmlspecialchars(MediaProcessor::url($continueItem['file_path'], 'card', 'image', $storage ?? null)) ?>" alt="" width="96" height="68">
            <?php endif; ?>
            <div class="archive-continue-text">
                <h2 data-continue-heading>Start Exploring</h2>
                <p><span data-continue-title><?= htmlspecialchars($continueItem['title']) ?></span><span data-continue-reg><?= htmlspecialchars($continueItem['reg_number']) ?></span></p>
            </div>
            <span class="archive-round-arrow"><?= archiveUiIcon('chevron-right') ?></span>
        </a>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <?php if ($homeCategories): ?>
    <section class="archive-section" id="categories" aria-labelledby="categories-title">
        <div class="archive-section-heading">
            <h2 id="categories-title">Browse by Category</h2>
            <a class="archive-text-link" href="<?= SITE_URL ?>/search.php">View All Categories <?= archiveUiIcon('arrow-right') ?></a>
        </div>
        <div class="archive-categories" style="--category-count:<?= min(5, count($homeCategories)) ?>">
            <?php foreach ($homeCategories as $cat):
                $categoryImage = !empty($cat['image_path'])
                    ? SITE_URL . '/uploads/categories/' . rawurlencode($cat['image_path'])
                    : (!empty($cat['sample_image']) ? MediaProcessor::url($cat['sample_image'], 'card', 'image', $storage ?? null) : '');
            ?>
            <a class="archive-category" href="<?= SITE_URL ?>/search.php?category_ids[]=<?= (int) $cat['id'] ?>">
                <div class="archive-category-image">
                    <?php if ($categoryImage): ?><img src="<?= htmlspecialchars($categoryImage) ?>" alt="" width="360" height="240" loading="lazy"><?php else: ?><?= archiveUiIcon('square-3-stack-3d') ?><?php endif; ?>
                </div>
                <div class="archive-category-label"><h3><?= htmlspecialchars($cat['name']) ?></h3><span><?= number_format((int) $cat['item_count']) ?> item<?= (int) $cat['item_count'] === 1 ? '' : 's' ?></span></div>
            </a>
            <?php endforeach; ?>
        </div>
    </section>
    <?php endif; ?>

    <section class="archive-section" aria-labelledby="recent-title">
        <div class="archive-section-heading">
            <h2 id="recent-title">Recently Added Items</h2>
            <a class="archive-text-link" href="<?= SITE_URL ?>/search.php">View All <?= archiveUiIcon('arrow-right') ?></a>
        </div>
        <?php if ($featuredItems): ?>
        <div class="archive-recent-grid" style="--recent-columns:<?= $gridCols ?>">
            <?php foreach ($featuredItems as $featured): ?>
            <a href="<?= SITE_URL ?>/item/<?= (int) $featured['id'] ?>" class="archive-item-card archive-panel">
                <div class="archive-card-image">
                    <?php if (!empty($featured['file_path'])): ?>
                    <img src="<?= htmlspecialchars(MediaProcessor::url($featured['file_path'], 'card', 'image', $storage ?? null)) ?>" alt="<?= htmlspecialchars($featured['title']) ?>" width="360" height="240" loading="lazy">
                    <?php else: ?><?= archiveUiIcon('photo') ?><?php endif; ?>
                    <?php if (class_exists('HookRegistry')) HookRegistry::doAction('item_card_badge', $featured); ?>
                </div>
                <div class="archive-card-content">
                    <span class="archive-reg"><?= htmlspecialchars($featured['reg_number']) ?></span>
                    <h3><?= htmlspecialchars($featured['title']) ?></h3>
                    <?php if (!empty($featured['production_date'])): ?><p class="archive-card-date"><?= htmlspecialchars(archiveUiDate($featured['production_date'])) ?></p><?php endif; ?>
                </div>
            </a>
            <?php endforeach; ?>
        </div>
        <?php else: ?>
        <div class="archive-empty archive-panel"><?= archiveUiIcon('book-open') ?><h3>No items available yet</h3><p>New additions to the collection will appear here.</p></div>
        <?php endif; ?>
    </section>
    <div class="archive-modules"><?php if (class_exists('HookRegistry')) HookRegistry::doAction('home_page_sections'); ?></div>
</main>
<?php require_once ThemeManager::getFooter(); ?>
