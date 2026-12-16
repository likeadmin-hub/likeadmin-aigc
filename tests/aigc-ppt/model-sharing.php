<?php
declare(strict_types=1);

use app\common\service\app\aigc_ppt\ModelPolicy;

if (PHP_SAPI !== 'cli') exit(2);
require dirname(__DIR__,2).'/app/common/service/app/aigc_ppt/ModelPolicy.php';

function check(bool $ok,string $description): void {
    if (!$ok) throw new RuntimeException($description);
    echo "PASS $description\n";
}

$rate=['sku_id'=>1,'platform_price'=>1,'tenant_price'=>2,'usage_unit_size'=>1000000];
$text=static fn($id)=>['id'=>$id,'name'=>"Text $id",'skus'=>[],'input'=>$rate,'output'=>$rate];
$sku=['id'=>'31','label'=>'Small','price'=>4,'cost'=>2,'unit'=>1,'settlement'=>'reserved'];
$image=['id'=>'3','name'=>'Art','skus'=>[$sku,['id'=>'32']+$sku]];
$catalog=[
    'agent'=>[$text('1'),$text('2')],'writing'=>[$text('1'),$text('2')],'layout'=>[$text('1'),$text('2')],
    'document'=>[$text('1')],'vision'=>[$text('1')],'image'=>[$image],'cover'=>[$image],
    'edit'=>[['skus'=>[$sku]]+$image],
];
$base=['status'=>1,'max_pages'=>10,'max_new_images'=>5,'max_user_points'=>50,'roles'=>[]];
$draft=$base;
$draft['roles']=['agent'=>['model'=>'1'],'image'=>['model'=>'3','sku'=>'31']];
$legacy=ModelPolicy::compile($base,$draft,$catalog,true);
check(!$legacy['issues'] && count($legacy['models'])===5 && $legacy['models']['cover']['source']==='image',
    'legacy assignments do not opt into vision, reading or editing');
$draft['roles']+=['document'=>['inherit'=>'vision'],'vision'=>['inherit'=>'agent'],'edit'=>['inherit'=>'image']];
$full=ModelPolicy::compile($base,$draft,$catalog,true);
check(!$full['issues'] && count($full['models'])===8 && array_unique(array_column($full['models'],'id'))===[0=>'1',1=>'3'],
    'two compatible products can serve all eight roles');
check($full['models']['document']['source']==='vision' && $full['models']['edit']['sku']['id']==='31',
    'vision chains and edit SKU are resolved from the effective parent');
$plain=ModelPolicy::estimate($full,5,0);
check(count($plain['items'])===3,'enabling optional capabilities does not add charges to a plain deck');
$withImages=ModelPolicy::estimate($full+['read_images'=>true],5,2);
check(count($withImages['items'])===6,'read a supplied image and generate two new images only when requested');
$pending=ModelPolicy::estimate($full+['image_counts'=>['image'=>1]],5,3);
check(in_array('默认生图',array_column($pending['items'],'label'),true)
    && !in_array('封面生图',array_column($pending['items'],'label'),true)
    && round($pending['total_user_price']-$plain['total_user_price'],6)===4.0,
    'resuming one body image omits the already completed cover');
$changed=$draft;
$changed['roles']['agent']['model']='2';
$changed['roles']['image']['sku']='32';
$limited=ModelPolicy::compile($base,$changed,$catalog,true);
check(!$limited['issues'] && count($limited['models'])===5 && $limited['models']['writing']['id']==='2'
    && $limited['models']['cover']['sku']['id']==='32','unsupported inherited capabilities stay unavailable without blocking the rest');
$changed['roles']['vision']=['model'=>'1'];
$changed['roles']['edit']=['model'=>'3','sku'=>'31'];
check(count(ModelPolicy::compile($base,$changed,$catalog,true)['models'])===8,'explicit compatible overrides restore optional capabilities');
$platform=$draft;
$platform['roles']['writing']=['model'=>'2'];
$platform['roles']['layout']=['model'=>'2'];
$platform['roles']['vision']=['model'=>'1'];
$tenant=$base;
$tenant['roles']=['agent'=>['model'=>'2']];
$inherited=ModelPolicy::compile($platform,$tenant,$catalog,true);
check($inherited['models']['vision']['source']==='platform' && $inherited['models']['document']['id']==='1',
    'platform selection and platform sharing rules apply to blank tenant roles');
$tenant['roles']=['agent'=>['model'=>'1'],'writing'=>['inherit'=>'agent','backup'=>'2']];
$selected=ModelPolicy::compile($platform,$tenant,$catalog,true);
check($selected['models']['layout']['id']==='2' && $selected['models']['writing']['id']==='1'
    && $selected['models']['writing']['backup']['id']==='2','explicit sharing overrides the platform role and keeps its own backup');
$tenant['roles']['agent']['model']='2';
check(isset(ModelPolicy::compile($platform,$tenant,$catalog,true)['issues']['writing']),
    'changing the parent cannot create a duplicate backup');
$platform['roles']['vision']['enabled']=false;
$platform['roles']['image']['enabled']=false;
$disabled=ModelPolicy::compile($platform,$draft,$catalog,true);
check(count($disabled['models'])===3 && !$disabled['issues'],'tenant reuse cannot bypass platform switches');
