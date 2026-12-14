<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__ . '/../includes/Autoloader.php';
define('ABSPATH', __DIR__ . '/.runtime/media-lifecycle');
define('SITE_URL', 'https://collection.example');

class FixtureBucket extends S3Storage
{
    public array $objects = [];
    public function __construct() {}
    public function put(string $storagePath, string $localFile, string $contentType = ''): bool
    {
        $this->objects[$storagePath] = file_get_contents($localFile);
        return true;
    }
    public function downloadToFile(string $key, string $destination): bool
    {
        if (!isset($this->objects[$key])) return false;
        return file_put_contents($destination, $this->objects[$key]) !== false;
    }
    public function delete(string $storagePath): bool
    {
        unset($this->objects[$storagePath]);
        return true;
    }
}
function checkMedia(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}
$pdo = new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE media(id INTEGER PRIMARY KEY, item_id INTEGER, file_path TEXT, media_type TEXT)');
$bucket = new FixtureBucket();
$processor = new MediaProcessor($pdo, $bucket);
$root = ABSPATH . '/uploads';
$storage = new LocalStorage($root, SITE_URL . '/uploads');
$migration = new StorageMigration($root, $storage, $bucket);
$insert = $pdo->prepare('INSERT INTO media VALUES(?,?,?,?)');
foreach ([1200 => 200, 2400 => 400] as $display => $thumb) {
    $base = "img_{$display}_0123456789abcdef";
    $name = $base . "_{$display}.webp";
    $files = ["original/$base.png", "thumbnails/{$base}_{$thumb}.webp", "thumbnails/{$base}_640.webp", "thumbnails/$name"];
    foreach ($files as $file) file_put_contents("$root/$file", "test bytes for $file");
    checkMedia($migration->copyMedia($name, 'image', true) === ['copied'=>4, 'complete'=>true], 'Incomplete upload');
    foreach ($files as $file) {
        checkMedia($bucket->objects[$file] === "test bytes for $file", "Wrong remote object $file");
        unlink("$root/$file");
    }
    checkMedia(!$migration->copyMedia($name, 'image', true)['complete'], 'Missing files not reported');
    checkMedia($migration->copyMedia($name, 'image', false) === ['copied'=>4, 'complete'=>true], 'Incomplete download');
    unlink("$root/$files[2]");
    checkMedia($migration->copyMedia($name, 'image', true) === ['copied'=>3, 'complete'=>false], 'Partial upload reported as complete');
    $migration->copyMedia($name, 'image', false);
    foreach ($files as $file) checkMedia(file_get_contents("$root/$file") === "test bytes for $file", "Wrong restored file $file");
    $insert->execute([1,1,$name,'image']);
    $insert->execute([2,2,$name,'image']);
    checkMedia($processor->deleteMedia(1,1)['success'], 'Individual media deletion failed');
    checkMedia(count($bucket->objects) === 4 && is_file("$root/$files[0]"), 'Shared image removed');
    $sibling = $base . ($display === 1200 ? '_2400.webp' : '_1200.webp');
    $insert->execute([3,3,$sibling,'image']);
    checkMedia($processor->deleteMedia(2,2)['success'], 'Could not remove one generation');
    checkMedia(isset($bucket->objects[$files[0]], $bucket->objects[$files[2]]) && count($bucket->objects) === 2,
        'Only the original and card should be shared across display sizes');
    checkMedia(is_file("$root/$files[0]") && is_file("$root/$files[2]"), 'Shared local files removed');
    $rows = $pdo->query('SELECT * FROM media')->fetchAll(PDO::FETCH_ASSOC);
    $pdo->exec('DELETE FROM media');
    $processor->deleteUnreferencedFiles($rows);
    checkMedia(!$bucket->objects, 'Orphaned remote images');
    foreach ($files as $file) checkMedia(!is_file("$root/$file"), "Orphaned local file $file");
}
$pdf = 'pdf_42_sample.pdf';
file_put_contents("$root/pdfs/$pdf", '%PDF-1.4');
checkMedia($migration->copyMedia($pdf, 'pdf', true) === ['copied'=>1, 'complete'=>true], 'PDF migration failed');
$insert->execute([3,3,$pdf,'pdf']);
checkMedia($processor->deleteMedia(3,3)['success'] && !$bucket->objects && !file_exists("$root/pdfs/$pdf"), 'PDF removal failed');
checkMedia(MediaProcessor::mediaStoragePaths('video', 'youtube') === [], 'Non-files must be ignored');
foreach (['../file.png','..\\file.png','', 'bad/file.png'] as $invalid) {
    checkMedia(MediaProcessor::mediaStoragePaths($invalid, 'image') === [], 'Invalid filename accepted');
}
foreach ([500, 1000, 1800, 2700] as $width) {
    $src = imagecreatetruecolor($width, 480);
    $save = new ReflectionMethod(MediaProcessor::class, 'saveVariant');
    foreach ([640, 2400] as $size) {
        $filename = $base . "_{$size}.webp";
        $save->invoke($processor, $src, $width, 480, 'thumbnails', $filename, $size);
        checkMedia(getimagesize("$root/thumbnails/$filename")[0] === min($width,$size), 'Wrong encoded width');
    }
    $mediaItems = [['file_path'=>$name, 'media_type'=>'image', 'title'=>'Fixture', 'item_id'=>1,
        'reg_number'=>'PC-0178', 'dimensions'=>$width . 'x480']];
    foreach (['default','glass','modern_blue'] as $theme) {
        ob_start();
        require __DIR__ . "/../themes/$theme/partials/gallery_items.php";
        $html = ob_get_clean();
        preg_match_all('/\b(\d+)w\b/', $html, $matches);
        checkMedia(array_map('intval',$matches[1]) === ($width <= 640 ? [] : [640,min(2400,$width)]), "Wrong srcset for $theme, $width");
    }
}
echo "PASS: both storage directions, shared files, deletion, PDFs and gallery widths\n";
