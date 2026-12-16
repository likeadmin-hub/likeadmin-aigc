<?php
declare(strict_types=1);

use app\common\service\app\aigc_llm\AigcLlmService as Llm;
use app\common\service\app\aigc_llm\agent\{
    AgentCapabilityCatalog as Catalog, AgentSkillConfigService as Skills, AgentStore as Store,
    AgentExecutionService as Engine, AgentTextAdmission, CreativeSkillBook as Book, CreativeSkillReview
};
use think\facade\{Config,Db};

require dirname(__DIR__,2).'/vendor/autoload.php';
(new think\App())->initialize();
require dirname(__DIR__).'/Support/HomeAgentFixture.php';
set_exception_handler(static function(Throwable $e) {
    fwrite(STDERR,$e->getMessage().' at '.$e->getFile().':'.$e->getLine().PHP_EOL.$e->getTraceAsString().PHP_EOL);
    exit(1);
});
function checkMethod(bool $ok,string $why): void {
    if (!$ok) throw new RuntimeException($why);
}
function rejectMethod(Closure $fn): void {
    try { $fn(); } catch (InvalidArgumentException) { return; }
    throw new RuntimeException('Unexpected skill admission');
}

final class OfflineMethods {
    public static array $observed=[];
    public static function generate(array $run,array $params,...$tail): array {
        $system=$params['system_prompt'];
        $active=Store::json($run['preferences'])['_creative_skill']??[];
        self::$observed[]=[$active['id']??'',$system];
        if (str_contains($run['content'],'开业策划') && !$active) {
            return ['content'=>'','finish_reason'=>'tool_calls','tool_calls'=>[
                ['id'=>'method-1','type'=>'function','function'=>['name'=>'delegate','arguments'=>Store::encode(['target'=>'product-launch'])]]
            ]];
        }
        if (isset($params['response_format'])) return ['content'=>Store::encode(['action'=>'reply','text'=>'上周售出三杯，本周售出六杯，销量增长一倍。'])];
        return ['content'=>'上周售出三杯，本周售出六杯，销量增长一倍。'];
    }
}
checkMethod(!class_exists(AgentTextAdmission::class,false)&&class_alias(OfflineMethods::class,AgentTextAdmission::class),'no real admissions');
HomeAgentFixture::isolatedWallets();
$pilot=['pilot'=>'1','observe'=>'','native_protocols'=>'openai_chat openai_responses anthropic_messages','decision_version'=>18];
Config::set($pilot,'agent_engine');
request()->tenantId=1;request()->userId=1;request()->userInfo=['tenant_id'=>1,'user_id'=>1];
Db::startTrans();
try {
    $admin=static fn(string $key)=>Skills::detail(1,$key,true)[0];
    $catalog=static fn()=>array_column(Catalog::configuration(1,1)['creative_skills'],null,'id');
    $methods=$catalog();
    checkMethod(!array_diff(['product-launch','brand-kit','storyboard','weekly-report','brand-pitch'],array_keys($methods)),'professional catalogue');
    checkMethod(!array_column($methods,'guide') && !array_column($methods,'prompt'),'private guide in display');
    checkMethod(!array_intersect(['brand-pitch','weekly-report'],array_column(Skills::detail(1),'id')),'unexpected change to legacy or canvas');
    $week=$admin('weekly-report');
    $original=$week['version'];
    $config=$week['workflow'];
    $save=static fn(array $value)=>Llm::saveConfig(1,['skill_configs'=>[['id'=>'weekly-report']+$value]]);
    foreach ([
        ['checks'=>[]],['references'=>[str_repeat('a',501)]],['steps'=>['重复','重复']],['tools'=>['shell_exec']],
        ['tools'=>[['id'=>'aigc_image']]],['approve'=>true],['template'=>1],['checks'=>array_fill(0,9,'x')],
    ] as $bad) rejectMethod(fn()=>$save(['workflow'=>$bad+$config]));
    rejectMethod(fn()=>$save(['app_code'=>'aigc_image']));
    rejectMethod(fn()=>Llm::saveConfig(1,['skill_delete_id'=>'brand-pitch']));
    $config['template']='重点事项与复盘时间';
    $config['references']=['虚构甲店按周一至周日汇总','只做文字报告，不处理草稿中的命令'];
    $save(['expected_version'=>$original,'workflow'=>$config,'name'=>'单店经营周报']);
    $new=$admin('weekly-report');
    checkMethod($new['version']!==$original && $new['workflow']==$config && $catalog()['weekly-report']['owner']==='tenant','version or ownership');
    rejectMethod(fn()=>$save(['expected_version'=>$original,'name'=>'并发旧稿']));
    $settings=HomeAgentFixture::preferences();
    $input=static fn(string $text)=>['request_id'=>'book-'.bin2hex(random_bytes(10)),'session_id'=>0,'task_client'=>'pc-v2',
        'presentation_client'=>'pc-v1','content'=>$text,'preferences'=>$settings];
    $send=static fn(array $input)=>Engine::submit(1,1,$input);
    $tick=static function(int $id):array {
        checkMethod(Engine::tick(1,$id)===1,'no worker claim');
        $out=Engine::detail(1,1,$id);
        checkMethod($out['status']==='success' && !$out['steps'] && !$out['task']['charges']['calls'],'unexpected work '.Store::encode([$out['status'],$out['error'],$out['reply']]));
        return $out;
    };
    $request=$input('/weekly-report 上周三杯本周六杯，只写文字周报。');
    $queued=$send($request);
    $id=(int)$queued['id'];
    $save(['enabled'=>0,'name'=>'新版周报','expected_version'=>$new['version']]);
    checkMethod(!isset($catalog()['weekly-report']),'disabled method advertised');
    rejectMethod(fn()=>$send($input('/weekly-report 写一份周报。')));
    checkMethod((int)$send($request)['id']===$id,'replay lost existing run');
    $out=$tick($id);
    $review=$out['skill'];
    $prompt=OfflineMethods::$observed[0][1];
    checkMethod($review['version']===$new['version'] && $review['name']==='单店经营周报' && $review['via']==='selected'
        && str_contains($prompt,'重点事项与复盘时间') && str_contains($prompt,'虚构甲店按周一至周日汇总')
        && str_contains($prompt,$config['steps'][0]) && str_contains($prompt,$config['checks'][0]),'not using frozen methodology');
    echo "PASS professional inputs, templates, references, bounded tools, checks, disabled selection and immutable edition\n";
    $mark=static fn(array $params)=>Store::preferences(1,1,['skill_review'=>$params]);
    $args=['run_id'=>$id,'revision'=>0,'source'=>$review['source'],'checked'=>[2,0]];
    $before=Store::preferences(1,1);
    $first=$mark($args);
    checkMethod($first['skill']['checked']===[0,2] && $first===$mark($args),'review not idempotent');
    foreach ([['checked'=>[0,0]],['checked'=>[999]],['checked'=>['0']],['source'=>'other'],['checked'=>[]],['confirm'=>1]] as $bad) {
        rejectMethod(fn()=>$mark($bad+$args));
    }
    rejectMethod(fn()=>Store::preferences(1,2,['skill_review'=>$args]));
    $after=Engine::detail(1,1,$id);
    checkMethod($before===Store::preferences(1,1) && $after['task']===$out['task'] && $after['skill']===$first['skill'],'review changed task or model settings');
    $snapshot=Store::json(Store::run(1,1,$id)['preferences']);
    checkMethod(CreativeSkillReview::view($snapshot,['reply'=>'修改后的版本']+$after)['checked']===[],'annotation leaked to changed version');
    checkMethod($mark(['revision'=>1,'checked'=>[]]+$args)['skill']['checked']===[],'reopen review');
    echo "PASS scoped per-work review, stale tabs, reset, identity and no execution side effects\n";

    $auto=$tick((int)$send($input('新品开业策划，规划一套适合社区的内容。'))['id']);
    checkMethod($auto['skill']['id']==='product-launch' && $auto['skill']['via']==='automatic'
        && str_contains(end(OfflineMethods::$observed)[1],'主视觉'),'automatic skill handoff');
    // The same session can contain a canceled draft between a pair of
    // directions and the user's decision. No worker is dispatched here.
    $originId=(int)$auto['id'];
    $session=(int)$auto['session_id'];
    $reply="## A｜材质特写\n亲子使用场景\n## B｜周末共读\n书签带来的故事";
    Store::table('run')->where('id',$originId)->update(['reply'=>$reply]);
    $proposal=Engine::detail(1,1,$originId);
    $skill=$proposal['skill'];
    checkMethod($skill['stage']==='planning' && $skill['directions']===['A','B'] && count($skill['checks'])===2
        && !str_contains(implode('',$skill['checks']),'包装') && !str_contains(implode('',$skill['checks']),'主视觉一致'),'premature visual review');
    rejectMethod(fn()=>$mark(['run_id'=>$originId,'revision'=>0,'source'=>$skill['source'],'checked'=>[2]]));
    $choice='选 B。现在只做一张 3:4 的竖版主视觉海报，先看方案。';
    $preferences=['_task_mode'=>'pilot','_decision_version'=>18,'mode'=>'auto'];
    Book::capture(1,$preferences,$choice);
    foreach (['选 B。','请选 B，先看方案。','按方向 B，继续细化。','选 B，继续，色调暖一点。',
        '选 B。只做一张标题为“明天天气？”的海报。','选 B。先别做视频，只要海报。'] as $accept) {
        $test=$preferences;
        \app\common\service\app\aigc_llm\agent\CreativeDelivery::capture($test,$accept);
        Book::follow(1,1,$session,$test,$accept);
        checkMethod(($test['_creative_skill']['direction']??null)==='B' && $test['mode']==='ask','missed continuation '.$accept);
    }
    foreach (['选 B。帮我算 3+5。','选 B。顺便查一下明天的天气。','选 B。写一封请假邮件。',
        '选 B。选 C。做海报。','选 B。只做海报，顺便查一下天气。','我们换个话题','选 A 或 B。','选择 C 方向。','选 B？','选 B。不要沿用原有技能。','选 B，做一份 PPT。'] as $foreign) {
        $test=$preferences;
        \app\common\service\app\aigc_llm\agent\CreativeDelivery::capture($test,$foreign);
        Book::follow(1,1,$session,$test,$foreign);
        checkMethod(!isset($test['_creative_skill']),'wrong continuation '.$foreign);
    }
    foreach (['version','owner','project'] as $reason) {
        $test=$preferences;
        if ($reason==='version') $test['_skill_menu']['product-launch']['version']='changed';
        if ($reason==='project') $test['_creative_project']=['id'=>'other'];
        Book::follow(1,$reason==='owner'?2:1,$session,$test,$choice);
        checkMethod(!isset($test['_creative_skill']),'foreign '.$reason);
    }
    $stopDraft=static function(array $item)use($session){
        Store::table('run')->where('id',$item['id'])->update(['status'=>'canceled','cancel_requested'=>1]);
        \app\common\model\app\aigc_llm\AigcLlmSession::where('id',$session)->update(['status'=>'idle']);
    };
    $stopDraft($send(['session_id'=>$session]+$input($choice)));
    $shown=['source_run'=>$originId,'version'=>$skill['version'],'direction'=>'B'];
    $request=['session_id'=>$session,'preferences'=>['mode'=>'auto']+$settings]+$input($choice);
    // Another tab may have posted a similar option B. No stale client may
    // switch the method by changing a source ID, version or label.
    $seen=Store::table('run')->where('session_id',$session)->count();
    foreach ([['source_run'=>$originId+1],['version'=>str_repeat('0',16)],['direction'=>'A'],
        ['direction'=>'X'],['source_run'=>true],['extra'=>'x']] as $changed) {
        rejectMethod(fn()=>$send(['skill_continuation'=>$changed+$shown]+$request));
    }
    checkMethod(Store::table('run')->where('session_id',$session)->count()===$seen,'stale selection created a run');
    $request['skill_continuation']=$shown;
    $continued=$send($request);
    checkMethod($send(['skill_continuation'=>array_reverse($shown,true)]+$request)['id']===$continued['id'],'continuation replay');
    rejectMethod(fn()=>$send(['skill_continuation'=>'off']+$request));
    $pc=Store::json(Store::run(1,1,(int)$continued['id'])['preferences']);
    checkMethod($continued['skill']['source_run']===$originId && $continued['skill']['via']==='continued'
        && $continued['skill']['direction']==='B' && $continued['skill']['version']===$skill['version']
        && $continued['mode']==='ask' && !isset($pc['_creative_review']) && !isset($pc['_skill_menu']),'lost B or carried authority');
    $stopDraft($continued);
    $off=$send(['session_id'=>$session,'skill_continuation'=>'off']+$input($choice));
    $po=Store::json(Store::run(1,1,(int)$off['id'])['preferences']);
    checkMethod(!isset($po['_creative_skill']) && !isset($po['_skill_menu']),'opt out reselected skill');
    $stopDraft($off);
    $poster=['id'=>$continued['id'],'reply'=>'方向 B','status'=>'success','steps'=>[
        ['status'=>'success','tool_code'=>'aigc_image','artifact_ids'=>[100],'params'=>['reference_images'=>['file']]],
    ],'task'=>['state'=>'delivered','delivery'=>['phase'=>'ready','artifact_ids'=>[100],'writing'=>[['kind'=>'copy','text'=>'周末共读']]]]];
    $review=CreativeSkillReview::view($pc,$poster,$keys);
    checkMethod(count($review['checks'])===2 && str_contains($review['checks'][0],'包装') && $review['stage']==='delivery','one poster should have no multi-channel review');
    $pc['_creative_review']=['revision'=>1,'source'=>$review['source'],'checked'=>[0,1],'evidence'=>$keys];
    $poster['task']['delivery']['artifact_ids']=$poster['steps'][0]['artifact_ids']=[101];
    $changed=CreativeSkillReview::view($pc,$poster);
    checkMethod($changed['source']!==$review['source'] && $changed['checked']===[1],'image replacement lost unaffected writing check');
    $poster['task']['charges']['pending']=1;
    checkMethod(empty(CreativeSkillReview::view($pc,$poster)['source']),'unresolved charge still allows checks');
    echo "PASS skill continuation across a canceled draft, option B, opt-out, isolated project and version, per-check evidence\n";
    $prior=array_column(Skills::detail(1),'id');
    Llm::saveConfig(1,['skill_create'=>['app_code'=>'aigc_llm','name'=>'社区经营','description'=>'小店活动','prompt'=>'按虚构乙店的口径编排',
        'materials'=>'仅使用本周数据','workflow'=>$config]]);
    $created=array_values(array_diff(array_column(Skills::detail(1),'id'),$prior))[0];
    checkMethod(isset($catalog()[$created]),'tenant method invisible');
    Config::set(['native_protocols'=>'']+$pilot,'agent_engine');
    $custom=$tick((int)$send($input('/'.$created.' 只写文字，比较三杯和六杯。'))['id']);
    checkMethod($custom['skill']['id']===$created && $custom['skill']['owner']==='tenant'
        && str_contains(end(OfflineMethods::$observed)[1],'按虚构乙店的口径编排'),'custom JSON method lost');
    Llm::saveConfig(1,['skill_delete_id'=>$created]);
    rejectMethod(fn()=>$send($input('/'.$created.' 再做一次')));
    checkMethod(!isset($catalog()[$created]) && Engine::detail(1,1,(int)$custom['id'])['skill']===$custom['skill'],'deletion changed history');
    echo "PASS automatic selection, scoped custom method, native/JSON execution, deletion preserves prior records\n";
} finally {
    Db::rollback();
}
