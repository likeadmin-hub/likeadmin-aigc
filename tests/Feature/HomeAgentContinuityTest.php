<?php
declare(strict_types=1);
use think\facade\Db;
use app\common\service\agent\{GoalLedger,RecoveryPoint};
use app\common\service\app\aigc_llm\agent\{
    AgentExecutionService as E,AgentStore as S,AgentTextAdmission,AgentGuidance as G,
    AgentRecovery,AgentContinuity,AgentMediaOptions,AgentTopicService,AgentReplyService
};

require dirname(__DIR__,2).'/vendor/autoload.php';
(new think\App())->initialize();
require dirname(__DIR__).'/Support/HomeAgentFixture.php';
function ensureGoal(bool $ok,string $message): void { if (!$ok) throw new RuntimeException($message); }
$db=config('database.connections.mysql');
ensureGoal(PHP_SAPI==='cli'&&$db['hostname']==='127.0.0.1'&&in_array($db['database'],['x_cn','z_cn'],true),'Local rollback only');
// Preserve the old JSON-only contract for queued work. In particular, that
// version accepted a partial withdrawal quote. V12 parity is checked below.
\think\facade\Config::set(['pilot'=>'1','observe'=>'','native_protocols'=>'','decision_version'=>11],'agent_engine');
request()->tenantId=1;
request()->userId=1;
request()->userInfo=['tenant_id'=>1,'user_id'=>1];

$first='小店活动，周五，统一墨绿';
$next='改成周日';
$updates=[
    GoalLedger::cite(['set'=>['日期'=>'周日','伪造'=>'蓝色']],$next)+['source'=>2],
    GoalLedger::cite(['set'=>['日期'=>'周五','配色'=>'墨绿']],$first)+['source'=>1],
];
ensureGoal(array_column(GoalLedger::project([$updates[1]],[1=>$first."\n补充要求\n换标题"]),'quote')===['周五','墨绿'],'appended guide lost goals');
$live=GoalLedger::project($updates,[1=>$first,2=>$next]);
ensureGoal(array_column($live,'quote')===['周日','墨绿'],'source projection');
ensureGoal(array_column(GoalLedger::project($updates,[1=>$first]),'quote')===['墨绿'],'revoked or replaced source resurfaced');
try { AgentMediaOptions::reconcile(['ratio'=>'16:9'],['ratio'=>'9:16']); throw new RuntimeException('silent override'); }
catch (InvalidArgumentException $e) { ensureGoal(str_contains($e->getMessage(),'16:9'),'no actual setting'); }

