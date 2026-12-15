<?php
declare(strict_types=1);

use RedBeanPHP\R;

if (!isset($_FILES['file'])) { http_response_code(400); exit('Field file tidak diterima server.'); }
if ($_FILES['file']['error'] !== UPLOAD_ERR_OK) { http_response_code(400); exit('Upload gagal: kode ' . (int) $_FILES['file']['error']); }
$storage = __DIR__ . '/storage';
if (!is_dir($storage) && !mkdir($storage, 0775, true) && !is_dir($storage)) exit('Folder storage tidak dapat dibuat.');
$original = basename((string) ($_POST['original_name'] ?? $_FILES['file']['name']));
$extension = strtolower((string) pathinfo($original, PATHINFO_EXTENSION));
$base = slugify((string) pathinfo($original, PATHINFO_FILENAME));
if ($base === '') $base = 'file';
$uploadId = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) ($_POST['upload_id'] ?? '')) ?: ulid();
$chunk = max(0, (int) ($_POST['chunk'] ?? 0));
$total = max(1, (int) ($_POST['total'] ?? 1));
$partDir = __DIR__ . '/storage/parts/' . $uploadId;
if ($total > 1) {
    if (!is_dir($partDir) && !mkdir($partDir, 0775, true) && !is_dir($partDir)) exit('Gagal membuat folder bagian.');
    if (!move_uploaded_file($_FILES['file']['tmp_name'], "$partDir/$chunk")) exit('Gagal menyimpan bagian.');
    if ($chunk + 1 < $total) { header('Content-Type: application/json'); echo json_encode(['done' => false]); exit; }
}
$storedName = $base . '-' . ulid() . ($extension !== '' ? '.' . $extension : '');
$directory = __DIR__ . '/storage/files';
if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) exit('Folder files tidak dapat dibuat.');
$destination = $directory . '/' . $storedName;
$out = fopen($destination, 'wb');
if ($total > 1) {
    for ($i = 0; $i < $total; $i++) { $in = fopen("$partDir/$i", 'rb'); stream_copy_to_stream($in, $out); fclose($in); unlink("$partDir/$i"); }
    rmdir($partDir);
} else { $in = fopen($_FILES['file']['tmp_name'], 'rb'); stream_copy_to_stream($in, $out); fclose($in); }
fclose($out);
$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host = $_SERVER['HTTP_HOST'] ?? 'localhost';
$baseUrl = rtrim(getenv('APP_URL') ?: ($scheme . '://' . $host), '/');
$file = R::dispense('upload'); $file->original_name = $original; $file->stored_name = $storedName; $file->size = filesize($destination); $file->url = $baseUrl . '/files/' . rawurlencode($storedName); $file->created_at = date('c'); R::store($file);
header('Content-Type: application/json'); echo json_encode(['done' => true, 'url' => $file->url]);
function slugify(string $value): string {
    $value = trim($value);
    $value = function_exists('iconv') ? (string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value) : $value;
    $value = strtolower($value);
    $value = preg_replace('/[^a-z0-9]+/', '-', $value) ?? '';
    return trim($value, '-');
}
function ulid(): string { $s = strtoupper(str_pad(base_convert((string) floor(microtime(true)*1000), 10, 32), 10, '0', STR_PAD_LEFT)); for ($i=0;$i<16;$i++) $s .= '0123456789ABCDEFGHJKMNPQRSTVWXYZ'[random_int(0,31)]; return $s; }
