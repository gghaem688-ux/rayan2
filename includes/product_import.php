<?php
declare(strict_types=1);

/**
 * CSV bulk import for inactive product drafts. Source identifiers remain
 * separate from SKU/barcode; target stock is always NULL until entered later.
 */
function product_import_schema_status(): array {
    try {
        $pdo = db();
        $columns = $pdo->query("SELECT COLUMN_NAME, IS_NULLABLE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='sm_products'")->fetchAll();
        $indexes = $pdo->query("SELECT INDEX_NAME, COLUMN_NAME, NON_UNIQUE, SEQ_IN_INDEX FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='sm_products'")->fetchAll();
    } catch (Throwable $e) {
        return ['ready'=>false,'missing'=>['دسترسی به ساختار پایگاه داده'],'error'=>'ساختار جدول محصولات خوانده نشد.'];
    }
    $map = [];
    foreach ($columns as $column) $map[(string)$column['COLUMN_NAME']] = strtoupper((string)$column['IS_NULLABLE']) === 'YES';
    $requiredNullable = ['sku','unit','price','stock'];
    $requiredColumns = [
        'source_id','source_category','source_current_price_raw','source_old_price_raw',
        'source_price_display','source_price_unit_status','source_price_unit',
        'source_discount_percent','source_listing_note','source_url','source_image_url',
        'source_listing_name','source_listing_page','source_listing_position',
    ];
    $missing = [];
    foreach ($requiredNullable as $name) {
        if (!array_key_exists($name,$map) || !$map[$name]) $missing[] = $name . ' (nullable)';
    }
    foreach ($requiredColumns as $name) if (!array_key_exists($name,$map)) $missing[] = $name;

    $groupedIndexes = [];
    foreach ($indexes as $index) $groupedIndexes[(string)$index['INDEX_NAME']][] = $index;
    $sourceIdUnique = false;
    foreach ($groupedIndexes as $indexRows) {
        if (count($indexRows) === 1 && (string)$indexRows[0]['COLUMN_NAME'] === 'source_id' && (int)$indexRows[0]['NON_UNIQUE'] === 0 && (int)$indexRows[0]['SEQ_IN_INDEX'] === 1) {
            $sourceIdUnique = true;
        }
    }
    if (!$sourceIdUnique) $missing[] = 'شاخص یکتای source_id';
    return ['ready'=>!$missing,'missing'=>$missing,'error'=>''];
}

/** Run only after an authorized manager clicks the schema-preparation button. */
function product_import_prepare_schema(): void {
    $pdo = db();
    $tableExists = (int)$pdo->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='sm_products'")->fetchColumn();
    if (!$tableExists) throw new RuntimeException('جدول محصولات پیدا نشد؛ ابتدا نصب فروشگاه را کامل کنید.');
    if (product_import_schema_status()['ready']) return;

    // No product rows are inserted or changed by these schema-only statements.
    $pdo->exec('ALTER TABLE sm_products MODIFY COLUMN sku VARCHAR(80) NULL DEFAULT NULL');
    $pdo->exec('ALTER TABLE sm_products MODIFY COLUMN unit VARCHAR(40) NULL DEFAULT NULL');
    $pdo->exec('ALTER TABLE sm_products MODIFY COLUMN price BIGINT NULL DEFAULT NULL');
    $pdo->exec('ALTER TABLE sm_products MODIFY COLUMN stock INT NULL DEFAULT NULL');

    $definitions = [
        'source_id' => 'VARCHAR(40) NULL DEFAULT NULL',
        'source_category' => 'VARCHAR(140) NULL DEFAULT NULL',
        'source_current_price_raw' => 'BIGINT NULL DEFAULT NULL',
        'source_old_price_raw' => 'BIGINT NULL DEFAULT NULL',
        'source_price_display' => 'VARCHAR(160) NULL DEFAULT NULL',
        'source_price_unit_status' => 'VARCHAR(80) NULL DEFAULT NULL',
        'source_price_unit' => 'VARCHAR(20) NULL DEFAULT NULL',
        'source_discount_percent' => 'INT NULL DEFAULT NULL',
        'source_listing_note' => 'VARCHAR(180) NULL DEFAULT NULL',
        'source_url' => 'VARCHAR(512) NULL DEFAULT NULL',
        'source_image_url' => 'VARCHAR(512) NULL DEFAULT NULL',
        'source_listing_name' => 'VARCHAR(190) NULL DEFAULT NULL',
        'source_listing_page' => 'INT NULL DEFAULT NULL',
        'source_listing_position' => 'INT NULL DEFAULT NULL',
    ];
    $known = [];
    $cols = $pdo->query("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='sm_products'")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($cols as $column) $known[(string)$column] = true;
    foreach ($definitions as $name=>$definition) {
        if (!isset($known[$name])) $pdo->exec('ALTER TABLE sm_products ADD COLUMN ' . $name . ' ' . $definition);
    }
    if (!product_import_schema_status()['ready']) {
        $pdo->exec('ALTER TABLE sm_products ADD UNIQUE KEY uq_sm_products_source_id (source_id)');
    }
    $after = product_import_schema_status();
    if (!$after['ready']) throw new RuntimeException('آماده‌سازی ساختار کامل نشد: ' . implode('، ',$after['missing']));
}

function product_import_int($raw, string $label, ?int $maximum = null): ?int {
    $value = trim((string)$raw);
    if ($value === '') return null;
    $value = normal_digits($value);
    $value = str_replace([',','٬',' '], '', $value);
    if (!preg_match('/^\d+$/',$value)) throw new RuntimeException($label . ' باید عدد صحیح نامنفی باشد.');
    $number = (int)$value;
    if ($maximum !== null && $number > $maximum) throw new RuntimeException($label . ' بیش از حد مجاز است.');
    return $number;
}