final class LocalDecisionFixture {
    public static array $choice=[];
    public static int $calls=0;
    public static function generate(array $run,array $params,...$tail): array {
        ++self::$calls;
        if (!self::$choice) throw new RuntimeException('unexpected model call');
        return ['content'=>S::encode(self::$choice)];
    }
}
ensureGoal(!class_exists(AgentTextAdmission::class,false)&&class_alias(LocalDecisionFixture::class,AgentTextAdmission::class),'transport unavailable');
$submit=static function(string $text,int $session=0):array {
    $params=['task_client'=>'pc-v2','presentation_client'=>'pc-v1','session_id'=>$session,
        'request_id'=>'test-goals-'.bin2hex(random_bytes(10)),'content'=>$text,'preferences'=>HomeAgentFixture::preferences(1)];
    $params['preferences']['mode']='ask';
    $id=E::submit(1,1,$params)['id'];
    return S::run(1,1,(int)$id);
};
$tick=static function(array $run,array $choice=[]):array {
    LocalDecisionFixture::$choice=$choice;
    E::tick(1,(int)$run['id']);
    return E::detail(1,1,(int)$run['id']);
};
$claim=static function(array $run):array {
    S::update($run,['status'=>'running','lease_until'=>time()+180,'lease_token'=>bin2hex(random_bytes(16))]);
    return S::run(1,1,(int)$run['id']);
};
Db::startTrans();
try {
    $settings=HomeAgentFixture::preferences(1);
    $settings['mode']='auto';
    $request=['task_client'=>'pc-v2','presentation_client'=>'pc-v1','request_id'=>'test-pref-'.bin2hex(random_bytes(10)),
        'content'=>'只咨询，不创建任务','preferences'=>$settings,'save_preferences'=>1];
    $admitted=E::submit(1,1,$request);
    $stored=S::preferences(1,1);
    ensureGoal($stored['mode']==='auto'&&!isset($stored['_workspace'])&&!isset($stored['_allow_guide']),'saved per-turn overrides');
    ensureGoal(S::json(S::run(1,1,(int)$admitted['id'])['preferences'])['mode']==='ask','lost preview guard');
    S::preferences(1,1,['mode'=>'ask']+$settings);
    ensureGoal(E::submit(1,1,$request)['id']===$admitted['id']&&S::preferences(1,1)['mode']==='ask','replay changed defaults');
    $card=$tick($submit($first),['action'=>'draft','tool'=>'aigc_image','title'=>'门店活动','prompt'=>'周五活动海报','summary'=>'这版主色用墨绿。',
        'goal'=>['set'=>['日期'=>'周五','配色'=>'墨绿']]]);
    ensureGoal($card['status']==='awaiting_confirmation','missing plan');
    ensureGoal($card['reply_format']==='text'&&$card['reply']==='这版主色用墨绿。','summary hidden');
    $sid=(int)$card['session_id'];
    $ask=$submit('这种颜色合适吗？',$sid);
    try { E::confirm(1,1,(int)$card['id'],$card['approval_hash']); throw new RuntimeException('concurrent confirmation'); }
    catch (InvalidArgumentException $e) { ensureGoal(str_contains($e->getMessage(),'本轮'),'unexpected rejection'); }
    $answer=$tick($ask,['action'=>'reply','text'=>'适合。','withdraw'=>'不存在的撤销请求']);
    ensureGoal($answer['prior_plan']['status']==='awaiting_confirmation','question canceled plan');
    $revision=$tick($submit('撤掉这版，改成周日',$sid),['action'=>'reply','text'=>'已撤下。','withdraw'=>'撤掉这版','goal'=>['set'=>['日期'=>'周日']]]);
    ensureGoal($revision['prior_plan']['status']==='canceled','withdraw failed');
    $row=S::run(1,1,(int)$revision['id']);
    ensureGoal(array_column(AgentContinuity::context($row)['goals'],'quote')===['周日','墨绿'],'stale goal');
    $reset=$tick($submit('新话题，如何排版？',$sid),['action'=>'reply','text'=>'分层。']);
    ensureGoal(!AgentContinuity::context(S::run(1,1,(int)$reset['id'])),'crossed topic');
    $guided=$submit('帮忙改一下');
    $cmd=['run_id'=>$guided['id'],'session_id'=>$guided['session_id']];
    foreach (['调整受众','改到周日','调整受众'] as $text) G::request(1,1,$cmd+['content'=>$text,'request_id'=>'guide-goal-'.md5($text)]);
    $waiting=E::detail(1,1,(int)$guided['id']);
    ensureGoal($waiting['guide_thread']['initial']==='帮忙改一下'
        &&array_column($waiting['guide_thread']['items'],'text')===['调整受众','改到周日'],'pending turn order');
    $merged=$tick($guided);
    ensureGoal($merged['guide_thread']===$waiting['guide_thread'],'transcript changed on handoff');
    S::event($guided,'sequence.continuing',[]);
    $literal="请保留原文\n\n补充要求\n这就是文案";
    G::request(1,1,$cmd+['content'=>$literal,'request_id'=>'guide-literal-in-content']);
    $second=$tick($guided);
    ensureGoal(array_column($second['guide_thread']['items'],'stage')===[1,1,2]
        &&$second['guide_thread']['items'][2]['text']===$literal,'lost stage or split user prose');
    ensureGoal($merged['status']==='queued'&&$merged['guide_version']===1&&$merged['guided_content']==="帮忙改一下\n\n补充要求\n调整受众\n\n补充要求\n改到周日",'batch order or identity');
    $tick($guided,['action'=>'reply','text'=>'收到']);
    $before=LocalDecisionFixture::$calls;
    $run=$claim($submit('稍后继续'));
    $run=AgentTopicService::resolve($run,static fn()=>[]);
    AgentReplyService::begin($run);
    AgentRecovery::mark($run,'choice',['choice'=>['action'=>'reply','text'=>'已接续']]);
    $point=RecoveryPoint::make($run,'choice',[]);
    ensureGoal(!RecoveryPoint::eligible($run,$point,['pending'=>1]),'unsettled replay');
    ensureGoal(!RecoveryPoint::eligible(['user_id'=>2]+$run,$point,[]),'wrong owner');
    ensureGoal(!RecoveryPoint::eligible(['content'=>'changed']+$run,$point,[]),'wrong goal');
    S::update($run,['lease_until'=>time()-1]);
    $resumed=$tick($run);
    ensureGoal($resumed['status']==='success'&&$resumed['reply']==='已接续','lost sealed reply');
    ensureGoal(!E::tick(1,(int)$run['id']),'second completion');
    foreach (E::events(1,1,(int)$run['id'],0) as $event) {
        if (str_starts_with($event['event'],'checkpoint.')) ensureGoal(!$event['data'],'private checkpoint payload');
    }
    // A replayed decision with a new lease must not keep granting itself
    // takeovers. Only the journal entry for durable progress opens the next.
    foreach (['reading.progress','sequence.continuing'] as $boundary) {
        $work=$claim($submit('验证分段接管 '.$boundary));
        AgentReplyService::begin($work);
        $save=static function(array $row): array {
            AgentRecovery::mark($row,'choice',['choice'=>['action'=>'reply','text'=>'继续']]);
            S::update($row,['lease_until'=>time()-1]);
            return S::run(1,1,(int)$row['id']);
        };
        $work=$save($work);
        ensureGoal(AgentRecovery::requeue($work),'first takeover refused');
        $queued=S::run(1,1,(int)$work['id']);
        ensureGoal(AgentRecovery::claim($queued)['kind']==='choice'&&AgentRecovery::claim($queued)===null,'duplicate claim');
        $work=$claim($queued);
        S::event($work,'guide.applied',['version'=>1]);
        S::event($work,'message.snapshot',['content'=>'草稿']);
        $work=$save($work);
        ensureGoal(!AgentRecovery::requeue($work),'same stage resumed twice');
        S::event($work,$boundary,[]);
        ensureGoal(!AgentRecovery::requeue($work),'old point revived by later progress');
        $work=$save($claim($work));
        ensureGoal(AgentRecovery::requeue($work),'new stage could not recover');
        ensureGoal(AgentRecovery::claim(S::run(1,1,(int)$work['id']))['kind']==='choice','new point lost');
        $work=$save($claim(S::run(1,1,(int)$work['id'])));
        ensureGoal(!AgentRecovery::requeue($work),'second stage resumed twice');
    }
    // A blocked continuation is a request for input, not a running task.
    // Preserve the dependency and never let an expired worker post twice.
    $blocked=$claim($submit('资料已保存，后续要竖屏方案'));
    AgentReplyService::begin($blocked);
    $prefs=S::json(S::run(1,1,(int)$blocked['id'])['preferences']);
    $prefs['_sequence']=['state'=>'continuing','first'=>'document','input_ids'=>[71],
        'active'=>['title'=>'视频方案','tool_code'=>'aigc_video'],'pending'=>[],'completed'=>[],
        'artifact_floor'=>71,'step_floor'=>0,'replies'=>[]];
    S::update($blocked,['preferences'=>S::encode($prefs)]);
    $finish=new ReflectionMethod(E::class,'finishBlocked');
    $finish->invoke(null,$blocked,['parameter'=>'media'],'请确认比例。');
    try {
        $finish->invoke(null,$blocked,['parameter'=>'media'],'重复提示');
        throw new LogicException('stale worker wrote a second receipt');
    } catch (RuntimeException $e) {
        ensureGoal(str_contains($e->getMessage(),'租约'),'unexpected worker rejection');
    }
    $saved=S::run(1,1,(int)$blocked['id']);
    $sequence=S::json($saved['preferences'])['_sequence'];
    ensureGoal($saved['status']==='success'&&$saved['reply']==='请确认比例。'
        &&$sequence['state']==='needs_input'&&$sequence['input_ids']===[71],'lost blocked plan');
    ensureGoal(S::owner('event',1,1)->where(['run_id'=>$blocked['id'],'event_type'=>'plan.unsupported'])->count()===1,
        'duplicate conflict receipt');
    $missing=$submit('丢失的恢复点');
    S::event($missing,'checkpoint.queued',['point'=>0]);
    ensureGoal($tick($missing)['status']==='needs_review','missing checkpoint replay');
    $uncertain=$claim($submit('不要重放'));
    AgentRecovery::mark($uncertain,'requesting');
    S::update($uncertain,['lease_until'=>time()-1]);
    ensureGoal($tick($uncertain)['status']==='needs_review','in-flight replay');
    ensureGoal($before===LocalDecisionFixture::$calls,'unexpected re-billing');
    \think\facade\Config::set(['pilot'=>'1','native_protocols'=>'','decision_version'=>12],'agent_engine');
    $new=$tick($submit($first),['action'=>'draft','tool'=>'aigc_image','title'=>'活动','parameters'=>['prompt'=>'纸船']]);
    $sid=(int)$new['session_id'];
    $prefs=S::json(S::run(1,1,(int)$new['id'])['preferences']);
    ensureGoal(empty($prefs['_decision_channel'])&&$prefs['_decision_version']===12,'wrong JSON contract');
    $partial=$tick($submit('撤掉这版，改成周日',$sid),['action'=>'reply','text'=>'已撤下。','withdraw'=>'撤掉这版']);
    ensureGoal($partial['status']==='success'&&$partial['prior_plan']['status']==='awaiting_confirmation'
        &&!str_contains($partial['reply'],'已撤下'),'partial JSON cancellation lost the draft');
    $newCard=$tick($submit('还是改成横屏视频，先看方案。',$sid),['action'=>'draft','tool'=>'aigc_video','title'=>'视频',
        'parameters'=>['prompt'=>'橙色纸船','ratio'=>'16:9']]);
    ensureGoal($newCard['status']==='awaiting_confirmation'&&$newCard['prior_plan']['status']==='canceled'
        &&count($newCard['steps'])===1&&!$newCard['steps'][0]['task_id'],'non-atomic JSON replacement');
    $cancel=$tick($submit('先取消方案',$sid),['action'=>'reply','text'=>'已撤销。','withdraw'=>'先取消方案']);
    ensureGoal($cancel['status']==='success'&&$cancel['prior_plan']['status']==='canceled','full JSON cancellation');
    echo "PASS goals, plan lock, batch steering, scoped recovery and uncertain call barrier\n";
} finally { Db::rollback(); }
