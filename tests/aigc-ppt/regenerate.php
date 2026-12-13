<?php
declare(strict_types=1);
use app\common\service\app\aigc_ppt\{PptWorkflow,PptSmartHtml,PptCatalogSlide};
require dirname(__DIR__,2).'/vendor/autoload.php';

$project=['stage'=>'render','status'=>'success','source'=>'材料'];
foreach (['smart'=>PptSmartHtml::FORMAT,'standard'=>PptCatalogSlide::FORMAT] as $mode=>$format) {
    $options=['workflow'=>$mode,'page_format'=>$format,'creation_intent'=>'report','auto_pages'=>true,
        'original_prompt'=>'参考材料','template'=>['catalog_key'=>'general'],'include_toc'=>true,'requested_toc_total'=>5,'toc_count'=>1,
        'community_reference'=>['id'=>6],'usage'=>['input'=>1],'edit_receipts'=>[1],'smart_run'=>[1],'removed_pages'=>[1]];
    if (!PptWorkflow::canRegenerate($project,$options) || PptWorkflow::canRegenerate(['status'=>'running']+$project,$options)
        || PptWorkflow::canRegenerate(['source'=>'']+$project,[])) throw new RuntimeException('Invalid availability');
    $snapshot=PptWorkflow::generationSnapshot($options,[$mode]);
    if ($snapshot['auto_pages'] || array_intersect(['requested_toc_total','usage','edit_receipts','removed_pages','smart_run'],array_keys($snapshot))
        || ($mode==='standard')!==isset($snapshot['template'],$snapshot['toc_count'])
        || ($mode==='smart')!==isset($snapshot['community_reference'])) throw new RuntimeException('Unsafe generation snapshot');
    try {PptWorkflow::generationSnapshot($options,[]);throw new RuntimeException('Disabled mode');}
    catch (InvalidArgumentException) {}
}
