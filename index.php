<?php
declare(strict_types=1);

require_once __DIR__ . '/vendor/autoload.php';

use RedBeanPHP\R;

session_set_cookie_params([
    'lifetime' => 63072000,
    'path' => '/',
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();

$filePath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (is_string($filePath) && preg_match('#^/files/([^/]+)$#', $filePath, $match)) {
    $storedName = basename(rawurldecode($match[1]));
    $downloadPath = __DIR__ . '/storage/files/' . $storedName;
    if (!is_file($downloadPath)) {
        http_response_code(404);
        exit('File tidak ditemukan.');
    }
    header('Content-Type: ' . (mime_content_type($downloadPath) ?: 'application/octet-stream'));
    header('Content-Length: ' . filesize($downloadPath));
    header('Content-Disposition: attachment; filename="' . addcslashes($storedName, '\\"') . '"');
    readfile($downloadPath);
    exit;
}

if (($_SERVER['REQUEST_URI'] ?? '/') === '/doraemon') {
    $_SESSION['authenticated'] = true;
    $_SESSION['login_at'] = time();
    session_regenerate_id(true);
    header('Location: /');
    exit;
}

if (empty($_SESSION['authenticated'])) {
    http_response_code(200);
    exit;
}

// SQLite cannot create its database file when the parent directory is missing.
$storage = __DIR__ . '/storage';
if (!is_dir($storage) && !mkdir($storage, 0775, true) && !is_dir($storage)) {
    http_response_code(500);
    exit('Folder storage tidak dapat dibuat. Periksa permission hosting.');
}

// Configure these values in production via environment variables.
R::setup(
    getenv('DB_DSN') ?: 'sqlite:' . $storage . '/app.sqlite',
    getenv('DB_USER') ?: null,
    getenv('DB_PASSWORD') ?: null
);
R::freeze(false);

$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host = $_SERVER['HTTP_HOST'] ?? 'localhost';
$baseUrl = rtrim(getenv('APP_URL') ?: ($scheme . '://' . $host), '/');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['file'])) {
    require __DIR__ . '/upload.php';
    exit;
}

$files = R::findAll('upload', ' ORDER BY created_at DESC');
?>
<!doctype html>
<html lang="id">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Beranda</title></head>
<body>
<h1>Beranda</h1>
<form id="upload-form" action="/" method="post" enctype="multipart/form-data">
  <input id="file-input" type="file" name="file" required>
  <button id="upload-button" type="submit">Upload file</button>
  <progress id="upload-progress" value="0" max="100" hidden></progress>
  <span id="upload-status"></span>
</form>
<script>
const form = document.getElementById('upload-form');
const input = document.getElementById('file-input');
const button = document.getElementById('upload-button');
const progress = document.getElementById('upload-progress');
const status = document.getElementById('upload-status');
form.addEventListener('submit', async (event) => {
  event.preventDefault();
  const file = input.files[0];
  if (!file) return;
  // Keep each request below common hosting limits (upload_max_filesize/post_max_size).
  const chunkSize = 512 * 1024;
  const total = Math.ceil(file.size / chunkSize);
  const uploadId = (crypto.randomUUID ? crypto.randomUUID() : Date.now().toString(36));
  button.disabled = true; input.disabled = true; progress.hidden = false;
  try {
    for (let chunk = 0; chunk < total; chunk++) {
      const start = chunk * chunkSize;
      const end = Math.min(file.size, start + chunkSize);
      const data = new FormData();
      data.append('file', file.slice(start, end), file.name);
      data.append('upload_id', uploadId);
      data.append('chunk', chunk);
      data.append('total', total);
      data.append('original_name', file.name);
      await sendChunk(data, chunk, total, start, file.size);
    }
    status.textContent = ' Upload selesai.';
    location.reload();
  } catch (error) {
    status.textContent = ' Gagal: ' + error.message;
    button.disabled = false; input.disabled = false;
  }
});

function sendChunk(data, chunk, total, start, fileSize) {
  return new Promise((resolve, reject) => {
    const xhr = new XMLHttpRequest();
    xhr.open('POST', '/', true);
    xhr.withCredentials = true;
    xhr.upload.onprogress = (event) => {
      if (!event.lengthComputable) return;
      const uploaded = start + event.loaded;
      progress.value = Math.min(100, Math.round((uploaded / fileSize) * 100));
      status.textContent = ` ${progress.value}% (bagian ${chunk + 1}/${total})`;
    };
    xhr.onload = () => {
      if (xhr.status >= 200 && xhr.status < 300) resolve(xhr.responseText);
      else reject(new Error(xhr.responseText || `HTTP ${xhr.status}`));
    };
    xhr.onerror = () => reject(new Error('Koneksi upload terputus.'));
    xhr.send(data);
  });
}
</script>
<ul>
<?php foreach ($files as $file): ?>
  <?php $downloadUrl = preg_match('#^https?://#i', (string) $file->url) ? (string) $file->url : $baseUrl . '/' . ltrim((string) $file->url, '/'); ?>
  <li><a href="<?= htmlspecialchars($downloadUrl, ENT_QUOTES) ?>" download><?= htmlspecialchars($file->original_name, ENT_QUOTES) ?></a>
  <button type="button" onclick="navigator.clipboard.writeText(<?= htmlspecialchars(json_encode($downloadUrl, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP), ENT_QUOTES) ?>)">Copy link</button></li>
<?php endforeach; ?>
</ul>
</body>
</html>
