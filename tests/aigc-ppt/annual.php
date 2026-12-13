<?php
declare(strict_types=1);

use app\common\service\app\aigc_ppt\{AnnualReport,ArtDirection,ModelPolicy,ReportCanvas};
require __DIR__.'/studio.php';
foreach (['AnnualReport','ReportCanvas'] as $class) require "$root/app/common/service/app/aigc_ppt/$class.php";

$brief=['prompt'=>'年度述职','language'=>'zh-CN'];
check(AnnualReport::year($brief,'回顾2023年的工作',2028)===2023,'explicit report year');
check(AnnualReport::year($brief,'个人述职',2028)===2028,'current report year');
check(!AnnualReport::year($brief+['style'=>'手绘'], '',2028) &&
    !AnnualReport::year(['prompt'=>'新品发布会','language'=>'zh-CN'],'',2028),'custom design and other topics remain freeform');
check(ArtDirection::supported('2029年计划','',2028)&&!ArtDirection::supported('净利润2029万元','',2028),'calendar is not a source of metrics');
$raw=[];
foreach (['cover','metrics','market','timeline','compare','action','focus'] as $type) {
    $raw[]=['type'=>$type,'title'=>'年度工作复盘','summary'=>'复盘团队的重要目标与行动。','notes'=>'未经核实的20%增长',
        'items'=>array_fill(0,4,['label'=>'项目进展','value'=>'[XX]万元','detail'=>'明确今年的工作进展并讨论改进措施。']),
        'insights'=>['季度观察','市场和业务']];
}
$pages=AnnualReport::plan($raw,'',7,2028);
check($pages[0]['summary']===$raw[0]['summary']&&!str_contains($pages[0]['notes'],'20%'),'unsupported notes do not erase verified copy');
check(AnnualReport::photos($pages,3)===[0,5,2] && AnnualReport::photos(array_reverse($pages),2)===[6,1] &&
    AnnualReport::photos($pages,0)===[],'semantic image allocation and no-art budget');
foreach ($pages as $i=>$page) {
    $photo=in_array($i,AnnualReport::photos($pages,4),true);
    $built=ReportCanvas::compose($page,2028,$photo);
    check($built['warnings']===[] && $photo===!!$built['photoId'] && count($built['slide']['objects'])>18,'editable '.$page['type'].' '.implode(',',$built['warnings']));
    foreach ($built['slide']['objects'] as $o) {
        if ($o['kind']==='chart') {
            check(array_column(array_slice($o['rows'],1),1)===['','','',''],'unknown quarterly data remain gaps');
            $o['rows'][1][1]='fake';
            $invalid=$built['slide'];
            $invalid['objects']=[$o];
            rejects(fn()=>\app\common\service\app\aigc_ppt\Deck::check(['schema_version'=>'deck.v2','slides'=>[$invalid]],1,[]),'chart rejects non-numeric observations');
        }
    }
}
$pages[2]['rows']=[['季度','成交数'],['Q1','8'],['Q2','4']];
check(in_array('chart',array_column(ReportCanvas::compose($pages[2],2028,true)['slide']['objects'],'kind'),true),'real figures yield native charts');
$mixed=['type'=>'market','title'=>'客户续约情况','items'=>[['label'=>'未续约','value'=>0]],
    'rows'=>[['季度','续约率（%）'],['第三季度',0],['Q1','18%'],['Q4','99']]];
$fromBrief=AnnualReport::plan([$mixed],'未续约为0，续约率 Q1 18%，Q3 0％。',1,2028)[0];
check(array_column(array_slice($fromBrief['rows'],1),1)===['18','','0',''] && $fromBrief['missing'],
    'preserve zero, gaps and unsorted quarters while dropping unsupported points');
foreach (['market','metrics','focus'] as $type) {
    $fromBrief['type']=$type;
    $view=ReportCanvas::compose($fromBrief,2028,true);
    check(in_array('0',array_column($view['slide']['objects'],'text'),true),'zero is a valid '.$type.' value');
}
$mixed['rows']=[['季度','新增数'],['Q1','1'],['Q2',3]];
$fromBrief=AnnualReport::plan([$mixed],'Q1 到 Q4 新增数，Q2 3',1,2028)[0];
check(array_column(array_slice($fromBrief['rows'],1),1)===['','3','',''],'axis labels are never values');
$m=['id'=>'42','sku'=>['id'=>3,'quality'=>'1K','ratios'=>['auto','16:9','1:1','3:4','2:3']]];
foreach ([[400,602,'2:3'],[520,543,'1:1'],[453,573,'3:4']] as [$w,$h,$ratio]) {
    check(ModelPolicy::imageSelection($m,$w/$h)['ratio']===$ratio,'nearest supported '.$ratio);
}
$shots=AnnualReport::shots(['shots'=>[['page'=>6,'scene'=>'入口'],['page'=>1,'scene'=>'外观'],['page'=>2,'scene'=>'错误图位']]], [['page'=>1],['page'=>3],['page'=>6]]);
check($shots===[6=>'入口',1=>'外观']&&!isset($shots[3]),'bind camera angles by original page, never by a sparse array offset');
