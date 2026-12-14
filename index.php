<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/views.php';
require_once __DIR__ . '/includes/store.php';
require_once __DIR__ . '/includes/product_import.php';
require_once __DIR__ . '/includes/admin.php';
$uri=(string)($_SERVER['REQUEST_URI']??'/');$path=rawurldecode((string)(parse_url($uri,PHP_URL_PATH)?:'/'));
$base=rtrim((string)($config['app']['base_path']??''),'/');if($base!==''&&str_starts_with($path,$base))$path=substr($path,strlen($base))?:'/';
$path='/'.trim($path,'/');if($path==='//')$path='/';
try{
    if($_SERVER['REQUEST_METHOD']==='POST'){
        if(str_starts_with($path,'/admin'))handle_admin_post($path);else handle_store_post($path);
    }
    if(str_starts_with($path,'/admin'))render_admin_page($path);else render_store_page($path);
}catch(Throwable $e){
    error_log('SuperMarket request failed: '.$e->getMessage());http_response_code(($e instanceof RuntimeException)?400:500);
    $msg=$e instanceof RuntimeException?$e->getMessage():'خطایی در نمایش صفحه رخ داد. چند لحظه بعد دوباره تلاش کنید.';
    if(str_starts_with($path,'/admin'))admin_shell('خطا','<div class="flash error">'.e($msg).'</div><a class="btn btn-light" href="'.e(url('/admin')).'">بازگشت به پنل</a>');else render_page('خطا','<div class="flash error">'.e($msg).'</div><a class="btn btn-light" href="'.e(url('/')).'">بازگشت به فروشگاه</a>');
}
