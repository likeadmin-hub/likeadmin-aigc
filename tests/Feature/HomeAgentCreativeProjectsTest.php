<?php
declare(strict_types=1);

use app\common\service\app\aigc_llm\agent\{
    AgentCapabilityCatalog,AgentExecutionService as Engine,AgentStore as Store,AgentTextAdmission,CreativeProjects,AgentArtifactService,AgentPresentation
};
use think\facade\{Config,Db};

require dirname(__DIR__,2).'/vendor/autoload.php';
(new think\App())->initialize();
require dirname(__DIR__).'/Support/HomeAgentFixture.php';

function projectCheck(bool $ok,string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}
function denyProject(callable $fn): void
{
    try { $fn(); } catch (InvalidArgumentException) { return; }
    throw new RuntimeException('Project scope was not enforced');
}
// The fixture only has a local, non-routable storage domain. Stop at
// URL projection and assert the exact registered file, without HTTP or DNS.
final class OfflineProjectNetwork
{
    public static string $expected='';
    public static function checkInputs(array $params,string $context='',?callable $ownedMedia=null): void {
        projectCheck(self::$expected!=='' && ($params['reference_images']??[])===[self::$expected]
            && str_contains(self::$expected,'/uploads/offline-cover-'),'unexpected storage input');
    }
}
projectCheck(class_alias(OfflineProjectNetwork::class,\app\common\service\open_platform\OpenSafeHttp::class),'network isolation');
final class OfflineProjectTransport
{
    public static array $messages=[];
    public static function generate(array $run,array $params,...$tail): array
    {
        self::$messages[]=Store::encode($params['messages']);
        if (str_contains($run['content'],'标志仅作参考图')||str_contains($run['content'],'把刚才那张图改成竖版')) {
            $names=array_column(array_column($params['tools']??[],'function'),'name');
            projectCheck(str_contains($params['system_prompt'],'直接绑定给制图工具')
                && !str_contains(Store::encode($params['messages']),'of_') && !str_contains(Store::encode($params['messages']),'image_url')
                && !in_array('draft_aigc_video',$names,true),'unexpected image model context');
            projectCheck(($params['tool_choice']??null)==='required' && $names===['draft_aigc_image','ask_for_detail'],'open approval menu');
            $args=['title'=>'开业海报','parameters'=>['prompt'=>'参考标志的纸船轮廓，深绿书屋开业海报。']];
            if (isset($params['response_format'])) return ['content'=>Store::encode(['action'=>'draft','tool'=>'aigc_image']+$args)];
            projectCheck(in_array('draft_aigc_image',$names,true),'missing draft '.implode(',',$names));
            return ['content'=>'','finish_reason'=>'tool_calls','tool_calls'=>[
                ['id'=>'preview','type'=>'function','function'=>['name'=>'draft_aigc_image','arguments'=>Store::encode($args)]]
            ]];
        }
        if (str_contains($run['content'],'招商 PPT')) {
            $args=['title'=>'招商说明','pages'=>4,'images'=>0,'approach'=>'依次介绍门店定位、品牌形象、开店计划和合作方式。'];
            if (isset($params['response_format'])) return ['content'=>Store::encode(['action'=>'proposal','tool'=>'presentation']+$args)];
            $defs=array_column(array_column($params['tools']??[],'function'),null,'name');
            projectCheck(isset($defs['prepare_presentation']),'missing PPT tool');
            $shape=$defs['prepare_presentation']['parameters']['properties'];
            if (isset($shape['payload'])) $args=['payload'=>$args];
            return ['content'=>'','finish_reason'=>'tool_calls','tool_calls'=>[
                ['id'=>'deck','type'=>'function','function'=>['name'=>'prepare_presentation','arguments'=>Store::encode($args)]]
            ]];
        }
        if (str_contains($run['content'],'固定主色')) {
            return ['content'=>'','finish_reason'=>'tool_calls','tool_calls'=>[
                ['id'=>'set-color','type'=>'function','function'=>['name'=>'update_context','arguments'=>Store::encode([
                    'text'=>'主色沿用琥珀色。','goal'=>['set'=>['主色'=>'固定主色是琥珀色']]])]]
            ]];
        }
        return ['content'=>'门口的暖灯，留给晚归的你。'];
    }
}
set_exception_handler(static function(Throwable $e) {
    fwrite(STDERR,$e->getMessage().' at '.$e->getFile().':'.$e->getLine().PHP_EOL);
    exit(1);
});
projectCheck(!class_exists(AgentTextAdmission::class,false)&&class_alias(OfflineProjectTransport::class,AgentTextAdmission::class),'provider isolation');
HomeAgentFixture::isolatedWallets();
Config::set(['pilot'=>'1','observe'=>'','native_protocols'=>'openai_chat openai_responses anthropic_messages','decision_version'=>17],'agent_engine');
request()->tenantId=1;
request()->userId=1;
request()->userInfo=['tenant_id'=>1,'user_id'=>1];
Db::startTrans();
try {
    $manage=static fn(array $params)=>Store::preferences(1,1,['creative_project'=>$params])['project'];
    $settings=HomeAgentFixture::preferences();
    $before=Store::preferences(1,1);
    $a=$manage(['action'=>'create','name'=>'雨天开业','brief'=>'深绿窗框']);
    $b=$manage(['action'=>'create','name'=>'另一家店','brief'=>'蓝色桌布']);
    $read=static fn()=>$manage(['action'=>'view','id'=>$a['id']]);
    $session=static function(string $text,?string $project,int $sid=0)use($settings){
        $input=['request_id'=>'project-'.bin2hex(random_bytes(12)),'session_id'=>$sid,'content'=>$text,'task_client'=>'pc-v2','preferences'=>$settings];
        if ($project!==null) $input['creative_project_id']=$project;
        $r=Engine::submit(1,1,$input);
        $id=(int)$r['id'];
        projectCheck(Engine::tick(1,$id)===1,'not claimed');
        $d=Engine::detail(1,1,$id);
        projectCheck($d['status']==='success'&&!$d['steps']&&!$d['task']['charges']['calls'],'unexpected result '.Store::encode([$d['status'],$d['error'],$d['reply']]));
        projectCheck((int)Engine::submit(1,1,$input)['id']===$id,'not idempotent');
        return $d;
    };
    projectCheck(in_array($a['id'],array_column(AgentCapabilityCatalog::configuration(1,1)['creative_projects'],'id'),true),'catalogue');
    denyProject(fn()=>CreativeProjects::manage(1,2,['action'=>'view','id'=>$a['id']]));
    denyProject(fn()=>$session('其他项目',str_repeat('f',24)));
    // Register only a local fixture in the same rollback transaction. No provider call.
    $c=$manage(['action'=>'create','name'=>'版本测试']);
    $origin=$session('门店资料，仅文字',$c['id']);
    $live=Store::run(1,1,(int)$origin['id']);
    $ids=AgentArtifactService::collect($live,['id'=>0,'tool_code'=>'aigc_image','title'=>'门店主视觉'],[
        'results'=>array_map(static fn($name)=>['image_uri'=>'uploads/offline-project-'.$live['id'].'-'.$name.'.png',
            'storage_scope'=>'platform','storage_engine'=>'local','storage_domain'=>'','mime'=>'image/png'],['a','b'])]);
    CreativeProjects::remember($live);
    $view=$manage(['action'=>'view','id'=>$c['id']]);
    projectCheck(count($view['works'])===2&&count(array_unique(array_column($view['works'],'file_id')))===2,'same title lost version');
    $select=['action'=>'pin','id'=>$c['id'],'version'=>1,'artifact_id'=>$ids[0]];
    denyProject(fn()=>$manage(['id'=>$a['id']]+$select));
    denyProject(fn()=>$manage(['artifact_id'=>0]+$select));
    $selected=$manage($select);
    projectCheck($selected['works'][0]['pinned']&&$selected['works'][0]['id']===$ids[0],'did not preserve exact version');
    denyProject(fn()=>$manage($select));
    $other=$session('只用文字回忆项目',$c['id']);
    $context=CreativeProjects::context(Store::run(1,1,(int)$other['id']));
    projectCheck(!empty($context['works'][0]['pinned'])&&!isset($context['works'][0]['file_id'])&&!isset($context['works'][0]['preview']),'implicit file access');
    projectCheck(!$read()['works'],'cross-project artifact');
    // Next conversation, same image title, exact selected version. Never
    // create a presentation or contact a provider.
    $deckRequest=['request_id'=>'project-deck-'.bin2hex(random_bytes(8)),'session_id'=>0,
        'content'=>'用选定的门店主视觉做一份四页招商 PPT，先给我方案。','task_client'=>'pc-v2',
        'presentation_client'=>'pc-v1','creation_intent'=>['id'=>'slides'],'creative_project_id'=>$c['id'],
        'preferences'=>$settings,'presentation_options'=>['project_work_id'=>(int)$ids[0],'pages'=>4]];
    $assets=static fn()=>Db::name('aigc_ppt_asset')->where(['tenant_id'=>1,'user_id'=>1])->count();
    $baseCount=$assets();
    denyProject(fn()=>Engine::submit(1,1,['creative_project_id'=>$a['id']]+$deckRequest));
    denyProject(fn()=>Engine::submit(1,1,['creative_project_id'=>null]+$deckRequest));
    foreach ([0,-1,true,'12',[],(int)max($ids)+100] as $bad) {
        denyProject(fn()=>Engine::submit(1,1,['presentation_options'=>['project_work_id'=>$bad]]+$deckRequest));
    }
    denyProject(fn()=>Engine::submit(1,1,['pilot_limit'=>1]+$deckRequest));
    projectCheck($assets()===$baseCount,'invalid reference left a PPT pointer');
    $deck=Engine::submit(1,1,$deckRequest);
    $did=(int)$deck['id'];
    projectCheck((int)Engine::submit(1,1,$deckRequest)['id']===$did && $assets()===$baseCount+1,'replay duplicated the selected version');
    $deckPrefs=Store::json(Store::run(1,1,$did)['preferences']);
    $pptId=$deckPrefs['_ppt_options']['project_asset_id'];
    $pointer=\app\common\service\app\aigc_ppt\Assets::owned(1,1,[$pptId])[$pptId];
    projectCheck($pointer['data']['file_id']===$selected['works'][0]['file_id'],'wrong selected image');
    denyProject(fn()=>AgentPresentation::options(1,1,['asset_ids'=>[$pptId]]));
    denyProject(fn()=>CreativeProjects::selectedImage(1,2,$deckPrefs,(int)$ids[0]));
    projectCheck(Engine::tick(1,$did)===1,'deck not claimed');
    $draft=Engine::detail(1,1,$did);
    projectCheck($draft['status']==='success' && !$draft['steps'] && empty($draft['presentation']['project_id'])
        && ($draft['presentation']['project_source']['id']??0)===$ids[0] && $draft['presentation']['source_count']===1
        && !str_contains(Store::encode($draft['presentation']),'file_id') && !$draft['task']['charges']['calls'],
        'missing image version on preview '.Store::encode([$draft['status'],$draft['error'],$draft['reply']]));
    $quote=static fn()=>AgentPresentation::dispatch(1,1,['agent_run_id'=>$did],false);
    projectCheck(!empty($quote()['quote_id']),'missing preview estimate');
    echo "PASS selected project version to slides, single scoped pointer, no media or deck dispatch\n";
    Db::name('aigc_llm_session')->where(['id'=>$origin['session_id'],'tenant_id'=>1,'user_id'=>1])->update(['delete_time'=>time()]);
    projectCheck(!$manage(['action'=>'view','id'=>$c['id']])['works'],'deleted source still offered');
    denyProject(fn()=>$manage(['version'=>2]+$select));
    denyProject($quote);
    Db::name('aigc_llm_session')->where(['id'=>$origin['session_id'],'tenant_id'=>1,'user_id'=>1])->update(['delete_time'=>0]);
    $cleared=$manage(['action'=>'forget','id'=>$c['id'],'version'=>2]);
    denyProject($quote);
    CreativeProjects::remember($live);
    projectCheck(!$cleared['works']&&!$manage(['action'=>'view','id'=>$c['id']])['works'],'forgotten version resurfaced');
    echo "PASS scoped project works, explicit version, deletion and no implicit model access\n";

    $d=$session('请记住，所有杯子保留白色。',$a['id']);
    $sid=(int)$d['session_id'];
    projectCheck($d['creative_project_id']===$a['id']&&str_contains(Store::encode($read()['facts']),'所有杯子保留白色'),'no explicit source');
    denyProject(fn()=>$session('不能换项目',$b['id'],$sid));
    $next=$session('写一条开业文案，只要文字',$a['id']);
    $messages=end(OfflineProjectTransport::$messages);
    projectCheck(str_contains($messages,'所有杯子保留白色')&&str_contains($messages,'深绿窗框')&&str_contains($messages,'门口的暖灯'),'missing cross-session facts');
    $session('记住，海报留出右下角放标志。',$a['id']);
    projectCheck(count($read()['facts'])===2,'explicit notes overwrote distinct earlier requirements');
    $session('请接着写一句，只要文字',$b['id']);
    $messages=end(OfflineProjectTransport::$messages);
    projectCheck(str_contains($messages,'蓝色桌布')&&!str_contains($messages,'深绿窗框')&&!str_contains($messages,'白色'),'cross-project leak');
    $session('普通对话，只要文字',null);
    projectCheck(!str_contains(end(OfflineProjectTransport::$messages),'深绿窗框'),'non-project leak');
    Db::name('aigc_llm_session')->where(['id'=>$sid,'tenant_id'=>1,'user_id'=>1])->update(['delete_time'=>time()]);
    projectCheck(count($read()['facts'])===1&&!str_contains(Store::encode($read()),'白色'),'deleted source');
    $d=$session('固定主色是琥珀色，请记下来。',$a['id']);
    projectCheck(str_contains(Store::encode($read()['facts']),'琥珀色'),'cited goal missing');
    $edited=$manage(['action'=>'edit','name'=>'开业','id'=>$a['id'],'version'=>1,'brief'=>'窗框改成暖色']);
    denyProject(fn()=>$manage(['action'=>'forget','id'=>$a['id'],'version'=>1]));
    $clean=$manage(['action'=>'forget','id'=>$a['id'],'version'=>$edited['version']]);
    CreativeProjects::remember(Store::run(1,1,(int)$d['id']));
    projectCheck(!$read()['facts']&&!$read()['recent']&&$read()['brief']==='窗框改成暖色','forgotten source revived');
    $continued=$session('换一句，只要文字',null,(int)$next['session_id']);
    projectCheck($continued['creative_project_id']===$a['id']&&str_contains(end(OfflineProjectTransport::$messages),'窗框改成暖色'),'lost binding');
    $projectSessions=static fn()=>\app\common\service\app\aigc_llm\agent\AgentSessionHistory::page(1,1,['view'=>'project','creative_project_id'=>$a['id']]);
    $listed=array_map('intval',array_column($projectSessions()['items'],'id'));
    projectCheck(in_array((int)$continued['session_id'],$listed,true)&&!in_array($sid,$listed,true),'project directory after forgetting memory and deleting a session');
    $manage(['action'=>'remove','id'=>$a['id'],'version'=>$clean['version']]);
    denyProject($read);
    denyProject($projectSessions);
    projectCheck(Store::preferences(1,1)===$before,'model or favorite changed');
    echo "PASS project context, citations, new conversations, isolation, deletion, updates, forgetting, stale writes and defaults\n";
    $workspace=$manage(['action'=>'create','name'=>'会话归档']);
    $target=$workspace['id'];
    $ordinary=$session('写一个简报标题，只要文字',null);
    $chat=(int)$ordinary['session_id'];
    $move=static fn($to,$from)=>CreativeProjects::manage(1,1,['action'=>'move_chat','session_id'=>$chat,'id'=>$to,'from'=>$from]);
    $move($target,'');
    $continued=$session('请继续，只要文字',null,$chat);
    projectCheck($continued['creative_project_id']===$target,'moved chat did not inherit new project');
    $workspace=$manage(['action'=>'save_reply','id'=>$target,'version'=>1,'message_id'=>(int)$continued['message_id']]);
    projectCheck(count($workspace['sources'])===1 && $workspace['sources'][0]['kind']==='reply','missing saved response');
    $nextInProject=$session('再写一份简报',$target);
    $context=CreativeProjects::context(Store::run(1,1,(int)$nextInProject['id']));
    projectCheck($context['sources'][0]['excerpt']===$workspace['sources'][0]['text'],'saved source unavailable to new chat');
    $move('',$target);
    $move('',$target);
    projectCheck(empty($session('继续普通对话',null,$chat)['creative_project_id']),'removed chat still bound to project');
    denyProject(fn()=>$manage(['action'=>'save_reply','id'=>$target,'version'=>3,'message_id'=>(int)$continued['message_id']]));
    $manage(['action'=>'remove','id'=>$target,'version'=>3,'delete_chats'=>true]);
    $sessions=Db::name('aigc_llm_session');
    projectCheck((int)$sessions->where('id',(int)$nextInProject['session_id'])->value('delete_time')>0,'did not delete member chat');
    projectCheck((int)Db::name('aigc_llm_session')->where('id',$chat)->value('delete_time')===0,'deleted moved-out chat');
    echo "PASS move in/out, resume, save reply as shared project context, and selective deletion\n";
    (require dirname(__DIR__).'/Support/HomeAgentProjectVersions.php')($manage,$session,$settings);
} finally { Db::rollback(); }
