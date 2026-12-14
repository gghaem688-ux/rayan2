<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

function api_out(array $data, int $status = 200): never {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function api_product(array $p): array {
    return [
        'id'=>(int)$p['id'], 'name'=>$p['name'], 'slug'=>$p['slug'],
        'description'=>$p['description'], 'sku'=>$p['sku'], 'unit'=>$p['unit'],
        'price'=>$p['price']===null?null:(int)$p['price'], 'old_price'=>$p['old_price']===null?null:(int)$p['old_price'],
        'stock'=>$p['stock']===null?null:(int)$p['stock'],

        'max_per_order'=>$p['max_per_order']===null?null:(int)$p['max_per_order'],
        'max_per_customer'=>$p['max_per_customer']===null?null:(int)$p['max_per_customer'],
        'image'=>$p['image']?url('/'.$p['image']):url('/assets/icon.svg'),
        'category'=>$p['category_name']??null,
    ];
}
function api_admin_product(array $p): array {
    return [
        'id'=>(int)$p['id'], 'name'=>$p['name'], 'slug'=>$p['slug'],
        'description'=>$p['description']??'', 'sku'=>$p['sku'], 'barcode'=>$p['sku'],
        'unit'=>$p['unit'], 'price'=>$p['price']===null?null:(int)$p['price'],
        'old_price'=>$p['old_price']===null?null:(int)$p['old_price'],
        'stock'=>$p['stock']===null?null:(int)$p['stock'], 'low_stock'=>(int)$p['low_stock'], 
        'max_per_order'=>$p['max_per_order']===null?null:(int)$p['max_per_order'],
        'max_per_customer'=>$p['max_per_customer']===null?null:(int)$p['max_per_customer'],
        'customer_limit_start'=>$p['customer_limit_start']??null,
        'customer_limit_end'=>$p['customer_limit_end']??null,
        'image'=>$p['image']?url('/'.$p['image']):url('/assets/icon.svg'),
        'category_id'=>$p['category_id']===null?null:(int)$p['category_id'],
        'category_name'=>$p['category_name']??null, 'brand'=>$p['brand']??'',
        'active'=>(int)$p['active'], 'featured'=>(int)$p['featured'],
        'bestseller'=>(int)$p['bestseller'], 'is_new'=>(int)$p['is_new'],
        'source_id'=>$p['source_id']??null,
    ];
}
function api_admin_access(string $area): array {
    $user = current_user();
    if (!$user) api_out(['ok'=>false,'message'=>'برای ادامه وارد حساب مدیر شوید.'], 401);
    if (!can_access($area, $user)) api_out(['ok'=>false,'message'=>'اجازهٔ دسترسی به این بخش را ندارید.'], 403);
    return $user;
}
function api_body(): array {
    $type = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
    if (str_contains($type, 'application/json')) {
        $decoded = json_decode((string)file_get_contents('php://input'), true);
        if (!is_array($decoded)) throw new RuntimeException('متن درخواست معتبر نیست.');
        return $decoded;
    }
    return $_POST;
}
function api_bool_value($value): bool {
    if (is_bool($value)) return $value;
    return in_array(strtolower(trim((string)$value)), ['1','true','yes','on'], true);
}
function api_date_value($value): ?string {
    $value = trim((string)$value);
    if ($value === '') return null;
    $value = str_replace('T', ' ', $value);
    if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $value)) $value .= ':00';
    if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value)) throw new RuntimeException('تاریخ سقف خرید معتبر نیست.');
    $dt = DateTime::createFromFormat('Y-m-d H:i:s', $value);
    if (!$dt || $dt->format('Y-m-d H:i:s') !== $value) throw new RuntimeException('تاریخ سقف خرید معتبر نیست.');
    return $value;
}
function api_openfoodfacts_lookup(string $code): array {
    $fields = 'code,product_name,product_name_fa,product_name_en,brands,quantity,image_front_url';
    $url = 'https://world.openfoodfacts.org/api/v3/product/'.rawurlencode($code).'.json?fields='.$fields;
    $body = false;
    $status = 0;
    if (function_exists('curl_init')) {
        $handle = curl_init($url);
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_USERAGENT => 'RayanMarket/1.0 (https://ghhaem.ir)',
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
        ]);
        $body = curl_exec($handle);
        $status = (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);
    } else {
        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => 12,
                'ignore_errors' => true,
                'header' => "User-Agent: RayanMarket/1.0 (https://ghhaem.ir)\r\nAccept: application/json\r\n",
            ],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);
        $body = @file_get_contents($url, false, $context);
        foreach (($http_response_header ?? []) as $header) {
            if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $header, $match)) $status = (int)$match[1];
        }
    }
    if (!is_string($body) || $body === '') {
        return ['ok'=>false, 'message'=>'سرور فروشگاه به سرویس اطلاعات کالا وصل نشد یا پاسخ معتبری نگرفت.'];
    }
    $data = json_decode($body, true);
    if (!is_array($data)) return ['ok'=>false, 'message'=>'پاسخ سرویس اطلاعات کالا قابل خواندن نبود.'];
    $productNotFound = ($data['result']['id'] ?? '') === 'product_not_found';
    if ($status === 404 && $productNotFound) return ['ok'=>true, 'data'=>$data];
    if ($status < 200 || $status >= 300) {
        return ['ok'=>false, 'message'=>'سرویس اطلاعات کالا پاسخ موفقی نداد (HTTP '.$status.').'];
    }
    return ['ok'=>true, 'data'=>$data];
}

