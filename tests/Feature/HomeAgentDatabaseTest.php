<?php
// Local transactional fixtures only. Never runs tick(), a provider, or any creative submission.
require dirname(__DIR__,2).'/vendor/autoload.php';(new think\App())->initialize();
require dirname(__DIR__).'/Support/HomeAgentFixture.php';
use think\facade\Db;
use app\common\service\app\aigc_llm\agent\{AgentStore as S,AgentExecutionService as E,AgentCapabilityCatalog as C,AgentToolContext as P};
function verify($ok,$message){if(!$ok)throw new RuntimeException($message);}
$db=config('database.connections.mysql');verify(PHP_SAPI==='cli'&&$db['hostname']==='127.0.0.1'&&in_array($db['database'],['x_cn','z_cn'],true),'Local rollback test only');
// ThinkPHP's console renderer may print the exception and return success.
// A lost assertion must fail the CLI invocation after the finally rollback.
set_exception_handler(static function(Throwable $e): void {
    fwrite(STDERR,get_class($e).' at '.basename($e->getFile()).':'.$e->getLine().' '.$e->getMessage().PHP_EOL);
    exit(1);
});
$request=request();$request->tenantId=1;$request->userId=1;$request->userInfo=['user_id'=>1,'tenant_id'=>1];
$balances=fn()=>[Db::name('user')->where(['tenant_id'=>1,'id'=>1])->value('user_money'),Db::name('tenant')->where('id',1)->value('point_balance')];$before=$balances();
Db::startTrans();try{
 $prefs=HomeAgentFixture::preferences();
 S::preferences(1,1,$prefs);
 $params=['request_id'=>'home_test_'.bin2hex(random_bytes(12)),'content'=>'离线验收：仅保存，不执行模型'];
 $one=E::submit(1,1,$params);$two=E::submit(1,1,$params);verify($one['phase']==='chat','initial run must not show submitted generation');verify($one['id']===$two['id'],'submit replay created a new run');
 try{E::submit(1,1,array_replace($params,['content'=>'changed']));throw new RuntimeException('replay mismatch accepted');}catch(InvalidArgumentException){}
 foreach([[2,1],[1,2]] as [$t,$u]){try{E::detail($t,$u,(int)$one['id']);throw new RuntimeException('foreign run readable');}catch(InvalidArgumentException){}}
 $run=S::run(1,1,(int)$one['id']);$quote=C::prepare($run,'aigc_image',['prompt'=>'offline test']);$again=C::prepare($run,'aigc_image',['prompt'=>'offline test']);verify(P::priceFingerprint($quote['quote'])===P::priceFingerprint($again['quote']),'random IV causes false price change');
 P::within($quote,static function()use($quote,$prefs){$image=P::image(1,1);verify($image['selection']['channel']['code']===$prefs['models']['image'],'selected model changed');try{P::image(1,2);throw new RuntimeException('foreign price snapshot readable');}catch(RuntimeException $e){verify($e->getMessage()!=='foreign price snapshot readable','snapshot leaked');}return [];});verify(P::image(1,1)===null,'context leaked');
 S::table('run')->where('id',$one['id'])->update(['status'=>'awaiting_confirmation','approval_hash'=>'v1']);
 try{E::confirm(1,1,(int)$one['id'],'old');throw new RuntimeException('stale confirmation accepted');}catch(InvalidArgumentException){}
 $confirmedEvents=fn()=>S::owner('event',1,1)->where(['run_id'=>$one['id'],'event_type'=>'plan.confirmed'])->count();
 verify($confirmedEvents()===0,'stale confirmation produced a receipt');
 $confirmed=E::confirm(1,1,(int)$one['id'],'v1');verify($confirmed['status']==='queued'&&$confirmed['phase']==='tools','confirmed run must expose generation queue');verify(E::confirm(1,1,(int)$one['id'],'v1')['status']==='queued','confirmation replay failed');
 verify($confirmedEvents()===1,'expected exactly one confirmation receipt after replay');
 verify(E::stop(1,1,(int)$one['id'])['status']==='canceled','queued stop not terminal');
 verify(!isset($one['task']),'legacy client unexpectedly enrolled');
 // Pin the decision version explicitly. Config::set merges with the
 // local rollout config, which may already be on the newest pilot.
 foreach ([['observe',18],['pilot',17],['off',18],['pilot',18],['pilot',18,true]] as $case) {
    [$mode,$version]=$case;
    $mixed=$case[2]??false;
    \think\facade\Config::set(['pilot'=>$mode==='pilot'?'1':'','observe'=>$mode==='observe'?'1':'',
        'decision_version'=>$version],'agent_engine');
    $requestData=['request_id'=>'scope_test_'.bin2hex(random_bytes(12)),'presentation_client'=>'pc-v1','task_client'=>'pc-v2']+$params;
    if ($mixed) $requestData['content']='做一张海报和一份招商 PPT。';
    $read=E::submit(1,1,$requestData);
    $rootId=(int)$read['id'];
    verify(E::submit(1,1,$requestData)['id']===$read['id'],'task admission replay changed the original');
    $opened=S::owner('event',1,1)->where(['run_id'=>$rootId,'event_type'=>'task.opened'])->column('payload');
    verify(count($opened)===($mode==='off'?0:1),'wrong passive registration count');
    if ($opened) {
        $payload=S::json($opened[0]);
        $expected=['task_id'=>$rootId,'session_id'=>(int)$read['session_id'],'entry'=>'auto','plan_version'=>1];
        if ($mode==='pilot' && $version===18) {
            $expected['requirements']=['revision'=>0,'requires_receipt'=>$mixed,'items'=>$mixed?[
                ['kind'=>'poster','count'=>1,'tool'=>'aigc_image','target_id'=>'r0-1'],
                ['kind'=>'slides','count'=>1,'tool'=>'presentation','target_id'=>'r0-2'],
            ]:[]];
        }
        verify($payload===$expected,'unexpected registration data for '.$mode.' v'.$version);
    }
    verify(isset($read['task'])===($mode==='pilot'),'passive recording changed legacy response');
    if ($mode==='pilot') {
        \think\facade\Config::set(['pilot'=>'','observe'=>''],'agent_engine');
        $old=E::detail(1,1,$rootId)['task'];
        verify($old['id']===$rootId&&$old['charge_scope']==='turn'&&!$old['charges']['calls'],
            'shutdown lost existing task or produced a provider call');
    }
    verify(E::stop(1,1,$rootId)['status']==='canceled','cannot stop during a rollout change');
 }
 echo "Pilot v17/v18 registration, empty and mixed snapshots, replay, shutdown and recovery passed\n";
 verify($balances()===$before,'Planning or confirmation charged a wallet');
}finally{Db::rollback();}
verify($balances()===$before,'Rollback did not preserve balances');
echo "Home Agent database contracts passed; no provider called\n";