function product_import_source_url(string $value, string $label): ?string {
    $value = trim($value);
    if ($value === '') return null;
    if (strlen($value) > 512 || !filter_var($value,FILTER_VALIDATE_URL) || strtolower((string)parse_url($value,PHP_URL_SCHEME)) !== 'https') {
        throw new RuntimeException($label . ' باید یک نشانی HTTPS معتبر باشد.');
    }
    return $value;
}

function product_import_text(string $value, int $length): string {
    if (function_exists('mb_substr')) return mb_substr($value,0,$length,'UTF-8');
    $characters = [];
    if (preg_match_all('/./us',$value,$characters)) return implode('',array_slice($characters[0],0,$length));
    return substr($value,0,$length*4);
}

/** Read the app-staging CSV by its headers; preserve blank destination cells. */
function product_import_parse_csv(string $path): array {
    if (!is_file($path) || !is_readable($path)) throw new RuntimeException('فایل CSV خوانده نشد.');
    if ((int)filesize($path) > 5*1024*1024) throw new RuntimeException('حجم CSV نباید از ۵ مگابایت بیشتر باشد.');
    $handle = fopen($path,'rb');
    if (!$handle) throw new RuntimeException('فایل CSV باز نشد.');
    try {
        $headers = fgetcsv($handle,0,',','"','');
        if (!is_array($headers) || !$headers) throw new RuntimeException('سطر عنوان ستون‌ها در CSV پیدا نشد.');
        $headers = array_map(static fn($h)=>trim((string)$h),$headers);
        if (isset($headers[0])) $headers[0] = preg_replace('/^\xEF\xBB\xBF/','',$headers[0]) ?? $headers[0];
        if (count($headers) !== count(array_unique($headers))) throw new RuntimeException('نام ستون تکراری در CSV وجود دارد.');
        $positions = array_flip($headers);
        foreach (['name','source_internal_id_not_barcode'] as $required) {
            if (!array_key_exists($required,$positions)) throw new RuntimeException('ستون لازم پیدا نشد: ' . $required);
        }
        $rows=[]; $line=1; $seenIds=[]; $seenSkus=[];
        while (($cells=fgetcsv($handle,0,',','"','')) !== false) {
            $line++;
            if ($cells === [null] || (count($cells)===1 && trim((string)$cells[0])==='')) continue;
            $errors=[];
            if (count($cells) !== count($headers)) {
                $errors[]='تعداد خانه‌های این ردیف با عنوان ستون‌ها برابر نیست.';
                $cells=array_pad(array_slice($cells,0,count($headers)),count($headers),'');
            }
            $raw=[];
            foreach ($headers as $i=>$header) $raw[$header]=trim((string)($cells[$i]??''));
            $name=$raw['name']??'';
            if ($name==='' || preg_match('//u',$name)!==1 || utf8_len($name)>190) $errors[]='نام کالا خالی، UTF-8 نامعتبر یا بیش از ۱۹۰ نویسه است.';
            $sourceId=$raw['source_internal_id_not_barcode']??'';
            if ($sourceId==='' || !preg_match('/^[A-Za-z0-9_-]{1,40}$/',$sourceId)) $errors[]='شناسه داخلی منبع خالی یا نامعتبر است؛ آن را به‌عنوان بارکد پر نکنید.';
            if ($sourceId!=='') {
                $idKey=strtolower($sourceId);
                if (isset($seenIds[$idKey])) $errors[]='شناسه منبع در همین فایل تکراری است.';
                $seenIds[$idKey]=true;
            }
            $sku=trim($raw['sku']??'');
            if ($sku!=='' && !preg_match('/^[A-Za-z0-9_-]{1,80}$/',$sku)) $errors[]='SKU واردشده نامعتبر است.';
            if ($sku!=='') {
                $skuKey=strtolower($sku);
                if (isset($seenSkus[$skuKey])) $errors[]='SKU در همین فایل تکراری است.';
                $seenSkus[$skuKey]=true;
            }
            $description=$raw['description']??'';
            if (strlen($description)>12000) $errors[]='توضیحات بیش از حد طولانی است.';

            $currentRaw=$oldRaw=$price=$oldPrice=$categoryId=null;
            try { $currentRaw=product_import_int($raw['source_current_price_raw']??'','قیمت خام منبع',100000000000); }
            catch (Throwable $e) { $errors[]=$e->getMessage(); }
            try { $oldRaw=product_import_int($raw['source_old_price_raw']??'','قیمت قبلی خام منبع',100000000000); }
            catch (Throwable $e) { $errors[]=$e->getMessage(); }
            try { $price=product_import_int($raw['price']??'','قیمت مقصد',100000000000); }
            catch (Throwable $e) { $errors[]=$e->getMessage(); }
            try { $oldPrice=product_import_int($raw['old_price']??'','قیمت قبلی مقصد',100000000000); }
            catch (Throwable $e) { $errors[]=$e->getMessage(); }
            try { $categoryId=product_import_int($raw['category_id']??'','شناسه دسته‌بندی مقصد',PHP_INT_MAX); }
            catch (Throwable $e) { $errors[]=$e->getMessage(); }
            $discount=null; $listingPage=null; $listingPosition=null;
            try { $discount=product_import_int($raw['source_discount_percent']??'','درصد تخفیف',100); }
            catch (Throwable $e) { $errors[]=$e->getMessage(); }
            try { $listingPage=product_import_int($raw['source_listing_page']??'','شماره صفحه فهرست',100000); }
            catch (Throwable $e) { $errors[]=$e->getMessage(); }
            try { $listingPosition=product_import_int($raw['source_listing_position']??'','جایگاه فهرست',100000); }
            catch (Throwable $e) { $errors[]=$e->getMessage(); }

            $image=trim($raw['image']??'');
            if ($image!=='') {
                if (!preg_match('#^(assets|uploads)/[A-Za-z0-9._/-]{1,500}$#',$image) || preg_match('#(^|/)\.\.?(/|$)#',$image)) {
                    $errors[]='تصویر مقصد باید مسیر محلی assets/ یا uploads/ باشد؛ URL منبع را در image نگذارید.';
                } elseif (!is_file(SM_ROOT.'/'.$image)) {
                    $errors[]='فایل تصویر مقصد در پوشه فروشگاه پیدا نشد.';
                }
            }
            $unit=trim($raw['unit']??'');
            $brand=trim($raw['brand']??'');
            $sourceCategory=trim($raw['source_category']??'');
            if (preg_match('//u',$sourceCategory)!==1 || utf8_len($sourceCategory)>140) $errors[]='نام دسته‌بندی منبع UTF-8 نامعتبر یا بیش از حد طولانی است.';
            if (preg_match('//u',$unit)!==1 || utf8_len($unit)>40) $errors[]='واحد مقصد UTF-8 نامعتبر یا بیش از حد طولانی است.';
            if (preg_match('//u',$brand)!==1 || utf8_len($brand)>120) $errors[]='نام برند UTF-8 نامعتبر یا بیش از حد طولانی است.';
            $sourceUrl=null; $sourceImageUrl=null;
            try { $sourceUrl=product_import_source_url($raw['source_product_url']??'','لینک محصول منبع'); }
            catch (Throwable $e) { $errors[]=$e->getMessage(); }
            try { $sourceImageUrl=product_import_source_url($raw['source_image_url']??'','لینک تصویر منبع'); }
            catch (Throwable $e) { $errors[]=$e->getMessage(); }
            $sourcePriceStatus=trim($raw['source_price_unit_status']??'');
            $sourceDisplay=trim($raw['source_price_display_text']??'');
            $sourceNote=trim($raw['source_listing_note_not_inventory']??'');
            $listingName=trim($raw['source_listing_name']??'');
            if (utf8_len($sourcePriceStatus)>80) $errors[]='شرح واحد قیمت منبع بیش از حد طولانی است.';
            if (utf8_len($sourceDisplay)>160) $errors[]='نمایش متنی قیمت منبع بیش از حد طولانی است.';
            if (utf8_len($sourceNote)>180) $errors[]='یادداشت منبع بیش از حد طولانی است.';
            if (utf8_len($listingName)>190) $errors[]='نام فهرست منبع بیش از حد طولانی است.';

            $rows[]=[
                'line'=>$line,'name'=>$name,'description'=>$description,'sku'=>$sku!==''?$sku:null,
                'unit'=>$unit!==''?$unit:null,'price'=>$price,'old_price'=>$oldPrice,'category_id'=>$categoryId,
                'brand'=>$brand!==''?$brand:null,'image'=>$image!==''?$image:null,
                'source_id'=>$sourceId,'source_category'=>$sourceCategory!==''?$sourceCategory:null,
                'source_current_price_raw'=>$currentRaw,'source_old_price_raw'=>$oldRaw,
                'source_price_display'=>product_import_text($sourceDisplay,160),
                'source_price_unit_status'=>product_import_text($sourcePriceStatus,80),
                'source_discount_percent'=>$discount,
                'source_listing_note'=>product_import_text($sourceNote,180),
                'source_url'=>$sourceUrl,'source_image_url'=>$sourceImageUrl,
                'source_listing_name'=>product_import_text($listingName,190),
                'source_listing_page'=>$listingPage,'source_listing_position'=>$listingPosition,
                'errors'=>$errors,
            ];
        }
        if (!$rows) throw new RuntimeException('CSV هیچ ردیف محصولی ندارد.');
        if (count($rows)>1000) throw new RuntimeException('حداکثر ۱۰۰۰ ردیف در هر بار قابل بررسی است.');
        return $rows;
    } finally { fclose($handle); }
}

