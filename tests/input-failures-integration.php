<?php
require dirname(__DIR__,2).'/_shared/tests/support/stage2-cms.php';
use Acms\Plugins\DF_ReleasePublisher\Services\ReleaseEntryPublisher as Publisher;
$testPdo->exec("INSERT INTO acms_category (category_id,category_blog_id,category_status) VALUES (1,1,'open'),(2,2,'open')");
file_put_contents('valid.json',json_encode(['product'=>'DF_Fixture','version'=>'1.0.0','changes'=>['fixture']]));file_put_contents('invalid.json','{bad');
$products=[['product'=>'DF_Fixture','display_name'=>'Fixture','json_url'=>'valid.json']];$settings=['blog_id'=>1,'category_id'=>1,'user_id'=>1,'status'=>'draft'];
foreach ([['blog_id'=>999],['category_id'=>999],['category_id'=>2],['user_id'=>999]] as $change) {
    $before=stage2Counts(['entry','column','field','fulltext']);$r=Publisher::publishLatest($products,10,$change+$settings);
    stage2Check(!$r['created'] && !empty($r['errors']) && stage2Counts(['entry','column','field','fulltext'])===$before,'invalid destination refused: '.json_encode($change));
}
foreach (['missing.json','invalid.json'] as $file) {
    $r=Publisher::publishLatest([['product'=>'DF_Bad','json_url'=>$file]],10,$settings);
    stage2Check(!$r['created'] && !empty($r['errors']),'feed failure reported: '.$file);
}
$r=Publisher::publishLatest([['product'=>'DF_Bad','json_url'=>'invalid.json'],...$products],10,$settings);
stage2Check(count($r['created'])===1 && count($r['errors'])===1,'mixed products preserve success and error');
$r=Publisher::publishLatest([['product'=>'DF_Bad','json_url'=>'missing.json'],...$products],10,$settings);
stage2Check(count($r['existing'])===1 && !$r['created'] && count($r['errors'])===1,'mixed resend reports existing and error');
stage2Finish();
