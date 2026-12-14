<?php
/* ============================================================================
   ARENA TOOLS  v1   —   بکاپ، خواندن کد، گرپ، لینت، بازرسی امنیت
   ----------------------------------------------------------------------------
   آپلود در public_html.  باز کن با ?t=TOKEN&a=…
     a=backup                       بکاپ کامل سایت (zip) در storage/backups
     a=read&path=FILE&from=1&to=200 خواندن فایل با شماره خط
     a=grep&pat=REGEX&path=FILE     جست‌وجو در یک فایل یا کل پروژه
     a=lint                         بررسی سینتکس همه فایل‌های PHP
     a=audit                        بازرسی امنیت و سرعت
   ============================================================================ */

declare(strict_types=1);

$TOKEN = 'aigR01kJ4s9Hi9L5';
$ROOT  = __DIR__;

function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

if (!isset($_GET['t']) || !hash_equals($TOKEN, (string)$_GET['t'])) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "forbidden\n";
    exit;
}

$isText = ($_GET['fmt'] ?? 'html') === 'text';
if ($isText) {
    header('Content-Type: text/plain; charset=utf-8');
} else {
    header('Content-Type: text/html; charset=utf-8');
    echo "<!doctype html><html lang=fa dir=rtl><head><meta charset=utf-8><title>arena-tools</title><style>
    body{font-family:Tahoma,sans-serif;font-size:13px;margin:20px;line-height:1.8;max-width:1250px}
    pre{background:#f6f8fa;border:1px solid #dde;padding:12px;overflow-x:auto;direction:ltr;text-align:left;
        font-family:Consolas,monospace;font-size:12.5px;white-space:pre-wrap;word-break:break-word;line-height:1.6}
    table{border-collapse:collapse;width:100%;margin:10px 0;font-size:12.5px}
    th,td{border:1px solid #d5dde8;padding:5px 9px;text-align:right}th{background:#eaf0f9}
    code{font-family:Consolas,monospace;background:#f0f3f8;padding:1px 5px;border-radius:3px;direction:ltr;display:inline-block}
    .ok{background:#e8f7ee;border-right:5px solid #2a9d4a;padding:9px 13px;margin:10px 0}
    .bad{background:#fdecec;border-right:5px solid #d33;padding:9px 13px;margin:10px 0}
    .warn{background:#fff7e6;border-right:5px solid #e0a028;padding:9px 13px;margin:10px 0}
    h3{color:#12325c;margin-top:22px}a{color:#0a58ca}
    </style></head><body>";
}

function out(string $s): void { echo $s; }
function safeRel(string $rel): ?string {
    $rel = ltrim($rel, '/');
    if ($rel === '' || strpos($rel, '..') !== false) return null;
    if (!preg_match('#^[A-Za-z0-9_\-./@ %+()\[\]]+$#u', $rel)) return null;
    return $rel;
}

$a = $_GET['a'] ?? '';

/* ============================== BACKUP ============================== */
if ($a === 'backup') {
    if (!class_exists('ZipArchive')) { out("<div class=bad>ZipArchive نیست</div>"); exit; }

    $skipDirs = ['.git', 'node_modules', 'vendor', 'cache', '_arena_backup', '.well-known', 'stats', 'awstats'];
    $bakDirRel = 'storage/backups';
    @mkdir($ROOT . '/' . $bakDirRel, 0755, true);
    $zipName = 'site-backup-' . date('Ymd-His') . '.zip';
    $zipPath = $ROOT . '/' . $bakDirRel . '/' . $zipName;

    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        out("<div class=bad>ساخت فایل zip ممکن نشد — مجوز پوشه storage/backups را چک کن</div></body></html>");
        exit;
    }

    $count = 0; $bytes = 0; $problems = [];
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($ROOT, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($it as $f) {
        $rel = ltrim(str_replace($ROOT, '', $f->getPathname()), '/');
        if ($rel === '') continue;
        /* skip backups dir itself and our tools */
        if (strpos($rel, $bakDirRel) === 0) continue;
        if (preg_match('#^(arena-tools|arena-import|arena-files|patch)#i', basename($rel))) continue;
        $parts = explode('/', $rel);
        $skip = false;
        foreach ($parts as $p) if (in_array(strtolower($p), $skipDirs, true)) { $skip = true; break; }
        if ($skip) continue;
        if ($f->isDir()) { $zip->addEmptyDir($rel); continue; }
        if (!$f->isReadable()) { $problems[] = "قابل خواندن نیست: $rel"; continue; }
        $zip->addFile($f->getPathname(), $rel);
        $bytes += $f->getSize();
        $count++;
    }
    $zip->close();

    $size = is_file($zipPath) ? filesize($zipPath) : 0;
    out("<div class=ok><b>✅ بکاپ کامل ساخته شد.</b><br>
      فایل: <code>" . h($bakDirRel . '/' . $zipName) . "</code><br>
      تعداد فایل: <b>" . number_format($count) . "</b> · حجم اصلی: <b>" . number_format($bytes) . "</b> بایت
      (" . round($bytes / 1048576, 2) . " MB) · حجم zip: <b>" . number_format($size) . "</b> بایت
      (" . round($size / 1048576, 2) . " MB)</div>");
    if ($problems) out("<div class=warn>" . count($problems) . " هشدار:<pre>" . h(implode("\n", array_slice($problems, 0, 20))) . "</pre></div>");
    out("<p>برای دانلود: <code>" . h($bakDirRel . '/' . $zipName) . "</code> — از File Manager دانلودش کن و جای امنی نگه دار.</p>");
    exit;
}

/* =============================== READ =============================== */
if ($a === 'read') {
    $rel = safeRel((string)($_GET['path'] ?? ''));
    if ($rel === null) { out("bad path\n"); exit; }
    $full = $ROOT . '/' . $rel;
    if (!is_file($full)) { out("not found: $rel\n"); exit; }
    $lines = file($full, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    $from = max(1, (int)($_GET['from'] ?? 1));
    $to   = min(count($lines), (int)($_GET['to'] ?? ($from + 300)));
    $size = filesize($full);
    $sha  = sha1_file($full);
    out("FILE: $rel | lines: " . count($lines) . " | size: $size | sha1: $sha\n");
    out(str_repeat('-', 100) . "\n");
    for ($i = $from; $i <= $to; $i++) {
        out(str_pad((string)$i, 5, ' ', STR_PAD_LEFT) . "| " . $lines[$i - 1] . "\n");
    }
    exit;
}

/* =============================== GREP =============================== */
if ($a === 'grep') {
    $pat = (string)($_GET['pat'] ?? '');
    if ($pat === '') { out("pat لازم است\n"); exit; }
    $re = '/' . str_replace('/', '\/', $pat) . '/i';
    $scope = (string)($_GET['path'] ?? '');
    $max = (int)($_GET['max'] ?? 120);
    $ctx = (int)($_GET['ctx'] ?? 0);

    $files = [];
    if ($scope !== '') {
        $rel = safeRel($scope);
        if ($rel === null) { out("bad path\n"); exit; }
        $full = $ROOT . '/' . $rel;
        if (is_file($full)) $files[] = $full;
        elseif (is_dir($full)) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($full, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) if ($f->isFile() && preg_match('/\.(php|js|css|html?|json|htaccess)$/i', $f->getFilename())) $files[] = $f->getPathname();
        }
    } else {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($ROOT, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if (!$f->isFile()) continue;
            $p = $f->getPathname();
            if (strpos($p, '/storage/backups/') !== false) continue;
            if (preg_match('/\.(php|js|css|html?|htaccess)$/i', $f->getFilename())) $files[] = $p;
        }
    }

    $hits = 0;
    foreach ($files as $fp) {
        $rel = ltrim(str_replace($ROOT, '', $fp), '/');
        if (strpos($fp, '.htaccess')) $rel = $rel;
        $lines = @file($fp, FILE_IGNORE_NEW_LINES) ?: [];
        $n = count($lines);
        for ($i = 0; $i < $n; $i++) {
            if (!preg_match($re, $lines[$i])) continue;
            out("── $rel:" . ($i + 1) . "\n");
            $s = max(0, $i - $ctx);
            $e = min($n - 1, $i + $ctx);
            for ($k = $s; $k <= $e; $k++) {
                $mark = ($k === $i) ? '>>' : '  ';
                out(sprintf("%s %5d| %s\n", $mark, $k + 1, $lines[$k]));
            }
            if ($ctx > 0) out("\n");
            if (++$hits >= $max) { out("\n... بریده شد ($max نتیجه)\n"); exit; }
        }
    }
    out("\n" . $hits . " نتیجه\n");
    exit;
}

/* =============================== LINT =============================== */
if ($a === 'lint') {
    if (!function_exists('exec')) { out("exec غیرفعال است\n"); exit; }
    $files = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($ROOT, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if (!$f->isFile() || !preg_match('/\.php$/i', $f->getFilename())) continue;
        $p = $f->getPathname();
        if (strpos($p, '/storage/backups/') !== false) continue;
        if (preg_match('#/(arena-tools|arena-import|arena-files)#', $p)) continue;
        $files[] = $p;
    }
    sort($files);
    $bad = 0;
    foreach ($files as $fp) {
        $rel = ltrim(str_replace($ROOT, '', $fp), '/');
        $o = trim((string)@shell_exec('php -l ' . escapeshellarg($fp) . ' 2>&1'));
        if (stripos($o, 'No syntax errors') === false) { $bad++; out("<div class=bad><b>$rel</b><pre>" . h($o) . "</pre></div>"); }
        else out("<div class=ok style='padding:3px 10px;margin:2px 0'>✓ " . h($rel) . "</div>");
    }
    out("<hr><b>" . count($files) . " فایل بررسی شد · " . $bad . " خطا</b>");
    exit;
}

/* =============================== AUDIT =============================== */
if ($a === 'audit') {
    out("<h3>۱) نسخه‌ها</h3><table>");
    out("<tr><th>PHP</th><td><code>" . PHP_VERSION . "</code></td></tr>");
    out("<tr><th>Server</th><td><code>" . h($_SERVER['SERVER_SOFTWARE'] ?? '?') . "</code></td></tr>");
    out("<tr><th>ZipArchive</th><td>" . (class_exists('ZipArchive') ? '✅' : '❌') . "</td></tr>");
    out("<tr><th>OPcache</th><td>" . (function_exists('opcache_get_status') ? ((opcache_get_status(false)['opcache_enabled'] ?? false) ? '✅ فعال' : '⚠️ خاموش') : '❌ نیست') . "</td></tr>");
    out("<tr><th>allow_url_fopen</th><td>" . (ini_get('allow_url_fopen') ? 'روشن' : 'خاموش') . "</td></tr>");
    out("<tr><th>display_errors</th><td>" . (ini_get('display_errors') ? '<span style=color:#c00>روشن (خطر لو رفتن مسیرها)</span>' : '✅ خاموش') . "</td></tr>");
    out("<tr><th>memory_limit</th><td>" . h((string)ini_get('memory_limit')) . "</td></tr>");
    out("<tr><th>max_execution_time</th><td>" . h((string)ini_get('max_execution_time')) . "s</td></tr>");
    out("</table>");

    out("<h3>۲) فایل‌های حساس — آیا از بیرون قابل دانلودند؟</h3><table><tr><th>فایل</th><th>وجود</th><th>وضعیت</th></tr>");
    foreach (['config.php', 'install.php', '.htaccess', 'data/demo_catalog.json', 'storage/.htaccess', 'includes/.htaccess', 'data/.htaccess'] as $f) {
        $p = $ROOT . '/' . $f;
        $ex = file_exists($p);
        $note = '';
        if ($ex) {
            if (in_array($f, ['config.php', 'install.php'], true)) $note = '<span style=color:#c00>باید محافظت شود</span>';
            else $note = 'موجود';
        } else $note = '—';
        out("<tr><td><code>$f</code></td><td>" . ($ex ? '✅' : '❌') . "</td><td>$note</td></tr>");
    }
    out("</table>");

    out("<h3>۳) محتوای .htaccess ها</h3>");
    foreach (['.htaccess', 'storage/.htaccess', 'includes/.htaccess', 'data/.htaccess'] as $f) {
        $p = $ROOT . '/' . $f;
        if (is_file($p)) out("<p><b>" . h($f) . "</b></p><pre>" . h((string)file_get_contents($p)) . "</pre>");
    }

    out("<h3>۴) مجوز فایل‌های حساس</h3><table><tr><th>مسیر</th><th>مجوز</th><th>ارزیابی</th></tr>");
    $checkPerm = function (string $rel) use ($ROOT) {
        $p = $ROOT . '/' . $rel;
        if (!file_exists($p)) { out("<tr><td><code>$rel</code></td><td>—</td><td>نیست</td></tr>"); return; }
        $perm = substr(sprintf('%o', fileperms($p)), -4);
        $eval = '';
        if (strpos($perm, '777') !== false || strpos($perm, '666') !== false) $eval = '<span style=color:#c00>خطرناک — باید 644/755 باشد</span>';
        elseif ($perm === '0644' || $perm === '0755' || $perm === '0640') $eval = '<span style=color:#2a9d4a>درست</span>';
        else $eval = 'قابل قبول';
        out("<tr><td><code>$rel</code></td><td><code>$perm</code></td><td>$eval</td></tr>");
    };
    $checkPerm('config.php');
    $checkPerm('uploads');
    $checkPerm('storage');
    $checkPerm('data');
    out("</table>");

    out("<h3>۵) فایل‌های PHP با مجوز نامناسب (۶۶۶ یا ۷۷۷)</h3>");
    $bad = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($ROOT, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if (!$f->isFile()) continue;
        $perm = substr(sprintf('%o', $f->getperms()), -4);
        if (in_array($perm, ['0666', '0777', '0775', '0664'], true)) {
            $bad[] = ltrim(str_replace($ROOT, '', $f->getPathname()), '/') . ' → ' . $perm;
        }
    }
    if ($bad) out("<pre>" . h(implode("\n", array_slice($bad, 0, 40))) . "</pre>");
    else out("<div class=ok>همه فایل‌ها مجوز درست دارند</div>");

    out("<h3>۶) حجم پوشه‌ها</h3><table><tr><th>پوشه</th><th>حجم</th><th>تعداد فایل</th></tr>");
    foreach (['', 'uploads', 'storage', 'assets', 'data', 'includes', 'storage/backups'] as $d) {
        $p = $d === '' ? $ROOT : $ROOT . '/' . $d;
        if (!is_dir($p)) continue;
        $s = 0; $c = 0;
        $ri = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($p, FilesystemIterator::SKIP_DOTS));
        foreach ($ri as $f) if ($f->isFile()) { $s += $f->getSize(); $c++; }
        out("<tr><td><code>" . h($d === '' ? '.' : $d) . "</code></td><td>" . number_format($s) . " B (" . round($s / 1048576, 2) . " MB)</td><td>" . number_format($c) . "</td></tr>");
        if ($d === '') break; /* only count root-level files, not recursive, to avoid double count */
    }
    out("</table>");

    out("<h3>۷) بکاپ‌های موجود</h3>");
    $bk = glob($ROOT . '/storage/backups/*.zip');
    if ($bk) {
        out("<table><tr><th>فایل</th><th>حجم</th><th>تاریخ</th></tr>");
        foreach ($bk as $b) out("<tr><td><code>" . h(basename($b)) . "</code></td><td>" . number_format(filesize($b)) . "</td><td>" . date('Y-m-d H:i', filemtime($b)) . "</td></tr>");
        out("</table>");
    } else out("<div class=warn>هیچ بکاپ zip موجود نیست — همین حالا یکی بگیر: <code>?a=backup</code></div>");

    exit;
}

/* =============================== INDEX =============================== */
out("<h3>ARENA TOOLS</h3><table>
<tr><th><a href='?t=$TOKEN&a=backup'>بکاپ کامل سایت</a></th><td>یک zip از تمام فایل‌ها در <code>storage/backups</code></td></tr>
<tr><th><a href='?t=$TOKEN&a=audit'>بازرسی امنیت و سرعت</a></th><td>مجوزها، htaccess، OPcache، حجم‌ها</td></tr>
<tr><th><a href='?t=$TOKEN&a=lint'>بررسی سینتکس PHP</a></th><td>php -l روی همه فایل‌ها</td></tr>
<tr><th>خواندن فایل</th><td><code>?t=…&a=read&path=assets/style.css&from=1&to=200</code></td></tr>
<tr><th>جست‌وجو</th><td><code>?t=…&a=grep&pat=product_card&ctx=3</code></td></tr>
</table>");
out("</body></html>");
