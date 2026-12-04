<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
// Existing fixtures shadow every mutated product/order table with connection-local temporary tables.
require __DIR__.'/product_builder_manual_transfers_test.php';
$pdo->exec("INSERT INTO order_items SELECT 99,order_id,title,sku,custom_label,item_type_code,qty,product_url,options_json,internal_options_json,NULL FROM order_items WHERE id=11");
$sourceBefore=$pdo->query('SELECT * FROM order_items ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$ordersBefore=$pdo->query('SELECT * FROM orders ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$productsBefore=$pdo->query('SELECT * FROM product_builder_products ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$componentsBefore=$pdo->query('SELECT * FROM product_builder_components ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$newManual=static fn()=>pb_save_manual_transfer($pdo,['request_key'=>bin2hex(random_bytes(16)),'title'=>'Transfer deletion test','source_sku'=>'DELETE-TEST'],81);
foreach(['','skip','gen','ready'] as $state){
 $transfer=$newManual();
 if($state!=='')$transfer=pb_transfer_save_image($pdo,['id'=>$transfer['id'],'version'=>$transfer['version'],'img_status'=>$state],82);
 $deleted=pb_delete_transfer($pdo,['id'=>$transfer['id'],'version'=>$transfer['version']]);
 transferAssert($deleted===(int)$transfer['id'],'Deleted ID returned.');
 transferReject(fn()=>pb_transfer_get($pdo,$deleted));
}
$automatic=pb_create_transfer($pdo,99,1,$definitions,81);$automatic=pb_transfer_get($pdo,(int)$automatic['id']);
pb_delete_transfer($pdo,['id'=>$automatic['id'],'version'=>$automatic['version']]);
$again=pb_create_transfer($pdo,99,1,$definitions,81);
transferAssert((int)$again['id']!==(int)$automatic['id'],'Deleted automatic transfer can be created again from its source order.');
$stale=$newManual();
$changed=pb_transfer_save_image($pdo,['id'=>$stale['id'],'version'=>$stale['version'],'img_status'=>'ready'],82);
transferReject(fn()=>pb_delete_transfer($pdo,['id'=>$stale['id'],'version'=>$stale['version']]));
transferAssert(pb_transfer_get($pdo,(int)$stale['id'])['img_status']==='ready','Stale delete preserves newer operator changes.');
$completed=$pdo->query("SELECT id,version FROM product_builder_transfers WHERE status='completed' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
transferAssert((bool)$completed,'Completed fixture is present.');
transferReject(fn()=>pb_delete_transfer($pdo,$completed));
$linked=$newManual();$productId=(int)$productsBefore[0]['id'];
$pdo->prepare("UPDATE product_builder_transfers SET product_id=? WHERE id=?")->execute([$productId,$linked['id']]);
transferReject(fn()=>pb_delete_transfer($pdo,['id'=>$linked['id'],'version'=>$linked['version']]));
$completeOnly=$newManual();$pdo->prepare("UPDATE product_builder_transfers SET status='completed' WHERE id=?")->execute([$completeOnly['id']]);
transferReject(fn()=>pb_delete_transfer($pdo,['id'=>$completeOnly['id'],'version'=>$completeOnly['version']]));
foreach([[],['id'=>[],'version'=>1],['id'=>0,'version'=>1],['id'=>-1,'version'=>1],['id'=>'1 OR 1=1','version'=>1],['id'=>$changed['id'],'version'=>[]],['id'=>$changed['id'],'version'=>0],['id'=>999999999,'version'=>1]] as $bad)transferReject(fn()=>pb_delete_transfer($pdo,$bad));
transferAssert(!$pdo->inTransaction(),'Failed deletions roll back their transaction.');
transferAssert($pdo->query('SELECT * FROM order_items ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)===$sourceBefore,'Source items remain untouched.');
transferAssert($pdo->query('SELECT * FROM orders ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)===$ordersBefore,'Source orders remain untouched.');
transferAssert($pdo->query('SELECT * FROM product_builder_products ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)===$productsBefore,'Existing products remain untouched.');
transferAssert($pdo->query('SELECT * FROM product_builder_components ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)===$componentsBefore,'Existing components remain untouched.');
echo "Transfer deletion: manual/automatic preparation states, repeat transfer, stale versions, completed/linked guards and untouched orders/products OK (temporary tables only).\n";
