<?php
declare(strict_types=1);
// Real read-only inventory and registry, with isolated application and market data.
use app\common\service\app\aigc_llm\agent\{AgentToolManagement,CreativeToolRegistry};
use app\common\service\app\AppDisplayConfigService;
if (PHP_SAPI!=='cli') exit(2);

final class ManagementFixture
{
    public const STATUS_INSTALLED='installed', STATUS_DISABLED='disabled';
    public static array $installed=[], $platform=[], $enabled=[], $granted=[], $closed=[], $writes=[];
    public static bool $ready=true;
    public static function whereIn($key,$codes):self {return new self();}
    public function column($key,$index=null):array {return $key==='status'?self::$installed:self::$closed;}
    public static function where($key,...$rest):self {return new self();}
    public function update(array $params):void {self::$writes[]=$params;}
    public static function filterAvailable(int $tenant,array $apps):array {return self::$platform;}
    public static function enabledTenantAppCodes(int $tenant):array {return self::$enabled;}
    public static function purchasedTenantAppCodes(int $tenant):array {return self::$granted;}
    public static function run(callable $callback):array {return $callback();}
    public static function config(int $tenant):array {
        return ['ai_ready'=>self::$ready,'max_new_images'=>2,'document_ready'=>true,'can_edit_image'=>true,
            'vision_ready'=>true,'auto_review_ready'=>false,'redesign_ready'=>false];
    }
    public static function textModel(int $tenant):string {return 'test';}
    public static function models(int $tenant):array {return ['models'=>[]];}
    public static function quote(int $tenant):array {throw new InvalidArgumentException('unavailable');}
}
function check(bool $value,string $label):void {
    if (!$value) throw new RuntimeException($label);
    echo "PASS $label\n";
}
foreach (['model/app/App','model/app/TenantAppConfig','service/app/AppRegistryService','service/app/AppAccessService',
    'service/app/AppAvailabilityConfigService','service/power/MarketCatalogReadScope','service/app/aigc_ppt/Projects',
    'service/app/aigc_llm/agent/AgentComposerSettings','service/app/aigc_llm/agent/AgentSpeechTool',
    'service/app/aigc_llm/agent/AgentTranscriptionTool'] as $class) {
    class_alias(ManagementFixture::class,str_replace('/','\\','app/common/'.$class));
}
chdir(dirname(__DIR__,2));
require 'app/common/service/app/AppDisplayConfigService.php';
require 'app/common/service/app/aigc_llm/agent/CreativeToolRegistry.php';
require 'app/common/service/app/aigc_llm/agent/AgentToolManagement.php';
function rows(int $tenant=7):array {return array_column(AgentToolManagement::overview($tenant),null,'code');}
$apps=['aigc_llm','aigc_ppt','aigc_image','aigc_video','aigc_music','aigc_fitting'];
ManagementFixture::$platform=ManagementFixture::$granted=ManagementFixture::$enabled=$apps;
ManagementFixture::$installed=array_fill_keys($apps,'installed');
foreach (['platform'=>0,'tenant'=>7] as $scope=>$id) {
    $data=rows($id);
    check(array_keys($data)===CreativeToolRegistry::codes(),$scope.' uses the Agent registry');
    foreach ($data as $row) {
        $code=$row['app_code'];
        if (!$row['config_component']) continue;
        $menus=json_decode(file_get_contents("app/apps/$code/menus/$scope.json"),true,512,JSON_THROW_ON_ERROR);
        $match=array_filter($menus[0]['children'],fn($m)=>($m['component']??'')===$row['config_component'] && $m['perms']===$row['config_permission']);
        check(count($match)===1,$scope.' link matches registered component and permission for '.$row['code']);
    }
}
check(rows(0)['presentation']['authorized']===null,'platform does not claim tenant access');
$slides=rows()['presentation'];
check($slides['available'] && str_contains($slides['reason'],'生成配图') && !str_contains($slides['reason'],'自动审稿'),'configured tenant and review limits');
check(!rows()['speech_synthesis']['available']&&!rows()['audio_transcription']['available'],'unavailable speech services');
ManagementFixture::$ready=false;
$slides=rows()['presentation'];
check(!$slides['available'] && $slides['status']==='制稿待配置' && str_contains($slides['reason'],'导入和编辑')
    && str_contains($slides['reason'],'手动审稿') && str_contains($slides['reason'],'改图')
    && !str_contains($slides['reason'],'生成配图'),'partial configuration describes available editing tools');
ManagementFixture::$closed=['aigc_ppt'];
check(rows()['presentation']['status']==='已隐藏','legacy display restriction has priority');
ManagementFixture::$closed=[];
ManagementFixture::$enabled=['aigc_llm'];
check(!rows()['presentation']['available']&&rows()['presentation']['authorized'],'shelf is not authorization');
ManagementFixture::$enabled=['aigc_ppt'];
check(rows()['presentation']['status']==='对话已关闭','PPT needs dialogue');
ManagementFixture::$granted=['aigc_llm'];
check(!rows()['presentation']['authorized'],'explicit grant check');
ManagementFixture::$installed['aigc_ppt']='disabled';
check(rows(0)['presentation']['status']==='平台已停用','platform disable');
foreach ([[],['display_config'=>['status'=>0]],['display_config'=>['title'=>'obsolete','status'=>1]]] as $params)
    AppDisplayConfigService::saveFromConfigPayload(7,'aigc_ppt',$params);
check(!ManagementFixture::$writes,'no implicit updates from old card data');
AppDisplayConfigService::saveFromConfigPayload(7,'aigc_ppt',['display_config'=>['status'=>1]]);
check(count(ManagementFixture::$writes)===1 && array_keys(ManagementFixture::$writes[0])===['status','update_time'],'restore only hidden flag');

$bootstrap=file_get_contents('app/platformapi/db/tenantData.sql');
$slides=array_filter(explode("\n",$bootstrap),static fn($line)=>str_contains($line,"'aigc_ppt_tenant"));
check(count($slides)===7 && !str_contains(implode("\n",$slides),'`la_tenant_system_menu`')
    && substr_count(implode("\n",$slides),'INSERT INTO `la_tenant_system_menu_{tenantSn}`')===7,
    'split tenants install slide menus and look up parents in their own table');
