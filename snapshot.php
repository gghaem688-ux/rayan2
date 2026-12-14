<?php
/* ============================================================================
   ARENA SNAPSHOT  (فقط خواندن)   v4
   ----------------------------------------------------------------------------
   یک فایل JSON می‌سازد که تمام فایل‌های متنی پروژه را (به صورت base64)
   در خود دارد. من آن را می‌خوانم، تغییر می‌دهم، و patch می‌فرستم.

   نحوه استفاده:
     1) آپلود در public_html
     2) باز کردن:  snapshot.php?t=aigR01kJ4s9Hi9L5
        برای یک زیرپوشه:  snapshot.php?t=aigR01kJ4s9Hi9L5&dir=wp-content/themes
     3) فایل دانلود می‌شود (site-snapshot.json). آن را برایم آپلود کن.
     4) بعد از کار، این فایل را از هاست پاک کن.
   ============================================================================ */

$TOKEN    = 'aigR01kJ4s9Hi9L5';     // بعد از پایان کار این فایل را پاک کن
$MAX_FILE = 400 * 1024;             // هر فایل حداکثر 400KB
$MAX_ALL  = 2.5 * 1024 * 1024;      // کل حجم محتوا حداکثر 2.5MB
$MAX_N    = 3000;                   // حداکثر تعداد فایل

$ROOT = __DIR__;

$SKIP_DIRS = [
  '.git','node_modules','vendor','cache','_arena_backup','.well-known','tmp','logs',
  'log','.cache','.trash','trash','backup','backups','.quarantine','cgi-bin','.cpanel',
  '.htpasswd','stats','awstats','.composer','.npm','.vscode','.idea',
];
$SKIP_EXT = [
  'zip','rar','7z','tar','gz','bz2','xz','jpg','jpeg','png','gif','webp','bmp','ico',
  'svgz','mp3','mp4','m4a','avi','mov','wmv','pdf','doc','docx','xls','xlsx','ppt',
  'pptx','exe','dll','so','ttf','woff','woff2','eot','otf','sql','log','iso','bin',
  'dat','db','sqlite','lock','map','min.js.min',
];

if (!isset($_GET['t']) || !hash_equals($TOKEN, (string)$_GET['t'])) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "forbidden — token لازم است:  ?t=YOUR_TOKEN\n";
    exit;
}

$sub  = isset($_GET['dir']) ? trim((string)$_GET['dir'], '/') : '';
$base = $sub === '' ? $ROOT : $ROOT . '/' . $sub;
if (!is_dir($base)) {
    header('Content-Type: text/plain; charset=utf-8');
    echo "not a directory: " . $sub . "\n";
    exit;
}

$files    = [];
$skipped  = [];
$total    = 0;

$it = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::SELF_FIRST
);

foreach ($it as $f) {
    $rel = ltrim(str_replace($base, '', $f->getPathname()), '/');
    if ($rel === '') continue;

    /* skip our own files */
    if (preg_match('#^(snapshot|apply|patch[0-9a-z]*|_arena)#i', basename($rel))) continue;

    /* skip excluded directories */
    $parts = explode('/', $rel);
    $hit = false;
    foreach ($parts as $p) {
        if (in_array(strtolower($p), $SKIP_DIRS, true)) { $hit = true; break; }
    }
    if ($hit) continue;

    if ($f->isDir()) continue;

    /* skip binary extensions */
    $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
    if (in_array($ext, $SKIP_EXT, true)) { $skipped['ext:' . $ext] = ($skipped['ext:' . $ext] ?? 0) + 1; continue; }

    $size = $f->getSize();
    if ($size > $MAX_FILE)  { $skipped['too-big'] = ($skipped['too-big'] ?? 0) + 1; continue; }
    if ($total + $size > $MAX_ALL) { $skipped['quota-hit'] = ($skipped['quota-hit'] ?? 0) + 1; continue; }
    if (count($files) >= $MAX_N) { $skipped['count-hit'] = ($skipped['count-hit'] ?? 0) + 1; continue; }

    $c = @file_get_contents($f->getPathname());
    if ($c === false) { $skipped['unreadable'] = ($skipped['unreadable'] ?? 0) + 1; continue; }

    /* binary sniff */
    if (strpos($c, "\0") !== false) { $skipped['binary'] = ($skipped['binary'] ?? 0) + 1; continue; }

    $total += strlen($c);
    $files[$rel] = base64_encode($c);
}

$payload = [
    'ok'          => true,
    'generated'   => date('c'),
    'php'         => PHP_VERSION,
    'web_root'    => $ROOT,
    'scanned_dir' => ($sub === '' ? '.' : $sub),
    'file_count'  => count($files),
    'total_bytes' => $total,
    'skipped'     => $skipped,
    'files'       => $files,
];

header('Content-Type: application/json; charset=utf-8');
header('Content-Disposition: attachment; filename="site-snapshot.json"');
echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
