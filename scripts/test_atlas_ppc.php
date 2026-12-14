<?php
declare(strict_types=1);

// Offline regression test. Use only a synthetic directory and an in-memory database.
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__ . '/../includes/HookRegistry.php';
require_once __DIR__ . '/../includes/BaseModule.php';
require_once __DIR__ . '/../modules/postmark_atlas/module.php';
require_once __DIR__ . '/../modules/postmark_atlas/PhilatelistPpc.php';

function verifyCsrfToken(?string $token): bool { return $token === 'test-token'; }
function checkPpc(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
function atlasRequest(string $action, array $fields): array {
    $_POST = $fields + ['csrf_token' => 'test-token'];
    ob_start();
    $handled = HookRegistry::applyFilters('admin_ajax_' . $action, false);
    $json = ob_get_clean();
    checkPpc($handled === true, "Missing handler for $action");
    return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
}

foreach (['', '<div data-points="[]"></div>', '<div id="philatelist-ppc-map" data-points="broken"></div>'] as $html) {
    try {
        PhilatelistPpc::parseMap($html);
        throw new LogicException('Malformed map accepted');
    } catch (RuntimeException $expected) {
        checkPpc(str_contains($expected->getMessage(), 'The Philatelist'), 'Explain the source failure');
    }
}

$points = [
    ['pin' => '605001', 'name' => 'A & B', 'office' => 'Bay H.O.', 'lat' => '11.934472', 'lng' => 79.835056, 'approx' => true],
    ['pin' => 560001, 'name' => 'Garden', 'office' => 'High Court S.O.', 'lat' => 12.96, 'lng' => 77.56],
    ['pin' => 560001, 'name' => 'Station', 'office' => 'High Court S.O.', 'lat' => 12.96, 'lng' => 77.56],
    ['pin' => 560001, 'name' => 'Clock Tower', 'office' => 'Philatelic Bureau, Bangalore G.P.O.', 'lat' => 12.98, 'lng' => 77.59],
    ['pin' => '000001', 'lat' => 12, 'lng' => 77],
    ['pin' => '560002', 'lat' => 77, 'lng' => 12],
    ['pin' => '560003', 'lat' => 'bad', 'lng' => 77],
    ['pin' => '560004', 'lat' => 0, 'lng' => 0],
    ['pin' => '560005', 'lat' => 12, 'lng' => 77, 'status' => 'removed'],
];
$encoded = htmlspecialchars(json_encode($points, JSON_THROW_ON_ERROR), ENT_QUOTES, 'UTF-8');
$index = PhilatelistPpc::parseMap('<div id="philatelist-ppc-map" data-points="' . $encoded . '"></div>');
checkPpc(count($index) === 2 && $index[605001][0]['name'] === 'A & B', 'Decode only usable PPC points');
$_SESSION['atlas_ppc_map'] = ['expires' => time() + 600, 'byPin' => $index];
$map = PhilatelistPpc::load();
foreach (['', '56000', '5600011', '560001x', '560 001', '999999'] as $pin) {
    checkPpc(isset($map->lookup(['pin_code' => $pin])['error']), "Reject invalid or missing PIN $pin");
}
$shared = ['pin_code' => '560001'];
checkPpc(isset($map->lookup($shared)['error']), 'Skip ambiguous PINs');
checkPpc($map->lookup($shared + ['post_office' => 'high court SO'])['lat'] === 12.96, 'Same office and coordinates across PPCs');
checkPpc($map->lookup($shared + ['post_office' => 'Bangalore GPO'])['lat'] === 12.98, 'Normalize office types');
checkPpc($map->lookup($shared + ['ppc_name' => 'Clock tower'])['lat'] === 12.98, 'Distinguish by PPC name');
checkPpc(isset($map->lookup($shared + ['post_office' => 'High Court', 'ppc_name' => 'Clock Tower'])['error']), 'Skip conflicting names');

$pdo = new PDO('sqlite::memory:');
$pdo->exec("CREATE TABLE postmark_locations (
    id INTEGER PRIMARY KEY, pin_code TEXT, post_office TEXT, ppc_name TEXT, district TEXT,
    state TEXT, latitude REAL, longitude REAL, is_locked INTEGER, is_acquired INTEGER DEFAULT 0
)");
$pdo->exec("INSERT INTO postmark_locations (id, pin_code, post_office, state, latitude, longitude, is_locked) VALUES
    (1, '605001', 'Bay', 'Puducherry', NULL, NULL, 0),
    (2, '560001', 'High Court', 'Karnataka', 10, 72, 0),
    (3, '560001', 'Unknown', 'Karnataka', 11, 75, 0),
    (4, '560001', 'High Court', 'Karnataka', 12, 76, 1),
    (5, '999999', 'Unknown', 'Karnataka', NULL, NULL, 0)");
(new PostmarkAtlasModule($pdo, 'postmark_atlas', []))->boot();
$before = $pdo->query('SELECT * FROM postmark_locations ORDER BY id')->fetchAll();
$lookup = 'postmark_atlas_lookup_pin';
checkPpc(!atlasRequest($lookup, $shared + ['csrf_token' => 'wrong'])['success'], 'Require CSRF token');
checkPpc(!atlasRequest($lookup, ['pin_code' => ['560001']])['success'], 'Reject malformed PIN input');
$preview = atlasRequest($lookup, ['pin_code' => '605001']);
checkPpc($preview['success'] && $preview['approx'] && str_contains($preview['display_name'], 'approximate'), 'Label approximate PIN areas');
checkPpc(!atlasRequest($lookup, $shared)['success'], 'Ambiguous edit leaves fields alone');
$batch = 'get_locations_by_state';
$source = ['provider' => 'philatelist'];
$all = atlasRequest($batch, $source + ['state' => 'ALL']);
$rows = array_column($all['locations'], 'ppc_match', 'id');
checkPpc(count($rows) === 5 && $rows[1]['lat'] === $preview['lat'] && $rows[2]['lng'] === 77.56, 'Batch matches use the same map');
checkPpc(isset($rows[3]['error'], $rows[4]['error'], $rows[5]['error']), 'Skip ambiguous, locked and missing locations');
$other = atlasRequest($batch, ['state' => 'Karnataka', 'provider' => 'osm']);
checkPpc($other['count'] === 4 && !isset($other['locations'][0]['ppc_match']), 'Leave other sources independent');
checkPpc($pdo->query('SELECT * FROM postmark_locations ORDER BY id')->fetchAll() === $before, 'Previews must be read-only');

$save = 'update_postmark_coords';
$coords = $source + ['latitude' => '12.96', 'longitude' => '77.56'];
foreach ([1, 3, 4, 5] as $id) {
    checkPpc(!atlasRequest($save, $coords + ['id' => $id])['success'], "Refuse incorrect PPC update for $id");
}
checkPpc($pdo->query('SELECT * FROM postmark_locations ORDER BY id')->fetchAll() === $before, 'Rejected saves must preserve coordinates');
$pdo->exec("UPDATE postmark_locations SET post_office = 'Bangalore GPO' WHERE id = 2");
checkPpc(!atlasRequest($save, $coords + ['id' => 2])['success'], 'Reject stale coordinates after an office change at the same PIN');
$pdo->exec("UPDATE postmark_locations SET post_office = 'High Court' WHERE id = 2");
checkPpc(atlasRequest($save, $coords + ['id' => 2])['success'], 'Save the resolved PIN match');
checkPpc($pdo->query('SELECT latitude, longitude FROM postmark_locations WHERE id=2')->fetch(PDO::FETCH_NUM) === [12.96, 77.56], 'Persist both coordinates');
checkPpc(atlasRequest($save, $source + ['id' => 1, 'latitude' => $preview['lat'], 'longitude' => $preview['lng']])['success'], 'Set missing coordinates from a reviewed match');
echo "PASS PPC map parser, PIN matching, edit and batch previews, protected saves\n";
