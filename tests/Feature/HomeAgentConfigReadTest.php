<?php
require dirname(__DIR__,2).'/vendor/autoload.php';
(new think\App())->initialize();
use app\common\service\app\aigc_llm\agent\{AgentWorkspaceScope as Workspace,AgentCapabilityCatalog as Catalog,AgentStore,AgentSkillConfigService,CreativeProjects,CreativeSkills,CreativeSkillBook,CreativeToolRegistry};
use app\common\service\app\AppDisplayConfigService;
use think\facade\Db;
set_exception_handler(static function(Throwable $e){fwrite(STDERR,$e->getMessage().PHP_EOL);exit(1);});
function verify($condition,string $message): void { if(!$condition)throw new RuntimeException($message); }
$db=config('database.connections.mysql');
verify(PHP_SAPI==='cli'&&$db['hostname']==='127.0.0.1'&&in_array($db['database'],['x_cn','z_cn'],true),'Local read-only test only');
$connections=config('database.connections');$connections['mysql']['trigger_sql']=true;config(['connections'=>$connections],'database');
$queries=0;Db::listen(static function($sql)use(&$queries){if(preg_match('/^(SELECT|SHOW|DESCRIBE)/i',trim($sql)))++$queries;});
request()->tenantId=1;request()->userId=1;request()->userInfo=['tenant_id'=>1,'user_id'=>1];
foreach([[],['app'=>'aigc_canvas','project_id'=>0,'page_id'=>'entry']] as $scope){
    Workspace::within($scope,function()use(&$queries){
        $before=$queries;$started=microtime(true);
        $tools=Catalog::all(1,1);$displays=[];
        if(Workspace::app()!=='aigc_canvas')foreach(array_unique(array_merge(['aigc_llm'],array_keys($tools))) as $code)$displays[$code]=AppDisplayConfigService::skillPreview(1,$code==='speech_synthesis'?'aigc_llm':$code);
        $expected=['preferences'=>AgentStore::preferences(1,1),'models'=>Catalog::models(1),'tools'=>array_values($tools),'skill_displays'=>$displays,'skill_configs'=>AgentSkillConfigService::forTools(1,array_keys($tools))];
        // Pilot projects and commands are optional on the desk and must never leak into canvas.
        if(Workspace::app()==='aigc_llm'){
            $professional=CreativeSkillBook::enabled(1);
            if ($professional) {
                $legacy=$expected['skill_configs'];
                $expected['skill_configs']=AgentSkillConfigService::forTools(1,array_keys($tools),true);
                $base=array_map(static fn($row)=>array_diff_key($row,array_flip(['workflow','version','customized'])),$expected['skill_configs']);
                verify($base===$legacy,'Pilot changed the legacy skill configuration');
            }
            $methods=CreativeSkills::deskCatalogue(1,$expected['skill_configs']);
            if($methods)$expected['creative_skills']=$methods;
            if ($professional) {
                $expected['creative_tools']=CreativeToolRegistry::desk(1,1,$tools);
                $expected['project_versions']=true;
                $expected['task_budget']=true;
                $codes=array_column($expected['creative_tools'],'code');
                verify(!array_diff($codes,['text','document','presentation',...array_keys($tools)])
                    && !array_diff(array_keys($tools),$codes),'Offered an unlicensed tool or lost a licensed tool');
                foreach ($methods as $method) {
                    verify(!isset($method['guide'])&&!isset($method['prompt'])&&isset($method['version'],$method['checks']),'Missing public method edition or leaked guidance');
                }
            }
            if(CreativeProjects::enabled(1))$expected['creative_projects']=CreativeProjects::catalogue(1,1);
        }
        $baseline=['queries'=>$queries-$before,'ms'=>round((microtime(true)-$started)*1000,1)];
        $before=$queries;$started=microtime(true);$actual=Catalog::configuration(1,1);
        $optimized=['queries'=>$queries-$before,'ms'=>round((microtime(true)-$started)*1000,1)];
        verify($actual===$expected,'Configuration changed models, retail prices, capabilities, skills or preferences');
        verify($optimized['queries']<$baseline['queries'],'Repeated configuration queries were not reduced');
        verify(request()->marketCatalogReadScope===null,'Display snapshot escaped the request scope');
        echo json_encode(['workspace'=>Workspace::app(),'before'=>$baseline,'after'=>$optimized],JSON_UNESCAPED_UNICODE).PHP_EOL;
    });
}
// Admission must read identical settings without constructing the PC model catalogue.
$llm=\app\common\service\app\aigc_llm\AigcLlmService::class;
$before=$queries; $full=$llm::config(1); $catalogReads=$queries-$before;
$before=$queries; $execution=$llm::executionConfig(1);
verify($queries-$before<$catalogReads,'Access unexpectedly built the model catalogue');
verify($execution['status']===$full['status'] && $execution['config_json']===$full['config_json'],'Worker lost tenant settings');
foreach (AgentSkillConfigService::forTools(1,array_keys(Catalog::all(1,1))) as $skill) {
    verify(AgentSkillConfigService::detail(1,$skill['id'])===[$skill],'Single entry changed the configured skill');
    if (isset($skill['tool'])) Catalog::assertEntry(1,1,$skill['tool']);
}
verify(AgentSkillConfigService::detail(1,'not-a-skill')===[],'Unknown entry unexpectedly available');
$catalogue=\app\common\service\power\MarketGenerationCatalogService::class;
$full=$catalogue::options(1,'video');
foreach ($full['models'] as $option) {
    verify($catalogue::selectedVideoChannels(1,$option['id'])===[$option],'Changed selected video channel');
}
verify(!$catalogue::selectedVideoChannels(1,'market_video_model:999999999999'),'Unknown model fallback');
verify($catalogue::selectedVideoChannels(1,'legacy-video')===$full['channels'],'Lost application channels');
echo "Agent configuration read regression passed: identical response and fewer queries; no provider requests\n";
