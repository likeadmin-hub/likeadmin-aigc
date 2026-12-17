<?php
declare(strict_types=1);

// Exercise real quote issuance, confirmation, checkpoints and price calculation offline.
use app\common\service\app\aigc_ppt\{Deck,ModelPolicy,Projects,TaskModelPolicy};

if (PHP_SAPI!=='cli') exit(2);
function request(): object
{
    static $request;
    return $request??=(object)['marketCatalogReadScope'=>null];
}
function check(bool $ok,string $name): void
{
    if (!$ok) throw new RuntimeException($name);
    echo "PASS $name\n";
}
function reject(callable $call,string $reason): void
{
    try { $call(); }
    catch (InvalidArgumentException $e) {
        if (!str_contains($e->getMessage(),$reason)) throw $e;
        return;
    }
    throw new RuntimeException("Expected rejection: $reason");
}

final class TaskFixture
{
    public static array $settings=[],$run=[],$cache=[],$charged=[];
    public static int $version=1,$status=1,$price=2;
    public static bool $render=true;
    private function __construct(private string $table) {}
    public static function name(string $table): self { return new self($table); }
    public function where(array|string $where,?int $tenant=null): self
    {
        if (is_array($where)&&($where['tenant_id']!==7||$where['user_id']!==9)) throw new RuntimeException('owner');
        return $this;
    }
    public function order(...$args): self { return $this; }
    public function find(): array
    {
        return match($this->table) {
            'aigc_ppt_config'=>['status'=>self::$status,'max_pages'=>20],
            'aigc_ppt_policy'=>['version'=>self::$version,'settings'=>Deck::encode(self::$settings)],
            Projects::BOOK=>['id'=>12,'tenant_id'=>7,'user_id'=>9,'revision'=>3,'active_run'=>self::$run?21:0,
                'document'=>'{"slides":[]}','brief'=>'{"prompt":"主题","asset_ids":[]}'],
            Projects::RUN=>['id'=>21,'events'=>'[]','state'=>self::$run['state'],'policy'=>Deck::encode(self::$run['policy']),
                'context'=>Deck::encode(self::$run['context'])],
            default=>throw new RuntimeException('unexpected table '.$this->table)
        };
    }
    public static function available(): bool { return self::$render; }
    public static function set(string $key,string $value,int $ttl): void { self::$cache[$key]=$value; }
    public static function get(string $key): ?string { return self::$cache[$key]??null; }
    public static function assertCanConsumeAmounts(int $t,int $u,float $cost,float $price): void
    {
        self::$charged=[$t,$u,$cost,$price];
    }
    public static function textOptions(int $t): array
    {
        return array_map(static function(int $id) {
            $rate=['sku_id'=>100+$id,'platform_price'=>1,'tenant_price'=>$id===4?self::$price:2,'usage_unit_size'=>100000];
            return ['market_product_id'=>$id,'model_code'=>'text'.$id,'name'=>'Model '.$id,'protocol'=>'openai_chat',
                'supports_vision'=>true,'input'=>$rate,'output'=>$rate];
        },[1,2,3,4,5]);
    }
    public static function options(int $t): array
    {
        return array_map(static fn($id)=>['market_product_id'=>$id,'name'=>'Image '.$id,'supports_reference_images'=>true,
            'skus'=>[['market_sku_id'=>$id+10,'title'=>'photo','quality'=>'high','ratio_options'=>['16:9'],
                'tenant_unit_price'=>$id,'platform_unit_cost'=>1,'usage_unit_size'=>1,'settlement_mode'=>'reserved']]], [6,7,8]);
    }
}
foreach (['think\facade\Db','think\facade\Cache','app\common\service\app\aigc_ppt\SlideProof',
    'app\common\service\point\PointService','app\common\service\power\MarketImageModelRuntimeService',
    'app\common\service\power\MarketTextModelRuntimeService'] as $name) class_alias(TaskFixture::class,$name);
$root=dirname(__DIR__,2).'/app/common/service';
require "$root/power/MarketCatalogReadScope.php";
foreach (['Assets','Deck','ModelPolicy','Projects','TaskModelPolicy','CreativeDirection','WorkPlan','Collaboration','VisualCheck'] as $name) {
    require "$root/app/aigc_ppt/$name.php";
}
function offer(array $request): array
{
    return $request+['quote_id'=>Projects::quote(7,9,$request)['quote_id']];
}
function confirm(array $request): array { return Projects::quote(7,9,offer($request),true); }
function roles(array $p): array { $roles=array_keys($p['models']); sort($roles); return $roles; }
function checkStage(array $saved,array $live,string $stage,array $context=[]): void
{
    TaskModelPolicy::assertCurrent($saved,$live,$stage,['prompt'=>'主题'],$context);
}

