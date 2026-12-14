<?php
declare(strict_types=1);
// No application bootstrap or live storage. Count actual SQL calls against an in-memory collection.
// For a local walkthrough: php -S 127.0.0.1:8127 scripts/test_virtual_museum_queries.php
$preview = PHP_SAPI === 'cli-server' && ($_SERVER['REMOTE_ADDR'] ?? '') === '127.0.0.1';
if (!$preview && PHP_SAPI !== 'cli') exit;
if ($preview) {
    $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if (preg_match('~^/(modules/virtual_museum/assets/(lib/)?[a-z.]+\.(js|css)|themes/common/dist/tailwind\.css|themes/custom/(style\.css|archive\.(css|js)))$~D', $path)) {
        header('Content-Type: ' . (str_ends_with($path, '.js') ? 'text/javascript' : 'text/css'));
        readfile(dirname(__DIR__) . $path);
        exit;
    }
    if (preg_match('~^/uploads/thumbnails/img_(\d+)_[a-f0-9]+_(\d+)\.webp$~D', $path, $parts)) {
        header('Content-Type: image/webp');
        $width = min(640, max(64, (int)$parts[2]));
        $image = imagecreatetruecolor($width, (int)($width / 2));
        imagefill($image, 0, 0, imagecolorallocate($image, 60 + (int)$parts[1] % 140, 98, 129));
        imagestring($image, 5, 36, 56, 'Object ' . $parts[1], 0xffffff);
        imagewebp($image);
        exit;
    }
    if (!preg_match('~^/(museum(?:/room-\d+)?|admin/(module_page|ajax)\.php)$~D', $path)) { http_response_code(404); exit; }
}
require_once __DIR__ . '/../includes/Autoloader.php';
require_once __DIR__ . '/../modules/virtual_museum/module.php';
define('SITE_URL', $preview ? 'http://127.0.0.1:' . (int) $_SERVER['SERVER_PORT'] : 'https://museum.example');
define('SITE_TITLE', 'Museum fixture');

