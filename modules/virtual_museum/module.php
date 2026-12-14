<?php
// modules/virtual_museum/module.php

require_once __DIR__ . '/lib/ItemSelection.php';

class VirtualMuseumModule extends BaseModule
{
    /** Theme presets exposed in admin + consumed by the 3D renderer. */
    public const THEMES = ['classic', 'dark', 'white_cube'];
    public const LAYOUTS = ['grand_hall', 'l_gallery', 'courtyard_loop'];

    /** Focal-point centerpiece models. 'auto' picks the layout's default. */
    public const CENTERPIECES = ['auto', 'torus_knot', 'icosahedron', 'obelisk', 'globe', 'none'];

    /** @var string|null Cached media ORDER BY clause (is_primary-aware). */
    private $mediaOrder = null;

    /** @var bool|null Whether museum_exhibitions.centerpiece exists (lazily migrated). */
    private $hasCenterpieceColumn = null;

    // ── Lifecycle ────────────────────────────────────────────────────────────

    public function activate()
    {
        ModuleDB::createTable($this->pdo, 'museum_exhibitions', "
            id INT AUTO_INCREMENT PRIMARY KEY,
            title VARCHAR(255) NOT NULL,
            slug VARCHAR(255) NOT NULL UNIQUE,
            description TEXT,
            source_type ENUM('category','collection','tag','manual') NOT NULL DEFAULT 'category',
            source_id INT DEFAULT NULL,
            item_limit INT NOT NULL DEFAULT 40,
            theme VARCHAR(32) NOT NULL DEFAULT 'classic',
            layout VARCHAR(32) NOT NULL DEFAULT 'grand_hall',
            centerpiece VARCHAR(32) NOT NULL DEFAULT 'auto',
            is_published TINYINT(1) NOT NULL DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ");

        ModuleDB::createTable($this->pdo, 'museum_exhibition_items', "
            exhibition_id INT NOT NULL,
            item_id INT NOT NULL,
            selection_state ENUM('include','exclude') NOT NULL DEFAULT 'include',
            sort_order INT NULL DEFAULT NULL,
            PRIMARY KEY (exhibition_id, item_id),
            KEY item_id (item_id),
            FOREIGN KEY (exhibition_id) REFERENCES museum_exhibitions(id) ON DELETE CASCADE,
            FOREIGN KEY (item_id) REFERENCES items(id) ON DELETE CASCADE
        ");

        ModuleDB::createTable($this->pdo, 'museum_exhibition_sources', "
            id INT AUTO_INCREMENT PRIMARY KEY,
            exhibition_id INT NOT NULL,
            source_type ENUM('category','collection','tag') NOT NULL,
            source_id INT NOT NULL,
            sort_order INT NOT NULL DEFAULT 0,
            UNIQUE KEY exhibition_source (exhibition_id, source_type, source_id),
            KEY source_lookup (source_type, source_id),
            FOREIGN KEY (exhibition_id) REFERENCES museum_exhibitions(id) ON DELETE CASCADE
        ");
    }

    public function deactivate()
    {
        // Data is preserved on disable. Tables are only removed on explicit uninstall.
    }

    public function uninstall()
    {
        ModuleDB::dropTable($this->pdo, 'museum_exhibition_sources');
        ModuleDB::dropTable($this->pdo, 'museum_exhibition_items');
        ModuleDB::dropTable($this->pdo, 'museum_exhibitions');
    }

    // ── Boot (auto-dispatched sub-methods) ───────────────────────────────────

    protected function registerRoutes()
    {
        HookRegistry::addFilter('route_request', function ($handled, $uri) {
            if ($handled) {
                return $handled;
            }
            if ($uri === 'museum' || $uri === 'museum/') {
                require __DIR__ . '/lobby.php';
                return true;
            }
            if (preg_match('#^museum/preview/(\d+)/?$#', $uri, $m)) {
                require_once __DIR__ . '/../../admin/auth.php';
                $_GET['preview_id'] = (int) $m[1];
                require __DIR__ . '/room.php';
                return true;
            }
            if (preg_match('#^museum/([a-zA-Z0-9_-]+)/?$#', $uri, $m)) {
                $_GET['slug'] = $m[1];
                require __DIR__ . '/room.php';
                return true;
            }
            return $handled;
        }, 10, 2);

        HookRegistry::addFilter('frontend_nav_links', function ($links) {
            $links['museum'] = ['url' => SITE_URL . '/museum', 'label' => '3D Museum'];
            return $links;
        });
    }

    protected function registerAdminMenu()
    {
        HookRegistry::addFilter('admin_sidebar_links', function (array $sections) {
            $sections['virtual_museum'] = [
                'label' => 'Virtual Museum',
                'links' => [
                    'exhibitions' => [
                        'url'   => SITE_URL . '/admin/module_page.php?m=virtual_museum',
                        'label' => 'Exhibitions',
                        'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M3 21h18M4 21V9l8-5 8 5v12M9 21v-6h6v6" />',
                    ],
                ],
            ];
            return $sections;
        });

        HookRegistry::addAction('admin_page_virtual_museum', function () {
            require_once __DIR__ . '/admin_exhibitions.php';
        });
    }

    protected function registerHooks()
    {
        // Frontend AJAX: item payload for a given exhibition slug (consumed by museum.js)
        HookRegistry::addFilter('frontend_ajax_museum_data', function ($handled) {
            header('Content-Type: application/json');
            $slug = trim($_REQUEST['slug'] ?? '');
            $ex = $this->getExhibitionBySlug($slug, true);
            if (!$ex) {
                http_response_code(404);
                echo json_encode(['success' => false, 'error' => 'Exhibition not found.']);
                return true;
            }
            echo json_encode([
                'success'    => true,
                'exhibition' => [
                    'title'       => $ex['title'],
                    'description' => $ex['description'],
                    'theme'       => in_array($ex['theme'], self::THEMES, true) ? $ex['theme'] : 'classic',
                    'layout'      => in_array($ex['layout'] ?? '', self::LAYOUTS, true) ? $ex['layout'] : 'grand_hall',
                    'centerpiece' => in_array($ex['centerpiece'] ?? '', self::CENTERPIECES, true) ? $ex['centerpiece'] : 'auto',
                    'item_count'  => count($items = $this->resolveItems($ex)),
                ],
                'items' => $items,
            ], JSON_UNESCAPED_SLASHES);
            return true;
        });

        // Admin AJAX: create / update / delete / reorder exhibitions
        HookRegistry::addFilter('admin_ajax_museum_save', [$this, 'ajaxSave']);
        HookRegistry::addFilter('admin_ajax_museum_delete', [$this, 'ajaxDelete']);
        HookRegistry::addFilter('admin_ajax_museum_duplicate', [$this, 'ajaxDuplicate']);
        HookRegistry::addFilter('admin_ajax_museum_item_search', [$this, 'ajaxItemSearch']);

        // Cross-link from an item's detail page into any published exhibition it belongs to
        HookRegistry::addAction('item_after_content', [$this, 'renderItemCrossLink'], 20, 1);
    }

    // ── Data access ──────────────────────────────────────────────────────────

    public function getExhibitionBySlug(string $slug, bool $publishedOnly = false): ?array
    {
        if ($slug === '') {
            return null;
        }
        $sql = "SELECT * FROM museum_exhibitions WHERE slug = ?" . ($publishedOnly ? " AND is_published = 1" : "");
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([$slug]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return $row ?: null;
        } catch (\PDOException $e) {
            return null;
        }
    }

    /** Only fetch descriptions and format URLs for objects actually hung in the room. */
    public function resolveItems(array $ex, ?array $sources = null, ?array $overrides = null): array
    {
        $id = (int) $ex['id'];
        $selection = $this->selectExhibitions([$ex], $sources === null ? null : [$id => $sources],
            $overrides === null ? null : [$id => $overrides])[$id]['items'];
        if (!$selection) return [];

        $ids = array_column($selection, 'id');
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare("SELECT id, title, reg_number, production_date, credit_line, physical_description
            FROM items WHERE is_visible = 1 AND id IN ($marks)");
        $stmt->execute($ids);
        $details = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), null, 'id');
        $items = [];
        foreach ($selection as $row) {
            if (isset($details[$row['id']])) $items[] = $this->formatItemPayload($row + $details[$row['id']]);
        }
        return $items;
    }

    public function exhibitionSummaries(array $exhibitions): array
    {
        $summaries = [];
        foreach (array_chunk($exhibitions, 50) as $batch) {
            foreach ($this->selectExhibitions($batch) as $id => $selection) {
                $items = $selection['items'];
                $summaries[$id] = [
                    'cover' => $items ? $this->mediaUrl('card', $items[0]['img']) : null,
                    'item_count' => count($items),
                    'source_count' => $selection['source_count'],
                ];
            }
        }
        return $summaries;
    }

    public function getExhibitionSources(int $exhibitionId, ?array $legacy = null): array
    {
        return $this->sourcesFor([['id' => $exhibitionId] + ($legacy ?? [])])[$exhibitionId];
    }

    private function sourcesFor(array $exhibitions): array
    {
        $ids = array_column($exhibitions, 'id');
        $sources = array_fill_keys($ids, []);
        if ($this->tableExists('museum_exhibition_sources')) {
            $marks = implode(',', array_fill(0, count($ids), '?'));
            $stmt = $this->pdo->prepare("SELECT exhibition_id, source_type, source_id, sort_order
                FROM museum_exhibition_sources WHERE exhibition_id IN ($marks) ORDER BY exhibition_id, sort_order, id");
            $stmt->execute($ids);
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $id = (int) $row['exhibition_id'];
                unset($row['exhibition_id']);
                $sources[$id][] = $row;
            }
        }
        foreach ($exhibitions as $ex) {
            $id = (int) $ex['id'];
            if (!$sources[$id] && in_array($ex['source_type'] ?? '', ['category','collection','tag'], true) && !empty($ex['source_id'])) {
                $sources[$id][] = ['source_type' => $ex['source_type'], 'source_id' => (int) $ex['source_id'], 'sort_order' => 0];
            }
        }
        return $sources;
    }

    public function getExhibitionOverrides(int $exhibitionId): array
    {
        return $this->overridesFor([$exhibitionId])[$exhibitionId];
    }

    private function overridesFor(array $ids): array
    {
        $out = array_fill_keys($ids, []);
        $state = $this->columnExists('museum_exhibition_items', 'selection_state')
            ? 'selection_state' : "'include' AS selection_state";
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare("SELECT exhibition_id, item_id, $state, sort_order
            FROM museum_exhibition_items WHERE exhibition_id IN ($marks) ORDER BY exhibition_id, item_id");
        $stmt->execute($ids);
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $out[$row['exhibition_id']][(int) $row['item_id']] = [
                'selection_state' => $row['selection_state'] === 'exclude' ? 'exclude' : 'include',
                'sort_order' => $row['sort_order'] === null ? null : (int) $row['sort_order'],
            ];
        }
        return $out;
    }

    /** Resolve each shared source once per batch. Keep curation and limits local to each room. */
    private function selectExhibitions(array $exhibitions, ?array $sources = null, ?array $overrides = null): array
    {
        $sources ??= $this->sourcesFor($exhibitions);
        $overrides ??= $this->overridesFor(array_column($exhibitions, 'id'));
        $unique = $manualIds = [];
        foreach ($sources as $list) {
            foreach ($list as $source) {
                $unique[$source['source_type'] . ':' . $source['source_id']] = $source;
            }
        }
        foreach ($overrides as $list) {
            foreach ($list as $itemId => $row) {
                if ($row['selection_state'] === 'include') $manualIds[$itemId] = $itemId;
            }
        }
        $bySource = $this->sourceRows($unique);
        $manual = [];
        foreach (array_chunk($manualIds, 500) as $ids) {
            $marks = implode(',', array_fill(0, count($ids), '?'));
            $stmt = $this->pdo->prepare("SELECT i.id, m.file_path AS img, m.dimensions AS dims
                FROM items i " . $this->imageJoin() . " WHERE i.is_visible = 1 AND i.id IN ($marks)");
            $stmt->execute($ids);
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) $manual[$row['id']] = $row;
        }

        $result = [];
        foreach ($exhibitions as $ex) {
            $id = (int) $ex['id'];
            $candidates = [];
            foreach ($sources[$id] as $index => $source) {
                $key = $source['source_type'] . ':' . $source['source_id'];
                foreach ($bySource[$key] ?? [] as $order => $row) {
                    $candidates[] = $row + ['source_order' => $source['sort_order'] ?? $index, 'native_order' => $order];
                }
            }
            $order = 0;
            foreach ($overrides[$id] as $itemId => $override) {
                if ($override['selection_state'] === 'include' && isset($manual[$itemId])) {
                    $candidates[] = $manual[$itemId] + ['source_order' => PHP_INT_MAX - 1, 'native_order' => $order++];
                }
            }
            $result[$id] = [
                'source_count' => count($sources[$id]),
                'items' => VirtualMuseumItemSelection::resolve($candidates, $overrides[$id], (int) ($ex['item_limit'] ?? 40)),
            ];
        }
        return $result;
    }

    /** Select one media row for both the path and dimensions, with deterministic primary-image ordering. */
    private function imageJoin(): string
    {
        $order = $this->mediaOrderClause();
        return " JOIN media m ON m.id = (SELECT id FROM media WHERE item_id = i.id AND media_type = 'image'
            ORDER BY $order LIMIT 1) AND m.file_path <> '' ";
    }

    /** Limit each source independently, including on MySQL versions without window functions. */
    private function sourceRows(array $unique): array
    {
        $rows = [];
        foreach (array_chunk($unique, 20, true) as $batch) {
            $parts = $params = $keys = [];
            foreach ($batch as $key => $source) {
                $join = '';
                $position = '0';
                $type = $source['source_type'];
                if ($type === 'category') {
                    $where = 'i.category_id = ?';
                } elseif ($type === 'collection' && $this->tableExists('collection_items')) {
                    $join = ' JOIN collection_items ci ON ci.item_id = i.id';
                    $where = 'ci.collection_id = ?';
                    $position = 'ci.sort_order';
                } elseif ($type === 'tag' && $this->tableExists('item_tag')) {
                    $join = ' JOIN item_tag it ON it.item_id = i.id';
                    $where = 'it.tag_id = ?';
                } else {
                    continue;
                }
                $index = count($keys);
                $keys[] = $key;
                $params[] = (int) $source['source_id'];
                $parts[] = "SELECT * FROM (SELECT $index AS src, i.id, m.file_path AS img, m.dimensions AS dims,
                    $position AS position_in_source FROM items i $join " . $this->imageJoin() . "
                    WHERE i.is_visible = 1 AND $where ORDER BY position_in_source, i.id DESC LIMIT 500) AS source_rows";
            }
            if (!$parts) continue;
            $stmt = $this->pdo->prepare(implode(' UNION ALL ', $parts) . ' ORDER BY src, position_in_source, id DESC');
            $stmt->execute($params);
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $key = $keys[$row['src']];
                unset($row['src'], $row['position_in_source']);
                $rows[$key][] = $row;
            }
        }
        return $rows;
    }

    private function formatItemPayload(array $row): array
    {
        $file = $row['img'];
        $display = $this->mediaUrl('display', $file);
        $thumb = $this->mediaUrl('thumbnails', $file);
        $ratio = null;
        if (!empty($row['dims']) && preg_match('/^(\d+)\s*[xX]\s*(\d+)$/', trim($row['dims']), $dm) && (int) $dm[2] > 0) {
            $ratio = round((int) $dm[1] / (int) $dm[2], 4);
        }
        $desc = trim(strip_tags($row['physical_description'] ?? ''));
        if (strlen($desc) > 320 && preg_match('/^(.{317}).{4}/us', $desc, $excerpt)) {
            $desc = $excerpt[1] . '…';
        }
        return [
            'id' => (int) $row['id'], 'title' => $row['title'], 'reg' => $row['reg_number'],
            'date' => $row['production_date'], 'credit' => $row['credit_line'], 'desc' => $desc,
            'display' => $display, 'card' => $this->mediaUrl('card', $file), 'thumb' => $thumb, 'ratio' => $ratio,
            'url' => SITE_URL . '/item/' . (int) $row['id'],
        ];
    }

    /** Apply the exact room selection rules without formatting the entire catalogue. */
    public function exhibitionsForItem(int $itemId): array
    {
        $matches = [];
        try {
            $exhibitions = $this->pdo->query("SELECT * FROM museum_exhibitions WHERE is_published = 1 ORDER BY created_at DESC")
                ->fetchAll(PDO::FETCH_ASSOC);
            foreach (array_chunk($exhibitions, 50) as $batch) {
                $selected = $this->selectExhibitions($batch);
                foreach ($batch as $ex) {
                    if (in_array($itemId, array_column($selected[$ex['id']]['items'], 'id'), true)) $matches[] = $ex;
                }
            }
        } catch (\PDOException $e) {
            // An unavailable optional module must not break an item page.
        }
        return $matches;
    }

    // ── Frontend injection ───────────────────────────────────────────────────

    public function renderItemCrossLink($item)
    {
        if (empty($item['id'])) {
            return;
        }
        $exhibitions = $this->exhibitionsForItem((int) $item['id']);
        if (empty($exhibitions)) {
            return;
        }
        $ex = $exhibitions[0];
        $url = SITE_URL . '/museum/' . rawurlencode($ex['slug']);
        echo '<div class="mt-6 flex justify-center">';
        echo '<a href="' . htmlspecialchars($url) . '" '
            . 'class="inline-flex items-center gap-2 px-5 py-3 rounded-xl bg-slate-900 text-white text-sm font-semibold shadow-lg hover:bg-slate-700 transition-colors">';
        echo '<svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M3 21h18M4 21V9l8-5 8 5v12M9 21v-6h6v6"/></svg>';
        echo 'Walk through this in the 3D exhibition &ldquo;' . htmlspecialchars($ex['title']) . '&rdquo;';
        echo '</a></div>';
    }

    // ── Admin AJAX ───────────────────────────────────────────────────────────

    public function ajaxSave($handled)
    {
        header('Content-Type: application/json');
        if (!$this->verifyCsrf()) return $this->jsonError('Invalid CSRF token.', 403);
        $stage = $_POST['stage'] ?? 'details';
        if (!in_array($stage, ['details', 'sources', 'curation', 'room_publish'], true)) {
            return $this->jsonError('Invalid editor stage.');
        }
        try {
            if ($stage === 'details') return $this->saveDetailsStage();
            $id = (int) ($_POST['id'] ?? 0);
            $ex = $this->getExhibitionById($id);
            if (!$ex) return $this->jsonError('Exhibition not found.', 404);
            if ($stage === 'sources') return $this->saveSourcesStage($id);
            if ($stage === 'curation') return $this->saveCurationStage($id);
            return $this->saveRoomStage($ex);
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            return $this->jsonError('Database error while saving.');
        }
    }

    public function getExhibitionById(int $id): ?array
    {
        if ($id <= 0) return null;
        try {
            $stmt = $this->pdo->prepare('SELECT * FROM museum_exhibitions WHERE id = ?');
            $stmt->execute([$id]);
            return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (\PDOException $e) {
            return null;
        }
    }

    private function saveDetailsStage()
    {
        $id = (int) ($_POST['id'] ?? 0);
        $title = trim($_POST['title'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $itemLimit = max(1, min(100, (int) ($_POST['item_limit'] ?? 40)));
        if ($title === '') return $this->jsonError('Title is required.');
        if ($id > 0) {
            $stmt = $this->pdo->prepare('UPDATE museum_exhibitions SET title = ?, description = ?, item_limit = ? WHERE id = ?');
            $stmt->execute([$title, $description, $itemLimit, $id]);
            $ex = $this->getExhibitionById($id);
            return $this->jsonSuccess(['id' => $id, 'slug' => $ex['slug']]);
        }
        $slug = $this->uniqueSlug($title);
        $stmt = $this->pdo->prepare(
            "INSERT INTO museum_exhibitions
             (title, slug, description, source_type, source_id, item_limit, theme, layout, is_published)
             VALUES (?, ?, ?, 'manual', NULL, ?, 'classic', 'grand_hall', 0)"
        );
        $stmt->execute([$title, $slug, $description, $itemLimit]);
        return $this->jsonSuccess(['id' => (int) $this->pdo->lastInsertId(), 'slug' => $slug]);
    }

    private function saveSourcesStage(int $id)
    {
        $sources = json_decode($_POST['sources_json'] ?? '[]', true);
        if (!is_array($sources)) return $this->jsonError('Invalid source payload.');
        $validated = [];
        foreach ($sources as $index => $source) {
            $type = $source['type'] ?? '';
            $sourceId = (int) ($source['id'] ?? 0);
            if (!in_array($type, ['category', 'collection', 'tag'], true) || $sourceId <= 0 || !$this->sourceExists($type, $sourceId)) {
                return $this->jsonError('One of the selected sources is no longer available.');
            }
            $validated[$type . ':' . $sourceId] = [$type, $sourceId, (int) ($source['sort_order'] ?? $index)];
        }
        $this->pdo->beginTransaction();
        $this->pdo->prepare('DELETE FROM museum_exhibition_sources WHERE exhibition_id = ?')->execute([$id]);
        $insert = $this->pdo->prepare(
            'INSERT INTO museum_exhibition_sources (exhibition_id, source_type, source_id, sort_order) VALUES (?, ?, ?, ?)'
        );
        foreach ($validated as [$type, $sourceId, $sortOrder]) $insert->execute([$id, $type, $sourceId, $sortOrder]);
        $this->pdo->commit();
        return $this->jsonSuccess(['source_count' => count($validated)]);
    }

    private function saveCurationStage(int $id)
    {
        $items = json_decode($_POST['items_json'] ?? '[]', true);
        if (!is_array($items)) return $this->jsonError('Invalid curation payload.');
        $this->pdo->beginTransaction();
        $this->pdo->prepare('DELETE FROM museum_exhibition_items WHERE exhibition_id = ?')->execute([$id]);
        $insert = $this->pdo->prepare(
            'INSERT INTO museum_exhibition_items (exhibition_id, item_id, selection_state, sort_order) VALUES (?, ?, ?, ?)'
        );
        $seen = [];
        foreach ($items as $item) {
            $itemId = (int) ($item['item_id'] ?? 0);
            if ($itemId <= 0 || isset($seen[$itemId])) continue;
            $seen[$itemId] = true;
            $state = ($item['selection_state'] ?? 'include') === 'exclude' ? 'exclude' : 'include';
            $sort = array_key_exists('sort_order', $item) && $item['sort_order'] !== null ? (int) $item['sort_order'] : null;
            $insert->execute([$id, $itemId, $state, $sort]);
        }
        $this->pdo->commit();
        return $this->jsonSuccess(['override_count' => count($seen)]);
    }

    private function saveRoomStage(array $ex)
    {
        $theme = in_array($_POST['theme'] ?? '', self::THEMES, true) ? $_POST['theme'] : null;
        $layout = in_array($_POST['layout'] ?? '', self::LAYOUTS, true) ? $_POST['layout'] : null;
        $centerpiece = in_array($_POST['centerpiece'] ?? '', self::CENTERPIECES, true) ? $_POST['centerpiece'] : 'auto';
        $published = !empty($_POST['is_published']) ? 1 : 0;
        if (!$theme || !$layout) return $this->jsonError('Choose a valid room theme and layout.');
        if ($published) {
            $sources = $this->getExhibitionSources((int) $ex['id'], $ex);
            $overrides = $this->getExhibitionOverrides((int) $ex['id']);
            $includes = array_filter($overrides, static fn(array $row): bool => $row['selection_state'] === 'include');
            if (!$sources && !$includes) return $this->jsonError('Add at least one source or hand-picked item before publishing.');
            if (!$this->selectExhibitions([$ex], [$ex['id'] => $sources], [$ex['id'] => $overrides])[$ex['id']]['items']) return $this->jsonError('This exhibition has no visible items with images.');
        }
        if ($this->ensureCenterpieceColumn()) {
            $stmt = $this->pdo->prepare('UPDATE museum_exhibitions SET theme = ?, layout = ?, centerpiece = ?, is_published = ? WHERE id = ?');
            $stmt->execute([$theme, $layout, $centerpiece, $published, (int) $ex['id']]);
        } else {
            $stmt = $this->pdo->prepare('UPDATE museum_exhibitions SET theme = ?, layout = ?, is_published = ? WHERE id = ?');
            $stmt->execute([$theme, $layout, $published, (int) $ex['id']]);
        }
        return $this->jsonSuccess(['published' => $published, 'layout' => $layout, 'centerpiece' => $centerpiece]);
    }

    public function ajaxDuplicate($handled)
    {
        header('Content-Type: application/json');
        if (!$this->verifyCsrf()) return $this->jsonError('Invalid CSRF token.', 403);
        $source = $this->getExhibitionById((int) ($_POST['id'] ?? 0));
        if (!$source) return $this->jsonError('Exhibition not found.', 404);
        try {
            $this->pdo->beginTransaction();
            $title = $source['title'] . ' Copy';
            $slug = $this->uniqueSlug($title);
            $stmt = $this->pdo->prepare(
                "INSERT INTO museum_exhibitions
                 (title, slug, description, source_type, source_id, item_limit, theme, layout, is_published)
                 VALUES (?, ?, ?, 'manual', NULL, ?, ?, ?, 0)"
            );
            $stmt->execute([$title, $slug, $source['description'], (int) $source['item_limit'], $source['theme'], $source['layout'] ?? 'grand_hall']);
            $id = (int) $this->pdo->lastInsertId();
            if ($this->ensureCenterpieceColumn()) {
                $this->pdo->prepare('UPDATE museum_exhibitions SET centerpiece = ? WHERE id = ?')
                    ->execute([$source['centerpiece'] ?? 'auto', $id]);
            }
            $this->pdo->prepare(
                'INSERT INTO museum_exhibition_sources (exhibition_id, source_type, source_id, sort_order)
                 SELECT ?, source_type, source_id, sort_order FROM museum_exhibition_sources WHERE exhibition_id = ?'
            )->execute([$id, (int) $source['id']]);
            $this->pdo->prepare(
                'INSERT INTO museum_exhibition_items (exhibition_id, item_id, selection_state, sort_order)
                 SELECT ?, item_id, selection_state, sort_order FROM museum_exhibition_items WHERE exhibition_id = ?'
            )->execute([$id, (int) $source['id']]);
            $this->pdo->commit();
            return $this->jsonSuccess(['id' => $id, 'slug' => $slug]);
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            return $this->jsonError('Could not duplicate the exhibition.');
        }
    }

    public function ajaxItemSearch($handled)
    {
        header('Content-Type: application/json');
        $query = trim($_REQUEST['q'] ?? '');
        $page = max(1, (int) ($_REQUEST['page'] ?? 1));
        $offset = ($page - 1) * 24;
        $params = [];
        $where = 'i.is_visible = 1';
        if ($query !== '') {
            $where .= ' AND (i.title LIKE ? OR i.reg_number LIKE ?)';
            $params[] = '%' . $query . '%';
            $params[] = '%' . $query . '%';
        }
        try {
            $stmt = $this->pdo->prepare(
                "SELECT i.id, i.title, i.reg_number, m.file_path AS img FROM items i " . $this->imageJoin() . "
                 WHERE {$where} ORDER BY i.id DESC LIMIT 25 OFFSET {$offset}"
            );
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $items = [];
            foreach (array_slice($rows, 0, 24) as $row) {
                $items[] = [
                    'id' => (int) $row['id'], 'title' => $row['title'], 'reg' => $row['reg_number'],
                    'thumb' => $this->mediaUrl('thumbnails', $row['img']),
                ];
            }
            return $this->jsonSuccess(['items' => $items, 'page' => $page, 'has_more' => count($rows) > 24]);
        } catch (\PDOException $e) {
            return $this->jsonError('Could not search items.');
        }
    }

    public function ajaxDelete($handled)
    {
        header('Content-Type: application/json');
        if (!$this->verifyCsrf()) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Invalid CSRF token.']);
            return true;
        }
        $id = (int) ($_POST['id'] ?? 0);
        if ($id <= 0) {
            echo json_encode(['success' => false, 'error' => 'Invalid exhibition ID.']);
            return true;
        }
        try {
            $this->pdo->prepare("DELETE FROM museum_exhibitions WHERE id = ?")->execute([$id]);
            echo json_encode(['success' => true]);
        } catch (\PDOException $e) {
            echo json_encode(['success' => false, 'error' => 'Database error while deleting.']);
        }
        return true;
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /**
     * Installs created before the centerpiece feature lack the column;
     * add it on first use instead of requiring a disable/enable cycle.
     */
    private function ensureCenterpieceColumn(): bool
    {
        if ($this->hasCenterpieceColumn !== null) return $this->hasCenterpieceColumn;
        if ($this->columnExists('museum_exhibitions', 'centerpiece')) {
            return $this->hasCenterpieceColumn = true;
        }
        try {
            $this->pdo->exec("ALTER TABLE museum_exhibitions ADD COLUMN centerpiece VARCHAR(32) NOT NULL DEFAULT 'auto' AFTER layout");
            return $this->hasCenterpieceColumn = true;
        } catch (\PDOException $e) {
            return $this->hasCenterpieceColumn = false;
        }
    }

    private function jsonSuccess(array $data = [])
    {
        echo json_encode(['success' => true] + $data, JSON_UNESCAPED_SLASHES);
        return true;
    }

    private function jsonError(string $message, int $status = 200)
    {
        if ($status !== 200) http_response_code($status);
        echo json_encode(['success' => false, 'error' => $message], JSON_UNESCAPED_SLASHES);
        return true;
    }

    private function sourceExists(string $type, int $id): bool
    {
        $tables = ['category' => ['categories', 'id'], 'collection' => ['collections', 'id'], 'tag' => ['tags', 'id']];
        if (!isset($tables[$type]) || !$this->tableExists($tables[$type][0])) return false;
        try {
            $stmt = $this->pdo->prepare("SELECT 1 FROM `{$tables[$type][0]}` WHERE `{$tables[$type][1]}` = ?");
            $stmt->execute([$id]);
            return (bool) $stmt->fetchColumn();
        } catch (\PDOException $e) {
            return false;
        }
    }

    private function mediaUrl(string $variant, string $file): string
    {
        global $storage;
        return MediaProcessor::url($file, $variant, 'image', $storage ?? null);
    }

    /** Match the core site's primary-image preference when the column exists. */
    private function mediaOrderClause(): string
    {
        if ($this->mediaOrder === null) {
            $this->mediaOrder = 'upload_date ASC, id ASC';
            try {
                if ($this->pdo->query("SHOW COLUMNS FROM media LIKE 'is_primary'")->fetch()) {
                    $this->mediaOrder = 'is_primary DESC, upload_date ASC, id ASC';
                }
            } catch (\PDOException $e) {
                // keep fallback ordering
            }
        }
        return $this->mediaOrder;
    }

    private function tableExists(string $table): bool
    {
        static $known = [];
        if (!isset($known[$table])) {
            try {
                $known[$table] = (bool) $this->pdo->query("SHOW TABLES LIKE " . $this->pdo->quote($table))->fetchColumn();
            } catch (\PDOException $e) {
                $known[$table] = false;
            }
        }
        return $known[$table];
    }

    private function columnExists(string $table, string $column): bool
    {
        static $known = [];
        $key = $table . '.' . $column;
        if (!array_key_exists($key, $known)) {
            try {
                $stmt = $this->pdo->query("SHOW COLUMNS FROM `{$table}` LIKE " . $this->pdo->quote($column));
                $known[$key] = (bool) $stmt->fetch(PDO::FETCH_ASSOC);
            } catch (\PDOException $e) {
                $known[$key] = false;
            }
        }
        return $known[$key];
    }

    private function uniqueSlug(string $title, int $ignoreId = 0): string
    {
        $base = preg_replace('/[^a-z0-9]+/', '-', strtolower($title));
        $base = trim($base, '-');
        if ($base === '') {
            $base = 'exhibition';
        }
        $slug = $base;
        $n = 2;
        while (true) {
            $stmt = $this->pdo->prepare("SELECT id FROM museum_exhibitions WHERE slug = ? AND id <> ?");
            $stmt->execute([$slug, $ignoreId]);
            if (!$stmt->fetch()) {
                return $slug;
            }
            $slug = $base . '-' . $n++;
        }
    }

    private function verifyCsrf(): bool
    {
        $token = $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
        if (function_exists('verifyCsrfToken')) {
            return verifyCsrfToken($token);
        }
        return true; // No core CSRF helper present — do not hard-block.
    }
}