$project=['base_revision'=>3,'project_id'=>12];
$review=['action'=>'review']+$project;
$edit=['action'=>'edit_image','images'=>1]+$project;
$base=['max_user_points'=>100,'max_new_images'=>2,'review_rounds'=>0,'roles'=>[
    'vision'=>['model'=>'4'],'image'=>['model'=>'6','sku'=>'16'],'cover'=>['model'=>'7','sku'=>'17'],'edit'=>['model'=>'8','sku'=>'18']]];
TaskFixture::$settings=$base;
$config=Projects::config(7);
check(!$config['ai_ready']&&!$config['redesign_ready']&&$config['vision_ready']&&!$config['auto_review_ready']
    &&$config['can_edit_image'],'imported deck without text models supports manual review and edit');
TaskFixture::$settings['review_rounds']=1;
check(!Projects::config(7)['auto_review_ready'],'automatic reflow also requires the production and layout roles');
TaskFixture::$settings=$base;
$quoted=offer($review);
TaskFixture::$settings['roles']['writing']=['model'=>'2'];
TaskFixture::$settings['max_new_images']=0;
TaskFixture::$settings['review_seconds']=60;
TaskFixture::$version++;
$saved=Projects::quote(7,9,$quoted,true);
check(roles($saved)===['vision']&&$saved['estimate_points']>0,'manual review survives unrelated revisions and limits');
checkStage($saved,ModelPolicy::resolve(7),'review');
TaskFixture::$price++;
reject(fn()=>Projects::quote(7,9,$quoted,true),'报价已过期');
reject(fn()=>checkStage($saved,ModelPolicy::resolve(7),'review'),'模型或计费');
TaskFixture::$price--;
reject(fn()=>offer($edit),'生图数量');
reject(fn()=>offer(['images'=>1]+$review),'生图数量');
reject(fn()=>offer(['images'=>0]+$edit),'改图不可用');
reject(fn()=>offer(['design_advice'=>true]+$review),'试算操作无效');
check(!Projects::config(7)['can_edit_image'],'image cap zero also removes edit control');

TaskFixture::$settings=$base;
$quoted=offer($edit);
TaskFixture::$settings['roles']['image']=['model'=>'7','sku'=>'17'];
$saved=Projects::quote(7,9,$quoted,true);
$slot=['slots'=>[['role'=>'edit']]];
checkStage($saved,ModelPolicy::resolve(7),'illustrate',$slot);
check(roles($saved)===['edit']&&TaskFixture::$charged===[7,9,1.0,8.0],'edit bills the selected reference-image SKU only');
TaskFixture::$run=['state'=>'failed','policy'=>$saved,'context'=>['resume'=>'illustrate']+$slot];
$retry=['action'=>'retry','pages'=>1,'images'=>1]+$project;
check(confirm($retry)['estimate_points']==8,'edit retry uses the server checkpoint');
TaskFixture::$settings['roles']['image']['enabled']=false;
reject(fn()=>offer($edit),'生图数量');
reject(fn()=>checkStage($saved,ModelPolicy::resolve(7),'illustrate',$slot),'模型或计费');
TaskFixture::$settings=$base;
TaskFixture::$run=['state'=>'paused','policy'=>confirm($review),'context'=>['resume'=>'review']];
check(roles(confirm(['images'=>0]+$retry))===['vision'],'manual review retry remains a vision call');
reject(fn()=>offer($retry),'保持原页数');
TaskFixture::$run['context']['uncertain']=true;
reject(fn()=>offer(['images'=>0]+$retry),'核对原任务回执');

TaskFixture::$settings['roles']['layout']=['model'=>'3'];
$approved=['prompt'=>"按逐页定稿排版\n标题|摘要",'pages'=>1];
check(roles(confirm($approved))===['layout'],'approved page text skips paid routing and writing');
reject(fn()=>offer(['prompt'=>'简单汇报','pages'=>1]),'未配置模型');
TaskFixture::$settings['roles']['writing']=['model'=>'2'];
TaskFixture::$run=[];
check(roles(confirm(['action'=>'outline','pages'=>2]+$project))===['layout','writing'],'outline uses writing and design');
TaskFixture::$settings['roles']['agent']=['model'=>'1'];
$all=TaskFixture::$settings;
check(roles(confirm(['action'=>'redesign']+$project))===['agent','layout'],'redesign does not require writing or automatic audit');
check(roles(confirm(['action'=>'collaborate']+$project))===['agent'],'conversation has one text role');
TaskFixture::$run=['state'=>'compose','policy'=>[],'context'=>[]];
$live=['action'=>'ask_live','run_id'=>21]+$project;
$advice=confirm(['design_advice'=>true]+$live);
check(roles(confirm($live))===['agent']&&roles($advice)===['layout']&&$advice['aside']===21,'live question and read-only design advice have separate prices');
checkStage($advice,ModelPolicy::resolve(7),'assist');
reject(fn()=>offer(['action'=>'collaborate','design_advice'=>true]+$live),'试算操作无效');

