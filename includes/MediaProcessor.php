<?php
/**
 * MediaProcessor — Image / PDF / YouTube media pipeline.
 *
 * Images  → uncropped WebP previews in thumbnails/ plus the untouched original.
 * PDFs    → stored in /uploads/pdfs/ — up to 20 MB
 * YouTube → URL stored in the database, no file needed
 */
class MediaProcessor
{
    private const ITEM_IMAGE_NAME = '/^(img_\d+_[a-f0-9]{16})_(1200|2400)\.webp$/D';
    private const DISPLAY_WIDTH = 2400;
    private const THUMBNAIL_WIDTH = 400;
    private const THUMBNAIL_QUALITY = 92;

    private PDO $db;
    private string $uploadRoot;
    private bool $hasIsPrimary;
    private ?StorageInterface $storage;

    const MAX_IMG_BYTES = 20 * 1024 * 1024;   // 20 MB for images
    const MAX_PDF_BYTES = 20 * 1024 * 1024;   // 20 MB for PDFs
    const ALLOWED_IMG = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    public function __construct(PDO $db, ?StorageInterface $storage = null)
    {
        $this->db = $db;
        $this->hasIsPrimary = $this->columnExists('media', 'is_primary');
        $this->storage = $storage;

        // Use ABSPATH (defined in config/config.php) to find the root uploads folder
        $root = defined('ABSPATH') ? ABSPATH : realpath(__DIR__ . '/..');
        $this->uploadRoot = $root . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR;

        // Ensure the root uploads folder exists first
        if (!is_dir($this->uploadRoot)) {
            @mkdir($this->uploadRoot, 0755, true);
        }

        foreach (['thumbnails', 'original', 'pdfs'] as $dir) {
            $path = $this->uploadRoot . $dir;
            if (!is_dir($path)) {
                @mkdir($path, 0755, true);
            }
        }
    }

    // ── Public: Image ────────────────────────────────────────────────────────

    /**
     * General purpose image optimization utility.
     * Resizes proportionally to fit within $maxWidth/$maxHeight and saves as WebP.
     */
    public static function optimizeImage(string $srcPath, string $destPath, int $maxW = 1920, int $maxH = 1920, int $quality = 85, bool $cropSquare = false): bool
    {
        try {
            ImageUploadValidator::inspect($srcPath, false);
        } catch (DomainException) {
            return false;
        }
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($srcPath);
        $src = self::gdLoadStatic($srcPath, $mime);
        if (!$src) return false;

        $srcW = imagesx($src);
        $srcH = imagesy($src);

        if ($cropSquare) {
            $img = self::smartCropSquareStatic($src, $srcW, $srcH, $maxW);
        } else {
            $ratio = min(1, $maxW / $srcW, $maxH / $srcH);
            $newW = (int) round($srcW * $ratio);
            $newH = (int) round($srcH * $ratio);
            $img = imagecreatetruecolor($newW, $newH);
            self::preserveAlphaStatic($img);
            imagecopyresampled($img, $src, 0, 0, 0, 0, $newW, $newH, $srcW, $srcH);
        }

        $success = imagewebp($img, $destPath, $quality);
        imagedestroy($img);
        imagedestroy($src);
        return $success;
    }

    private static function gdLoadStatic(string $path, string $mime)
    {
        return match ($mime) {
            'image/jpeg' => imagecreatefromjpeg($path),
            'image/png' => imagecreatefrompng($path),
            'image/gif' => imagecreatefromgif($path),
            'image/webp' => imagecreatefromwebp($path),
            default => false,
        };
    }

    private static function preserveAlphaStatic($img): void
    {
        imagealphablending($img, false);
        imagesavealpha($img, true);
        imagefilledrectangle($img, 0, 0, imagesx($img), imagesy($img), imagecolorallocatealpha($img, 255, 255, 255, 127));
    }

    private static function smartCropSquareStatic($src, int $srcW, int $srcH, int $size)
    {
        $ratio = max($size / $srcW, $size / $srcH);
        $scaledW = (int) round($srcW * $ratio);
        $scaledH = (int) round($srcH * $ratio);
        $tmp = imagecreatetruecolor($scaledW, $scaledH);
        self::preserveAlphaStatic($tmp);
        imagecopyresampled($tmp, $src, 0, 0, 0, 0, $scaledW, $scaledH, $srcW, $srcH);
        $x = (int) (($scaledW - $size) / 2);
        $y = (int) (($scaledH - $size) / 2);
        $dst = imagecreatetruecolor($size, $size);
        self::preserveAlphaStatic($dst);
        imagecopy($dst, $tmp, 0, 0, $x, $y, $size, $size);
        imagedestroy($tmp);
        return $dst;
    }

