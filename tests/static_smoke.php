<?php
declare(strict_types=1);
$routes=file_get_contents(__DIR__.'/../routes/web.php');
$seed=file_get_contents(__DIR__.'/../database/seed.php');
$errors=[];
preg_match_all("/\[([A-Za-z]+Controller)::class,'([A-Za-z0-9_]+)'\]/",$routes,$matches,PREG_SET_ORDER);
$controllerMethods=[];
foreach(glob(__DIR__.'/../app/Controllers/*Controller.php') as $file){$name=basename($file,'.php');$src=file_get_contents($file);preg_match_all('/public function ([A-Za-z0-9_]+)\s*\(/',$src,$m);$controllerMethods[$name]=array_flip($m[1]);preg_match_all("/(?:PermissionService::(?:require|allows)\([^,]+,\s*['\"]([^'\"]+)['\"])/",$src,$pm);foreach($pm[1] as $code)if(!preg_match("/['\"]".preg_quote($code,'/')."['\"]\s*=>/",$seed))$errors[]="Permission used but not seeded: {$code} ({$name})";}
foreach($matches as $m)if(!isset($controllerMethods[$m[1]][$m[2]]))$errors[]="Route references missing method: {$m[1]}::{$m[2]}";
foreach(glob(__DIR__.'/../app/Controllers/*Controller.php') as $file){$src=file_get_contents($file);preg_match_all("/View::render\('([^']+)'/",$src,$views);foreach(array_unique($views[1]) as $view)if(!is_file(__DIR__.'/../views/'.$view.'.php'))$errors[]="Missing view wrapper: {$view}.php";}
preg_match_all("/\[['\"]([^'\"]+)['\"],['\"]([^'\"]+)['\"],['\"]\/pricing\/public\/[^'\"]+['\"]\]/",file_get_contents(__DIR__.'/../views/layout.php'),$mm,PREG_SET_ORDER);
foreach($mm as $m)if(!preg_match("/['\"]".preg_quote($m[1],'/')."['\"]\s*=>/",$seed))$errors[]="Menu permission not seeded: {$m[1]}";
$rahkaranController=file_get_contents(__DIR__.'/../app/Controllers/RahkaranRegistrationController.php');
$rahkaranRoutes=file_get_contents(__DIR__.'/../routes/web.php');
$migration=file_get_contents(__DIR__.'/../database/migrate.php');
if(strpos($rahkaranRoutes,'/rahkaran/registration/reject')===false)$errors[]='Missing Rahkaran rejection route';
if(strpos($rahkaranController,'rahkaran_registration_rejections')===false)$errors[]='Missing persisted Rahkaran rejection handling';
if(strpos($migration,'rahkaran_registration_rejections')===false)$errors[]='Missing Rahkaran rejection migration';
if(strpos($rahkaranController,'rahkaran_registration_completed')===false)$errors[]='Missing persisted Rahkaran completion handling';
if(strpos($migration,'rahkaran_registration_completed')===false)$errors[]='Missing Rahkaran completion migration';
$schema=file_get_contents(__DIR__.'/../database/schema.sql');
if(strpos($schema,'rahkaran_registration_completed')===false)$errors[]='Missing Rahkaran completion schema';
if(strpos($rahkaranController,'isset($completedIds[$monitorId])')===false)$errors[]='Completed Rahkaran rows are not excluded from preview';
if(strpos($rahkaranController,'isset($rejectedIds[$monitorId])')===false)$errors[]='Rejected Rahkaran rows are not excluded from preview';
$rahkaranSql=file_get_contents(__DIR__.'/../database/queries/rahkaran_price_list_multi_item_autonumber_test_v6.sql');
$titleAssignmentPattern='/SET\\s+@PriceListTitle\\s*=\\s*CONVERT\\s*\\(\\s*nvarchar\\s*\\(\\s*256\\s*\\)\\s*,\\s*CONCAT\\s*\\(\\s*@PriceListTitlePrefix\\s*,\\s*N\\'-\\',\\s*@PriceListNumber\\s*\\)\\s*\\)\\s*;/i';
if(preg_match($titleAssignmentPattern,$rahkaranSql)!==1)$errors[]='V6 PriceList title assignment pattern did not match the SQL script';
if(strpos($rahkaranSql,'@NumberingRangeID = 77')===false && strpos($rahkaranSql,'@NumberingRangeID bigint = 77')===false)$errors[]='V6 numbering range declaration changed unexpectedly';
$rahkaranService=file_get_contents(__DIR__.'/../app/Services/RahkaranRegistrationService.php');
if(strpos($rahkaranService,'array $items')===false)$errors[]='Rahkaran registration service does not accept multiple PriceList items';
if(strpos($rahkaranController,"\$productGroup['source_key']")===false || strpos($rahkaranController,"\$productGroup['date']")===false || strpos($rahkaranController,"\$agreementIds")===false)$errors[]='Rahkaran shared header grouping key is incomplete';
if(strpos($rahkaranController,"Jalali::fromGregorian(substr(\$group['date'], 0, 10))")===false || strpos($rahkaranController,"\$headerTitle = trim(\$group['source'])")===false)$errors[]='Rahkaran header title is missing company/date/time';
if(strpos($rahkaranService,'string $headerTitle')===false || strpos($rahkaranService,'@PriceListTitle=CONVERT(nvarchar(256), @PriceListTitlePrefix);')===false)$errors[]='Rahkaran header title is not dynamically applied';
if(strpos($rahkaranController,'price_monitor_ids')===false)$errors[]='Selected Pricing row IDs are not tracked through multi-item registration';
if(strpos($rahkaranController,'$fee = ceil($fee);')===false || strpos($rahkaranController,"number_format(\$fee, 0, '.', '')")===false)$errors[]='Rahkaran controller does not round item fees upward to whole units';
if(strpos($rahkaranController,"\$groupFingerprint = strtoupper(substr(hash('sha256', serialize([")===false || strpos($rahkaranController,"' G' . \$groupFingerprint")===false)$errors[]='Rahkaran header title is missing its stable group fingerprint';
$rahkaranView=file_get_contents(__DIR__.'/../views/rahkaran/registration-content.php');
if(strpos($rahkaranView,"'ثبت در راهکاران'")===false || strpos($rahkaranView,'ثبت گروه‌های انتخاب‌شده در دیتابیس تست راهکاران')!==false)$errors[]='Rahkaran registration button label is not updated';
if(strpos($rahkaranService,'$fee = ceil($fee);')===false || strpos($rahkaranService,"number_format(\$fee, 0, '.', '')")===false)$errors[]='Rahkaran service does not enforce whole-unit fee rounding';
$queueController=file_get_contents(__DIR__.'/../app/Controllers/PriceController.php');
$queueView=file_get_contents(__DIR__.'/../views/prices/queue-content.php');
$queueJs=file_get_contents(__DIR__.'/../assets/js/app.js');
if(strpos($queueController,'selected_item_count')===false || strpos($queueView,'name="selected_item_count"')===false || strpos($queueJs,'selected_item_count')===false)$errors[]='Queue form does not verify that all selected products reached the server';
if(strpos($queueController,'has_base_price')!==false || strpos($queueView,'has_base_price')!==false)$errors[]='Queue registration still rejects manually priced products without a historical base price';
if(strpos($queueController,'(float) $priceText <= 0')===false)$errors[]='Queue registration does not validate a positive price for each selected product';
if($errors){fwrite(STDERR,implode(PHP_EOL,$errors).PHP_EOL);exit(1);}
echo "Static smoke test passed.".PHP_EOL;