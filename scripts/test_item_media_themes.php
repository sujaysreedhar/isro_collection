<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__ . '/archive_search_fixture.php';
require_once __DIR__ . '/../includes/Autoloader.php';
require_once __DIR__ . '/../includes/frontend.php';
define('SITE_URL','https://collection.example');
define('SITE_TITLE','Item test');
define('ABSPATH', __DIR__ . '/.runtime/item-media');
session_set_save_handler(fn()=>true, fn()=>true, fn()=>'', fn()=>true, fn()=>true, fn()=>0);
$pdo = archiveSearchFixturePdo();
$pdo->exec("CREATE TABLE narratives(id INTEGER PRIMARY KEY,title TEXT, content_body TEXT);
    CREATE TABLE item_narrative(item_id INTEGER,narrative_id INTEGER);
    CREATE TABLE item_related(item_id INTEGER,related_item_id INTEGER);
    UPDATE media SET file_path='img_1_0123456789abcdef_2400.webp' WHERE item_id=1;
    INSERT INTO media VALUES(99,1,'img_1_fedcba9876543210_1200.webp','image','2026-02-02',0)");
$_SERVER['REQUEST_URI'] = '/item/1';
$storage = new LocalStorage(ABSPATH . '/uploads', SITE_URL . '/uploads');
foreach (['glass','modern_blue'] as $theme) {
    $appSettings = ['active_theme'=>$theme,'enable_cache'=>'0'];
    AppConfig::load($appSettings);
    HookRegistry::reset();
    ob_start();
    Router::dispatch();
    $html = ob_get_clean();
    foreach (['function useOriginalAfterPreviewError(', 'id="main-media"', 'data-original=', '_2400.webp', '_1200.webp', 'data-media-src='] as $expected) {
        if (!str_contains($html,$expected)) throw new RuntimeException("Missing $expected in $theme");
    }
    if (str_contains($html, 'Warning:') || str_contains($html, 'No Media Available')) throw new RuntimeException("Broken $theme viewer");
}
echo "PASS: routed Glass and Modern Blue viewers and preview fallback\n";
