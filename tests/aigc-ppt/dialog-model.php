<?php
declare(strict_types=1);

// Exercise the real Agent default, PPT policy and quote digest without a database or provider.
use app\common\service\app\aigc_ppt\{ModelPolicy,Projects,WorkerSource};

if (PHP_SAPI!=='cli') exit(2);
function request(): object
{
    static $request;
    return $request??=(object)['marketCatalogReadScope'=>null];
}
function check(bool $ok,string $label): void
{
    if (!$ok) throw new RuntimeException($label);
    echo "PASS $label\n";
}
function rejected(callable $call,string $reason): void
{
    try { $call(); }
    catch (InvalidArgumentException $e) { check(str_contains($e->getMessage(),$reason),$reason); return; }
    throw new RuntimeException('expected rejection '.$reason);
}

final class DialogFixture
{
    public static array $cache=[],$local=[];
    public static string $configured='market_text_2';
    public static bool $enabled=true;
    public static int $calls=0,$outputSku=44;
    private int $tenant;
    private function __construct(private string $table) {}
    public static function name(string $table): self { return new self($table); }
    public function where(string $key,int $tenant): self { $this->tenant=$tenant; return $this; }
    public function order(...$args): self { return $this; }
    public function find(): array
    {
        if ($this->table==='aigc_ppt_config') return ['status'=>1,'max_pages'=>20];
        if ($this->table!=='aigc_ppt_policy') throw new RuntimeException('unexpected table');
        $roles=$this->tenant?self::$local:['agent'=>['model'=>'1']];
        return ['version'=>5,'settings'=>json_encode(['roles'=>$roles])];
    }
    public static function set(string $key,string $value,int $ttl): void { self::$cache[$key]=$value; }
    public static function get(string $key): string { return self::$cache[$key]; }
    public static function access(int $tenant,int $user): void { if ($tenant!==7||$user!==9) throw new RuntimeException('wrong owner'); }
    public static function assertTenantCanUse(int $tenant,string $code,int $user,bool $userAccess,bool $initialize): bool
    {
        self::access($tenant,$user);
        if ($code!=='aigc_ppt'||!$userAccess||$initialize) throw new RuntimeException('wrong PPT access check');
        return false;
    }
    public static function tenantCanUse(int $tenant,string $code,bool $initialize): bool
    {
        if ($tenant!==7||$code!=='aigc_llm'||$initialize) throw new RuntimeException('wrong scope');
        return self::$enabled;
    }
    public static function executionConfig(int $tenant): array
    {
        self::$calls++;
        if ($tenant!==7) throw new RuntimeException('wrong tenant');
        return ['config_json'=>['agent_text_model'=>self::$configured]];
    }
    public static function config(int $tenant): array
    {
        return self::executionConfig($tenant)+['option_config'=>['models'=>[['code'=>'market_text_1']]]];
    }
    public static function options(int $tenant): array { return []; }
    public static function textOptions(int $tenant): array
    {
        $rate=['sku_id'=>33,'usage_unit_size'=>100000,'platform_price'=>1,'tenant_price'=>2];
        return array_map(static fn($id)=>['market_product_id'=>$id,'model_code'=>'same-code','name'=>'M'.$id,
            'protocol'=>'openai_chat','supports_vision'=>false,'capabilities'=>['supports_tools'=>$id!==3],
            'input'=>$rate,'output'=>['sku_id'=>$id===4?0:self::$outputSku]+$rate],[1,2,3,4]);
    }
    public static function resolveAgentModel(int $tenant,string $code): array
    {
        foreach (self::textOptions($tenant) as $m) if ($code==='market_text_'.$m['market_product_id']) return $m;
        throw new InvalidArgumentException('unlisted');
    }
}
foreach (['think\facade\Db','think\facade\Cache','app\common\service\app\AppAccessService',
    'app\common\service\app\aigc_llm\AigcLlmService','app\common\service\power\MarketTextModelRuntimeService',
    'app\common\service\power\MarketImageModelRuntimeService'] as $name) class_alias(DialogFixture::class,$name);
class_alias(DialogFixture::class,app\common\service\app\aigc_llm\agent\AgentStore::class);
use app\common\service\app\aigc_llm\agent\AgentPresentation;
$root=dirname(__DIR__,2).'/app/common/service';
require "$root/power/MarketCatalogReadScope.php";
require "$root/app/aigc_llm/agent/AgentComposerSettings.php";
require "$root/app/aigc_llm/agent/AgentPresentation.php";
require "$root/app/aigc_llm/agent/AgentTurn.php";
require "$root/agent/AgentPilot.php";
foreach (['WorkerSource','Assets','Deck','ModelPolicy','SlideProof','TaskModelPolicy','WorkPlan','CreativeDirection','Projects'] as $file) require "$root/app/aigc_ppt/$file.php";

$source=tempnam(sys_get_temp_dir(),'ppt-worker-');
try {
    file_put_contents($source,'v1');
    $watch=new WorkerSource([$source]);
    check(!$watch->changed(1),'unchanged policy does not retire a worker');
    file_put_contents($source,'v2');
    check(!$watch->changed(2)&&$watch->changed(4),'detect same-size policy updates between batches');
    check(!(new WorkerSource([$source]))->changed(5),'replacement consumer accepts the current policy');
} finally {
    unlink($source);
}