function product_import_category_catalog(): array {
    $all = db()->query('SELECT id,name,active FROM sm_categories ORDER BY name,id')->fetchAll();
    $byId=[]; $activeById=[]; $activeByName=[]; $allNames=[];
    foreach ($all as $category) {
        $id=(int)$category['id']; $name=(string)$category['name'];
        $byId[$id]=$category; $allNames[$name]=true;
        if ((int)$category['active']===1) {
            $activeById[$id]=$category;
            if (!array_key_exists($name,$activeByName)) $activeByName[$name]=$id;
            else $activeByName[$name]=null;
        }
    }
    return ['all_by_id'=>$byId,'active_by_id'=>$activeById,'active_by_name'=>$activeByName,'all_names'=>$allNames];
}

function product_import_existing_ids(array $rows): array {
    $ids=[];
    foreach ($rows as $row) if (!empty($row['source_id'])) $ids[(string)$row['source_id']]=true;
    if (!$ids) return [];
    $existing=[];
    foreach (array_chunk(array_keys($ids),300) as $chunk) {
        $marks=implode(',',array_fill(0,count($chunk),'?'));
        $stmt=db()->prepare("SELECT source_id FROM sm_products WHERE source_id IN ($marks)");
        $stmt->execute($chunk);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) $existing[strtolower((string)$id)]=true;
    }
    return $existing;
}

