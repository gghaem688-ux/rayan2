<?php
declare(strict_types=1);

/** @var PDO $pdo */
function db(): PDO { global $pdo; return $pdo; }
function cfg(): array { global $config; return $config; }
function e($value): string { return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function url(string $path = ''): string {
    $base = rtrim((string)(cfg()['app']['base_path'] ?? ''), '/');
    if ($path === '') return $base . '/';
    if (preg_match('#^https?://#i', $path)) return $path;
    return $base . '/' . ltrim($path, '/');
}
function redirect(string $path): never { header('Location: ' . url($path), true, 303); exit; }
function fa_digits(string $text): string { return strtr($text, ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']); }
function utf8_len(string $text): int { if (function_exists('mb_strlen')) return mb_strlen($text, 'UTF-8'); $m=[]; return preg_match_all('/./us', $text, $m) ?: 0; }
function money($amount, bool $withUnit = true): string { $txt = fa_digits(number_format((float)$amount, 0, '.', ',')); return $withUnit ? $txt . ' تومان' : $txt; }
function normal_digits(string $text): string {
    return strtr($text, ['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9']);
}
function normalize_phone(string $phone): string {
    $phone = preg_replace('/[^0-9+]/', '', normal_digits(trim($phone))) ?? '';
    if (str_starts_with($phone, '+98')) $phone = '0' . substr($phone, 3);
    if (str_starts_with($phone, '0098')) $phone = '0' . substr($phone, 4);
    return $phone;
}
function valid_mobile(string $phone): bool { return (bool)preg_match('/^09\d{9}$/', normalize_phone($phone)); }
function csrf_token(): string { if (empty($_SESSION['_csrf'])) $_SESSION['_csrf'] = bin2hex(random_bytes(32)); return (string)$_SESSION['_csrf']; }
function csrf_input(): string { return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">'; }
function verify_csrf(): void {
    $given = (string)($_POST['_csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
    if (!$given || !hash_equals(csrf_token(), $given)) { http_response_code(419); throw new RuntimeException('نشست شما منقضی شده است. صفحه را تازه کنید و دوباره تلاش کنید.'); }
}
function flash(string $type, string $message): void { $_SESSION['_flash'] = ['type'=>$type,'message'=>$message]; }
function take_flash(): ?array { $x = $_SESSION['_flash'] ?? null; unset($_SESSION['_flash']); return is_array($x) ? $x : null; }
function setting(string $key, $default = '') {
    static $cache = null;
    if ($cache === null) {
        $cache = [];
        try { foreach (db()->query('SELECT setting_key,setting_value FROM sm_settings')->fetchAll() as $row) $cache[$row['setting_key']] = $row['setting_value']; } catch (Throwable $e) { return $default; }
    }
    return array_key_exists($key, $cache) ? $cache[$key] : $default;
}
function save_settings(array $settings): void {
    $stmt = db()->prepare('INSERT INTO sm_settings(setting_key,setting_value) VALUES(?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)');
    foreach ($settings as $key=>$value) $stmt->execute([(string)$key,(string)$value]);
}
function current_user(): ?array {
    static $loaded = false; static $user = null;
    if ($loaded) return $user;
    $loaded = true;
    $id = (int)($_SESSION['user_id'] ?? 0);
    if (!$id) return null;
    $stmt = db()->prepare('SELECT id,phone,name,role,active FROM sm_users WHERE id=? LIMIT 1');
    $stmt->execute([$id]); $row = $stmt->fetch();
    if (!$row || !(int)$row['active']) { unset($_SESSION['user_id']); return null; }
    $user = $row; return $user;
}
function is_staff(?array $user = null): bool { $user = $user ?? current_user(); return $user && in_array($user['role'], ['SUPER_ADMIN','MANAGER','SELLER','WAREHOUSE','ORDER_OPERATOR','COURIER'], true); }
function role_title(string $role): string { return ['SUPER_ADMIN'=>'مدیر اصلی','MANAGER'=>'مدیر فروشگاه','SELLER'=>'فروشنده','WAREHOUSE'=>'انباردار','ORDER_OPERATOR'=>'اپراتور سفارش','COURIER'=>'پیک','CUSTOMER'=>'مشتری'][$role] ?? 'کاربر'; }
function can_access(string $area, ?array $user = null): bool {
    $user = $user ?? current_user(); if (!$user) return false;
    $role = $user['role'];
    if (in_array($role, ['SUPER_ADMIN','MANAGER'], true)) return true;
    $rules = [
        'dashboard'=>['SELLER','WAREHOUSE','ORDER_OPERATOR','COURIER'],
        'orders'=>['SELLER','ORDER_OPERATOR','COURIER'],
        'pos'=>['SELLER'],
        'products'=>['WAREHOUSE'],
        'inventory'=>['WAREHOUSE','SELLER'],
        'categories'=>[], 'settings'=>[], 'reports'=>[], 'backup'=>[],
    ];
    return in_array($role, $rules[$area] ?? [], true);
}
function require_access(string $area): array {
    $user = current_user();
    if (!$user) redirect('/admin/login');
    if (!can_access($area, $user)) { http_response_code(403); throw new RuntimeException('شما اجازهٔ دسترسی به این بخش را ندارید.'); }
    return $user;
}
function client_ip_hash(): string { return hash('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown') . (string)(cfg()['app']['url'] ?? '')); }
function enforce_rate_limit(string $bucket, string $key, int $limit, int $minutes): void {
    $cleanup=date('Y-m-d H:i:s',time()-86400);
    db()->prepare('DELETE FROM sm_api_limits WHERE created_at<?')->execute([$cleanup]);
    $hash=hash('sha256',$key.'|'.(string)(cfg()['app']['url']??''));
    $since=date('Y-m-d H:i:s',time()-max(1,$minutes)*60);
    $stmt=db()->prepare('SELECT COUNT(*) FROM sm_api_limits WHERE bucket=? AND key_hash=? AND created_at>=?');
    $stmt->execute([$bucket,$hash,$since]);
    if((int)$stmt->fetchColumn()>=$limit)throw new RuntimeException('درخواست‌های زیادی ارسال شده است؛ کمی بعد دوباره تلاش کنید.');
    db()->prepare('INSERT INTO sm_api_limits(bucket,key_hash) VALUES(?,?)')->execute([$bucket,$hash]);
}
function log_activity(string $action, string $entity, $entityId = null, string $details = ''): void {
    $user = current_user();
    $stmt = db()->prepare('INSERT INTO sm_activity_logs(user_id,action,entity,entity_id,details,ip_hash) VALUES(?,?,?,?,?,?)');
    $stmt->execute([$user['id'] ?? null,$action,$entity,$entityId === null ? null : (string)$entityId,$details,client_ip_hash()]);
}
function login_staff(string $phone, string $password): bool {
    $phone = normalize_phone($phone); $ip = client_ip_hash(); $ph = hash('sha256', $phone);
    db()->prepare('DELETE FROM sm_login_attempts WHERE attempted_at<?')->execute([date('Y-m-d H:i:s',time()-86400)]);
    $check = db()->prepare('SELECT COUNT(*) FROM sm_login_attempts WHERE (ip_hash=? OR phone_hash=?) AND attempted_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)');
    $check->execute([$ip,$ph]);
    if ((int)$check->fetchColumn() >= 8) throw new RuntimeException('تلاش‌های ورود زیاد است. ۱۵ دقیقه بعد دوباره امتحان کنید.');
    $stmt = db()->prepare('SELECT id,phone,name,password_hash,role,active FROM sm_users WHERE phone=? LIMIT 1'); $stmt->execute([$phone]); $user = $stmt->fetch();
    if (!$user || !(int)$user['active'] || !password_verify($password, (string)$user['password_hash']) || $user['role'] === 'CUSTOMER') {
        db()->prepare('INSERT INTO sm_login_attempts(ip_hash,phone_hash) VALUES(?,?)')->execute([$ip,$ph]);
        throw new RuntimeException('شماره موبایل یا رمز عبور درست نیست.');
    }
    db()->prepare('DELETE FROM sm_login_attempts WHERE ip_hash=? OR phone_hash=?')->execute([$ip,$ph]);
    session_regenerate_id(true); $_SESSION['user_id'] = (int)$user['id']; unset($_SESSION['_csrf']); csrf_token();
    log_activity('ورود','کاربر',$user['id'],'ورود موفق مدیر');
    return true;
}
function logout_staff(): void { $u = current_user(); if ($u) log_activity('خروج','کاربر',$u['id'],'خروج مدیر'); $_SESSION = []; if (ini_get('session.use_cookies')) { $p=session_get_cookie_params(); setcookie(session_name(), '', time()-42000, $p['path'], $p['domain'], (bool)$p['secure'], (bool)$p['httponly']); } session_destroy(); }
function slug_key(string $name): string {
    $s = iconv('UTF-8','ASCII//TRANSLIT//IGNORE',$name); if ($s === false) $s='';
    $s = strtolower(trim(preg_replace('/[^a-z0-9]+/i','-',$s) ?? '', '-'));
    return ($s !== '' ? substr($s,0,120) : 'product') . '-' . bin2hex(random_bytes(4));
}
function product_image(array $p): string { $img = (string)($p['image'] ?? ''); if ($img && (str_starts_with($img,'assets/') || str_starts_with($img,'uploads/'))) return url('/'.$img); return url('/assets/icon.svg'); }
function cart_count(): int { return array_sum(array_map('intval', (array)($_SESSION['cart'] ?? []))); }
function get_cart_products(): array {
    $cart = $_SESSION['cart'] ?? []; if (!$cart) return [];
    $ids = array_values(array_filter(array_map('intval', array_keys($cart)), fn($x)=>$x>0)); if (!$ids) return [];
    $marks = implode(',', array_fill(0,count($ids),'?'));
    $stmt = db()->prepare("SELECT p.*,c.name AS category_name FROM sm_products p LEFT JOIN sm_categories c ON c.id=p.category_id WHERE p.id IN ($marks)");
    $stmt->execute($ids); $rows=[];
    foreach ($stmt->fetchAll() as $p) { $p['qty'] = max(0,(int)($cart[$p['id']] ?? 0)); if ($p['qty']>0) $rows[]=$p; }
    return $rows;
}
function active_customer_limit(array $p, ?string $now = null): bool {
    $limit = (int)($p['max_per_customer'] ?? 0); if ($limit <= 0) return false;
    $start = (string)($p['customer_limit_start'] ?? ''); $end = (string)($p['customer_limit_end'] ?? '');
    if (!$start || !$end) throw new RuntimeException('برای محصول «' . e($p['name']) . '» بازهٔ سقف خرید مشتری کامل نیست؛ مدیر باید تاریخ شروع و پایان را تنظیم کند.');
    $now = $now ?? date('Y-m-d H:i:s');
    return $now >= $start && $now <= $end;
}
function place_order(array $lines, array $info, string $deliveryType = 'HOME'): array {
    $pdo = db();
    $name = trim((string)($info['customer_name'] ?? ''));
    $phone = normalize_phone((string)($info['phone'] ?? ''));
    $address = trim((string)($info['address'] ?? ''));
    $city = trim((string)($info['city'] ?? ''));
    $notes = trim((string)($info['notes'] ?? ''));
    $method = strtoupper((string)($info['payment_method'] ?? 'CASH'));
    if (!in_array($method,['CASH','CARD'],true)) throw new RuntimeException('روش پرداخت معتبر نیست.');
    if (utf8_len($name) < 2 || utf8_len($name) > 140) throw new RuntimeException('نام مشتری را درست وارد کنید.');
    if (utf8_len($city) > 120 || utf8_len($address) > 2000 || utf8_len($notes) > 2000) throw new RuntimeException('یکی از توضیحات سفارش بیش از اندازه طولانی است.');
    if ($deliveryType === 'HOME' && !valid_mobile($phone)) throw new RuntimeException('شماره موبایل باید ۱۱ رقم و با ۰۹ شروع شود.');
    if ($deliveryType === 'HOME' && utf8_len($address) < 5) throw new RuntimeException('نشانی تحویل را کامل وارد کنید.');
    if ($deliveryType === 'POS' && $phone !== '' && !valid_mobile($phone)) throw new RuntimeException('شماره موبایل واردشده درست نیست.');
    if ($deliveryType === 'HOME' && (string)setting('delivery_enabled','1') !== '1') throw new RuntimeException('ثبت سفارش اینترنتی در حال حاضر غیرفعال است.');
    $quantities = [];
    foreach ($lines as $id=>$qty) { $id=(int)$id; $qty=(int)$qty; if($id>0 && $qty>0){$quantities[$id]=($quantities[$id]??0)+$qty;} }
    if (!$quantities || count($quantities)>80) throw new RuntimeException('سبد خرید خالی یا بزرگ‌تر از حد مجاز است.');
    ksort($quantities); $ids=array_keys($quantities); $marks=implode(',',array_fill(0,count($ids),'?'));
    $staff = current_user();
    $orderCode = 'SM' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
    try {
        $pdo->beginTransaction();
        $stmt=$pdo->prepare("SELECT * FROM sm_products WHERE id IN ($marks) ORDER BY id FOR UPDATE"); $stmt->execute($ids); $found=[];
        foreach($stmt->fetchAll() as $p) $found[(int)$p['id']]=$p;
        if (count($found)!==count($quantities)) throw new RuntimeException('یکی از محصولات دیگر در فروشگاه موجود نیست.');
        $subtotal=0; $linesToSave=[]; $now=date('Y-m-d H:i:s');
        foreach($quantities as $id=>$qty){
            $p=$found[$id];
            if(!(int)$p['active']) throw new RuntimeException('محصول «'.$p['name'].'» برای فروش فعال نیست.');
            if($p['price']===null||$p['stock']===null) throw new RuntimeException('قیمت یا موجودی «'.$p['name'].'» هنوز ثبت نشده است.');
            if((int)$p['stock']<$qty) throw new RuntimeException('موجودی «'.$p['name'].'» کافی نیست.');
            if($p['max_per_order']!==null && (int)$p['max_per_order']>0 && $qty>(int)$p['max_per_order']) throw new RuntimeException('سقف خرید هر سفارش برای «'.$p['name'].'» رعایت نشده است.');
            if(active_customer_limit($p,$now)){
                if(!valid_mobile($phone)) throw new RuntimeException('برای خرید «'.$p['name'].'» با سقف مشتری، شماره موبایل مشتری لازم است.');
                $limitStmt=$pdo->prepare("SELECT COALESCE(SUM(oi.qty),0) FROM sm_order_items oi INNER JOIN sm_orders o ON o.id=oi.order_id WHERE oi.product_id=? AND o.phone=? AND o.status<>'CANCELLED' AND o.created_at>=? AND o.created_at<=?");
                $limitStmt->execute([$id,$phone,$p['customer_limit_start'],$p['customer_limit_end']]);
                $already=(int)$limitStmt->fetchColumn();
                if($already+$qty>(int)$p['max_per_customer']) throw new RuntimeException('مشتری در بازهٔ تخفیف، به سقف خرید «'.$p['name'].'» رسیده است.');
            }
            $line=(int)$p['price']*$qty; $subtotal+=$line; $linesToSave[]=['p'=>$p,'qty'=>$qty,'line'=>$line];
        }
        $deliveryFee=0;
        if($deliveryType==='HOME'){
            $min=(int)setting('min_order','0'); if($subtotal<$min) throw new RuntimeException('حداقل مبلغ سفارش ' . money($min) . ' است.');
            $fee=(int)setting('delivery_fee','0'); $free=(int)setting('free_delivery_above','0');
            $deliveryFee=($free>0 && $subtotal >= $free)?0:$fee;
        }
        $total=$subtotal+$deliveryFee;
        $status=$deliveryType==='POS'?'DELIVERED':'PLACED'; $paid=$deliveryType==='POS'?$total:0;
        $stmt=$pdo->prepare('INSERT INTO sm_orders(code,user_id,customer_name,phone,address,city,notes,delivery_type,payment_method,status,subtotal,delivery_fee,discount,total,paid_amount) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,0,?,?)');
        $stmt->execute([$orderCode,$staff['id']??null,$name,$phone?:null,$address?:null,$city?:null,$notes?:null,$deliveryType,$method,$status,$subtotal,$deliveryFee,$total,$paid]);
        $orderId=(int)$pdo->lastInsertId();
        $itemStmt=$pdo->prepare('INSERT INTO sm_order_items(order_id,product_id,product_name,unit_price,qty,line_total) VALUES(?,?,?,?,?,?)');
        $stockStmt=$pdo->prepare('UPDATE sm_products SET stock=stock-? WHERE id=? AND stock>=?');
        $moveStmt=$pdo->prepare('INSERT INTO sm_inventory_movements(product_id,delta,reason,ref_type,ref_id,user_id,note) VALUES(?,?,?,?,?,?,?)');
        foreach($linesToSave as $line){$p=$line['p'];$qty=$line['qty'];$itemStmt->execute([$orderId,$p['id'],$p['name'],$p['price'],$qty,$line['line']]);$stockStmt->execute([$qty,$p['id'],$qty]);if($stockStmt->rowCount()!==1)throw new RuntimeException('موجودی یکی از کالاها هم‌زمان تغییر کرد؛ دوباره تلاش کنید.');$moveStmt->execute([$p['id'],-$qty,$deliveryType==='POS'?'فروش حضوری':'سفارش اینترنتی',$deliveryType,$orderId,$staff['id']??null,'شماره سفارش '.$orderCode]);}
        log_activity($deliveryType==='POS'?'ثبت فروش حضوری':'ثبت سفارش اینترنتی','سفارش',$orderId,'کد '.$orderCode.'؛ مبلغ '.$total);
        $pdo->commit();
        return ['id'=>$orderId,'code'=>$orderCode,'subtotal'=>$subtotal,'delivery_fee'=>$deliveryFee,'total'=>$total,'payment_method'=>$method];
    } catch(Throwable $e){ if($pdo->inTransaction())$pdo->rollBack(); throw $e; }
}
function adjust_stock(int $productId, int $delta, string $reason, string $note = ''): void {
    if($productId<1 || $delta===0 || abs($delta)>100000) throw new RuntimeException('مقدار تغییر موجودی معتبر نیست.');
    $pdo=db(); $user=current_user();
    try{$pdo->beginTransaction();$stmt=$pdo->prepare('SELECT id,stock,name FROM sm_products WHERE id=? FOR UPDATE');$stmt->execute([$productId]);$p=$stmt->fetch();if(!$p)throw new RuntimeException('محصول پیدا نشد.');$new=(int)$p['stock']+$delta;if($new<0)throw new RuntimeException('موجودی نمی‌تواند منفی شود.');$pdo->prepare('UPDATE sm_products SET stock=? WHERE id=?')->execute([$new,$productId]);$pdo->prepare('INSERT INTO sm_inventory_movements(product_id,delta,reason,user_id,note) VALUES(?,?,?,?,?)')->execute([$productId,$delta,$reason,$user['id']??null,$note]);log_activity('تغییر موجودی','محصول',$productId,$p['name'].'؛ تغییر '.$delta);$pdo->commit();}catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}
function update_order_status(int $orderId,string $newStatus): void {
    $valid=['PLACED','CONFIRMED','PREPARING','ON_THE_WAY','DELIVERED','CANCELLED'];
    if(!in_array($newStatus,$valid,true))throw new RuntimeException('وضعیت سفارش معتبر نیست.');
    $pdo=db(); $user=current_user();
    try{$pdo->beginTransaction();$s=$pdo->prepare('SELECT * FROM sm_orders WHERE id=? FOR UPDATE');$s->execute([$orderId]);$order=$s->fetch();if(!$order)throw new RuntimeException('سفارش پیدا نشد.');$old=$order['status'];
        if($newStatus==='CANCELLED' && $old!=='CANCELLED'){
            if($order['delivery_type']==='POS'||$old==='DELIVERED')throw new RuntimeException('فروش تکمیل‌شده از این بخش لغو نمی‌شود؛ در صورت مرجوعی، موجودی را جداگانه اصلاح کنید.');
            $items=$pdo->prepare('SELECT product_id,qty FROM sm_order_items WHERE order_id=? AND product_id IS NOT NULL');$items->execute([$orderId]);
            $up=$pdo->prepare('UPDATE sm_products SET stock=stock+? WHERE id=?');$mv=$pdo->prepare('INSERT INTO sm_inventory_movements(product_id,delta,reason,ref_type,ref_id,user_id,note) VALUES(?,?,?,?,?,?,?)');
            foreach($items->fetchAll() as $item){$up->execute([(int)$item['qty'],(int)$item['product_id']]);$mv->execute([(int)$item['product_id'],(int)$item['qty'],'بازگشت موجودی سفارش','CANCEL',$orderId,$user['id']??null,'لغو سفارش '.$order['code']]);}
        }
        $pdo->prepare('UPDATE sm_orders SET status=? WHERE id=?')->execute([$newStatus,$orderId]);log_activity('تغییر وضعیت سفارش','سفارش',$orderId,$old.' به '.$newStatus);$pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}
function upload_product_image(): ?string {
    if(empty($_FILES['image']) || (int)($_FILES['image']['error'] ?? UPLOAD_ERR_NO_FILE)===UPLOAD_ERR_NO_FILE)return null;
    $f=$_FILES['image']; if((int)$f['error']!==UPLOAD_ERR_OK)throw new RuntimeException('بارگذاری تصویر ناموفق بود.');if((int)$f['size']>5*1024*1024)throw new RuntimeException('حجم تصویر باید کمتر از ۵ مگابایت باشد.');
    $mime=(new finfo(FILEINFO_MIME_TYPE))->file((string)$f['tmp_name']);$exts=['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'];if(!isset($exts[$mime]))throw new RuntimeException('فقط تصویر JPG، PNG یا WEBP پذیرفته می‌شود.');
    $dir=SM_ROOT.'/uploads';if(!is_dir($dir)||!is_writable($dir))throw new RuntimeException('پوشهٔ uploads قابل نوشتن نیست؛ از پشتیبانی هاست راهنمایی بگیرید.');$name=bin2hex(random_bytes(18)).'.'.$exts[$mime];if(!move_uploaded_file((string)$f['tmp_name'],$dir.'/'.$name))throw new RuntimeException('ذخیرهٔ تصویر انجام نشد.');return 'uploads/'.$name;
}
function product_by_id(int $id): ?array { $s=db()->prepare('SELECT p.*,c.name AS category_name FROM sm_products p LEFT JOIN sm_categories c ON c.id=p.category_id WHERE p.id=?');$s->execute([$id]);$r=$s->fetch();return $r?:null; }
function order_status_title(string $s): string { return ['PLACED'=>'ثبت‌شده','CONFIRMED'=>'تأییدشده','PREPARING'=>'در حال آماده‌سازی','ON_THE_WAY'=>'در مسیر ارسال','DELIVERED'=>'تحویل‌شده','CANCELLED'=>'لغوشده'][$s]??$s; }
