<?php
/* ============================================================================
   ARENA FILES  v6   -   فایل‌مرورگر برای من + فرم اعمال تغییرات
   ----------------------------------------------------------------------------
   چرا این روش: هیچ فایلی بین ما آپلود/دانلود نمی‌شود.
     • من فایل‌های پروژه را از همین صفحه می‌خوانم (ابزار خواندن وب من
       سایت تو را می‌خواند).
     • برای نوشتن، من کد نهایی را در چت می‌فرستم، تو آن را در فرم پیست
       می‌کنی و Submit می‌زنی. فایل قبلی خودکار بکاپ می‌شود.

   نصب: آپلود در public_html، بعد باز کن:
         http://ghhaem.ir/arena-files.php?t=aigR01kJ4s9Hi9L5
   ============================================================================ */

$TOKEN    = 'aigR01kJ4s9Hi9L5';
$MAX_FILE = 300 * 1024;
$ROOT     = __DIR__;

$SKIP_DIRS = [
  '.git','node_modules','vendor','cache','_arena_backup','.well-known','tmp','logs',
  'log','.cache','.trash','trash','backup','backups','.quarantine','cgi-bin','.cpanel',
  'stats','awstats','.composer','.vscode','.idea',
];
$SKIP_EXT = [
  'zip','rar','7z','tar','gz','bz2','xz','jpg','jpeg','png','gif','webp','bmp','ico',
  'mp3','mp4','m4a','avi','mov','wmv','pdf','doc','docx','xls','xlsx','ppt','pptx',
  'exe','dll','so','ttf','woff','woff2','eot','otf','sql','log','iso','bin','dat',
  'db','sqlite','lock','map',
];

function h($s) { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }

if (!isset($_GET['t']) || !hash_equals($TOKEN, (string)$_GET['t'])) {
    http_response_code(403);
    header('Content-Type: text/html; charset=utf-8');
    echo "<h3>forbidden</h3><p>token لازم است: <code>?t=YOUR_TOKEN</code></p>";
    exit;
}

header('Content-Type: text/html; charset=utf-8');
$t   = urlencode($TOKEN);
$sub = isset($_GET['dir']) ? trim((string)$_GET['dir'], '/') : '';

/* ============================ SHOW A FILE ============================ */
if (isset($_GET['f'])) {
    $rel = ltrim((string)$_GET['f'], '/');
    if ($rel === '' || strpos($rel, '..') !== false) { echo "<p>bad path</p>"; exit; }
    $full = $ROOT . '/' . $rel;
    if (!is_file($full)) { echo "<p>not found: " . h($rel) . "</p>"; exit; }
    $c = @file_get_contents($full);
    if ($c === false) { echo "<p>unreadable</p>"; exit; }

    echo "<!doctype html><html><head><meta charset=utf-8><title>" . h($rel) . "</title>";
    echo "<style>body{font-family:Consolas,monospace;font-size:13px;margin:20px}";
    echo "pre{background:#f6f8fa;border:1px solid #ddd;padding:12px;overflow-x:auto;white-space:pre-wrap;word-break:break-all}";
    echo ".meta{color:#666;margin-bottom:10px}</style></head><body>";
    echo "<div class=meta>FILE: <b>" . h($rel) . "</b> | size: " . strlen($c) . " bytes | sha1: " . sha1($c) . "</div>";
    echo "<h4>base64 (decode this):</h4><pre>" . chunk_split(base64_encode($c), 76, "\n") . "</pre>";
    echo "<h4>plain text preview:</h4><pre>" . h(substr($c, 0, 120000)) . "</pre>";
    echo "</body></html>";
    exit;
}

/* ============================ SAVE A FILE ============================ */
$saved = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['op']) && $_POST['op'] === 'write') {
    $rel = ltrim((string)($_POST['path'] ?? ''), '/');
    $new = (string)($_POST['content'] ?? '');
    if ($rel === '' || strpos($rel, '..') !== false) {
        $saved = ['ok' => false, 'msg' => 'مسیر نامعتبر'];
    } else {
        $full = $ROOT . '/' . $rel;
        $dir  = dirname($full);
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        $bak = '—';
        if (is_file($full)) {
            @mkdir($ROOT . '/_arena_backup', 0755, true);
            $bak = '_arena_backup/' . str_replace('/', '__', $rel) . '.' . date('Ymd-His') . '.bak';
            if (!@copy($full, $ROOT . '/' . $bak)) $bak = '❌ بکاپ نشد';
        }
        $w = @file_put_contents($full, $new);
        if ($w === false) {
            $saved = ['ok' => false, 'msg' => 'نوشتن نشد (مجوز فایل؟)'];
        } else {
            @chmod($full, 0644);
            $lint = '';
            if (preg_match('/\.php$/i', $rel) && function_exists('exec')) {
                $lint = trim((string)@exec('php -l ' . escapeshellarg($full) . ' 2>&1'));
            }
            $bad = ($lint !== '' && stripos($lint, 'No syntax errors') === false);
            $saved = ['ok' => !$bad, 'msg' => ($bad ? '⚠️ نوشته شد ولی خطای سینتکس دارد' : '✅ ذخیره شد'),
                      'path' => $rel, 'bytes' => $w, 'backup' => $bak, 'lint' => $lint];
        }
    }
}

