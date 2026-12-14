<?php
declare(strict_types=1);

function ensure_content_schema(): void {
    static $ready = false;
    if ($ready) return;
    $pdo = db();
    $check = $pdo->prepare('SELECT setting_value FROM sm_settings WHERE setting_key=? LIMIT 1');
    $check->execute(['schema_content_v1']);
    if ((string)$check->fetchColumn() === '1') { $ready = true; return; }

    $pdo->exec("CREATE TABLE IF NOT EXISTS sm_content_pages (
        slug VARCHAR(80) NOT NULL PRIMARY KEY,
        title VARCHAR(190) NOT NULL,
        body MEDIUMTEXT NOT NULL,
        updated_by BIGINT UNSIGNED NULL,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS sm_articles (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        title VARCHAR(190) NOT NULL,
        slug VARCHAR(190) NOT NULL UNIQUE,
        summary TEXT NULL,
        body MEDIUMTEXT NOT NULL,
        published TINYINT(1) NOT NULL DEFAULT 0,
        published_at DATETIME NULL,
        created_by BIGINT UNSIGNED NULL,
        updated_by BIGINT UNSIGNED NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_article_status_date (published,published_at),
        KEY idx_article_created (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->beginTransaction();
    try {
        $page = $pdo->prepare('INSERT IGNORE INTO sm_content_pages(slug,title,body) VALUES(?,?,?)');
        $page->execute(['about','دربارهٔ رایان مارکت','رایان مارکت فروشگاهی برای تهیهٔ آسان کالاهای روزمره است. تلاش می‌کنیم اطلاعات کالاها و موجودی فروشگاه را به‌روز نگه داریم. پرداخت سفارش هنگام تحویل، نقدی یا با کارت‌خوان انجام می‌شود.']);
        $page->execute(['shopping-guide','راهنمای خرید از رایان مارکت',"۱. کالاهای موردنیازتان را انتخاب و به سبد خرید اضافه کنید.\n۲. نام، شمارهٔ تماس و نشانی تحویل را وارد کنید.\n۳. سفارش را ثبت کنید و کد پیگیری را نگه دارید.\n۴. هزینه را هنگام تحویل، نقدی یا با کارت‌خوان بپردازید.\n\nقیمت و موجودی کالا پیش از نهایی‌شدن سفارش دوباره بررسی می‌شود."]);
        $pdo->prepare("UPDATE sm_settings SET setting_value=? WHERE setting_key='store_name' AND setting_value='SuperMarket'")->execute(['رایان مارکت']);
        $pdo->prepare('INSERT INTO sm_settings(setting_key,setting_value) VALUES(?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)')->execute(['schema_content_v1','1']);
        $pdo->commit();
        $ready = true;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function store_content_page(string $slug): ?array {
    if (!in_array($slug, ['about','shopping-guide'], true)) return null;
    $stmt = db()->prepare('SELECT slug,title,body,updated_at FROM sm_content_pages WHERE slug=? LIMIT 1');
    $stmt->execute([$slug]);
    $page = $stmt->fetch();
    return $page ?: null;
}

function save_store_content_page(string $slug, string $title, string $body): void {
    if (!in_array($slug, ['about','shopping-guide'], true)) throw new RuntimeException('صفحهٔ انتخاب‌شده معتبر نیست.');
    $title = trim($title); $body = trim($body);
    if ($title === '' || utf8_len($title) > 190) throw new RuntimeException('عنوان صفحه را وارد کنید (حداکثر ۱۹۰ نویسه).');
    if ($body === '' || strlen($body) > 200000) throw new RuntimeException('متن صفحه را کامل و کوتاه‌تر از ۲۰۰ کیلوبایت وارد کنید.');
    $user = current_user();
    db()->prepare('INSERT INTO sm_content_pages(slug,title,body,updated_by) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE title=VALUES(title),body=VALUES(body),updated_by=VALUES(updated_by),updated_at=CURRENT_TIMESTAMP')
        ->execute([$slug,$title,$body,$user['id']??null]);
    log_activity('ویرایش صفحهٔ فروشگاه','صفحه',$slug,$title);
}

function list_store_articles(bool $publishedOnly = false, int $limit = 100): array {
    $limit = max(1,min(200,$limit));
    $where = $publishedOnly ? 'WHERE published=1' : '';
    $order = $publishedOnly ? 'ORDER BY published_at DESC,id DESC' : 'ORDER BY id DESC';
    return db()->query('SELECT id,title,slug,summary,body,published,published_at,created_at,updated_at FROM sm_articles '.$where.' '.$order.' LIMIT '.$limit)->fetchAll();
}

function store_article_by_id(int $id): ?array {
    $stmt = db()->prepare('SELECT * FROM sm_articles WHERE id=? LIMIT 1');
    $stmt->execute([$id]);
    $article = $stmt->fetch();
    return $article ?: null;
}

function store_article_by_slug(string $slug, bool $publishedOnly = true): ?array {
    $sql = 'SELECT * FROM sm_articles WHERE slug=?'.($publishedOnly?' AND published=1':'').' LIMIT 1';
    $stmt = db()->prepare($sql);
    $stmt->execute([$slug]);
    $article = $stmt->fetch();
    return $article ?: null;
}

function save_store_article(int $id, string $title, string $summary, string $body, bool $published): int {
    $title = trim($title); $summary = trim($summary); $body = trim($body);
    if ($title === '' || utf8_len($title) > 190) throw new RuntimeException('عنوان مقاله را وارد کنید (حداکثر ۱۹۰ نویسه).');
    if (strlen($summary) > 5000 || strlen($body) < 1 || strlen($body) > 500000) throw new RuntimeException('خلاصه یا متن مقاله معتبر نیست یا بیش از حد طولانی است.');
    $user = current_user();
    if ($id > 0) {
        $old = store_article_by_id($id);
        if (!$old) throw new RuntimeException('مقاله پیدا نشد.');
        db()->prepare('UPDATE sm_articles SET title=?,summary=?,body=?,published=?,published_at=CASE WHEN ?=1 THEN COALESCE(published_at,NOW()) ELSE NULL END,updated_by=? WHERE id=?')
            ->execute([$title,$summary?:null,$body,$published?1:0,$published?1:0,$user['id']??null,$id]);
        log_activity('ویرایش مقاله','مقاله',$id,$title);
        return $id;
    }
    $slug = slug_key($title);
    db()->prepare('INSERT INTO sm_articles(title,slug,summary,body,published,published_at,created_by,updated_by) VALUES(?,?,?,?,?,IF(?=1,NOW(),NULL),?,?)')
        ->execute([$title,$slug,$summary?:null,$body,$published?1:0,$published?1:0,$user['id']??null,$user['id']??null]);
    $newId = (int)db()->lastInsertId();
    log_activity('افزودن مقاله','مقاله',$newId,$title);
    return $newId;
}
