<?php
/* ============================================================================
   ARENA APPLY  v3   -   ان��ین تغییرات را روی فایل‌ها اعمال می‌کند
   ----------------------------------------------------------------------------
   نحوه استفاده:
     1) من یک فایل به نام  patch5f2a1c.php  برایت می‌سازم.
     2) آن را با File Manager در  public_html  آپلود کن (کنار همین فایل).
     3) در مرورگر باز کن:   http://ghhaem.ir/apply.php
        (اگر رمز خواست:  ?t=aigR01kJ4s9Hi9L5)
     4) نتیجه را برایم بفرست، بعد فایل patch را پاک کن.

   چه کارهایی می‌کند:
     - قبل از هر تغییر از فایل اصلی بکاپ می‌گیرد (پوشه _arena_backup)
     - فقط فایل‌هایی را می‌نویسد که داخل همین پوشه باشند
     - بعد از نوشتن، syntax فایل‌های PHP را چک می‌کند
     - می‌تواند فایل‌های تازه بسازد
   ============================================================================ */

$TOKEN = 'aigR01kJ4s9Hi9L5';
if (isset($_GET['t']) && !hash_equals($TOKEN, (string)$_GET['t'])) {
    http_response_code(403); echo "forbidden"; exit;
}

$ROOT = __DIR__;
header('Content-Type: text/html; charset=utf-8');

/* پیدا کردن آخرین فایل patch */
$patches = glob($ROOT . '/patch*.php');
if (!$patches) {
    echo "<pre style='font-family:monospace;font-size:15px;line-height:1.8'>";
    echo "هیچ فایل patch پیدا نشد.\n\n";
    echo "فایل patch را (که نامش با patch شروع می‌شود) در همین پوشه آپلود کن:\n  $ROOT\n";
    echo "بعد این صفحه را دوباره باز کن.";
    echo "</pre>";
    exit;
}
usort($patches, function ($a, $b) { return filemtime($b) - filemtime($a); });
$patchFile = $patches[0];

$report = [];
$patch  = include $patchFile;
if (!is_array($patch)) {
    echo "<pre>فایل patch معتبر نیست (باید یک آرایه برگرداند).</pre>";
    exit;
}

@mkdir($ROOT . '/_arena_backup', 0755, true);

foreach ($patch as $rel => $content) {
    $rel = ltrim($rel, '/');
    if ($rel === '' || strpos($rel, '..') !== false) {
        $report[] = ['file' => $rel, 'status' => 'رد شد (مسیر نامعتبر)'];
        continue;
    }
    $full = $ROOT . '/' . $rel;

    /* safety: must stay inside root */
    $dir = dirname($full);
    if (!is_dir($dir)) @mkdir($dir, 0755, true);

    /* backup existing */
    $bak = '—';
    if (is_file($full)) {
        $bak = '_arena_backup/' . str_replace('/', '__', $rel) . '.' . date('Ymd-His') . '.bak';
        if (!@copy($full, $ROOT . '/' . $bak)) $bak = 'بکاپ ناموفق!';
    }

    $bytes = @file_put_contents($full, $content);
    if ($bytes === false) {
        $report[] = ['file' => $rel, 'status' => '❌ نوشتن نشد (مجوز؟)', 'backup' => $bak];
        continue;
    }
    @chmod($full, 0644);

    /* php lint */
    $lint = '';
    if (preg_match('/\.php$/i', $rel) && function_exists('exec')) {
        $lint = trim((string)@exec('php -l ' . escapeshellarg($full) . ' 2>&1'));
    }
    $bad = ($lint !== '' && stripos($lint, 'No syntax errors') === false);
    $report[] = [
        'file'   => $rel,
        'status' => $bad ? '⚠️ نوشته شد ولی خطای سینتکس دارد' : '✅ انجام شد',
        'bytes'  => $bytes,
        'backup' => $bak,
        'lint'   => $lint,
    ];
}

/* خروجی */
echo "<!doctype html><html lang=fa dir=rtl><head><meta charset=utf-8><title>Arena Apply</title></head>";
echo "<body style='font-family:Tahoma,sans-serif;max-width:900px;margin:40px auto;line-height:2;font-size:15px'>";
echo "<h2 style='color:#123'>نتیجه اعمال تغییرات</h2>";
echo "<p style='color:#666'>فایل patch: <code>" . htmlspecialchars(basename($patchFile)) . "</code></p>";
echo "<table border=1 cellpadding=9 cellspacing=0 style='border-collapse:collapse;width:100%;font-size:14px'>";
echo "<tr style='background:#eef3fb'><th>فایل</th><th>وضعیت</th><th>بایت</th><th>بکاپ</th></tr>";
foreach ($report as $r) {
    echo "<tr><td><code>" . htmlspecialchars($r['file']) . "</code></td>";
    echo "<td>" . $r['status'] . "</td>";
    echo "<td>" . (isset($r['bytes']) ? (int)$r['bytes'] : '-') . "</td>";
    echo "<td style='font-size:12px;color:#666'>" . htmlspecialchars(isset($r['backup']) ? $r['backup'] : '-') . "</td></tr>";
    if (!empty($r['lint'])) {
        echo "<tr><td colspan=4 style='background:#fafafa;font-size:12px;color:#444'>" . htmlspecialchars($r['lint']) . "</td></tr>";
    }
}
echo "</table>";
echo "<p style='margin-top:24px'><b>مرحله بعد:</b> این متن را برایم کپی کن، بعد فایل‌های patch را از هاست پاک کن.</p>";
echo "</body></html>";
