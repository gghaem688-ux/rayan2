<?php
declare(strict_types=1);
$environmentError = '';
if (PHP_VERSION_ID < 80300) $environmentError = 'برای نصب فروشگاه در حال حاضر PHP 8.3 یا جدیدتر لازم است؛ PHP 8.4 یا جدیدتر توصیه می‌شود. در cPanel نسخه را بالا ببرید یا از پشتیبانی هاست بپرسید.';
elseif (!extension_loaded('pdo_mysql')) $environmentError = 'افزونه PDO MySQL فعال نیست. از پشتیبانی هاست بخواهید آن را فعال کند.';
elseif (!extension_loaded('fileinfo')) $environmentError = 'افزونه Fileinfo برای بررسی امن تصویرها فعال نیست. از پشتیبانی هاست بخواهید آن را فعال کند.';
session_name('sm_php_installer');
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
if (is_file(__DIR__ . '/config.php') || is_file(__DIR__ . '/storage/install.lock')) {
    http_response_code(403);
    ?><!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>نصب انجام شده</title><body style="font-family:Tahoma,sans-serif;background:#f4f7f3;padding:28px"><main style="max-width:650px;margin:8vh auto;background:#fff;border-radius:18px;padding:28px;line-height:2"><h1>نصب قبلاً انجام شده</h1><p>برای امنیت، فایل <code>install.php</code> را از هاست حذف کنید. اگر قصد نصب دوباره دارید، ابتدا از اطلاعات نسخهٔ فعلی پشتیبان بگیرید و از پشتیبانی کمک بخواهید.</p></main></body></html><?php
    exit;
}
if (empty($_SESSION['install_csrf'])) $_SESSION['install_csrf'] = bin2hex(random_bytes(32));
$error = '';
$done = false;
$defaults = ['host'=>'localhost','db'=>'','db_user'=>'','admin_name'=>'مدیر اصلی','admin_phone'=>'','store_name'=>'رایان مارکت','site_url'=>'https://ghhaem.ir'];
$values = $defaults;