/** Report unresolved destination categories without guessing a fuzzy match. */
function product_import_category_report(array $rows, array $existingIds, array $mappings = [], bool $createMissing = false, bool $canCreate = false, ?array $catalog = null): array {
    $catalog=$catalog??product_import_category_catalog();
    $unresolved=0; $uncreatable=0; $sources=[]; $creatable=[]; $rowStates=[];
    foreach ($rows as $row) {
        $line=(int)$row['line'];
        if (isset($existingIds[strtolower((string)$row['source_id'])])) { $rowStates[$line]='duplicate'; continue; }
        if (!empty($row['errors'])) { $rowStates[$line]='error'; continue; }
        $ok=false; $canCreateThis=false; $reason='دسته مقصد هنوز نگاشت نشده است.';
        if ($row['category_id']!==null) {
            $ok=isset($catalog['active_by_id'][(int)$row['category_id']]);
            if (!$ok) $reason='شناسه دسته مقصد در فایل پیدا نشد یا دسته غیرفعال است.';
        } elseif ($row['source_category']!==null) {
            $source=(string)$row['source_category'];
            if (array_key_exists($source,$mappings)) {
                $ok=isset($catalog['active_by_id'][(int)$mappings[$source]]);
                if (!$ok) $reason='نگاشت ذخیره‌شده به دسته فعال معتبری اشاره نمی‌کند.';
            } elseif (array_key_exists($source,$catalog['active_by_name'])) {
                $ok=$catalog['active_by_name'][$source]!==null;
                if (!$ok) $reason='چند دسته فعال با همین نام وجود دارد؛ نگاشت دستی لازم است.';
            } else {
                $canCreateThis=$canCreate && !isset($catalog['all_names'][$source]);
                if ($canCreateThis) $creatable[$source]=true;
                elseif (isset($catalog['all_names'][$source])) $reason='دسته‌ای با این نام غیرفعال است؛ آن را فعال یا به دسته فعال دیگری نگاشت کنید.';
            }
            if (!$ok && $source!=='') $sources[$source]=$reason;
        } else {
            $reason='دسته منبع و شناسه دسته مقصد هر دو خالی‌اند؛ category_id را در CSV نگاشت کنید.';
        }
        if (!$ok && $createMissing && $canCreateThis) $ok=true;
        if (!$ok) {
            $unresolved++;
            if (!$canCreateThis) $uncreatable++;
            $rowStates[$line]=$reason;
        } else {
            $rowStates[$line]=$canCreateThis && $createMissing?'دسته تازه با نام منبع ساخته می‌شود':'دسته مقصد نگاشت شده';
        }
    }
    return [
        'unresolved_rows'=>$unresolved,'uncreatable_rows'=>$uncreatable,
        'sources'=>array_keys($sources),'creatable_sources'=>array_keys($creatable),
        'row_states'=>$rowStates,
    ];
}

