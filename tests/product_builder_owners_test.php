<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/../includes/conn.php';
require_once __DIR__.'/../scripts/product_builder/service.php';
function ownerAssert(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
// Every write is connection-local; real products and employees remain unchanged.
foreach(['product_builder_uni_categories','product_builder_boxes','product_builder_products','product_builder_compatibility','product_builder_components','product_builder_channel_listings','product_builder_transfers','orders','order_items'] as $table){
 $ddl=$pdo->query('SHOW CREATE TABLE '.$table)->fetch(PDO::FETCH_NUM)[1];
 $ddl=str_replace('CREATE TABLE','CREATE TEMPORARY TABLE',$ddl);
 $ddl=preg_replace('/^\s*CONSTRAINT[^\n]*\n/m','',$ddl);
 $pdo->exec(preg_replace('/,\s*\)/',"\n)",$ddl));
}
$pdo->exec('CREATE TEMPORARY TABLE employees(id INT PRIMARY KEY,firstname VARCHAR(100),lastname VARCHAR(100),photo VARCHAR(255))');
$pdo->exec("INSERT INTO employees VALUES(101,'Anna','Nováková','avatars/anna photo.png'),(102,'Peter','Tester',NULL)");
$creatorIds=[101,102,999,null];$productIds=[];$transferIds=[];
$productInsert=$pdo->prepare("INSERT INTO product_builder_products(sku,name,bundle_type,category_kind,brand,model,year_range,modelcode,notes,request_key,created_by) VALUES(?,?,'G','specific','Test','Model','2026','OWN1','',?,?)");
$transferInsert=$pdo->prepare("INSERT INTO product_builder_transfers(source_kind,request_key,order_number,title,source_sku,snapshot_json,work_note,created_by,updated_by) VALUES('manual',?,'',?,'','{}','',?,102)");
foreach($creatorIds as $i=>$creator){
 $productInsert->execute(['G_OWNER_TEST_'.$i,'Owner product '.$i,bin2hex(random_bytes(16)),$creator]);$productIds[]=(int)$pdo->lastInsertId();
 $transferInsert->execute([bin2hex(random_bytes(16)),'Owner transfer '.$i,$creator]);$transferIds[]=(int)$pdo->lastInsertId();
}
$products=pb_product_overview($pdo);$transfers=pb_transfer_list($pdo,[]);
ownerAssert($products['pagination']['total']===4&&count($products['rows'])===4,'Owner joins preserve every product and pagination count.');
ownerAssert($transfers['total']===4&&count($transfers['rows'])===4,'Owner joins preserve transfers with missing employees.');
foreach([$products['rows'],$transfers['rows']] as $rows){
 $byCreator=[];foreach($rows as $row)$byCreator[(int)$row['created_by']]=$row;
 ownerAssert($byCreator[101]['owner_name']==='Anna Nováková'&&$byCreator[101]['owner_photo']==='avatars/anna photo.png','Name and photo come from the creator.');
 ownerAssert($byCreator[102]['owner_name']==='Peter Tester'&&$byCreator[102]['owner_photo']===null,'Employees without photos still have a name.');
 ownerAssert($byCreator[999]['owner_name']===''&&$byCreator[999]['owner_photo']===null,'Removed employee retains creator ID without losing the row.');
 ownerAssert($byCreator[0]['owner_name']===''&&$byCreator[0]['owner_photo']===null,'Legacy records without a creator remain visible.');
}
$transfer=pb_transfer_get($pdo,$transferIds[0]);
ownerAssert($transfer['owner_name']==='Anna Nováková','Transfer detail carries its owner for immediate row updates.');
$updated=pb_transfer_save_image($pdo,['id'=>$transfer['id'],'version'=>$transfer['version'],'img_status'=>'ready'],102);
ownerAssert((int)$updated['created_by']===101&&(int)$updated['updated_by']===102&&$updated['owner_name']==='Anna Nováková','Changing preparation state never replaces the original owner.');
$pdo->exec("UPDATE employees SET photo='avatars/new photo.png' WHERE id=101");
ownerAssert(pb_transfer_get($pdo,$transferIds[0])['owner_photo']==='avatars/new photo.png','Current employee photo is used, without copying it into transfer records.');
ownerAssert(pb_product_overview($pdo,'G_OWNER_TEST_0')['rows'][0]['owner_photo']==='avatars/new photo.png','Current photo also refreshes for saved products.');
echo "Owners: creator identity, current photos, null/missing employees, list/detail consistency, pagination and editor changes OK (temporary tables only).\n";