$roles=array_fill_keys(array_keys(ModelPolicy::ROLES),[]);
$draft=['status'=>1,'max_pages'=>10,'max_new_images'=>0,'max_user_points'=>100,'roles'=>$roles];
check(!isset(ModelPolicy::adminModels(0)['dialog_model']),'platform keeps independent defaults');
check(ModelPolicy::resolve(7,$draft)['models']['agent']['id']==='1'&&!DialogFixture::$calls,'legacy policies skip dialogue lookup');
$draft['roles']['agent']=['follow_dialog'=>true];
rejected(fn()=>ModelPolicy::resolve(0,$draft),'仅租户');
$bad=$draft;
$bad['roles']['agent']['model']='2';
rejected(fn()=>ModelPolicy::resolve(7,$bad),'同时指定');
$bad['roles']['agent']=['follow_dialog'=>'false'];
rejected(fn()=>ModelPolicy::resolve(7,$bad),'有效的 PPT 制作模型来源');
DialogFixture::$local=$draft['roles'];
$admin=ModelPolicy::adminModels(7);
check($admin['dialog_model']===['id'=>'2','name'=>'M2','reason'=>''] && DialogFixture::$calls===1,'single tenant default resolution for admin catalogue');
check($admin['platform_limits']['max_pages']===20 && !isset($admin['platform_limits']['roles'])
    && is_bool($admin['renderer_ready']),'admin receives effective restrictions and renderer status');
$models=$admin['effective'];
check($models['agent']['source']==='dialog'&&$models['agent']['id']==='2'&&$models['writing']['id']==='2'&&$models['layout']['id']==='2','market product identity and dependent role inheritance');
check(count($models)===3 && Projects::config(7)['ai_ready'] && !Projects::config(7)['vision_ready']
    && Projects::config(7)['max_new_images']===0,'one tool-capable text model enables slide creation without image or vision models');
$run=['tenant_id'=>7,'user_id'=>9,'content'=>'给我生成一份4页的新人培训ppt'];
check(AgentPresentation::preflight($run,[])===null,'dialogue default reaches Agent slide generation without an explicit model');
check(AgentPresentation::preflight(array_replace($run,['content'=>'生成99页新人培训ppt']),[])['reason']==='page_limit','page cap still applies');
$draft['roles']['writing']['model']='1';
check(ModelPolicy::resolve(7,$draft)['models']['writing']['id']==='1','explicit writing override survives');
$draft['roles']['agent']['backup']='2';
check(isset(ModelPolicy::resolve(7,$draft)['issues']['agent']),'reject duplicate backup after default change');
$draft['roles']['agent']['backup']='';
$input=['pages'=>3,'prompt'=>'测试样例'];
$input['quote_id']=Projects::quote(7,9,$input)['quote_id'];
DialogFixture::$outputSku++;
rejected(fn()=>Projects::quote(7,9,$input,true),'报价已过期');
DialogFixture::$outputSku--;
DialogFixture::$configured='';
check(ModelPolicy::resolve(7)['models']['agent']['id']==='1','empty dialogue configuration follows Agent default');
rejected(fn()=>Projects::quote(7,9,$input,true),'报价已过期');
foreach (['market_text_3'=>'工具调用','market_text_4'=>'计费规格','market_text_999'=>'对话模型不可用'] as $code=>$reason) {
    DialogFixture::$configured=$code;
    $admin=ModelPolicy::adminModels(7);
    check($admin['dialog_model']['id']==='' && !isset($admin['effective']['agent']) && str_contains($admin['issues']['agent'],$reason),'no silent fallback for '.$code);
    rejected(fn()=>ModelPolicy::save(7,1,$draft),$reason);
    check(!Projects::config(7)['ai_ready'],'generation unavailable for '.$code);
    check(AgentPresentation::preflight($run,[])['reason']==='unavailable','preflight fails closed for '.$code);
}
DialogFixture::$configured='market_text_2';
DialogFixture::$enabled=false;
check(!Projects::config(7)['ai_ready'],'closed dialogue cannot be followed');
rejected(fn()=>ModelPolicy::save(7,1,$draft),'未启用');
$draft['roles']['agent']=['follow_dialog'=>false,'model'=>'1'];
check(ModelPolicy::resolve(7,$draft)['models']['agent']['source']==='fixed','switching off follow restores fixed choice');
foreach (['agent'=>'vision','vision'=>'document','edit'=>'agent','layout'=>'layout','cover'=>['image']] as $key=>$parent) {
    $bad=$draft;
    $bad['roles'][$key]=['inherit'=>$parent];
    rejected(fn()=>ModelPolicy::resolve(7,$bad),'有效的模型来源');
}
$bad=$draft;
$bad['roles']['layout']=['inherit'=>'agent','model'=>'1'];
rejected(fn()=>ModelPolicy::resolve(7,$bad),'不能同时指定模型或规格');
$bad['roles']['layout']=['inherit'=>'agent','sku'=>'1'];
rejected(fn()=>ModelPolicy::resolve(7,$bad),'不能同时指定模型或规格');
$optional=$draft;
$optional['roles']['vision']=['enabled'=>true,'inherit'=>'agent'];
$optional['roles']['document']=['enabled'=>true,'inherit'=>'vision'];
$textOnly=ModelPolicy::resolve(7,$optional);
check(!$textOnly['issues'] && !isset($textOnly['models']['vision']) && !isset($textOnly['models']['document']),
    'a text-only model cannot activate optional vision or reference image reading');

require "$root/app/aigc_ppt/AdminStudio.php";
$draft['max_pages']=4;
$controller=new class($draft) {
    use \app\common\service\app\aigc_ppt\AdminStudio;
    private array $adminInfo=['root'=>true];
    private object $request;
    public function __construct(private array $draft) { $this->request=$this; }
    public function post():array { return $this->draft; }
    private function scope():int { return 7; }
    private function success(string $message,array $data): array { return $data; }
    private function fail(string $message):never { throw new RuntimeException($message); }
};
$preview=$controller->preview();
check($preview['sample']===['pages'=>4,'images'=>0,'review_rounds'=>0] && count($preview['items'])===3,
    'admin sample reflects actual page limit and excludes optional image and review stages');
