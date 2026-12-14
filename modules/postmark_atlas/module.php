<?php
// modules/postmark_atlas/module.php

class PostmarkAtlasModule extends BaseModule {

    public function boot() {
        parent::boot();
        // Ensure new columns exist on existing installations
        try { $this->runMigrations(); } catch (\Throwable $e) { /* table may not exist yet */ }

        HookRegistry::addFilter('admin_sidebar_links', function($sections) {
            $sections['atlas'] = [
                'label' => 'Postmark Atlas',
                'links' => [
                    'atlas_locations' => [
                        'url'   => SITE_URL . '/admin/module_page.php?m=postmark_atlas&page=locations',
                        'label' => 'Locations Tracker',
                        'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" d="M15 10.5a3 3 0 11-6 0 3 3 0 016 0z" /><path stroke-linecap="round" stroke-linejoin="round" d="M19.5 10.5c0 7.142-7.5 11.25-7.5 11.25S4.5 17.642 4.5 10.5a7.5 7.5 0 1115 0z" />'
                    ],
                    'atlas_map' => [
                        'url'   => SITE_URL . '/admin/module_page.php?m=postmark_atlas&page=map',
                        'label' => 'Atlas Map',
                        'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" d="M9 6.75V15m6-10.5v.15m0 4.5v.15m0 4.5v.15m0 4.5V21l-3.375-3.375L9 21l-3.375-3.375H3.75a1.125 1.125 0 01-1.125-1.125V4.875c0-.621.504-1.125 1.125-1.125h2.25l3.375 3.375L12.75 3.75h2.25c.621 0 1.125.504 1.125 1.125V18" />'
                    ],
                    'atlas_validate' => [
                        'url'   => SITE_URL . '/admin/module_page.php?m=postmark_atlas&page=validate',
                        'label' => 'Validate Coords',
                        'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75L11.25 15 15 9.75M21 12c0 1.268-.63 2.39-1.593 3.068a3.745 3.745 0 01-1.043 3.296 3.745 3.745 0 01-3.296 1.043A3.745 3.745 0 0112 21c-1.268 0-2.39-.63-3.068-1.593a3.746 3.746 0 01-3.296-1.043 3.745 3.745 0 01-1.043-3.296A3.745 3.745 0 013 12c0-1.268.63-2.39 1.593-3.068a3.745 3.745 0 011.043-3.296 3.746 3.746 0 013.296-1.043A3.746 3.746 0 0112 3c1.268 0 2.39.63 3.068 1.593a3.746 3.746 0 013.296 1.043 3.746 3.746 0 011.043 3.296A3.745 3.745 0 0121 12z" />'
                    ],
                    'atlas_import' => [
                        'url'   => SITE_URL . '/admin/module_page.php?m=postmark_atlas&page=import',
                        'label' => 'Import & Sync',
                        'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4" />'
                    ],
                ]
            ];
            return $sections;
        });

        HookRegistry::addFilter('frontend_nav_links', function($links) {
            $links['atlas'] = ['url' => SITE_URL . '/atlas.php', 'label' => 'Atlas Map'];
            return $links;
        });

        HookRegistry::addAction('admin_page_postmark_atlas', function() {
            $page = $_GET['page'] ?? 'locations';
            
            if ($page === 'locations') {
                require_once __DIR__ . '/admin_locations.php';
            } elseif ($page === 'map') {
                require_once __DIR__ . '/admin_map.php';
            } elseif ($page === 'import') {
                require_once __DIR__ . '/import_kml.php';
            } elseif ($page === 'validate') {
                require_once __DIR__ . '/admin_validate.php';
            } else {
                echo "<p>Unknown page.</p>";
            }
        });
    }

    protected function registerHooks() {
        $pdo = $this->pdo;

        // AJAX: Update a single location's coordinates
        HookRegistry::addFilter('admin_ajax_update_postmark_coords', function($handled) use ($pdo) {
            $csrfToken = $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
            if (!verifyCsrfToken($csrfToken)) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'Invalid CSRF token.']);
                return true;
            }

            $id  = (int) ($_POST['id'] ?? 0);
            $lat = (float) ($_POST['latitude']  ?? 0);
            $lng = (float) ($_POST['longitude'] ?? 0);