function product_import_commit(array $rows, string $priceMapping, bool $createMissingCategories, array $categoryMappings = []): array {
    if (!in_array($priceMapping,['unset','toman'],true)) throw new RuntimeException('روش نگاشت قیمت معتبر نیست.');
    foreach ($rows as $row) if (!empty($row['errors'])) throw new RuntimeException('ابتدا خطاهای ردیف‌های CSV را برطرف کنید.');
    $schema=product_import_schema_status();
    if (!$schema['ready']) throw new RuntimeException('ابتدا مدیر فروشگاه باید ساختار پایگاه داده را از همین صفحه آماده کند.');
    $canCreate=can_access('categories');
    if ($createMissingCategories && !$canCreate) throw new RuntimeException('فقط مدیر فروشگاه می‌تواند هنگام ورود گروهی دسته مقصد تازه بسازد.');
    $existingIds=product_import_existing_ids($rows);
    $initialCatalog=product_import_category_catalog();
    $initialReport=product_import_category_report($rows,$existingIds,$categoryMappings,$createMissingCategories,$canCreate,$initialCatalog);
    if ($initialReport['unresolved_rows']>0) {
        throw new RuntimeException('ورود متوقف شد: برای '.$initialReport['unresolved_rows'].' ردیف، دسته مقصد روشن نیست. ابتدا نگاشت دسته را ذخیره کنید یا (با دسترسی مدیر) ساخت دسته‌های تازه را تأیید کنید.');
    }

    $pdo=db(); $inserted=0; $skipped=count($existingIds); $categoriesCreated=0;
    try {
        $pdo->beginTransaction();
        $categoryCatalog=product_import_category_catalog();
        $freshReport=product_import_category_report($rows,$existingIds,$categoryMappings,$createMissingCategories,$canCreate,$categoryCatalog);
        if ($freshReport['unresolved_rows']>0) throw new RuntimeException('نگاشت دسته مقصد هنگام ورود تغییر کرده است؛ پیش‌نمایش را تازه کنید.');
        $insertCategory=$pdo->prepare('INSERT INTO sm_categories(name,slug,icon,parent_id,sort_order,active) VALUES(?,?,?,NULL,0,1)');
        $insert=$pdo->prepare('INSERT INTO sm_products(name,slug,description,sku,unit,price,old_price,max_per_order,max_per_customer,customer_limit_start,customer_limit_end,stock,low_stock,image,category_id,brand,active,featured,bestseller,is_new,source_id,source_category,source_current_price_raw,source_old_price_raw,source_price_display,source_price_unit_status,source_price_unit,source_discount_percent,source_listing_note,source_url,source_image_url,source_listing_name,source_listing_page,source_listing_position) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $checkSku=$pdo->prepare('SELECT id FROM sm_products WHERE sku=? LIMIT 1');
        foreach ($rows as $row) {
            if (isset($existingIds[strtolower((string)$row['source_id'])])) continue;
            $sku=$row['sku'];
            if ($sku!==null) {
                $checkSku->execute([$sku]);
                if ($checkSku->fetchColumn()) throw new RuntimeException('SKU «'.$sku.'» در پایگاه داده از قبل استفاده شده است؛ فایل را اصلاح و دوباره پیش‌نمایش کنید.');
            }

            $categoryId=null;
            if ($row['category_id']!==null) {
                $categoryId=(int)$row['category_id'];
                if (!isset($categoryCatalog['active_by_id'][$categoryId])) throw new RuntimeException('دسته مقصد انتخاب‌شده برای «'.$row['name'].'» فعال یا معتبر نیست.');
            } elseif ($row['source_category']!==null) {
                $source=(string)$row['source_category'];
                if (array_key_exists($source,$categoryMappings)) {
                    $categoryId=(int)$categoryMappings[$source];
                    if (!isset($categoryCatalog['active_by_id'][$categoryId])) throw new RuntimeException('نگاشت دسته مقصد برای «'.$source.'» دیگر معتبر نیست.');
                } elseif (array_key_exists($source,$categoryCatalog['active_by_name']) && $categoryCatalog['active_by_name'][$source]!==null) {
                    $categoryId=(int)$categoryCatalog['active_by_name'][$source];
                } elseif ($createMissingCategories && $canCreate && !isset($categoryCatalog['all_names'][$source]) && !array_key_exists($source,$categoryCatalog['active_by_name'])) {
                    $insertCategory->execute([$source,slug_key($source),'🛒']);
                    $categoryId=(int)$pdo->lastInsertId(); $categoriesCreated++;
                    $created=['id'=>$categoryId,'name'=>$source,'active'=>1];
                    $categoryCatalog['all_by_id'][$categoryId]=$created;
                    $categoryCatalog['active_by_id'][$categoryId]=$created;
                    $categoryCatalog['active_by_name'][$source]=$categoryId;
                    $categoryCatalog['all_names'][$source]=true;
                } else {
                    throw new RuntimeException('دسته مقصد برای «'.$row['name'].'» نگاشت نشده است؛ ردیف وارد نشد.');
                }
            } else {
                throw new RuntimeException('برای «'.$row['name'].'» دسته مقصد لازم است؛ ردیف وارد نشد.');
            }

            // Manually filled app price cells are already target values; raw source
            // prices are copied only after an explicit confirmation that they are Toman.
            $price=$row['price']; $oldPrice=$row['old_price'];
            if ($price===null && $priceMapping==='toman') $price=$row['source_current_price_raw'];
            if ($oldPrice===null && $priceMapping==='toman') $oldPrice=$row['source_old_price_raw'];
            $priceUnit=($row['price']!==null || $row['old_price']!==null || ($priceMapping==='toman' && ($row['source_current_price_raw']!==null || $row['source_old_price_raw']!==null)))?'toman':null;
            $insert->execute([
                $row['name'],slug_key($row['name']),$row['description']!==''?$row['description']:null,
                $sku,$row['unit'],$price,$oldPrice,null,null,null,null,
                null,5,$row['image'],$categoryId,$row['brand'],
                0,0,0,0,$row['source_id'],$row['source_category'],
                $row['source_current_price_raw'],$row['source_old_price_raw'],
                $row['source_price_display']!==''?$row['source_price_display']:null,
                $row['source_price_unit_status']!==''?$row['source_price_unit_status']:null,
                $priceUnit,$row['source_discount_percent'],
                $row['source_listing_note']!==''?$row['source_listing_note']:null,
                $row['source_url'],$row['source_image_url'],
                $row['source_listing_name']!==''?$row['source_listing_name']:null,
                $row['source_listing_page'],$row['source_listing_position'],
            ]);
            $inserted++;
        }
        log_activity('ورود گروهی کالا','محصول',null,'افزوده شد: '.$inserted.'؛ رد شد چون تکراری بود: '.$skipped.'؛ دسته جدید: '.$categoriesCreated.'؛ کالاها غیرفعال و موجودی خالی ماند.');
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    return ['inserted'=>$inserted,'skipped'=>$skipped,'categories_created'=>$categoriesCreated];
}

function product_import_admin_page(): void {
    require_access('products');
    $schema=product_import_schema_status();
    $preview=$_SESSION['_product_import_preview']??null;
    $mappings=$_SESSION['_product_import_category_mappings']??[];
    if (!is_array($mappings)) $mappings=[];
    $existing=[]; $categoryCatalog=null;
    if (is_array($preview) && !empty($preview['rows'])) {
        if ($schema['ready']) {
            try { $existing=product_import_existing_ids($preview['rows']); } catch (Throwable $e) { $existing=[]; }
        }
        try { $categoryCatalog=product_import_category_catalog(); } catch (Throwable $e) { $categoryCatalog=['all_by_id'=>[],'active_by_id'=>[],'active_by_name'=>[],'all_names'=>[]]; }
    }
    $canCreateCategories=can_access('categories');
    ob_start(); ?>
    <div class="section-toolbar"><a class="btn btn-light btn-sm" href="<?php echo e(url('/admin/products')); ?>">بازگشت به محصولات</a></div>
    <section class="panel">
      <h2>ورود گروهی از CSV</h2>
      <p class="muted" style="line-height:2">فایل <code>gharchakmarket_app_staging.csv</code> را انتخاب کنید. ابتدا فقط پیش‌نمایش انجام می‌شود؛ هیچ محصولی تا زدن دکمهٔ نهایی و تأیید دوم ثبت نخواهد شد.</p>
      <div class="notice" style="line-height:2">موجودی مقصد در این واردکننده همیشه خالی (NULL) می‌ماند؛ شناسهٔ منبع در فیلدی جداگانه ذخیره می‌شود و هیچ‌گاه SKU/بارکد نیست. محصولات پس از ورود غیرفعال می‌مانند.</div>
    </section>
    <?php if (!$schema['ready']): ?>
      <section class="panel" style="margin-top:14px"><h2>یک‌بار آماده‌سازی ساختار لازم است</h2><p class="muted" style="line-height:2">برای نگهداری جداگانهٔ شناسه و قیمت خام منبع، و خالی‌ماندن امنِ قیمت، SKU، واحد و موجودیِ مقصد، ساختار جدول محصولات باید به‌روزرسانی شود. این کار ردیف محصولی ثبت یا موجودی را تغییر نمی‌دهد؛ فقط ستون‌ها و شاخص‌های جدول را آماده می‌کند.</p>
      <?php if (!empty($schema['missing'])): ?><p class="muted">موارد نیازمند آماده‌سازی: <?php echo e(implode('،',$schema['missing'])); ?></p><?php endif; ?>
      <?php if (can_access('settings')): ?><form method="post" action="<?php echo e(url('/admin/products/import')); ?>" onsubmit="return confirm('فقط ساختار جدول محصولات آماده می‌شود؛ هیچ کالایی وارد نمی‌شود. ادامه می‌دهید؟')"><?php echo csrf_input(); ?><input type="hidden" name="action" value="prepare_schema"><button class="btn btn-primary">آماده‌سازی ساختار (بدون ثبت محصول)</button></form><?php else: ?><div class="notice">برای اجرای یک‌بارهٔ آماده‌سازی ساختار، از مدیر فروشگاه بخواهید همین صفحه را باز کند.</div><?php endif; ?></section>
    <?php else: ?>
      <div class="notice" style="margin-top:14px">ساختار لازم آماده است. ستون‌های <code>source_*_raw</code> مرجع منبع‌اند؛ قیمت مقصد از آن‌ها پر نمی‌شود مگر با انتخاب و تأیید صریحِ واحد تومان.</div>
    <?php endif; ?>
    <section class="panel" style="margin-top:14px"><h2>۱) انتخاب فایل و ساخت پیش‌نمایش</h2><form method="post" action="<?php echo e(url('/admin/products/import')); ?>" enctype="multipart/form-data"><?php echo csrf_input(); ?><input type="hidden" name="action" value="preview"><div class="field"><label>فایل CSV UTF-8</label><input type="file" name="csv_file" accept=".csv,text/csv" required></div><button class="btn btn-primary" style="margin-top:12px">نمایش پیش‌نمایش</button></form></section>
    <?php if (is_array($preview) && !empty($preview['rows'])):
        $rows=$preview['rows']; $errorCount=0; $priceCount=0; $unpriced=0; $sourceCategories=[]; $duplicateCount=0;
        foreach($rows as $row){ if(!empty($row['errors']))$errorCount++; if($row['source_current_price_raw']!==null)$priceCount++;else $unpriced++; if($row['source_category']!==null)$sourceCategories[$row['source_category']]=true; if(isset($existing[strtolower((string)$row['source_id'])]))$duplicateCount++; }
        $catalog=$categoryCatalog??['all_by_id'=>[],'active_by_id'=>[],'active_by_name'=>[],'all_names'=>[]];
        $categoryReport=product_import_category_report($rows,$existing,$mappings,false,$canCreateCategories,$catalog);
        $categoryReportWithCreate=product_import_category_report($rows,$existing,$mappings,true,$canCreateCategories,$catalog);
        $canCommitWithoutCreate=$schema['ready']&&$errorCount===0&&$categoryReport['unresolved_rows']===0;
        $canCommitWithCreate=$schema['ready']&&$errorCount===0&&$canCreateCategories&&$categoryReportWithCreate['unresolved_rows']===0&&$categoryReport['unresolved_rows']>0;
        $canCommit=$canCommitWithoutCreate||$canCommitWithCreate;
        $targetCategories=array_values($catalog['active_by_id']);
    ?>
      <section class="panel" style="margin-top:14px"><div class="section-toolbar"><h2>۲) بازبینی فایل: <?php echo e($preview['filename']??'CSV'); ?></h2><form method="post" action="<?php echo e(url('/admin/products/import')); ?>"><?php echo csrf_input(); ?><input type="hidden" name="action" value="clear"><button class="btn btn-light btn-sm">پاک‌کردن پیش‌نمایش</button></form></div>
      <div class="stats-grid"><div class="stat-card"><small>ردیف‌ها</small><strong><?php echo fa_digits((string)count($rows)); ?></strong></div><div class="stat-card"><small>قیمت خام منبع</small><strong><?php echo fa_digits((string)$priceCount); ?></strong></div><div class="stat-card"><small>بدون قیمت خام</small><strong><?php echo fa_digits((string)$unpriced); ?></strong></div><div class="stat-card"><small>شناسه‌هایی که قبلاً وارد شده‌اند</small><strong><?php echo fa_digits((string)$duplicateCount); ?></strong></div></div>
      <p class="muted">دسته‌بندی‌های منبع: <?php echo fa_digits((string)count($sourceCategories)); ?> · ردیف‌های دارای خطا: <?php echo fa_digits((string)$errorCount); ?> · ردیف‌های بدون دسته مقصد روشن: <?php echo fa_digits((string)$categoryReport['unresolved_rows']); ?>.</p>
      <?php if($errorCount): ?><div class="flash error">تا رفع خطاهای CSV، ورود فعال نمی‌شود.</div><?php endif; ?>
      <?php if($categoryReport['unresolved_rows']>0): ?><div class="notice" style="margin:12px 0">ورود نهایی برای ردیف‌های بدون دستهٔ مقصد متوقف است. نام مشابه حدس زده نمی‌شود؛ دسته را در جدول زیر نگاشت کنید، یا مدیر می‌تواند صریحاً دسته‌های تازه با همان نام منبع بسازد. اگر نام دستهٔ منبع خالی است، ستون <code>category_id</code> را در CSV پر کنید.</div><?php endif; ?>
      <?php if($categoryReport['sources'] && $targetCategories): ?>
        <section class="panel" style="margin:12px 0"><h3>نگاشت صریح دسته‌های منبع به دسته‌های فعال اپ</h3><p class="muted">این مرحله فقط نگاشت را در نشست شما ذخیره می‌کند؛ هنوز محصول یا دسته‌ای ساخته نمی‌شود.</p><form method="post" action="<?php echo e(url('/admin/products/import')); ?>"><?php echo csrf_input(); ?><input type="hidden" name="action" value="save_category_mappings"><div class="table-wrap"><table class="data-table"><thead><tr><th>دسته منبع</th><th>دسته مقصد در اپ</th></tr></thead><tbody>
        <?php foreach($categoryReport['sources'] as $sourceName): $mappingKey=hash('sha256',(string)$sourceName); $selectedId=(int)($mappings[$sourceName]??0); ?><tr><td><?php echo e($sourceName); ?></td><td><select name="category_mapping[<?php echo e($mappingKey); ?>]"><option value="0">— انتخاب نشده —</option><?php foreach($targetCategories as $target): ?><option value="<?php echo (int)$target['id']; ?>" <?php echo $selectedId===(int)$target['id']?'selected':''; ?>><?php echo e($target['name']); ?> · #<?php echo fa_digits((string)$target['id']); ?></option><?php endforeach; ?></select></td></tr><?php endforeach; ?>
        </tbody></table></div><button class="btn btn-light" style="margin-top:12px">ذخیرهٔ نگاشت دسته‌ها (بدون ورود کالا)</button></form></section>
      <?php elseif($categoryReport['sources'] && !$targetCategories): ?><div class="notice">هنوز دستهٔ فعال مقصدی در اپ نیست. مدیر می‌تواند دسته‌های تازه را در مرحلهٔ ورود ایجاد کند، یا ابتدا دسته‌های مقصد را در پنل بسازد.</div><?php endif; ?>
      <div class="table-wrap"><table class="data-table"><thead><tr><th>ردیف</th><th>نام محصول</th><th>دسته منبع</th><th>قیمت خام منبع</th><th>شناسه منبع (بارکد نیست)</th><th>بررسی</th></tr></thead><tbody>
      <?php foreach(array_slice($rows,0,25) as $row): $lineState=$categoryReport['row_states'][(int)$row['line']]??'دسته مقصد بررسی شود'; ?><tr><td><?php echo fa_digits((string)$row['line']); ?></td><td><?php echo e($row['name']); ?></td><td><?php echo e($row['source_category']??'—'); ?></td><td><?php echo $row['source_current_price_raw']===null?'—':fa_digits(number_format((int)$row['source_current_price_raw'])); ?><?php if($row['source_price_unit_status']!==''): ?><small class="muted"> · <?php echo e($row['source_price_unit_status']); ?></small><?php endif; ?></td><td><?php echo e($row['source_id']); ?></td><td><?php echo !empty($row['errors'])?e(implode('؛ ',$row['errors'])):(isset($existing[strtolower((string)$row['source_id'])])?'از قبل وارد شده؛ دوباره ثبت نمی‌شود':e($lineState)); ?></td></tr><?php endforeach; ?>
      </tbody></table></div><?php if(count($rows)>25): ?><p class="muted">۲۵ ردیف اول نمایش داده شده‌اند؛ همهٔ ردیف‌ها اعتبارسنجی و در شمارش‌ها لحاظ شده‌اند.</p><?php endif; ?>
      <form method="post" action="<?php echo e(url('/admin/products/import')); ?>" style="margin-top:18px" onsubmit="return confirm('فقط پیش‌نویس‌های غیرفعال ثبت می‌شوند؛ موجودی خالی می‌ماند و شناسه منبع بارکد نیست. ورود را تأیید می‌کنید؟')"><?php echo csrf_input(); ?><input type="hidden" name="action" value="commit">
        <div class="form-grid"><div class="field"><label>قیمت خام منبع</label><select name="price_mapping"><option value="unset">فعلاً قیمت مقصد خالی بماند (پیش‌فرض ایمن)</option><option value="toman">منبع تومان است؛ عدد خام را بدون تغییر به قیمت تومان اپ منتقل کن</option></select><small class="muted">اگر واحد قیمت را نمی‌دانی، گزینهٔ اول را انتخاب کن. هیچ تبدیل ریال/تومان یا گردکردنی انجام نمی‌شود.</small></div><div class="field">
        <?php if($canCreateCategories && $categoryReport['creatable_sources']): ?><label><input type="checkbox" name="create_categories" value="1" <?php echo $canCommitWithCreate&&!$canCommitWithoutCreate?'required':''; ?>> برای دسته‌های منبعیِ بدون همتای مقصد، دستهٔ جدیدِ سطح‌بالا با همان نام بساز</label><small class="muted">این انتخاب صریحاً دسته‌های اپ را ایجاد می‌کند؛ نام مشابه حدس زده یا به دسته‌ای دیگر وصل نمی‌شود.</small><?php else: ?><small class="muted">دسته‌های مقصد باید با انتخاب بالا یا ستون <code>category_id</code> در CSV نگاشت شوند.</small><?php endif; ?></div></div>
        <div class="notice" style="margin:14px 0">ورود نهایی: همهٔ محصولات غیرفعال، موجودی NULL/خالی، SKU و واحد خالی مگر اینکه خودت در CSV مقدار معتبر گذاشته باشی. قیمت خام منبع جداگانه نگهداری می‌شود و فقط پس از تأیید صریحِ تومان به قیمت مقصد می‌رود.</div>
        <label style="display:block;margin:12px 0"><input type="checkbox" name="confirm_drafts" value="1" required> تأیید می‌کنم این‌ها پیش‌نویس غیرفعال هستند و بعداً قیمت، SKU، واحد و موجودی را بازبینی می‌کنم.</label>
        <button class="btn btn-primary" <?php echo $canCommit?'':'disabled'; ?>>ثبت پیش‌نویس‌ها در پایگاه داده</button>
      </form></section>
    <?php endif; ?>
    <?php $content=(string)ob_get_clean(); admin_shell('ورود گروهی محصولات',$content);
}