final class MuseumFixtureDb extends PDO
{
    public int $calls = 0;
    public function __construct()
    {
        parent::__construct('sqlite::memory:');
        $this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }
    public function query(string $query, ?int $fetchMode = null, mixed ...$args): PDOStatement|false
    {
        $this->calls++;
        // All optional tables and primary-media columns are present in this fixture.
        if (str_starts_with($query, 'SHOW ')) $query = 'SELECT 1';
        return parent::query($query, $fetchMode, ...$args);
    }
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->calls++;
        return parent::prepare($query, $options);
    }
}
function museumCheck(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}
$pdo = new MuseumFixtureDb();
$pdo->exec("CREATE TABLE museum_exhibitions(id INTEGER PRIMARY KEY, title TEXT, slug TEXT, source_type TEXT, source_id INTEGER, item_limit INTEGER, is_published INTEGER, created_at INTEGER, theme TEXT, description TEXT);
CREATE TABLE museum_exhibition_sources(id INTEGER PRIMARY KEY, exhibition_id INTEGER, source_type TEXT, source_id INTEGER, sort_order INTEGER);
CREATE TABLE museum_exhibition_items(exhibition_id INTEGER, item_id INTEGER, selection_state TEXT, sort_order INTEGER, PRIMARY KEY(exhibition_id,item_id));
CREATE TABLE items(id INTEGER PRIMARY KEY, category_id INTEGER, is_visible INTEGER, title TEXT, reg_number TEXT, production_date TEXT, credit_line TEXT, physical_description TEXT);
CREATE TABLE media(id INTEGER PRIMARY KEY, item_id INTEGER, media_type TEXT, file_path TEXT, dimensions TEXT, is_primary INTEGER, upload_date INTEGER);
CREATE INDEX media_item ON media(item_id);
CREATE TABLE collection_items(collection_id INTEGER, item_id INTEGER, sort_order INTEGER);
CREATE TABLE item_tag(tag_id INTEGER, item_id INTEGER);
INSERT INTO collection_items VALUES(1,4,0),(1,9,1),(1,3,2);
INSERT INTO item_tag VALUES(7,9),(7,11),(7,2);
INSERT INTO media VALUES(0,4,'image','secondary.jpg','100x200',0,0);");
$add = $pdo->prepare("INSERT INTO items VALUES(?,1,?,'Artwork','VM','2020','Archive',?)");
$image = $pdo->prepare("INSERT INTO media VALUES(?,?,'image',?,'2400x1200',1,1)");
for ($id=1; $id<=200; $id++) {
    $add->execute([$id, $id === 200 ? 0 : 1, str_repeat('Archive ', 100)]);
    if ($id !== 199) $image->execute([$id,$id,"img_{$id}_0123456789abcdef_2400.webp"]);
}
for ($id=1; $id<=12; $id++) {
    $pdo->exec("INSERT INTO museum_exhibitions VALUES($id,'Exhibition','room-$id','manual',NULL,6,1,$id,'classic','Description');
        INSERT INTO museum_exhibition_sources VALUES(NULL,$id,'collection',1,0),(NULL,$id,'tag',7,1),(NULL,$id,'category',1,2);
        INSERT INTO museum_exhibition_items VALUES($id,9,'exclude',NULL),($id,100,'include',0),($id,200,'include',1),($id,199,'include',2)");
}
$museum = new VirtualMuseumModule($pdo,'virtual_museum',[]);
if ($preview) {
    require_once __DIR__ . '/../includes/frontend.php';
    $appSettings = ['active_theme'=>'custom', 'enable_cache'=>'0'];
    AppConfig::load($appSettings);
    $pdo->exec("UPDATE museum_exhibitions SET item_limit=100");
    $museum->boot();
    if ($path === '/admin/module_page.php') {
        echo '<link rel="stylesheet" href="/themes/common/dist/tailwind.css">';
        HookRegistry::doAction('admin_page_virtual_museum');
        exit;
    }
    if ($path === '/admin/ajax.php') {
        if (($_GET['action'] ?? '') === 'museum_item_search') $museum->ajaxItemSearch(false);
        else http_response_code(404);
        exit;
    }
    Router::dispatch();
    exit;
}
$rows = $pdo->query('SELECT * FROM museum_exhibitions ORDER BY created_at DESC')->fetchAll(PDO::FETCH_ASSOC);
$caption = str_repeat('世界', 100);
$pdo->prepare('UPDATE items SET physical_description = ? WHERE id = 4')->execute([$caption]);
ob_start(); // Keep headers available for the AJAX search tests below.
$pdo->calls = 0;
$start = hrtime(true);
$members = $museum->exhibitionsForItem(4);
$cost = $pdo->calls;
printf("Item links, 12 exhibitions: %d SQL calls, %.2f ms\n", $cost, (hrtime(true)-$start)/1e6);
museumCheck(count($members) === 12 && $members[0]['id'] === 12, 'Published membership order');
museumCheck(!$museum->exhibitionsForItem(9) && !$museum->exhibitionsForItem(197), 'Excluded or beyond limit');
$items = $museum->resolveItems($rows[0]);
museumCheck(array_column($items,'id') === [100,4,3,11,2,198], 'Ordering, visibility, limit, or deduplication changed');
museumCheck($items[1]['ratio'] === 2.0 && str_contains($items[1]['display'],'img_4_'), 'Use matching primary media and dimensions');
museumCheck($items[1]['desc'] === $caption, 'Short multilingual caption must remain intact');
$pdo->calls = 0;
$start = hrtime(true);
$cards = $museum->exhibitionSummaries($rows);
printf("Lobby, 12 exhibitions: %d SQL calls, %.2f ms\n", $pdo->calls, (hrtime(true)-$start)/1e6);
museumCheck(count($cards) === 12 && $cards[1]['item_count'] === 6 && str_contains($cards[1]['cover'],'img_100_'), 'Summary mismatch');
museumCheck($cost <= 12 && $pdo->calls <= 6, 'Repeated queries per exhibition');
museumCheck(str_ends_with($cards[1]['cover'],'_640.webp') && $cards[1]['source_count'] === 3, 'Card summary');
$legacy = ['id'=>50,'source_type'=>'category','source_id'=>1,'item_limit'=>2];
museumCheck(array_column($museum->resolveItems($legacy),'id') === [198,197], 'Legacy source');
museumCheck($museum->resolveItems(['id'=>51,'source_type'=>'manual']) === [], 'Empty exhibition');
$pdo->exec("INSERT INTO museum_exhibition_items VALUES(51,11,'include',1),(51,4,'include',0)");
museumCheck(array_column($museum->resolveItems(['id'=>51,'source_type'=>'manual']),'id') === [4,11], 'Manual room');
$museum->boot();
$_SERVER['REQUEST_URI'] = '/museum/room-1';
ob_start();
Router::dispatch();
$html = ob_get_clean();
museumCheck((bool) preg_match('/window\.MUSEUM_CONFIG=(.+?);<\/script>/', $html, $match), 'Room configuration missing');
$config = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
museumCheck(array_column($config['items'], 'id') === [100,4,3,11,2,198], 'Public room must reuse resolved data');
$pdo->exec("UPDATE items SET reg_number='TEST-48' WHERE id <= 48");
$resultIds = [];
foreach ([1,2] as $page) {
    $_REQUEST = ['q'=>'TEST-', 'page'=>$page];
    ob_start();
    $museum->ajaxItemSearch(false);
    $result = json_decode(ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
    museumCheck($result['success'] && count($result['items']) === 24, 'Search page size');
    museumCheck($result['has_more'] === ($page === 1), 'Last full page must stop pagination');
    array_push($resultIds, ...array_column($result['items'], 'id'));
}
museumCheck($resultIds === range(48,1), 'Search results duplicated or out of order');
ob_end_flush();
echo "PASS: public room, lobby, curated, manual and legacy selection, editor search\n";