$request=['prompt'=>'主题','pages'=>3,'images'=>0];
$saved=confirm($request);
$now=ModelPolicy::resolve(7);
$read=$now+['read_images'=>true,'pages'=>3,'images'=>0];
$read['models']['document']=$now['models']['vision'];
$preparing=TaskModelPolicy::scope($read,'queued',['prompt'=>'主题'],[]);
check(isset($preparing['models']['document']),'uploaded images include reference reading on the first step');
reject(fn()=>checkStage($preparing,$now,'queued'),'模型或计费');
checkStage($preparing,$now,'brief');
$changed=$now;
unset($changed['models']['agent'],$changed['models']['writing']);
$changed['version']++;
$changed['review_rounds']=1;
$changed['max_new_images']=0;
$changed['models']['layout']['name']='renamed';
checkStage($saved,$changed,'compose');
reject(fn()=>checkStage($saved,$changed,'brief'),'模型或计费');
foreach (['status'=>0,'max_pages'=>2,'max_user_points'=>5] as $key=>$value) {
    reject(fn()=>checkStage($saved,[$key=>$value]+$now,'compose'),'模型或计费');
}
foreach (['id'=>'5','protocol'=>'openai_responses','backup'=>$now['models']['writing']] as $key=>$value) {
    $changed=$now;
    $changed['models']['layout'][$key]=$value;
    reject(fn()=>checkStage($saved,$changed,'compose'),'模型或计费');
}
$legacy=$saved;
unset($legacy['task_stage'],$legacy['models']['layout']['protocol']);
$legacy['models']+=$now['models'];
checkStage($legacy,$now,'compose');
$changed=$now;
$changed['models']['layout']['output']['sku_id']++;
reject(fn()=>checkStage($legacy,$changed,'compose'),'模型或计费');
checkStage(confirm(['creation_limit'=>5]+$request),['max_user_points'=>30]+$now,'compose');
check(true,'running and legacy jobs bind outstanding models, SKU, backups and effective caps only');

$saved=confirm(['images'=>2]+$request);
$ctx=['resume'=>'illustrate','slots'=>[['role'=>'image']]];
TaskFixture::$run=['state'=>'failed','policy'=>$saved,'context'=>$ctx];
$retry=['action'=>'retry','pages'=>3,'images'=>2]+$project;
unset(TaskFixture::$settings['roles']['agent'],TaskFixture::$settings['roles']['writing'],TaskFixture::$settings['roles']['layout']);
$art=confirm($retry);
check(roles($art)===['image']&&$art['estimate_points']==6,'remaining artwork excludes already generated cover and text');
check(Projects::quote(7,9,$retry)['images']===1 && $art['images']===2,
    'confirmation shows only outstanding images while retaining the original authorization');
$changed=ModelPolicy::resolve(7);
$changed['models']['image']['sku']['price']++;
reject(fn()=>checkStage($art,$changed,'illustrate',$ctx),'模型或计费');
check(confirm(['skip_images'=>true]+$retry)['estimate_points']==0,'local finish does not bill the skipped illustration');
TaskFixture::$settings=$all;
TaskFixture::$settings['review_rounds']=1;
$audit=confirm(['auto_review'=>true,'images'=>2]+$request);
$now=ModelPolicy::resolve(7);
TaskFixture::$run=['state'=>'failed','policy'=>$audit,'context'=>['resume'=>'proof','generated'=>['a','b','c']]];
$proof=confirm($retry);
check(roles($proof)===['agent','layout','vision']&&$proof['estimate_points']>0,'resume review includes eligible reflow and excludes finished image and writing roles');
check(Projects::quote(7,9,$retry)['images']===0,'review replay quotes no new images');
checkStage($proof,['max_new_images'=>0]+$now,'proof');
reject(fn()=>checkStage($proof,['review_seconds'=>100]+$now,'proof'),'模型或计费');
TaskFixture::$status=0;
reject(fn()=>offer($review),'不可继续');
check(!Projects::config(7)['vision_ready']&&!Projects::config(7)['agent_ready'],'disabled service prevents new model calls');
