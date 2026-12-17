<?php
declare(strict_types=1);

// Exercise the public controller split without a database, queue, or provider.
use app\api\controller\app\aigc_ppt\{ProjectController,RunController};

if (PHP_SAPI!=='cli') exit(2);

class PptControllerFixture
{
    public array $input=[];
    protected function handle(string $method,callable $call): array
    {
        if ($method!=='POST') throw new RuntimeException('unexpected method');
        return $call(1,7,$this->input,0);
    }
}

class PptEndpointFixture
{
    public static string $denied='';
    public static function app(): string { return 'aigc_llm'; }
    public static function access(int $t,int $u): void
    {
        if (self::$denied==='aigc_llm') throw new InvalidArgumentException('denied');
    }
    public static function assertTenantCanUse(int $t,string $code,int $u,bool $membership,bool $initialize):bool
    {
        if ($t!==1||$u!==7||$code!=='aigc_ppt'||!$membership) throw new RuntimeException('wrong PPT access check');
        return self::$denied===$code;
    }
    public static function assertRun(int $t,int $u,int $id):void
    {
        // Stop at the first database lookup. queue.php exercises the rest.
        if ($id!==42) throw new RuntimeException('wrong run');
        throw new DomainException('agent');
    }
    public static function quote(int $t,int $u,array $input): array { return ['edit',$input]; }
    public static function create(int $t,int $u,array $input): array { return ['import',$input]; }
}

class_alias(PptControllerFixture::class,'app\api\controller\app\aigc_ppt\StudioEndpoint');
foreach (['common\service\app\aigc_ppt\Projects',
    'common\service\app\aigc_llm\agent\AgentStore','common\service\app\aigc_llm\agent\AgentWorkspaceScope',
    'common\service\app\AppAccessService'] as $name) {
    if (!class_alias(PptEndpointFixture::class,'app\\'.$name)) throw new RuntimeException('Unable to isolate '.$name);
}
$root=dirname(__DIR__,2).'/app';
require "$root/common/service/app/aigc_llm/agent/AgentPresentation.php";
require "$root/api/controller/app/aigc_ppt/ProjectController.php";
require "$root/api/controller/app/aigc_ppt/RunController.php";

function route(string $action,array $input,string $expected):void
{
    $controller=$action==='create'?new ProjectController():new RunController();
    $controller->input=$input;
    try {
        $result=$controller->$action();
        if ($result===[$expected,$input]) return;
    } catch (InvalidArgumentException $e) {
        if ($expected==='reject') return;
    } catch (DomainException $e) {
        if ($expected==='agent'&&$e->getMessage()==='agent') return;
    }
    throw new RuntimeException($action.' expected '.$expected.' for '.json_encode(array_keys($input)));
}

$import=['request_key'=>'import_request_123','title'=>'产品演示','document'=>['schema_version'=>'deck.v2']];
$agent=['agent_run_id'=>42];
foreach ([[],['action'=>'create'],['action'=>null],['prompt'=>'旧版创建','discuss'=>true],['agent_run_id'=>0]] as $input) {
    route('estimate',$input,'reject');
    route('create',$input,'reject');
}
route('estimate',$agent,'agent');
route('create',$agent+['quote_id'=>'confirmed'],'agent');
route('create',$agent,'reject');
route('estimate',$agent+['action'=>'retry'],'reject');
route('estimate',$import,'reject');
route('create',$import,'import');
foreach ([$agent,['prompt'=>'生成'],['quote_id'=>'old'],['discuss'=>true],['document'=>null],
    ['request_key'=>'HOME_PPT_123456789']] as $extra) route('create',$extra+$import,'reject');
foreach (['aigc_llm','aigc_ppt'] as $code) {
    PptEndpointFixture::$denied=$code;
    route('create',$import,'reject');
    route('estimate',$agent,'reject');
}
PptEndpointFixture::$denied='';
foreach (['assist','redesign','edit_image','review','collaborate','ask_live','outline','retry'] as $action) {
    route('estimate',['action'=>$action,'project_id'=>10,'base_revision'=>1],'edit');
}
echo "PASS PPT creation via Agent, isolated imports and existing editor estimates\n";