function handle_product_import_post(): never {
    require_access('products');
    verify_csrf();
    $action=(string)($_POST['action']??'');
    if ($action==='prepare_schema') {
        if (!can_access('settings')) throw new RuntimeException('فقط مدیر فروشگاه می‌تواند ساختار پایگاه داده را آماده کند.');
        product_import_prepare_schema();
        log_activity('آماده‌سازی ورود گروهی','ساختار','sm_products','ستون‌های nullable و مشخصات منبع آماده شد؛ محصولی وارد نشد.');
        flash('success','ساختار آماده شد؛ هیچ محصولی ثبت نشد. حالا CSV را پیش‌نمایش کنید.');
        redirect('/admin/products/import');
    }
    if ($action==='preview') {
        $file=$_FILES['csv_file']??null;
        if (!is_array($file) || (int)($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK) throw new RuntimeException('بارگذاری CSV انجام نشد. فایل را دوباره انتخاب کنید.');
        $rows=product_import_parse_csv((string)$file['tmp_name']);
        $_SESSION['_product_import_preview']=['rows'=>$rows,'filename'=>product_import_text(basename((string)$file['name']),120),'created_at'=>time()];
        unset($_SESSION['_product_import_category_mappings']);
        flash('success','پیش‌نمایش آماده شد؛ هنوز هیچ محصولی ثبت نشده است.');
        redirect('/admin/products/import');
    }
    if ($action==='save_category_mappings') {
        $preview=$_SESSION['_product_import_preview']??null;
        if (!is_array($preview) || empty($preview['rows'])) throw new RuntimeException('ابتدا CSV را پیش‌نمایش کنید.');
        $sourceKeys=[];
        foreach ($preview['rows'] as $row) if ($row['source_category']!==null) $sourceKeys[hash('sha256',(string)$row['source_category'])]=(string)$row['source_category'];
        $activeCategories=product_import_category_catalog()['active_by_id'];
        $clean=[];
        foreach ((array)($_POST['category_mapping']??[]) as $key=>$rawId) {
            if (!isset($sourceKeys[(string)$key])) throw new RuntimeException('کلید نگاشت دسته معتبر نیست؛ CSV را دوباره پیش‌نمایش کنید.');
            $targetId=product_import_int($rawId,'شناسه دسته مقصد',PHP_INT_MAX);
            if ($targetId===null || $targetId===0) continue;
            if (!isset($activeCategories[$targetId])) throw new RuntimeException('دسته مقصد انتخاب‌شده فعال یا معتبر نیست.');
            $clean[$sourceKeys[(string)$key]]=$targetId;
        }
        $_SESSION['_product_import_category_mappings']=$clean;
        flash('success','نگاشت دسته‌ها فقط در پیش‌نمایش ذخیره شد؛ هنوز هیچ محصول یا دسته‌ای ثبت نشده است.');
        redirect('/admin/products/import');
    }
    if ($action==='clear') {
        unset($_SESSION['_product_import_preview'],$_SESSION['_product_import_category_mappings']);
        flash('success','پیش‌نمایش پاک شد؛ هیچ محصولی تغییر نکرد.');
        redirect('/admin/products/import');
    }
    if ($action==='commit') {
        if (empty($_POST['confirm_drafts'])) throw new RuntimeException('برای ادامه، تأییدِ ورود به شکل پیش‌نویس را علامت بزنید.');
        $preview=$_SESSION['_product_import_preview']??null;
        if (!is_array($preview) || empty($preview['rows'])) throw new RuntimeException('پیش‌نمایش CSV پیدا نشد؛ فایل را دوباره بارگذاری کنید.');
        if ((int)($preview['created_at']??0)<time()-3600) throw new RuntimeException('پیش‌نمایش بیش از یک ساعت قدیمی است؛ فایل را دوباره بارگذاری کنید.');
        $result=product_import_commit($preview['rows'],(string)($_POST['price_mapping']??'unset'),!empty($_POST['create_categories']),(array)($_SESSION['_product_import_category_mappings']??[]));
        unset($_SESSION['_product_import_preview'],$_SESSION['_product_import_category_mappings']);
        flash('success','ورود انجام شد: '.$result['inserted'].' پیش‌نویس غیرفعال؛ '.$result['skipped'].' مورد تکراری رد شد؛ '.$result['categories_created'].' دسته ساخته شد. موجودی هیچ‌کدام وارد نشد.');
        redirect('/admin/products');
    }
    throw new RuntimeException('عملیات ورود گروهی معتبر نیست.');
}
