<?php
// Include database connection
if (session_status() === PHP_SESSION_NONE) session_start();
global $pdo, $storage;

// Get and validate the Item ID from the URL (rewritten by .htaccess)
$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($id <= 0) {
    http_response_code(404);
    require_once ThemeManager::getTemplatePath('404.php');
    exit;
}

// 1. Fetch Item (respect visibility for public, allow preview for logged-in admins)
$isAdmin = isset($_SESSION['admin_id']);
$itemSql = "SELECT * FROM items WHERE id = :id";
if (!$isAdmin) {
    $itemSql .= " AND is_visible = 1";
}
$itemStmt = $pdo->prepare($itemSql);
$itemStmt->execute([':id' => $id]);
$item = $itemStmt->fetch();

if (!$item) {
    http_response_code(404);
    require_once ThemeManager::getTemplatePath('404.php');
    exit;
}

// 1b. Fetch all Categories for this item
$catStmt = $pdo->prepare("
    SELECT c.id, c.name 
    FROM categories c
    INNER JOIN item_category ic ON c.id = ic.category_id
    WHERE ic.item_id = :id
    ORDER BY c.name ASC
");
$catStmt->execute([':id' => $id]);
$itemCategories = $catStmt->fetchAll();

// For backward compatibility with themes that use $item['category_name']
$item['category_name'] = !empty($itemCategories) ? implode(', ', array_column($itemCategories, 'name')) : 'Uncategorized';
$item['category_id']   = !empty($itemCategories) ? $itemCategories[0]['id'] : 0;

// 1b. Increment View Count (once per session)
try {
    if (!isset($_SESSION['viewed_items'])) $_SESSION['viewed_items'] = [];
    if (!in_array($id, $_SESSION['viewed_items'])) {
        $pdo->prepare("UPDATE items SET view_count = view_count + 1 WHERE id = :id")->execute([':id' => $id]);
        $_SESSION['viewed_items'][] = $id;
    }
} catch (\Exception $e) {}

// 2. Fetch Media for the item — split by type
$hasIsPrimary = AppConfig::get('media_has_is_primary', '0') === '1';

$mediaStmt = $pdo->prepare("SELECT * FROM media WHERE item_id = :id ORDER BY " . ($hasIsPrimary ? "is_primary DESC, " : "") . "upload_date ASC");
$mediaStmt->execute([':id' => $id]);
$mediaItems   = $mediaStmt->fetchAll();
// Glass and Modern Blue support these types in their switchable media viewers.
$allMedia = array_values(array_filter($mediaItems, static fn($m) =>
    in_array($m['media_type'] ?? '', ['image', 'document', 'video', 'youtube'], true)));
$imageMedia   = array_values(array_filter($mediaItems, fn($m) => ($m['media_type'] ?? 'image') === 'image'));
$pdfMedia     = array_values(array_filter($mediaItems, fn($m) => ($m['media_type'] ?? '') === 'pdf'));
$youtubeMedia = array_values(array_filter($mediaItems, fn($m) => ($m['media_type'] ?? '') === 'youtube'));
$primaryMedia = $imageMedia[0] ?? null;

// 3. Fetch Related Stories (Narratives)
$narrativeStmt = $pdo->prepare("
    SELECT n.id, n.title, n.content_body 
    FROM narratives n
    INNER JOIN item_narrative inv ON n.id = inv.narrative_id
    WHERE inv.item_id = :id
");
$narrativeStmt->execute([':id' => $id]);
$stories = $narrativeStmt->fetchAll();

// 4b. Fetch Tags
$tagStmt = $pdo->prepare("
    SELECT t.id, t.name, t.slug
    FROM tags t
    INNER JOIN item_tag it ON t.id = it.tag_id
    WHERE it.item_id = :id
    ORDER BY t.name ASC
");
$tagStmt->execute([':id' => $id]);
$itemTags = $tagStmt->fetchAll();

// 4. Generate Citation
$currentYear = date('Y');
$citationUrl = SITE_URL . "/item/" . htmlspecialchars($item['id']);
$citation = SITE_TITLE . ". (n.d.). \"" . htmlspecialchars($item['title']) . ".\" Reg: " . htmlspecialchars($item['reg_number']) . ". Retrieved " . date('F j, Y') . ", from " . $citationUrl;

// 5. SEO Engine: OpenGraph + Schema.org JSON-LD
$rawDescription = strip_tags($item['physical_description'] ?? '');
$descriptionSnippet = !empty($rawDescription) ? $rawDescription : 'View this artifact in our collection.';
$itemCategory = $item['category_name'] ?? 'Uncategorized';
$itemReg = $item['reg_number'] ?? 'No Reg';

// Combine for a richer meta description
$fullOgDescription = $descriptionSnippet;
if (strlen($fullOgDescription) < 120) {
    $fullOgDescription .= " — Part of our {$itemCategory} collection (Registration: {$itemReg}).";
}
$ogDescription = htmlspecialchars(substr($fullOgDescription, 0, 160), ENT_QUOTES);

$ogTitle = htmlspecialchars($item['title'] . ' — ' . $itemReg, ENT_QUOTES);
$ogUrl   = SITE_URL . '/item/' . $id;
$ogImage = '';

if ($primaryMedia) $ogImage = MediaProcessor::url($primaryMedia['file_path'], 'display', 'image', $storage ?? null);

$keywords = array_column($itemTags ?? [], 'name');

$jsonLd = array_filter([
    '@context'    => 'https://schema.org',
    '@type'       => (!empty($item['category_name']) && stripos($item['category_name'], 'art') !== false) ? 'VisualArtwork' : 'ArchiveComponent',
    'name'        => $item['title'],
    'identifier'  => $item['reg_number'],
    'description' => $rawDescription,
    'url'         => $ogUrl,
    'image'       => $ogImage ?: null,
    'dateCreated' => $item['production_date'] ?? null,
    'creditText'  => $item['credit_line'] ?? null,
    'keywords'    => !empty($keywords) ? implode(', ', $keywords) : null,
    'isPartOf'    => [
        '@type' => 'ArchiveOrganization', 
        'name' => SITE_TITLE,
        'url'  => SITE_URL
    ],
]);
$jsonLdJson = json_encode($jsonLd, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

// 6. Fetch Related Items (Manual Links + Category Fallback)
$relatedItems = [];
$manualIds = [];
try {
    $orderClause = $hasIsPrimary ? "is_primary DESC, upload_date ASC" : "upload_date ASC";
    $manualStmt = $pdo->prepare("
        SELECT i.id, i.title, i.reg_number, 
               (SELECT file_path FROM media WHERE item_id = i.id AND media_type = 'image' ORDER BY {$orderClause} LIMIT 1) as thumb
        FROM items i
        JOIN item_related r
          ON (i.id = r.related_item_id AND r.item_id = :id)
          OR (i.id = r.item_id AND r.related_item_id = :id2)
        WHERE i.id <> :id3
    ");
    $manualStmt->execute([':id' => $id, ':id2' => $id, ':id3' => $id]);
    $relatedItems = $manualStmt->fetchAll();
    $manualIds = array_column($relatedItems, 'id');
} catch (\Exception $e) {}

// Stage B: Support with Auto-Suggestions (same category) if < 4
if (count($relatedItems) < 4) {
    $limit = 4 - count($relatedItems);
    $excludeIds = array_merge([$id], $manualIds);
    $placeholders = implode(',', array_fill(0, count($excludeIds), '?'));
    
    // Get all category IDs for this item to find related ones
    $catIds = array_column($itemCategories, 'id');
    if (!empty($catIds)) {
        $catPlaceholders = implode(',', array_fill(0, count($catIds), '?'));
        
        $orderClause = $hasIsPrimary ? "is_primary DESC, upload_date ASC" : "upload_date ASC";
        $autoStmt = $pdo->prepare("
            SELECT DISTINCT i.id, i.title, i.reg_number, 
                   (SELECT file_path FROM media WHERE item_id = i.id AND media_type = 'image' ORDER BY {$orderClause} LIMIT 1) as thumb
            FROM items i
            INNER JOIN item_category ic ON i.id = ic.item_id
            WHERE ic.category_id IN ($catPlaceholders) AND i.id NOT IN ($placeholders)
            ORDER BY i.id DESC
            LIMIT " . (int)$limit
        );
        
        $paramsArray = array_merge($catIds, $excludeIds);
        $autoStmt->execute($paramsArray);
        $autoResults = $autoStmt->fetchAll();
        $relatedItems = array_merge($relatedItems, $autoResults);
    }
}

?>
<?php
// All themes offer the complete source scans; default/custom also integrate originals into their viewers.
if (class_exists('HookRegistry') && !in_array(AppConfig::get('active_theme', 'default'), ['default', 'custom'], true)) {
    HookRegistry::addAction('item_after_content', function($record) use ($imageMedia, $storage) {
        if (empty($record['is_visible'])) return;
        $links = [];
        foreach ($imageMedia as $scan) {
            if (!MediaProcessor::originalStoragePath($scan['file_path'], $storage ?? null)) continue;
            $label = htmlspecialchars($scan['caption'] ?: 'Original scan ' . (count($links) + 1), ENT_QUOTES, 'UTF-8');
            $view = htmlspecialchars(MediaProcessor::url($scan['file_path'], 'original', 'image', $storage ?? null), ENT_QUOTES, 'UTF-8');
            $download = htmlspecialchars(MediaProcessor::originalDownloadUrl((int)$scan['id']), ENT_QUOTES, 'UTF-8');
            $links[] = '<li style="margin:12px 0"><span>' . $label . '</span> · <a style="text-decoration:underline" href="' . $view . '" target="_blank" rel="noopener">View full resolution</a> · <a style="text-decoration:underline" href="' . $download . '">Download original</a></li>';
        }
        if ($links) echo '<section style="margin:24px 0;padding:20px;border:1px solid #cbd5e1;border-radius:8px"><h2 style="font-size:20px;font-weight:600">Original scans</h2><ul>' . implode('', $links) . '</ul></section>';
    }, 25);
}
require_once ThemeManager::getTemplatePath('item_detail.php'); ?>