    public function process(
        array $file,
        int $itemId,
        string $caption = '',
        string $license = 'Public Domain',
        bool $isPrimary = false,
        ?array $croppedFile = null
    ): array {
        $runtimeError = $this->imageRuntimeError();
        if ($runtimeError !== null)
            return ['success' => false, 'message' => $runtimeError];

        try {
            $imageInfo = ImageUploadValidator::uploaded($file);
            if ($croppedFile && ($croppedFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                ImageUploadValidator::uploaded($croppedFile);
            }
        } catch (DomainException $error) {
            return ['success' => false, 'message' => $error->getMessage()];
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($file['tmp_name']);
        if (!in_array($mime, self::ALLOWED_IMG, true))
            return ['success' => false, 'message' => 'Unsupported type. Upload JPG, PNG, GIF, or WebP.'];

        $src = $this->gdLoad($file['tmp_name'], $mime);
        if (!$src)
            return ['success' => false, 'message' => 'Could not decode image — file may be corrupt.'];

        $origW = imagesx($src);
        $origH = imagesy($src);
        $baseName = sprintf('img_%d_%s', $itemId, bin2hex(random_bytes(8)));

        // Save untouched original
        $origExt = $this->mimeExt($mime);
        $origPath = $this->uploadRoot . 'original' . DIRECTORY_SEPARATOR . $baseName . '.' . $origExt;
        if (!move_uploaded_file($file['tmp_name'], $origPath)) {
            imagedestroy($src);
            return ['success' => false, 'message' => 'Unable to store original image.'];
        }
        $webpName = $baseName . '_' . self::DISPLAY_WIDTH . '.webp';
        $variantNames = [$baseName . '_' . self::THUMBNAIL_WIDTH . '.webp', $baseName . '_640.webp', $webpName];
        try {
            if ($this->storage && !$this->storage->put('original/' . $baseName . '.' . $origExt, $origPath, $mime)) {
                throw new RuntimeException('Original storage failed.');
            }
            $thumbnailSource = $src;
            if ($croppedFile && $croppedFile['error'] === UPLOAD_ERR_OK) {
                $croppedMime = $finfo->file($croppedFile['tmp_name']);
                $thumbnailSource = $this->gdLoad($croppedFile['tmp_name'], $croppedMime);
                if (!$thumbnailSource) throw new RuntimeException('Cropped image could not be decoded.');
            }
            try {
                $this->saveVariant($thumbnailSource, imagesx($thumbnailSource), imagesy($thumbnailSource), 'thumbnails', $variantNames[0], self::THUMBNAIL_WIDTH, self::THUMBNAIL_QUALITY);
            } finally {
                if ($thumbnailSource !== $src) imagedestroy($thumbnailSource);
            }
            $this->saveVariant($src, $origW, $origH, 'thumbnails', $variantNames[1], 640);
            $this->saveVariant($src, $origW, $origH, 'thumbnails', $variantNames[2], self::DISPLAY_WIDTH);
            if ($this->hasIsPrimary && $isPrimary) {
                $this->db->prepare('UPDATE media SET is_primary = 0 WHERE item_id = ?')->execute([$itemId]);
            }

            if ($this->hasIsPrimary) {
                $this->db->prepare("
                    INSERT INTO media (item_id, file_path, caption, license_type, is_primary,
                                       file_size, mime_type, dimensions, media_type, upload_date)
                    VALUES (?, ?, ?, ?, ?, ?, 'image/webp', ?, 'image', NOW())
                ")->execute([$itemId, $webpName, $caption, $license, $isPrimary ? 1 : 0, $imageInfo['bytes'], "{$origW}x{$origH}"]);
            } else {
                $this->db->prepare("
                    INSERT INTO media (item_id, file_path, caption, license_type,
                                       file_size, mime_type, dimensions, media_type, upload_date)
                    VALUES (?, ?, ?, ?, ?, 'image/webp', ?, 'image', NOW())
                ")->execute([$itemId, $webpName, $caption, $license, $imageInfo['bytes'], "{$origW}x{$origH}"]);
            }

            return ['success' => true, 'message' => 'Image saved in three WebP sizes and original.', 'file' => $webpName];
        } catch (Throwable $error) {
            foreach ($variantNames as $variant) {
                $this->deleteFileIfExists($this->uploadRoot . 'thumbnails' . DIRECTORY_SEPARATOR . $variant);
                if ($this->storage) $this->storage->delete('thumbnails/' . $variant);
            }
            $this->deleteFileIfExists($origPath);
            if ($this->storage) $this->storage->delete('original/' . $baseName . '.' . $origExt);
            error_log('Media processing failed: ' . $error->getMessage());
            return ['success' => false, 'message' => 'Image could not be saved.'];
        } finally {
            imagedestroy($src);
        }
    }

    // ── Public: PDF ──────────────────────────────────────────────────────────

    public function processPdf(
        array $file,
        int $itemId,
        string $caption = '',
        bool $isPrimary = false
    ): array {
        if ($file['error'] !== UPLOAD_ERR_OK)
            return ['success' => false, 'message' => $this->uploadError($file['error'])];
        if ($file['size'] > self::MAX_PDF_BYTES)
            return ['success' => false, 'message' => 'PDF exceeds the 20 MB maximum.'];

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        if ($finfo->file($file['tmp_name']) !== 'application/pdf')
            return ['success' => false, 'message' => 'Only PDF files are accepted here.'];

        $filename = sprintf('pdf_%d_%s.pdf', $itemId, bin2hex(random_bytes(6)));
        $dest = $this->uploadRoot . 'pdfs' . DIRECTORY_SEPARATOR . $filename;
        if (!move_uploaded_file($file['tmp_name'], $dest))
            return ['success' => false, 'message' => 'Failed to write PDF to disk.'];

        // Upload PDF to storage backend
        if ($this->storage) {
            $this->storage->put('pdfs/' . $filename, $dest, 'application/pdf');
        }

        try {
            if ($this->hasIsPrimary) {
                $this->db->prepare("
                    INSERT INTO media (item_id, file_path, caption, is_primary, file_size,
                                       mime_type, media_type, upload_date)
                    VALUES (?, ?, ?, ?, ?, 'application/pdf', 'pdf', NOW())
                ")->execute([$itemId, $filename, $caption, $isPrimary ? 1 : 0, $file['size']]);
            } else {
                $this->db->prepare("
                    INSERT INTO media (item_id, file_path, caption, file_size,
                                       mime_type, media_type, upload_date)
                    VALUES (?, ?, ?, ?, 'application/pdf', 'pdf', NOW())
                ")->execute([$itemId, $filename, $caption, $file['size']]);
            }

            return ['success' => true, 'message' => 'PDF uploaded successfully.', 'file' => $filename];
        } catch (\PDOException $e) {
            return ['success' => false, 'message' => 'DB error: ' . $e->getMessage()];
        }
    }

    // ── Public: YouTube ──────────────────────────────────────────────────────

    public function processYoutube(string $youtubeUrl, int $itemId, string $caption = ''): array
    {
        $videoId = self::extractYoutubeId($youtubeUrl);
        if (!$videoId)
            return ['success' => false, 'message' => 'Could not parse a valid YouTube video ID from that URL.'];

        try {
            if ($this->hasIsPrimary) {
                $this->db->prepare("
                    INSERT INTO media (item_id, file_path, caption, is_primary, mime_type,
                                       media_type, youtube_url, upload_date)
                    VALUES (?, ?, ?, 0, 'video/youtube', 'youtube', ?, NOW())
                ")->execute([$itemId, $videoId, $caption, $youtubeUrl]);
            } else {
                $this->db->prepare("
                    INSERT INTO media (item_id, file_path, caption, mime_type,
                                       media_type, youtube_url, upload_date)
                    VALUES (?, ?, ?, 'video/youtube', 'youtube', ?, NOW())
                ")->execute([$itemId, $videoId, $caption, $youtubeUrl]);
            }

            return [
                'success' => true,
                'message' => 'YouTube video linked successfully.',
                'video_id' => $videoId,
                'embed_url' => "https://www.youtube.com/embed/{$videoId}",
            ];
        } catch (\PDOException $e) {
            return ['success' => false, 'message' => 'DB error: ' . $e->getMessage()];
        }
    }

    // ── Public: Delete media ────────────────────────────────────────────────

    public function deleteMedia(int $mediaId, int $itemId): array
    {
        try {
            $stmt = $this->db->prepare('SELECT id, file_path, media_type FROM media WHERE id = ? AND item_id = ? LIMIT 1');
            $stmt->execute([$mediaId, $itemId]);
            $media = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$media) {
                return ['success' => false, 'message' => 'Media item not found.'];
            }

            $this->db->prepare('DELETE FROM media WHERE id = ?')->execute([$mediaId]);

            $this->deleteUnreferencedFiles([$media]);
            return ['success' => true, 'message' => 'Media deleted successfully.'];
        } catch (\PDOException $e) {
            return ['success' => false, 'message' => 'DB error: ' . $e->getMessage()];
        }
    }

    /** Physical keys used by cleanup, migration and archive exports. No URL aliases. */
    public static function mediaStoragePaths(string $filename, string $type): array
    {
        if ($filename === '' || $filename === '.' || $filename === '..'
            || preg_match('~[\\\\/:\x00]~', $filename)) return [];
        if ($type === 'pdf') return ['pdfs/' . $filename];
        if ($type !== 'image') return [];

        $base = self::itemImageBaseName($filename);
        if ($base !== null) {
            $paths = [];
            foreach (['thumbnails', 'card', 'display'] as $variant) {
                $paths[] = self::variantStoragePath($filename, $variant);
            }
            foreach (['jpg', 'png', 'gif', 'webp'] as $extension) {
                $paths[] = 'original/' . $base . '.' . $extension;
            }
            return $paths;
        }

        $paths = ['thumbnails/' . $filename, 'display/' . $filename];
        $stem = pathinfo($filename, PATHINFO_FILENAME);
        foreach (['original', 'originals'] as $folder) {
            $paths[] = $folder . '/' . $filename;
            foreach (['jpg', 'jpeg', 'png', 'gif', 'webp'] as $extension) {
                $paths[] = $folder . '/' . $stem . '.' . $extension;
            }
        }
        return array_values(array_unique($paths));
    }

    /** Clean up only after rows are removed. Imported items can share the same file. */
    public function deleteUnreferencedFiles(array $rows): void
    {
        foreach (array_chunk($rows, 500) as $batch) {
            // Two generations of an image can share an original and a 640px card.
            $names = $paths = [];
            foreach ($batch as $media) {
                $name = (string) $media['file_path'];
                $type = $media['media_type'] ?? 'image';
                $names[$name] = true;
                $base = self::itemImageBaseName($name);
                if ($base !== null) {
                    $names[$base . '_1200.webp'] = $names[$base . '_2400.webp'] = true;
                }
                foreach (self::mediaStoragePaths($name, $type) as $path) {
                    $paths[$path] = true;
                    if ($base === null && str_starts_with($path, 'original/')) $names[basename($path)] = true;
                }
            }
            if (!$paths) continue;
            $marks = implode(',', array_fill(0, count($names), '?'));
            $stmt = $this->db->prepare("SELECT DISTINCT file_path, media_type FROM media WHERE file_path IN ($marks)");
            $stmt->execute(array_keys($names));
            while ($retained = $stmt->fetch(PDO::FETCH_ASSOC)) {
                foreach (self::mediaStoragePaths($retained['file_path'], $retained['media_type'] ?? 'image') as $path) {
                    unset($paths[$path]);
                }
            }
            foreach ($paths as $path => $_) {
                $this->deleteFileIfExists($this->uploadRoot . str_replace('/', DIRECTORY_SEPARATOR, $path));
                if ($this->storage) $this->storage->delete($path);
            }
        }
    }

    // ── Static helpers ───────────────────────────────────────────────────────

    /** Read-only compatibility for installations predating the thumbnail folder rename. */
    public static function legacyThumbnailPath(string $filename): string
    {
        return 'thumbs/' . $filename;
    }

    /**
     * Extract an 11-char YouTube video ID from any standard YouTube URL format.
     */
    public static function extractYoutubeId(string $url): ?string
    {
        preg_match('/(?:youtu\.be\/|youtube\.com\/(?:watch\?(?:.*&)?v=|embed\/|shorts\/|v\/))([a-zA-Z0-9_-]{11})/', $url, $m);
        return $m[1] ?? null;
    }

    /**
     * Build public URL for a media row.
     *   image   → /uploads/{variant}/{file_path}
     *   pdf     → /uploads/pdfs/{file_path}
     *   youtube → https://www.youtube.com/embed/{file_path (videoId)}
     */
    public static function url(string $filename, string $variant = 'display', string $mediaType = 'image', ?StorageInterface $storage = null): string
    {
        if ($mediaType === 'youtube') {
            return 'https://www.youtube.com/embed/' . htmlspecialchars($filename);
        }

        $itemImage = $mediaType === 'image' && self::itemImageBaseName($filename) !== null;
        $storagePath = $mediaType === 'pdf' ? 'pdfs/' . $filename : self::variantStoragePath($filename, $variant);
        if ($mediaType === 'image' && in_array($variant, ['original', 'originals', 'full'], true)) {
            $storagePath = self::originalStoragePath($filename, $storage) ?? self::variantStoragePath($filename, 'display');
        }
        if ($mediaType === 'image' && $variant === 'thumbnails' && !$itemImage) {
            $legacy = self::legacyThumbnailPath($filename);
            if ($storage && !$storage->exists($storagePath) && $storage->exists($legacy)) {
                $storagePath = $legacy;
            } elseif (!$storage && !is_file(__DIR__ . '/../uploads/' . $storagePath)
                && is_file(__DIR__ . '/../uploads/' . $legacy)) {
                $storagePath = $legacy;
            }
        }
        if ($storage) {
            // The storage adapters treat a media row name in thumbnails/ as a thumbnail request.
            if ($itemImage && $storagePath === 'thumbnails/' . $filename) {
                $storagePath = 'display/' . $filename;
            }
            return $storage->url($storagePath);
        }
        return SITE_URL . '/uploads/' . implode('/', array_map('rawurlencode', explode('/', $storagePath)));
    }

    /** Locate the unmodified source for both current and legacy upload names. */
    public static function originalStoragePath(string $filename, ?StorageInterface $storage = null): ?string
    {
        if ($filename === '' || basename(str_replace('\\', '/', $filename)) !== $filename || str_contains($filename, "\0")) return null;
        static $resolved = [];
        $cacheKey = ($storage ? spl_object_id($storage) : 0) . ':' . $filename;
        if (array_key_exists($cacheKey, $resolved)) return $resolved[$cacheKey];
        $candidates = [];
        $baseName = self::itemImageBaseName($filename);
        if ($baseName !== null) {
            foreach (['jpg', 'png', 'webp', 'gif'] as $ext) $candidates[] = 'original/' . $baseName . '.' . $ext;
        }
        foreach (['original', 'originals'] as $folder) $candidates[] = $folder . '/' . $filename;
        $root = defined('ABSPATH') ? ABSPATH : dirname(__DIR__);
        foreach ($candidates as $path) {
            if ($storage ? $storage->exists($path) : is_file($root . '/uploads/' . $path)) return $resolved[$cacheKey] = $path;
        }
        return $resolved[$cacheKey] = null;
    }

    public static function originalDownloadUrl(int $mediaId): string
    {
        return SITE_URL . '/media/' . $mediaId . '/original?download=1';
    }

    public static function itemImageBaseName(string $filename): ?string
    {
        return preg_match(self::ITEM_IMAGE_NAME, $filename, $match) ? $match[1] : null;
    }

    /** Width descriptors must match the encoded pixels. The upload pipeline never upscales. */
    public static function galleryImage(string $filename, ?string $dimensions, ?StorageInterface $storage): array
    {
        $display = self::url($filename, 'display', 'image', $storage);
        $single = ['src' => $display, 'srcset' => null];
        if (!preg_match(self::ITEM_IMAGE_NAME, $filename, $match)) return $single;
        $limit = (int) $match[2];
        $cardWidth = $displayWidth = 0;
        if (preg_match('/^(\d+)\s*[xX]\s*(\d+)$/D', trim($dimensions ?? ''), $size)) {
            $width = (int) $size[1];
            // Older portrait variants may have been capped by height during migration.
            if ($limit === self::DISPLAY_WIDTH || $width >= (int) $size[2]) {
                $cardWidth = min($width, 640);
                $displayWidth = min($width, $limit);
            }
        }
        if (!$displayWidth) {
            $root = (defined('ABSPATH') ? ABSPATH : dirname(__DIR__)) . '/uploads/';
            $cardWidth = @getimagesize($root . self::variantStoragePath($filename, 'card'))[0] ?? 0;
            $displayWidth = @getimagesize($root . self::variantStoragePath($filename, 'display'))[0] ?? 0;
        }
        if (!$cardWidth || $displayWidth <= $cardWidth) return $single;
        $card = self::url($filename, 'card', 'image', $storage);
        return ['src' => $card, 'srcset' => "$card {$cardWidth}w, $display {$displayWidth}w"];
    }

    public static function variantStoragePath(string $filename, string $variant = 'display'): string
    {
        if (preg_match(self::ITEM_IMAGE_NAME, $filename, $match)) {
            $thumbnailWidth = (int) $match[2] === self::DISPLAY_WIDTH ? self::THUMBNAIL_WIDTH : 200;
            $variantName = match ($variant) {
                'thumbnails', 'thumbnail' => $match[1] . '_' . $thumbnailWidth . '.webp',
                'card' => $match[1] . '_640.webp',
                default => $filename,
            };
            return 'thumbnails/' . $variantName;
        }

        $subdir = $variant === 'card' ? 'display' : $variant;

        // Fallback for renamed folder: thumbnails -> thumbs
        if ($subdir === 'thumbnails' && !is_dir(__DIR__ . '/../uploads/thumbnails')) {
            $subdir = 'thumbs';
        }

        return $subdir . '/' . $filename;
    }

    public static function normalizeStoragePath(string $path): string
    {
        if (preg_match('#^(thumbnails|display)/([^/]+)$#D', $path, $match)
            && self::itemImageBaseName($match[2]) !== null) {
            return self::variantStoragePath($match[2], $match[1]);
        }
        return $path;
    }

    /**
     * Return files in /uploads/ subdirectories that are not referenced in the database.
     */
    public function orphanedFiles(): array
    {
        $known = $this->db->query("SELECT file_path FROM media")->fetchAll(\PDO::FETCH_COLUMN);
        $knownSet = array_flip($known);
        foreach ($known as $filename) {
            $baseName = self::itemImageBaseName($filename);
            if ($baseName !== null) {
                foreach (['thumbnails', 'card'] as $variant) {
                    $knownSet[basename(self::variantStoragePath($filename, $variant))] = true;
                }
                foreach (['jpg', 'png', 'gif', 'webp'] as $ext) $knownSet[$baseName . '.' . $ext] = true;
            }
        }
        // Biography photos are referenced by people rather than the media table.
        // Protect both original uploads and their uncropped preview variants.
        $peopleImagesReadable = true;
        try {
            $profileImages = $this->db->query("SELECT profile_image FROM people WHERE profile_image IS NOT NULL AND profile_image <> ''")->fetchAll(\PDO::FETCH_COLUMN);
            foreach ($profileImages as $profileImage) {
                if (preg_match('#^original/(person_[a-f0-9]+)\.(jpg|png|gif|webp)$#D', $profileImage, $personImage)) {
                    $knownSet[basename($profileImage)] = true;
                    $knownSet[$personImage[1] . '.webp'] = true;
                } elseif (preg_match('/^[a-zA-Z0-9_.-]+$/D', $profileImage) && !str_contains($profileImage, '..')) {
                    $knownSet[$profileImage] = true;
                }
            }
        } catch (\PDOException) {
            // An inactive/missing module must never make its photos disposable.
            $peopleImagesReadable = false;
        }
        $wishlistImagesReadable = true;
        try {
            foreach ($this->db->query("SELECT image_url FROM module_wishlist_items WHERE image_url IS NOT NULL AND image_url <> ''")->fetchAll(\PDO::FETCH_COLUMN) as $wishlistImage) {
                if (preg_match('/^[a-zA-Z0-9_.-]+$/D', $wishlistImage) && !str_contains($wishlistImage, '..')) $knownSet[$wishlistImage] = true;
            }
        } catch (\PDOException) { $wishlistImagesReadable = false; }
        $orphans = [];
        foreach (['thumbnails', 'display', 'original', 'pdfs'] as $dir) {
            foreach (glob($this->uploadRoot . $dir . DIRECTORY_SEPARATOR . '*.*') ?: [] as $f) {
                $base = basename($f);
                if (!$peopleImagesReadable && preg_match('/^person_[a-f0-9]+\.(jpg|png|gif|webp)$/D', $base)) continue;
                if (!$wishlistImagesReadable && preg_match('/^wish_[a-f0-9]+\.(jpg|png|gif|webp)$/D', $base)) continue;
                if (!isset($knownSet[$base]))
                    $orphans[] = "$dir/$base";
            }
        }
        return $orphans;
    }


    private function columnExists(string $table, string $column): bool
    {
        try {
            $stmt = $this->db->prepare("SHOW COLUMNS FROM `{$table}` LIKE ?");
            $stmt->execute([$column]);
            return (bool) $stmt->fetch();
        } catch (\PDOException) {
            return false;
        }
    }

    // ── Private GD helpers ───────────────────────────────────────────────────

    private function saveVariant($src, int $srcW, int $srcH, string $folder, string $fn, int $targetW, int $quality = 85): void
    {
        $path = $this->uploadRoot . $folder . DIRECTORY_SEPARATOR . $fn;
        $ratio = min(1, $targetW / $srcW);
        $newW = (int) round($srcW * $ratio);
        $newH = max(1, (int) round($srcH * $ratio));
        $img = imagecreatetruecolor($newW, $newH);
        $this->preserveAlpha($img);
        imagecopyresampled($img, $src, 0, 0, 0, 0, $newW, $newH, $srcW, $srcH);

        if (class_exists('HookRegistry')) {
            $img = HookRegistry::applyFilters('after_image_resize', $img, $folder);
        }

        $saved = imagewebp($img, $path, $quality);
        imagedestroy($img);
        if (!$saved) throw new RuntimeException('WebP encoding failed.');

        // Upload the variant to storage backend
        if ($this->storage) {
            if (!$this->storage->put($folder . '/' . $fn, $path, 'image/webp')) {
                throw new RuntimeException('Variant storage failed.');
            }
        }
    }

    private function preserveAlpha($img): void
    {
        imagealphablending($img, false);
        imagesavealpha($img, true);
        imagefilledrectangle($img, 0, 0, imagesx($img), imagesy($img), imagecolorallocatealpha($img, 255, 255, 255, 127));
    }

    private function imageRuntimeError(): ?string
    {
        $required = [
            'imagecreatefromjpeg',
            'imagecreatefrompng',
            'imagecreatefromgif',
            'imagecreatefromwebp',
            'imagecreatetruecolor',
            'imagecopyresampled',
            'imagecopy',
            'imagewebp',
            'imagedestroy',
            'imagealphablending',
            'imagesavealpha',
            'imagefilledrectangle',
            'imagecolorallocatealpha',
            'imagesx',
            'imagesy',
        ];

        foreach ($required as $fn) {
            if (!function_exists($fn)) {
                return 'Image processing is currently unavailable on this server (missing GD support). Please contact an administrator.';
            }
        }

        return null;
    }

    private function gdLoad(string $path, string $mime)
    {
        return match ($mime) {
            'image/jpeg' => imagecreatefromjpeg($path),
            'image/png' => imagecreatefrompng($path),
            'image/gif' => imagecreatefromgif($path),
            'image/webp' => imagecreatefromwebp($path),
            default => false,
        };
    }

    private function mimeExt(string $mime): string
    {
        return match ($mime) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/gif' => 'gif',
            'image/webp' => 'webp',
            default => 'jpg',
        };
    }

    private function uploadError(int $code): string
    {
        return match ($code) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'File exceeds the server size limit.',
            UPLOAD_ERR_PARTIAL => 'File was only partially uploaded.',
            UPLOAD_ERR_NO_FILE => 'No file was submitted.',
            UPLOAD_ERR_NO_TMP_DIR => 'Server has no temp directory.',
            UPLOAD_ERR_CANT_WRITE => 'Server could not write to disk.',
            default => "Upload failed (error code {$code}).",
        };
    }

    private function deleteFileIfExists(string $path): void
    {
        if (is_file($path)) {
            @unlink($path);
        }
    }
}