try {
    $route = trim((string)($_GET['route'] ?? ''), '/');
    if ($route === '') {
        $uri = (string)($_SERVER['REQUEST_URI'] ?? '');
        $path = trim((string)(parse_url($uri, PHP_URL_PATH) ?? ''), '/');
        $route = preg_replace('#^api/?#', '', $path) ?? '';
    }
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $m = [];

    // نشست امن و API مدیریت برای برنامهٔ اندروید؛ از همان حساب‌های مدیر سایت استفاده می‌شود.
    if ($method === 'GET' && $route === 'admin/csrf') {
        api_out(['ok'=>true,'data'=>['csrf'=>csrf_token()]]);
    }
    if ($method === 'POST' && $route === 'admin/login') {
        verify_csrf();
        $body = api_body();
        login_staff((string)($body['phone'] ?? ''), (string)($body['password'] ?? ''));
        api_out(['ok'=>true,'data'=>['user'=>current_user(),'csrf'=>csrf_token()]]);
    }
    if ($method === 'GET' && $route === 'admin/me') {
        $user = current_user();
        if (!$user) api_out(['ok'=>false,'message'=>'وارد نشده‌اید.'], 401);
        api_out(['ok'=>true,'data'=>['user'=>$user,'csrf'=>csrf_token()]]);
    }
    if ($method === 'POST' && $route === 'admin/logout') {
        api_admin_access('dashboard');
        verify_csrf();
        logout_staff();
        api_out(['ok'=>true,'message'=>'از حساب خارج شدید.']);
    }
    if ($method === 'GET' && $route === 'admin/barcode-lookup') {
        api_admin_access('products');
        $code = trim((string)($_GET['code'] ?? ''));
        if (!preg_match('/\A[0-9]{6,20}\z/', $code)) api_out(['ok'=>false,'message'=>'بارکد باید بین ۶ تا ۲۰ رقم باشد.'],400);
        $lookup = api_openfoodfacts_lookup($code);
        if (empty($lookup['ok'])) api_out(['ok'=>false,'message'=>$lookup['message'] ?? 'جست‌وجوی کالا انجام نشد.'],502);
        api_out($lookup['data']);
    }
    if ($method === 'GET' && $route === 'admin/products') {
        api_admin_access('products');
        $q = trim((string)($_GET['q'] ?? ''));
        if ($q !== '') {
            $stmt = db()->prepare('SELECT p.*,c.name AS category_name FROM sm_products p LEFT JOIN sm_categories c ON c.id=p.category_id WHERE p.name LIKE ? OR p.sku LIKE ? ORDER BY p.id DESC LIMIT 500');
            $stmt->execute(['%'.$q.'%','%'.$q.'%']);
        } else {
            $stmt = db()->query('SELECT p.*,c.name AS category_name FROM sm_products p LEFT JOIN sm_categories c ON c.id=p.category_id ORDER BY p.id DESC LIMIT 500');
        }
        api_out(['ok'=>true,'data'=>array_map('api_admin_product', $stmt->fetchAll())]);
    }
    if ($method === 'GET' && $route === 'admin/categories') {
        api_admin_access('products');
        $rows = db()->query('SELECT id,name,slug,icon,parent_id FROM sm_categories WHERE active=1 ORDER BY sort_order,name')->fetchAll();
        api_out(['ok'=>true,'data'=>$rows]);
    }
    if ($method === 'POST' && $route === 'admin/products/save') {
        $user = api_admin_access('products');
        verify_csrf();
        $body = api_body();
        $id = max(0, (int)($body['id'] ?? 0));
        $existing = $id ? product_by_id($id) : null;
        if ($id && !$existing) throw new RuntimeException('محصول پیدا نشد.');

        $name = trim((string)($body['name'] ?? ($existing['name'] ?? '')));
        $barcode = trim((string)($body['barcode'] ?? $body['sku'] ?? ($existing['sku'] ?? '')));
        $generatedSku=(!$existing||(!empty($existing['source_id'])?false:empty($existing['sku'])))?'SKU-'.strtoupper(bin2hex(random_bytes(4))):null;
        $defaultSku=$existing&&!empty($existing['source_id'])?null:(string)(($existing['sku']??'')?:$generatedSku);
        $sku = $barcode !== '' ? $barcode : ($existing ? $defaultSku : $generatedSku);
        $unitRaw = array_key_exists('unit',$body) ? trim((string)$body['unit']) : ($existing ? (string)($existing['unit']??(!empty($existing['source_id'])?'':'عدد')) : 'عدد');
        $unit = $unitRaw!==''?$unitRaw:(!empty($existing['source_id'])?null:'عدد');
        $priceRaw = array_key_exists('price',$body) ? trim((string)$body['price']) : ($existing ? (string)($existing['price']??(!empty($existing['source_id'])?'':'0')) : '0');
        $price = $priceRaw!=='' ? (int)normal_digits(preg_replace('/[^0-9۰-۹٠-٩]/u', '', $priceRaw) ?? '0') : (!empty($existing['source_id'])?null:0);
        $oldRaw = trim((string)($body['old_price'] ?? ($existing['old_price'] ?? '')));
        $oldPrice = $oldRaw !== '' ? (int)normal_digits(preg_replace('/[^0-9۰-۹٠-٩]/u', '', $oldRaw) ?? '0') : null;
        $lowStock = (int)normal_digits((string)($body['low_stock'] ?? ($existing['low_stock'] ?? 5)));
        $stockRaw = array_key_exists('stock',$body) ? trim((string)$body['stock']) : ($existing ? (string)($existing['stock']??'') : '0');
        $targetStock = $stockRaw!=='' ? (int)normal_digits($stockRaw) : ($existing && $existing['stock']!==null ? (int)$existing['stock'] : null);
        if ($existing && !empty($existing['source_id'])) $targetStock=$existing['stock']===null?null:(int)$existing['stock'];
        $description = trim((string)($body['description'] ?? ($existing['description'] ?? '')));
        $brand = trim((string)($body['brand'] ?? ($existing['brand'] ?? '')));
        $categoryId = (int)($body['category_id'] ?? ($existing['category_id'] ?? 0));
        $categoryId = $categoryId > 0 ? $categoryId : null;
        $maxOrderRaw = trim((string)($body['max_per_order'] ?? ($existing['max_per_order'] ?? '')));
        $maxCustomerRaw = trim((string)($body['max_per_customer'] ?? ($existing['max_per_customer'] ?? '')));
        $maxOrder = $maxOrderRaw !== '' ? (int)normal_digits($maxOrderRaw) : null;
        $maxCustomer = $maxCustomerRaw !== '' ? (int)normal_digits($maxCustomerRaw) : null;
        $limitStart = api_date_value($body['customer_limit_start'] ?? ($existing['customer_limit_start'] ?? ''));
        $limitEnd = api_date_value($body['customer_limit_end'] ?? ($existing['customer_limit_end'] ?? ''));
        $active = array_key_exists('active', $body) ? (api_bool_value($body['active']) ? 1 : 0) : (int)($existing['active'] ?? 0);
        $featured = array_key_exists('featured', $body) ? (api_bool_value($body['featured']) ? 1 : 0) : (int)($existing['featured'] ?? 0);
        $bestseller = array_key_exists('bestseller', $body) ? (api_bool_value($body['bestseller']) ? 1 : 0) : (int)($existing['bestseller'] ?? 0);
        $isNew = array_key_exists('is_new', $body) ? (api_bool_value($body['is_new']) ? 1 : 0) : (int)($existing['is_new'] ?? 0);

        if ($name === '' || utf8_len($name) > 190) throw new RuntimeException('نام کالا را وارد کنید (حداکثر ۱۹۰ نویسه).');
        if ($sku!==null && !preg_match('/^[A-Za-z0-9_-]{1,80}$/', $sku)) throw new RuntimeException('بارکد یا کد کالا معتبر نیست.');
        if ($unit!==null && utf8_len($unit)>40) throw new RuntimeException('واحد کالا معتبر نیست.');
        if ($price!==null && ($price < 0 || $price > 100000000000)) throw new RuntimeException('قیمت کالا معتبر نیست.');
        if ($oldPrice !== null && $oldPrice < 0) throw new RuntimeException('قیمت قبلی معتبر نیست.');
        if ($targetStock!==null && ($targetStock < 0 || $targetStock > 100000000)) throw new RuntimeException('موجودی کالا معتبر نیست.');
        if ($active && ($unit===null || $price===null || $targetStock===null)) throw new RuntimeException('پیش از فعال‌کردن، قیمت، واحد و موجودی واقعی را ثبت کنید.');
        if ($lowStock < 0 || $lowStock > 100000000) throw new RuntimeException('حد هشدار موجودی معتبر نیست.');
        if ($maxOrder !== null && $maxOrder < 1) throw new RuntimeException('سقف هر سفارش باید دست‌کم یک باشد.');
        if ($maxCustomer !== null && $maxCustomer < 1) throw new RuntimeException('سقف هر مشتری باید دست‌کم یک باشد.');
        if ($maxCustomer !== null && (!$limitStart || !$limitEnd)) throw new RuntimeException('برای سقف مشتری، تاریخ شروع و پایان لازم است.');
        if ($limitStart && $limitEnd && $limitStart > $limitEnd) throw new RuntimeException('تاریخ شروع سقف مشتری باید پیش از پایان باشد.');
        if (utf8_len($brand) > 120 || strlen($description) > 12000) throw new RuntimeException('توضیحات یا نام سازنده بیش از حد طولانی است.');
        if ($categoryId !== null) {
            $cat = db()->prepare('SELECT COUNT(*) FROM sm_categories WHERE id=?');
            $cat->execute([$categoryId]);
            if (!(int)$cat->fetchColumn()) $categoryId = null;
        }
        if ($active && $existing && !empty($existing['source_id']) && $categoryId===null) throw new RuntimeException('پیش از فعال‌کردن این پیش‌نویس، دسته مقصد را نگاشت کنید.');
        if ($sku!==null) {
            $duplicate = db()->prepare('SELECT id FROM sm_products WHERE sku=? AND id<>? LIMIT 1');
            $duplicate->execute([$sku, $id]);
            if ($duplicate->fetch()) throw new RuntimeException('این بارکد قبلاً برای کالای دیگری ثبت شده است.');
        }

        // تصویر ارسالی با همان اعتبارسنجی و پوشهٔ uploads فعلی ذخیره می‌شود.
        $newImage = upload_product_image();
        $image = $newImage ?? ($existing['image'] ?? null);
        $pdo = db();
        try {
            $pdo->beginTransaction();
            if ($existing) {
                $lock = $pdo->prepare('SELECT stock FROM sm_products WHERE id=? FOR UPDATE');
                $lock->execute([$id]);
                $currentStockRaw = $lock->fetchColumn();
                $currentStock = $currentStockRaw===null?null:(int)$currentStockRaw;
                $delta = ($targetStock??0) - ($currentStock??0);
                $sql = 'UPDATE sm_products SET name=?,description=?,sku=?,unit=?,price=?,old_price=?,max_per_order=?,max_per_customer=?,customer_limit_start=?,customer_limit_end=?,stock=?,low_stock=?,image=?,category_id=?,brand=?,active=?,featured=?,bestseller=?,is_new=? WHERE id=?';
                $pdo->prepare($sql)->execute([$name,$description?:null,$sku,$unit,$price,$oldPrice,$maxOrder,$maxCustomer,$limitStart,$limitEnd,$targetStock,$lowStock,$image,$categoryId,$brand?:null,$active,$featured,$bestseller,$isNew,$id]);
                if ($delta !== 0) $pdo->prepare('INSERT INTO sm_inventory_movements(product_id,delta,reason,user_id,note) VALUES(?,?,?,?,?)')->execute([$id,$delta,'اصلاح موجودی از برنامهٔ موبایل',$user['id'],'ثبت از اپلیکیشن SuperMarket']);
                log_activity('ویرایش کالا','محصول',$id,$name.'؛ ثبت از اپ موبایل');
            } else {
                $slug = slug_key($name);
                $pdo->prepare('INSERT INTO sm_products(name,slug,description,sku,unit,price,old_price,max_per_order,max_per_customer,customer_limit_start,customer_limit_end,stock,low_stock,image,category_id,brand,active,featured,bestseller,is_new) VALUES(?,?,?,?,?,?,?,?,?,?,?,0,?,?,?,?,?,?,?,?)')
                    ->execute([$name,$slug,$description?:null,$sku,$unit,$price,$oldPrice,$maxOrder,$maxCustomer,$limitStart,$limitEnd,$lowStock,$image,$categoryId,$brand?:null,$active,$featured,$bestseller,$isNew]);
                $id = (int)$pdo->lastInsertId();
                if ($targetStock > 0) {
                    $pdo->prepare('UPDATE sm_products SET stock=? WHERE id=?')->execute([$targetStock,$id]);
                    $pdo->prepare('INSERT INTO sm_inventory_movements(product_id,delta,reason,user_id,note) VALUES(?,?,?,?,?)')->execute([$id,$targetStock,'موجودی اولیه از برنامهٔ موبایل',$user['id'],'ثبت هنگام افزودن کالا']);
                }
                log_activity('افزودن کالا','محصول',$id,$name.'؛ ثبت از اپ موبایل');
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        $saved = product_by_id($id);
        api_out(['ok'=>true,'data'=>api_admin_product($saved)], $existing ? 200 : 201);
    }
    if ($method === 'POST' && $route === 'admin/products/toggle') {
        $user = api_admin_access('products');
        verify_csrf();
        $body = api_body();
        $id = (int)($body['id'] ?? 0);
        $product = product_by_id($id);
        if (!$product) throw new RuntimeException('محصول پیدا نشد.');
        $active = !(int)$product['active'];
        if ($active && ($product['price']===null || $product['unit']===null || $product['unit']==='' || $product['stock']===null)) throw new RuntimeException('پیش از فعال‌کردن، قیمت، واحد و موجودی واقعی محصول را ثبت کنید.');
        if ($active && !empty($product['source_id']) && $product['category_id']===null) throw new RuntimeException('پیش از فعال‌کردن این پیش‌نویس، دسته مقصد را نگاشت کنید.');
        db()->prepare('UPDATE sm_products SET active=? WHERE id=?')->execute([$active,$id]);
        log_activity($active?'فعال‌سازی کالا':'غیرفعال‌سازی کالا','محصول',$id,$product['name'].'؛ از اپ موبایل');
        api_out(['ok'=>true,'data'=>api_admin_product(product_by_id($id))]);
    }
    if ($method === 'POST' && $route === 'admin/inventory') {
        $user = api_admin_access('inventory');
        verify_csrf();
        $body = api_body();
        adjust_stock((int)($body['product_id'] ?? 0),(int)normal_digits((string)($body['delta'] ?? '0')),trim((string)($body['reason'] ?? 'ورود کالا')),trim((string)($body['note'] ?? '')));
        api_out(['ok'=>true,'message'=>'موجودی به‌روز شد.']);
    }

    if ($method === 'GET' && preg_match('#^pages/(about|shopping-guide)$#', $route, $m)) {
        $page = store_content_page($m[1]);
        if (!$page) api_out(['ok'=>false,'message'=>'صفحه پیدا نشد.'],404);
        api_out(['ok'=>true,'data'=>$page]);
    }
    if ($method === 'GET' && $route === 'articles') {
        api_out(['ok'=>true,'data'=>list_store_articles(true,100)]);
    }
    if ($method === 'GET' && preg_match('#^articles/([A-Za-z0-9-]+)$#', $route, $m)) {
        $article = store_article_by_slug($m[1],true);
        if (!$article) api_out(['ok'=>false,'message'=>'مقاله پیدا نشد.'],404);
        api_out(['ok'=>true,'data'=>$article]);
    }
    if ($method === 'GET' && ($route === 'products' || preg_match('#^products/([^/]+)$#', $route, $m))) {
        if (!empty($m[1])) {
            $stmt = db()->prepare('SELECT p.*,c.name AS category_name FROM sm_products p LEFT JOIN sm_categories c ON c.id=p.category_id WHERE p.slug=? AND p.active=1 AND p.price IS NOT NULL AND p.stock IS NOT NULL LIMIT 1');
            $stmt->execute([$m[1]]); $p = $stmt->fetch();
            if (!$p) api_out(['ok'=>false,'message'=>'محصول پیدا نشد'],404);
            api_out(['ok'=>true,'data'=>api_product($p)]);
        }
        $q = trim((string)($_GET['q'] ?? '')); $category = trim((string)($_GET['category'] ?? ''));
        $where = ['p.active=1','p.price IS NOT NULL','p.stock IS NOT NULL']; $params = [];
        if ($q !== '') { $where[]='(p.name LIKE ? OR p.sku LIKE ?)'; $params[]='%'.$q.'%'; $params[]='%'.$q.'%'; }
        if ($category !== '') { $where[]='c.slug=?'; $params[]=$category; }
        if (!empty($_GET['discount'])) $where[]='p.old_price>p.price';
        $stmt = db()->prepare('SELECT p.*,c.name AS category_name FROM sm_products p LEFT JOIN sm_categories c ON c.id=p.category_id WHERE '.implode(' AND ',$where).' ORDER BY p.featured DESC,p.name LIMIT 200');
        $stmt->execute($params);
        api_out(['ok'=>true,'data'=>array_map('api_product',$stmt->fetchAll())]);
    }
    if ($method === 'GET' && $route === 'categories') {
        $cats = db()->query('SELECT id,name,slug,icon,image,parent_id FROM sm_categories WHERE active=1 ORDER BY sort_order,name')->fetchAll();
        api_out(['ok'=>true,'data'=>$cats]);
    }
    if ($method === 'GET' && preg_match('#^orders/([A-Za-z0-9-]+)$#', $route, $m)) {
        $code = strtoupper($m[1]); $phone = normalize_phone((string)($_GET['phone'] ?? ''));
        if (!valid_mobile($phone)) api_out(['ok'=>false,'message'=>'شماره موبایل معتبر نیست'],400);
        enforce_rate_limit('api-track',client_ip_hash(),30,60);
        $s = db()->prepare('SELECT id,code,customer_name,status,total,payment_method,created_at FROM sm_orders WHERE code=? AND phone=? LIMIT 1');
        $s->execute([$code,$phone]); $o = $s->fetch();
        if (!$o) api_out(['ok'=>false,'message'=>'سفارش پیدا نشد'],404);
        $it = db()->prepare('SELECT product_name,unit_price,qty,line_total FROM sm_order_items WHERE order_id=? ORDER BY id');
        $it->execute([$o['id']]); $o['items']=$it->fetchAll(); $o['total']=(int)$o['total']; $o['status_title']=order_status_title($o['status']);
        api_out(['ok'=>true,'data'=>$o]);
    }
    if ($method === 'POST' && $route === 'orders') {
        $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
        $originHost = strtolower((string)parse_url($origin,PHP_URL_HOST));
        $requestHost = strtolower((string)(parse_url('http://'.(string)($_SERVER['HTTP_HOST'] ?? ''),PHP_URL_HOST) ?: ''));
        if ($origin !== '' && $originHost !== $requestHost) api_out(['ok'=>false,'message'=>'مبدأ درخواست پذیرفته نشد'],403);
        enforce_rate_limit('api-order',client_ip_hash(),12,60);
        $type = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
        if (!str_contains($type,'application/json')) api_out(['ok'=>false,'message'=>'درخواست باید به صورت JSON ارسال شود'],415);
        $body = api_body(); $lines=[];
        foreach ((array)($body['items'] ?? []) as $item) {
            $id=(int)($item['product_id'] ?? $item['productId'] ?? 0); $qty=(int)($item['qty'] ?? 0);
            if ($id>0 && $qty>0) $lines[$id]=($lines[$id]??0)+$qty;
        }
        $order = place_order($lines,['customer_name'=>$body['customer_name']??'','phone'=>$body['phone']??'','address'=>$body['address']??'','city'=>$body['city']??'','notes'=>$body['notes']??'','payment_method'=>$body['payment_method']??'CASH'],'HOME');
        api_out(['ok'=>true,'data'=>['id'=>$order['id'],'code'=>$order['code'],'total'=>$order['total'],'payment_method'=>$order['payment_method']]],201);
    }
    api_out(['ok'=>false,'message'=>'نشانی API پیدا نشد'],404);
} catch (Throwable $e) {
    error_log('SuperMarket API error: '.$e->getMessage());
    $status = http_response_code();
    if ($status < 400) $status = $e instanceof RuntimeException ? 400 : 500;
    $message = $e instanceof RuntimeException ? $e->getMessage() : 'خطایی رخ داد؛ دوباره تلاش کنید.';
    api_out(['ok'=>false,'message'=>$message],$status);
}
