<?php
declare(strict_types=1);

/** Copy existing assets only. Neither migration direction removes its source. */
final class StorageMigration
{
    public function __construct(
        private string $root,
        private LocalStorage $local,
        private S3Storage $remote
    ) {}

    /** @return array{copied:int,complete:bool} */
    public function copyMedia(string $filename, string $type, bool $toS3): array
    {
        $paths = MediaProcessor::mediaStoragePaths($filename, $type);
        $variants = 0;
        $hasOriginal = false;
        $currentImage = $type === 'image' && MediaProcessor::itemImageBaseName($filename) !== null;
        $copied = 0;
        foreach ($paths as $path) {
            // Older installations may only have a legacy thumbnail. Always write the canonical key.
            $fallback = $path === 'thumbnails/' . $filename && !$currentImage
                ? MediaProcessor::legacyThumbnailPath($filename) : null;
            if ($toS3) {
                $source = $this->root . '/' . $path;
                if (!is_file($source) && $fallback) $source = $this->root . '/' . $fallback;
                if (!is_file($source)) continue;
                $mime = (new finfo(FILEINFO_MIME_TYPE))->file($source);
                if (!filesize($source) || !$this->remote->put($path, $source, $mime ?: 'application/octet-stream')) {
                    throw new RuntimeException("Upload failed for $path");
                }
            } else {
                $temp = tempnam(sys_get_temp_dir(), 'collection-media-');
                if ($temp === false) throw new RuntimeException('Cannot stage storage download.');
                try {
                    if (!$this->remote->downloadToFile($path, $temp)
                        && (!$fallback || !$this->remote->downloadToFile($fallback, $temp))) continue;
                    if (!$this->local->put($path, $temp)) throw new RuntimeException("Local write failed for $path");
                } finally {
                    if (is_file($temp)) unlink($temp);
                }
            }
            if (str_starts_with($path, 'original/')) $hasOriginal = true;
            else $variants++;
            $copied++;
        }
        // The three WebP sizes are required, but original file extensions are alternatives.
        $complete = $currentImage ? $hasOriginal && $variants === 3 : $copied > 0;
        return ['copied' => $copied, 'complete' => $complete];
    }
}