function i_h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function i_schema(PDO $pdo): void {
    $sql = [
"CREATE TABLE IF NOT EXISTS sm_users (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 phone VARCHAR(20) NOT NULL UNIQUE,
 name VARCHAR(120) NOT NULL,
 password_hash VARCHAR(255) NOT NULL,
 role VARCHAR(30) NOT NULL DEFAULT 'CUSTOMER',
 active TINYINT(1) NOT NULL DEFAULT 1,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 KEY idx_user_role (role)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
"CREATE TABLE IF NOT EXISTS sm_categories (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 name VARCHAR(140) NOT NULL,
 slug VARCHAR(190) NOT NULL UNIQUE,
 icon VARCHAR(32) NULL,
 image VARCHAR(512) NULL,
 parent_id BIGINT UNSIGNED NULL,
 sort_order INT NOT NULL DEFAULT 0,
 active TINYINT(1) NOT NULL DEFAULT 1,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 KEY idx_category_parent (parent_id),
 CONSTRAINT fk_sm_category_parent FOREIGN KEY (parent_id) REFERENCES sm_categories(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
"CREATE TABLE IF NOT EXISTS sm_products (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 name VARCHAR(190) NOT NULL,
 slug VARCHAR(190) NOT NULL UNIQUE,
 description TEXT NULL,
 sku VARCHAR(80) NULL DEFAULT NULL UNIQUE,
 unit VARCHAR(40) NULL DEFAULT NULL,
 price BIGINT NULL DEFAULT NULL,
 old_price BIGINT NULL,
 max_per_order INT NULL,
 max_per_customer INT NULL,
 customer_limit_start DATETIME NULL,
 customer_limit_end DATETIME NULL,
 stock INT NULL DEFAULT NULL,
 low_stock INT NOT NULL DEFAULT 5,
 image VARCHAR(512) NULL,
 category_id BIGINT UNSIGNED NULL,
 brand VARCHAR(120) NULL,
 source_id VARCHAR(40) NULL DEFAULT NULL,
 source_category VARCHAR(140) NULL DEFAULT NULL,
 source_current_price_raw BIGINT NULL DEFAULT NULL,
 source_old_price_raw BIGINT NULL DEFAULT NULL,
 source_price_display VARCHAR(160) NULL DEFAULT NULL,
 source_price_unit_status VARCHAR(80) NULL DEFAULT NULL,
 source_price_unit VARCHAR(20) NULL DEFAULT NULL,
 source_discount_percent INT NULL DEFAULT NULL,
 source_listing_note VARCHAR(180) NULL DEFAULT NULL,
 source_url VARCHAR(512) NULL DEFAULT NULL,
 source_image_url VARCHAR(512) NULL DEFAULT NULL,
 source_listing_name VARCHAR(190) NULL DEFAULT NULL,
 source_listing_page INT NULL DEFAULT NULL,
 source_listing_position INT NULL DEFAULT NULL,
 active TINYINT(1) NOT NULL DEFAULT 1,
 featured TINYINT(1) NOT NULL DEFAULT 0,
 bestseller TINYINT(1) NOT NULL DEFAULT 0,
 is_new TINYINT(1) NOT NULL DEFAULT 0,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 KEY idx_product_category (category_id),
 KEY idx_product_active (active),
 KEY idx_product_name (name),
 UNIQUE KEY uq_sm_products_source_id (source_id),
 CONSTRAINT fk_sm_product_category FOREIGN KEY (category_id) REFERENCES sm_categories(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
"CREATE TABLE IF NOT EXISTS sm_orders (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 code VARCHAR(32) NOT NULL UNIQUE,
 user_id BIGINT UNSIGNED NULL,
 customer_name VARCHAR(140) NOT NULL,
 phone VARCHAR(20) NULL,
 address TEXT NULL,
 city VARCHAR(120) NULL,
 notes TEXT NULL,
 delivery_type VARCHAR(20) NOT NULL DEFAULT 'HOME',
 payment_method VARCHAR(20) NOT NULL DEFAULT 'CASH',
 status VARCHAR(30) NOT NULL DEFAULT 'PLACED',
 subtotal BIGINT NOT NULL DEFAULT 0,
 delivery_fee BIGINT NOT NULL DEFAULT 0,
 discount BIGINT NOT NULL DEFAULT 0,
 total BIGINT NOT NULL DEFAULT 0,
 paid_amount BIGINT NOT NULL DEFAULT 0,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 KEY idx_order_phone (phone),
 KEY idx_order_status (status),
 KEY idx_order_date (created_at),
 KEY idx_order_user (user_id),
 CONSTRAINT fk_sm_order_user FOREIGN KEY (user_id) REFERENCES sm_users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
"CREATE TABLE IF NOT EXISTS sm_order_items (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 order_id BIGINT UNSIGNED NOT NULL,
 product_id BIGINT UNSIGNED NULL,
 product_name VARCHAR(190) NOT NULL,
 unit_price BIGINT NOT NULL,
 qty INT NOT NULL,
 line_total BIGINT NOT NULL,
 KEY idx_order_item_order (order_id),
 KEY idx_order_item_product (product_id),
 CONSTRAINT fk_sm_item_order FOREIGN KEY (order_id) REFERENCES sm_orders(id) ON DELETE CASCADE,
 CONSTRAINT fk_sm_item_product FOREIGN KEY (product_id) REFERENCES sm_products(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
"CREATE TABLE IF NOT EXISTS sm_inventory_movements (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 product_id BIGINT UNSIGNED NOT NULL,
 delta INT NOT NULL,
 reason VARCHAR(80) NOT NULL,
 ref_type VARCHAR(40) NULL,
 ref_id BIGINT UNSIGNED NULL,
 user_id BIGINT UNSIGNED NULL,
 note VARCHAR(500) NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 KEY idx_movement_product (product_id),
 KEY idx_movement_date (created_at),
 CONSTRAINT fk_sm_movement_product FOREIGN KEY (product_id) REFERENCES sm_products(id) ON DELETE CASCADE,
 CONSTRAINT fk_sm_movement_user FOREIGN KEY (user_id) REFERENCES sm_users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
"CREATE TABLE IF NOT EXISTS sm_activity_logs (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 user_id BIGINT UNSIGNED NULL,
 action VARCHAR(100) NOT NULL,
 entity VARCHAR(80) NOT NULL,
 entity_id VARCHAR(80) NULL,
 details TEXT NULL,
 ip_hash CHAR(64) NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 KEY idx_activity_date (created_at),
 CONSTRAINT fk_sm_activity_user FOREIGN KEY (user_id) REFERENCES sm_users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
"CREATE TABLE IF NOT EXISTS sm_settings (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 setting_key VARCHAR(100) NOT NULL UNIQUE,
 setting_value TEXT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
"CREATE TABLE IF NOT EXISTS sm_login_attempts (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 ip_hash CHAR(64) NOT NULL,
 phone_hash CHAR(64) NOT NULL,
 attempted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 KEY idx_login_ip_time (ip_hash, attempted_at),
 KEY idx_login_phone_time (phone_hash, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
"CREATE TABLE IF NOT EXISTS sm_api_limits (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 bucket VARCHAR(40) NOT NULL,
 key_hash CHAR(64) NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 KEY idx_api_rate (bucket,key_hash,created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ];
    foreach ($sql as $query) $pdo->exec($query);
}
function i_import_demo(PDO $pdo): int {
    $file = __DIR__ . '/data/demo_catalog.json';
    if (!is_file($file)) return 0;
    $data = json_decode((string)file_get_contents($file), true);
    if (!is_array($data) || !empty($pdo->query('SELECT COUNT(*) FROM sm_products')->fetchColumn())) return 0;
    $insertCat = $pdo->prepare('INSERT INTO sm_categories(name,slug,icon,image,parent_id,sort_order,active) VALUES(?,?,?,?,?,?,0)');
    $catIds = [];
    $pending = $data['categories'] ?? [];
    foreach ($pending as $cat) {
        if (!empty($cat['parent_slug'])) continue;
        $insertCat->execute([$cat['name'],$cat['slug'],$cat['icon'] ?: null,$cat['image'] ?: null,null,(int)$cat['sortOrder']]);
        $catIds[$cat['slug']] = (int)$pdo->lastInsertId();
    }
    foreach ($pending as $cat) {
        if (empty($cat['parent_slug'])) continue;
        $parent = $catIds[$cat['parent_slug']] ?? null;
        $insertCat->execute([$cat['name'],$cat['slug'],$cat['icon'] ?: null,$cat['image'] ?: null,$parent,(int)$cat['sortOrder']]);
        $catIds[$cat['slug']] = (int)$pdo->lastInsertId();
    }
    $insert = $pdo->prepare('INSERT INTO sm_products(name,slug,description,sku,unit,price,old_price,max_per_order,max_per_customer,stock,low_stock,image,category_id,brand,active,featured,bestseller,is_new) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,0,?,?,?)');
    $count = 0;
    foreach (($data['products'] ?? []) as $p) {
        $insert->execute([
            $p['name'], $p['slug'], $p['description'], $p['sku'], $p['unit'], (int)$p['price'], $p['oldPrice'] ?: null,
            $p['maxPerOrder'] ?: null, $p['maxPerCustomer'] ?: null, (int)$p['stock'], (int)$p['lowStock'],
            $p['image'] ?: null, $catIds[$p['category_slug'] ?? ''] ?? null, $p['brand'] ?: null,
            (int)$p['featured'], (int)$p['bestseller'], (int)$p['isNew'],
        ]);
        $count++;
    }
    return $count;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $environmentError === '') {
    $values = array_merge($defaults, [
        'host'=>trim((string)($_POST['host'] ?? '')),
        'db'=>trim((string)($_POST['db'] ?? '')),
        'db_user'=>trim((string)($_POST['db_user'] ?? '')),
        'admin_name'=>trim((string)($_POST['admin_name'] ?? '')),
        'admin_phone'=>trim((string)($_POST['admin_phone'] ?? '')),
        'store_name'=>trim((string)($_POST['store_name'] ?? '')),
        'site_url'=>rtrim(trim((string)($_POST['site_url'] ?? '')), '/'),
    ]);
    try {
        if (!hash_equals((string)$_SESSION['install_csrf'], (string)($_POST['csrf'] ?? ''))) throw new RuntimeException('صفحه منقضی شده است. آن را تازه کنید و دوباره تلاش کنید.');
        $dbPass = (string)($_POST['db_pass'] ?? '');
        $adminPass = (string)($_POST['admin_pass'] ?? '');
        $phone = preg_replace('/\D+/', '', strtr($values['admin_phone'], ['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9']));
        if (!$values['host'] || !$values['db'] || !$values['db_user'] || !$values['admin_name'] || !$values['store_name']) throw new RuntimeException('همهٔ خانه‌های ضروری را کامل کنید.');
        if (!preg_match('/^[A-Za-z0-9._:-]{1,255}$/', $values['host'])) throw new RuntimeException('نام میزبان پایگاه داده معتبر نیست.');
        if (!preg_match('/^[A-Za-z0-9_$-]{1,64}$/', $values['db']) || !preg_match('/^[A-Za-z0-9_$-]{1,64}$/', $values['db_user'])) throw new RuntimeException('نام پایگاه داده یا کاربر معتبر نیست.');
        if (!preg_match('/^09\d{9}$/', $phone)) throw new RuntimeException('شمارهٔ مدیر باید ۱۱ رقم و با ۰۹ شروع شود.');
        if (strlen($adminPass) < 12) throw new RuntimeException('رمز مدیر باید دست‌کم ۱۲ نویسه داشته باشد.');
        if (strlen($dbPass) < 1) throw new RuntimeException('رمز پایگاه داده را وارد کنید.');
        if (!preg_match('#^https://#i', $values['site_url'])) throw new RuntimeException('نشانی فروشگاه باید با https:// آغاز شود.');
        $dsn = 'mysql:host=' . $values['host'] . ';dbname=' . $values['db'] . ';charset=utf8mb4';
        $pdo = new PDO($dsn, $values['db_user'], $dbPass, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
        $pdo->exec("SET time_zone = '+03:30'");
        i_schema($pdo);
        $defaultsSettings = [
            'store_name'=>$values['store_name'],
            'store_phone'=>'',
            'store_address'=>'',
            'delivery_fee'=>'30000',
            'free_delivery_above'=>'500000',
            'min_order'=>'100000',
            'delivery_enabled'=>'1',
            'store_open'=>'1',
            'hero_title'=>'خرید روزانه، ساده و مطمئن',
            'hero_text'=>'محصولات مورد نیازتان را انتخاب کنید و پرداخت را هنگام تحویل انجام دهید.',
        ];
        $set = $pdo->prepare('INSERT INTO sm_settings(setting_key,setting_value) VALUES(?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)');
        foreach ($defaultsSettings as $k=>$v) $set->execute([$k,$v]);
        $hash = password_hash($adminPass, PASSWORD_DEFAULT);
        $user = $pdo->prepare("INSERT INTO sm_users(phone,name,password_hash,role,active) VALUES(?,?,?,'SUPER_ADMIN',1) ON DUPLICATE KEY UPDATE name=VALUES(name),password_hash=VALUES(password_hash),role='SUPER_ADMIN',active=1");
        $user->execute([$phone,$values['admin_name'],$hash]);
        $imported = !empty($_POST['demo_catalog']) ? i_import_demo($pdo) : 0;
        $config = [
            'db'=>['host'=>$values['host'],'name'=>$values['db'],'user'=>$values['db_user'],'pass'=>$dbPass,'charset'=>'utf8mb4'],
            'app'=>['name'=>$values['store_name'],'url'=>$values['site_url'],'base_path'=>''],
        ];
        $configSource = "<?php\ndeclare(strict_types=1);\nreturn " . var_export($config, true) . ";\n";
        if (file_put_contents(__DIR__ . '/config.php', $configSource, LOCK_EX) === false) throw new RuntimeException('ذخیره تنظیمات ناموفق بود؛ مجوز نوشتن پوشه را از پشتیبانی هاست بپرسید.');
        @chmod(__DIR__ . '/config.php', 0640);
        file_put_contents(__DIR__ . '/storage/install.lock', 'installed ' . date('c'), LOCK_EX);
        @chmod(__DIR__ . '/storage/install.lock', 0640);
        $done = true;
        $successImported = $imported;
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}
?><!doctype html>
<html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>راه‌اندازی رایان مارکت</title><style>
:root{font-family:Tahoma,Arial,sans-serif;color:#183328;background:#eef4ef}*{box-sizing:border-box}body{margin:0;padding:24px}.box{max-width:760px;margin:3vh auto;background:#fff;padding:28px;border-radius:22px;box-shadow:0 16px 50px #173b2417}h1{margin-top:0;color:#17613c}.hint{background:#f0f8f2;border:1px solid #c9e5d0;border-radius:12px;padding:14px;line-height:1.9}.error{background:#fff0ef;color:#9c2920;padding:12px;border-radius:10px;margin:14px 0}.done{background:#edfaef;color:#165a2b;padding:16px;border-radius:12px;line-height:2}.grid{display:grid;grid-template-columns:1fr 1fr;gap:14px}.field{display:flex;flex-direction:column;gap:7px}.field label{font-size:14px;font-weight:bold}.field input{border:1px solid #d2ddd4;border-radius:10px;padding:12px;font:inherit;min-width:0}.wide{grid-column:1/-1}button,.btn{border:0;background:#167447;color:white;border-radius:11px;padding:13px 18px;font:inherit;font-weight:bold;cursor:pointer}.check{line-height:1.8;background:#fff9e8;padding:13px;border-radius:10px}.muted{color:#68776d;font-size:13px;line-height:1.9}code{direction:ltr;display:inline-block}@media(max-width:620px){body{padding:12px}.box{padding:18px}.grid{grid-template-columns:1fr}.wide{grid-column:auto}}
</style></head><body><main class="box"><h1>راه‌اندازی رایان مارکت با PHP</h1><p class="muted">این نصب‌کننده برای هاست PHP و پایگاه دادهٔ MySQL/MariaDB است. پیش از اجرا، در cPanel یک پایگاه داده و کاربر بسازید و دسترسی کامل کاربر را به همان پایگاه داده بدهید.</p>
<?php if ($done): ?><div class="done"><strong>راه‌اندازی انجام شد.</strong><br>حساب مدیر با شماره‌ای که وارد کردید ساخته شد. برای امنیت، همین حالا فایل <code>install.php</code> را از هاست حذف کنید.<?php if (!empty($successImported)): ?><br><?php echo (int)$successImported; ?> کالای نمونهٔ غیرفعال اضافه شد؛ قیمت و موجودی آن‌ها واقعی نیست و باید پیش از فعال‌سازی بازبینی شوند.<?php endif; ?><br><a href="/admin/login">رفتن به ورود مدیر</a> · <a href="/">دیدن فروشگاه</a></div>
<?php elseif ($environmentError): ?><div class="error"><?php echo i_h($environmentError); ?></div><p class="muted">فرم نصب پس از فعال‌شدن نسخه و افزونه‌های لازم در دسترس خواهد بود.</p><?php else: if ($error): ?><div class="error"><?php echo i_h($error); ?></div><?php endif; ?>
<form method="post" autocomplete="off"><input type="hidden" name="csrf" value="<?php echo i_h($_SESSION['install_csrf']); ?>"><div class="grid">
<div class="field"><label>نشانی پایگاه داده</label><input name="host" value="<?php echo i_h($values['host']); ?>" required><span class="muted">معمولاً localhost است؛ مقدار دقیق را از cPanel یا پشتیبانی بگیرید.</span></div>
<div class="field"><label>نام پایگاه داده</label><input name="db" value="<?php echo i_h($values['db']); ?>" required></div>
<div class="field"><label>نام کاربر پایگاه داده</label><input name="db_user" value="<?php echo i_h($values['db_user']); ?>" required></div>
<div class="field"><label>رمز پایگاه داده</label><input type="password" name="db_pass" required autocomplete="new-password"></div>
<div class="field"><label>نام فروشگاه</label><input name="store_name" value="<?php echo i_h($values['store_name']); ?>" required></div>
<div class="field"><label>نشانی سایت</label><input name="site_url" value="<?php echo i_h($values['site_url']); ?>" required></div>
<div class="field"><label>نام مدیر</label><input name="admin_name" value="<?php echo i_h($values['admin_name']); ?>" required></div>
<div class="field"><label>شماره موبایل مدیر</label><input name="admin_phone" inputmode="numeric" value="<?php echo i_h($values['admin_phone']); ?>" placeholder="0912..." required></div>
<div class="field wide"><label>رمز ورود مدیر (حداقل ۱۲ نویسه)</label><input type="password" name="admin_pass" minlength="12" required autocomplete="new-password"></div>
<label class="check wide"><input type="checkbox" name="demo_catalog" value="1"> افزودن محصولات نمونه برای آزمایش (غیرفعال وارد می‌شوند). قیمت و موجودی نمونه‌اند و نباید بدون بازبینی به مشتری نمایش داده شوند.</label>
<div class="wide"><button type="submit">ساخت پایگاه داده و مدیر</button></div>
</div></form><p class="muted">این برنامه درگاه پرداخت اینترنتی ندارد. سفارش اینترنتی با پرداخت نقدی یا کارت‌خوان هنگام تحویل ثبت می‌شود. ورود پیامکی تا زمانی که پنل پیامک واقعی وصل نشده، فعال نیست.</p><?php endif; ?></main></body></html>
