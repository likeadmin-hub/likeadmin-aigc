<?php
declare(strict_types=1);

use app\common\service\app\aigc_ppt\{PptDraftReview,PptSmartHtml,PptCatalogSlide};
require dirname(__DIR__,2).'/vendor/autoload.php';

$project=['attempt'=>4,'stage'=>'render','status'=>'success','phase'=>'','source'=>"月份\t一月\t二月\n库存（件）\t114\t128\n销量（件）\t96\t87"];
$options=['page_format'=>PptSmartHtml::FORMAT,'draft_review_attempt'=>4,'include_title'=>false,
    'instructions'=>'仅使用原始资料，中文，图表和数据表一起展示。'];
$check=static function(bool $ok) { if (!$ok) throw new RuntimeException('Draft review mismatch'); };
$check(PptDraftReview::pending($project,$options));
foreach ([['attempt'=>5],['status'=>'running'],['phase'=>'edited'],['source'=>''],['stage'=>'outline']] as $patch) {
    $check(!PptDraftReview::pending($patch+$project,$options));
}
$check(!PptDraftReview::pending($project,[]));
$check(!PptDraftReview::pending($project,['edit_receipts'=>['saved']]+$options));
$html='<section data-slide-type="content" data-slide-title="月度对比" class="relative h-[720px] w-[1280px] overflow-hidden"><span>内部简报 · 库存</span><h2>一月二月库存、销量对比</h2><div><div><div><span class="bg-blue"></span><span>库存</span></div><div><span class="bg-green"></span><span>销量</span></div></div></div><div class="relative flex-1"></div><div class="border-t text-xs">数据来源：未提供的文件</div><div class="flex-1 border rounded-lg overflow-hidden"></div><p>需求明显增长。</p></section>';
$slides=[['html'=>$html,'title'=>'月度对比','notes'=>'保留备注']];
$next=PptDraftReview::apply($slides,$project['source'],$options);
$check(substr_count($next[0]['html'],'<table')===1 && str_contains($next[0]['html'],'[114,128]'));
$check(str_contains($next[0]['html'],'<span>库存</span>') && !str_contains($next[0]['html'],'内部简报'));
$check(!str_contains($next[0]['html'],'bg-blue') && !str_contains($next[0]['html'],'未提供的文件'));
$check(!str_contains($next[0]['html'],'明显增长') && $next[0]['notes']==='保留备注');
$check(PptDraftReview::apply($next,$project['source'],$options)===$next);
$check(PptDraftReview::apply($slides,$project['source'],['page_format'=>PptCatalogSlide::FORMAT]+$options)===$slides);
echo "Draft projection, revision, preservation and idempotency passed.\n";