            if ($id <= 0) {
                echo json_encode(['success' => false, 'error' => 'Invalid location ID.']);
                return true;
            }
            if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180 || ($lat == 0 && $lng == 0)) {
                echo json_encode(['success' => false, 'error' => 'Coordinates out of valid range.']);
                return true;
            }

            // Respect is_locked — never overwrite manually-locked coordinates
            $check = $pdo->prepare("SELECT is_locked, pin_code, post_office, ppc_name, latitude, longitude FROM postmark_locations WHERE id = ?");
            $check->execute([$id]);
            $row = $check->fetch(PDO::FETCH_ASSOC);

            if (!$row) {
                echo json_encode(['success' => false, 'error' => 'Location not found.']);
                return true;
            }
            if ((int) $row['is_locked'] === 1) {
                echo json_encode(['success' => false, 'error' => 'Location is locked and cannot be updated automatically.']);
                return true;
            }

            // Recheck the current record against the preview before applying a PIN match.
            if (($_POST['provider'] ?? '') === 'philatelist') {
                require_once __DIR__ . '/PhilatelistPpc.php';
                try {
                    $match = PhilatelistPpc::load()->lookup($row);
                } catch (RuntimeException $e) {
                    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
                    return true;
                }
                if (isset($match['error']) || $lat !== $match['lat'] || $lng !== $match['lng']) {
                    echo json_encode(['success' => false, 'error' => $match['error'] ?? 'PIN match changed. Validate coordinates again.']);
                    return true;
                }
            }

            // A record can be locked or reassigned while a map request is in flight.
            $stmt = $pdo->prepare("UPDATE postmark_locations SET latitude = ?, longitude = ?
                WHERE id = ? AND COALESCE(is_locked, 0) = 0 AND pin_code = ?
                AND post_office = ? AND COALESCE(ppc_name, '') = ?");
            if (!$stmt->execute([$lat, $lng, $id, $row['pin_code'], $row['post_office'], $row['ppc_name'] ?? ''])) {
                echo json_encode(['success' => false, 'error' => 'Database update failed.']);
                return true;
            }
            if ($stmt->rowCount() === 0) {
                // MySQL also reports zero affected rows for an unchanged coordinate pair.
                $check->execute([$id]);
                $current = $check->fetch(PDO::FETCH_ASSOC);
                if ($current !== $row) {
                    echo json_encode(['success' => false, 'error' => 'Location changed. Validate coordinates again.']);
                    return true;
                }
            }
            echo json_encode(['success' => true, 'id' => $id, 'latitude' => $lat, 'longitude' => $lng]);
            return true;
        });

        // Preview coordinates for the current (possibly unsaved) Edit Location fields.
        HookRegistry::addFilter('admin_ajax_postmark_atlas_lookup_pin', function($handled) {
            if (!verifyCsrfToken($_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null)) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'Invalid CSRF token.']);
                return true;
            }

            require_once __DIR__ . '/PhilatelistPpc.php';
            if (!PhilatelistPpc::validPin($_POST['pin_code'] ?? null)) {
                echo json_encode(['success' => false, 'error' => 'Enter a six-digit PIN code.']);
                return true;
            }
            try {
                $match = PhilatelistPpc::load()->lookup($_POST);
                echo json_encode(['success' => !isset($match['error'])] + $match);
            } catch (RuntimeException $e) {
                echo json_encode(['success' => false, 'error' => $e->getMessage()]);
            }
            return true;
        });

        // AJAX: Load locations by state (for Coordinate Validator)
        HookRegistry::addFilter('admin_ajax_get_locations_by_state', function($handled) use ($pdo) {
            $csrfToken = $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
            if (!verifyCsrfToken($csrfToken)) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'Invalid CSRF token.']);
                return true;
            }

            $state = trim($_POST['state'] ?? '');
            if ($state === '') {
                echo json_encode(['success' => false, 'error' => 'State is required.']);
                return true;
            }

            if ($state === 'ALL' || strtolower($state) === 'all') {
                $stmt = $pdo->query("
                    SELECT id, pin_code, post_office, ppc_name, district, state, latitude, longitude, is_acquired, is_locked
                    FROM postmark_locations
                    ORDER BY state ASC, district ASC, post_office ASC
                ");
                $locs = $stmt->fetchAll(PDO::FETCH_ASSOC);
            } else {
                $stmt = $pdo->prepare("
                    SELECT id, pin_code, post_office, ppc_name, district, state, latitude, longitude, is_acquired, is_locked
                    FROM postmark_locations
                    WHERE state = ?
                    ORDER BY district ASC, post_office ASC
                ");
                $stmt->execute([$state]);
                $locs = $stmt->fetchAll(PDO::FETCH_ASSOC);
            }

            if ($locs && ($_POST['provider'] ?? '') === 'philatelist') {
                require_once __DIR__ . '/PhilatelistPpc.php';
                try {
                    $map = PhilatelistPpc::load();
                } catch (RuntimeException $e) {
                    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
                    return true;
                }
                foreach ($locs as $index => $loc) {
                    $locs[$index]['ppc_match'] = $loc['is_locked']
                        ? ['error' => 'Location is locked for manual changes.']
                        : $map->lookup($loc);
                }
            }

            echo json_encode(['success' => true, 'locations' => $locs, 'count' => count($locs)]);
            return true;
        });

        // AJAX: Geocode via OpenStreetMap (Nominatim proxy for Coordinate Validator)
        HookRegistry::addFilter('admin_ajax_postmark_atlas_geocode_osm', function($handled) {
            $csrfToken = $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
            if (!verifyCsrfToken($csrfToken)) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'Invalid CSRF token.']);
                return true;
            }

            $pinCode    = trim($_POST['pin_code'] ?? '');
            $postOffice = trim($_POST['post_office'] ?? '');
            $district   = trim($_POST['district'] ?? '');
            $state      = trim($_POST['state'] ?? '');

            $fetchJson = function($url) {
                if (function_exists('curl_init')) {
                    $ch = curl_init($url);
                    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                    curl_setopt($ch, CURLOPT_USERAGENT, 'ISROPostmarkAtlas/1.0 (internal admin validator)');
                    curl_setopt($ch, CURLOPT_TIMEOUT, 10);
                    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
                    $resp = curl_exec($ch);
                    curl_close($ch);
                    return $resp ? json_decode($resp, true) : null;
                } else {
                    $ctx = stream_context_create([
                        'http' => [
                            'header'  => "User-Agent: ISROPostmarkAtlas/1.0\r\nAccept: application/json\r\n",
                            'timeout' => 10,
                        ]
                    ]);
                    $resp = @file_get_contents($url, false, $ctx);
                    return $resp ? json_decode($resp, true) : null;
                }
            };

            $result = null;

            // 1. Try search by postalcode in India
            if ($pinCode !== '') {
                $url = 'https://nominatim.openstreetmap.org/search?postalcode=' . urlencode($pinCode) . '&country=India&format=json&limit=1';
                $arr = $fetchJson($url);
                if (!empty($arr) && isset($arr[0]['lat'], $arr[0]['lon'])) {
                    $result = $arr[0];
                }
            }

            // 2. Fallback: try search by post office + district + state if no postalcode hit
            if (!$result && ($postOffice !== '' || $district !== '')) {
                $q = trim("{$postOffice} Post Office, {$district}, {$state}, India");
                $url = 'https://nominatim.openstreetmap.org/search?q=' . urlencode($q) . '&format=json&limit=1';
                $arr = $fetchJson($url);
                if (!empty($arr) && isset($arr[0]['lat'], $arr[0]['lon'])) {
                    $result = $arr[0];
                }
            }

            if ($result) {
                echo json_encode([
                    'success'      => true,
                    'status'       => 'OK',
                    'lat'          => (float) $result['lat'],
                    'lng'          => (float) $result['lon'],
                    'display_name' => $result['display_name'] ?? 'OpenStreetMap result',
                ]);
            } else {
                echo json_encode([
                    'success' => true,
                    'status'  => 'ZERO_RESULTS',
                    'message' => 'No result found from OpenStreetMap',
                ]);
            }

            return true;
        });
    }

    public function activate() {
        $schemaDef = "
            id INT AUTO_INCREMENT PRIMARY KEY,
            pin_code VARCHAR(20) NOT NULL,
            post_office VARCHAR(100) NOT NULL,
            ppc_name VARCHAR(200) DEFAULT NULL,
            district VARCHAR(100),
            state VARCHAR(100),
            latitude DECIMAL(10,8),
            longitude DECIMAL(11,8),
            is_acquired TINYINT(1) DEFAULT 0,
            linked_item_id INT DEFAULT NULL,
            is_locked TINYINT(1) DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ";

        if (class_exists('ModuleDB')) {
            ModuleDB::createTable($this->pdo, 'postmark_locations', $schemaDef);
        }

        // Safe migration for existing tables — add new columns if absent
        $this->runMigrations();
    }

    /**
     * Safe ALTER TABLE migrations — idempotent, can be called on existing DBs.
     */
    public function runMigrations(): void {
        $cols = $this->pdo->query("SHOW COLUMNS FROM postmark_locations")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('ppc_name', $cols)) {
            $this->pdo->exec("ALTER TABLE postmark_locations ADD COLUMN ppc_name VARCHAR(200) DEFAULT NULL AFTER post_office");
        }
        if (!in_array('linked_item_id', $cols)) {
            $this->pdo->exec("ALTER TABLE postmark_locations ADD COLUMN linked_item_id INT DEFAULT NULL AFTER is_acquired");
        }
        if (!in_array('is_locked', $cols)) {
            $this->pdo->exec("ALTER TABLE postmark_locations ADD COLUMN is_locked TINYINT(1) DEFAULT 0 AFTER linked_item_id");
        }
    }
}