/* ============================ LISTING ============================ */
$base = $sub === '' ? $ROOT : $ROOT . '/' . $sub;

echo "<!doctype html><html><head><meta charset=utf-8><title>arena-files</title>";
echo "<style>body{font-family:Consolas,monospace;font-size:14px;margin:24px;line-height:1.7;max-width:1100px}";
echo "a{text-decoration:none;color:#0a58ca}td{padding:2px 16px 2px 0}.d{color:#0a58ca;font-weight:bold}";
echo ".ok{background:#e7f7ec;border-right:5px solid #2a9d4a;padding:10px 14px;margin:14px 0}";
echo ".bad{background:#fdecec;border-right:5px solid #d33;padding:10px 14px;margin:14px 0}";
echo "form{margin-top:26px;border-top:2px solid #ccc;padding-top:18px}";
echo "textarea{width:100%;height:320px;font-family:Consolas,monospace;font-size:13px;direction:ltr}";
echo "input[type=text]{width:100%;font-family:Consolas,monospace;direction:ltr;padding:6px}";
echo "button{padding:9px 22px;font-size:15px;cursor:pointer;background:#0a58ca;color:#fff;border:0;border-radius:5px}";
echo "</style></head><body>";

echo "<h3>ARENA FILES — /" . h($sub === '' ? '.' : $sub) . "</h3>";
echo "<p style='color:#666'>PHP " . PHP_VERSION . " &middot; root: " . h($ROOT) . "</p>";

if ($saved) {
    echo "<div class='" . ($saved['ok'] ? 'ok' : 'bad') . "'>";
    echo "<b>" . $saved['msg'] . "</b><br>";
    if (!empty($saved['path'])) echo "file: <code>" . h($saved['path']) . "</code> &middot; {$saved['bytes']} bytes &middot; backup: <code>" . h($saved['backup']) . "</code><br>";
    if (!empty($saved['lint'])) echo "<code>" . h($saved['lint']) . "</code>";
    echo "</div>";
}

if (is_dir($base)) {
    if ($sub !== '') {
        $up = dirname($sub); if ($up === '.') $up = '';
        echo "<p><a href=\"?t=$t&dir=" . urlencode($up) . "\">../</a></p>";
    }
    $dirs = $files = [];
    foreach (scandir($base) as $f) {
        if ($f === '.' || $f === '..') continue;
        if (preg_match('#^(arena-files|snapshot|apply|patch[0-9a-z]*)#i', $f)) continue;
        $p = $base . '/' . $f;
        if (is_dir($p)) {
            if (!in_array(strtolower($f), $SKIP_DIRS, true)) $dirs[] = $f;
            continue;
        }
        $ext = strtolower(pathinfo($f, PATHINFO_EXTENSION));
        if (in_array($ext, $SKIP_EXT, true)) continue;
        $files[] = [$f, filesize($p)];
    }
    echo "<table>";
    foreach ($dirs as $dn) {
        echo "<tr><td class=d>[DIR]</td><td><a class=d href=\"?t=$t&dir=" . urlencode(($sub === '' ? '' : $sub . '/') . $dn) . "\">" . h($dn) . "/</a></td><td></td></tr>";
    }
    foreach ($files as $it) {
        $rel = ($sub === '' ? '' : $sub . '/') . $it[0];
        echo "<tr><td></td><td><a href=\"?t=$t&f=" . urlencode($rel) . "\">" . h($it[0]) . "</a></td><td>" . $it[1] . " B</td></tr>";
    }
    echo "</table>";
} else {
    echo "<p class='bad'>پوشه نیست: " . h($sub) . "</p>";
}

/* ---------------------------- write form ---------------------------- */
echo "<form method=post>";
echo "<input type=hidden name=op value=write>";
echo "<h3 style='margin-bottom:6px'>اعمال تغییر (برای من: کد را اینجا پیست کن)</h3>";
echo "<p style='color:#666;margin-top:0'>مسیر فایل نسبت به public_html — مثال: <code>includes/header.php</code></p>";
echo "<p>path: <input type=text name=path placeholder='includes/header.php' value=\"" . h($_GET['path'] ?? '') . "\"></p>";
echo "<p>content:</p><textarea name=content placeholder='کد کامل فایل جدید را اینجا پیست کن'></textarea>";
echo "<p><button type=submit>ذخیره کن (بکاپ خودکار)</button></p>";
echo "</form>";

echo "</body></html>";
