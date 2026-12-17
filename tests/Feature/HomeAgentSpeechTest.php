<?php
// Real wallet/database transactions; only outbound synthesis, download and storage are replaced.
namespace app\common\service\update {
    final class UpdateSourceClient {
        public static function getSource():array{return ['base_url'=>'https://fixture.invalid','api_key'=>'fixture-only'];}
        public static function sslVerify(array $source):bool{return true;}
    }
}
namespace app\common\service\app\aigc_llm\agent {
    final class SpeechFixture {public static int $calls=0;public static int $queries=0;public static string $mode='success';public static string $queryMode='success';public static bool $storageFail=false;}
    function curl_init($url){$ch=new \stdClass();$ch->url=$url;return $ch;}
    function curl_setopt_array($ch,$options){$ch->options=$options;return true;}
    function curl_exec($ch){
        if($ch->options[CURLOPT_HTTPGET]??false){
            SpeechFixture::$queries++;$mode=SpeechFixture::$queryMode;
            $body=$mode==='unavailable'?['code'=>0,'msg'=>'not found']:['code'=>1,'data'=>['task_id'=>$mode==='mismatch'?'other-task':'fixture-async','status'=>$mode==='pending'?'running':($mode==='failed'?'failed':'completed'),'result'=>['audio_url'=>'https://fixture.invalid/audio.mp3']]];
            ($ch->options[CURLOPT_WRITEFUNCTION])($ch,json_encode($body));return $mode!=='timeout';
        }
        SpeechFixture::$calls++;$body=SpeechFixture::$mode==='reject'?['code'=>0,'msg'=>'fixture rejection']:(str_ends_with($ch->url,'/tts_async')?['code'=>1,'data'=>['task_id'=>'fixture-async','status'=>'pending']]:['code'=>1,'data'=>['result'=>['audio_url'=>'https://fixture.invalid/audio.mp3']]]);
        ($ch->options[CURLOPT_WRITEFUNCTION])($ch,json_encode($body));return SpeechFixture::$mode!=='timeout';
    }
    function curl_getinfo($ch,$option){return ($ch->options[CURLOPT_HTTPGET]??false)?(SpeechFixture::$queryMode==='unavailable'?404:200):(SpeechFixture::$mode==='reject'?400:200);}
    function curl_errno($ch){return SpeechFixture::$mode==='timeout'?28:0;}
    function curl_close($ch){}
}
namespace app\common\service\open_platform {
    final class OpenSafeHttp {public static function get($url,$max,$timeout):array{return ['body'=>"ID3\x04\x00\x00\x00\x00\x00\x00".str_repeat("\xff\xfb\x90\x00".str_repeat("\0",413),5)];}}
}
namespace app\common\service\app\aigc_music {
    final class AigcMusicAssetService {
        public static function persistGeneratedAudio($url,$tenant,$user):array {
            if(\app\common\service\app\aigc_llm\agent\SpeechFixture::$storageFail)throw new \RuntimeException('fixture storage failure');
            return ['stored'=>true,'uri'=>'uploads/fixture/speech.mp3','file_size'=>2095,'duration'=>1,'storage_scope'=>'tenant','storage_engine'=>'local','storage_domain'=>''];
        }
    }
}
namespace {
    require dirname(__DIR__,2).'/vendor/autoload.php';(new think\App())->initialize();
    require dirname(__DIR__).'/Support/HomeAgentFixture.php';
    set_exception_handler(static function(\Throwable $e){fwrite(STDERR,$e->getMessage()."\n".$e->getTraceAsString()."\n");exit(1);});
    use think\facade\Db;
    use app\common\service\app\aigc_llm\agent\{AgentStore as S,AgentExecutionService as E,AgentSpeechTool as T,SpeechFixture as F,AgentArtifactService};
    use app\common\model\ai\{AiConsumptionLog,AiAppTask};
    function check($ok,$message){if(!$ok)throw new \RuntimeException($message);}
    function balance(){return (float)Db::name('user')->where('id',1)->value('user_money');}
    function fixture(callable $fn){$before=balance();$files=glob(runtime_path().'home-agent-speech-receipts/*')?:[];Db::startTrans();try{F::$calls=0;F::$queries=0;F::$mode='success';F::$queryMode='success';F::$storageFail=false;$fn();}finally{Db::rollback();foreach(array_diff(glob(runtime_path().'home-agent-speech-receipts/*')?:[],$files) as $file)unlink($file);}check(balance()===$before,'Test altered wallet');}
    $db=config('database.connections.mysql');check(PHP_SAPI==='cli'&&$db['hostname']==='127.0.0.1'&&in_array($db['database'],['x_cn','z_cn'],true),'Local rollback test only');
    check(S::table('run')->whereIn('status',['queued','running','waiting_tasks'])->count()===0,'Active Agent jobs present');
    request()->tenantId=1;request()->userId=1;request()->userInfo=['tenant_id'=>1,'user_id'=>1];
    $models=T::models(1);check(count($models['models'])>0,'A priced default speech SKU is required');
    $prefs=HomeAgentFixture::preferences();$prefs['models']['voice']=$models['defaults']['model'];$prefs['mode']='ask';
    function prepared(array $prefs):array {
        $view=E::submit(1,1,['session_id'=>0,'content'=>'测试配音','request_id'=>'speech-test-'.bin2hex(random_bytes(12)),'preferences'=>$prefs]);
        // Keep the original explicitly selected-service fixtures as legacy compatibility coverage.
        S::table('run')->where('id',$view['id'])->update(['preferences'=>S::encode($prefs)]);
        S::table('run')->where('id',$view['id'])->update(['status'=>'running','phase'=>'tools','lease_token'=>'fixture']);$run=S::run(1,1,$view['id']);
        $p=T::prepare($run,['text'=>'你好，世界。']);
        $p['step_id']=S::table('step')->insertGetId(['tenant_id'=>1,'user_id'=>1,'run_id'=>$view['id'],'step_key'=>bin2hex(random_bytes(16)),'title'=>'配音测试','tool_code'=>T::CODE,'prepared'=>S::encode($p),'result'=>'','status'=>'submitting','create_time'=>time(),'update_time'=>time()]);
        return [$run,$p];
    }
    fixture(function()use($prefs){
        [$run,$p]=prepared($prefs);$before=balance();$first=T::submit($p);check($first['status']==='success'&&count($first['results'])===1,'Speech did not finish');
        $cid=(int)AiConsumptionLog::where('app_task_id',$first['task_id'])->value('id');$paid=balance();check(abs($before-$paid-$p['quote']['user'])<0.0001,'Wrong character charge');
        T::submit($p);T::reconcile($cid,1);check(F::$calls===1&&balance()===$paid,'Duplicate submit/recovery charged twice');
        $step=S::table('step')->where('id',$p['step_id'])->find();AgentArtifactService::collect($run,$step,$first);AgentArtifactService::collect($run,$step,$first);
        check(S::table('artifact')->where('run_id',$run['id'])->count()===1,'Duplicate artifact');
        $assets=AgentArtifactService::lists(1,1,(int)$run['session_id']);check($assets[0]['kind']==='audio'&&$assets[0]['generation']['prompt']==='你好，世界。','Audio metadata did not use submitted text');
        $audit=(new \ReflectionMethod(\app\common\service\ai\MarketTaskReconciliationService::class,'issues'))->invoke(null,AiConsumptionLog::find($cid)->toArray());check($audit===[],'Settled speech audit failed');
        try{T::query(1,999999,$first['task_id']);throw new \LogicException('Other user got task');}catch(\InvalidArgumentException){}
        try{T::reconcile($cid,999999);throw new \LogicException('Other tenant got receipt');}catch(\InvalidArgumentException){}
    });
    fixture(function()use($prefs){[$run,$p]=prepared($prefs);$before=balance();F::$mode='reject';$r=T::submit($p);check($r['status']==='failed'&&balance()===$before,'Explicit rejection was not refunded');check(T::query(1,1,$r['task_id'])['billing_status']==='refunded','Speech retry cannot verify refund');T::submit($p);check(F::$calls===1&&balance()===$before,'Rejected task was resubmitted');});
    fixture(function()use($prefs){[$run,$p]=prepared($prefs);$before=balance();F::$mode='timeout';$r=T::submit($p);$cid=(int)AiConsumptionLog::where('app_task_id',$r['task_id'])->value('id');T::reconcile($cid,1);check($r['status']==='needs_review'&&F::$calls===1&&abs($before-balance()-$p['quote']['user'])<0.0001,'Unknown receipt refunded or resubmitted');
        check(AiConsumptionLog::find($cid)['error_code']==='speech_receipt_uncertain','Missing provider receipt marked as generated audio');
    });
    fixture(function()use($prefs){[$run,$p]=prepared($prefs);F::$storageFail=true;$r=T::submit($p);check($r['status']==='needs_review','Storage failure presented as complete');
        $log=AiConsumptionLog::where('app_task_id',$r['task_id'])->find();
        check($log['error_code']==='speech_audio_storage_pending'&&$log['billing_status']==='reserved','Audio delivery failure lost its confirmed provider receipt');
        $cid=(int)$log['id'];F::$storageFail=false;T::reconcile($cid,1);check(T::query(1,1,$r['task_id'])['status']==='success'&&F::$calls===1,'Storage recovery regenerated speech');
        S::table('step')->where('id',$p['step_id'])->update(['status'=>'needs_review']);S::table('run')->where('id',$run['id'])->update(['status'=>'needs_review','lease_token'=>'','lease_until'=>0]);T::scan();check(S::run(1,1,$run['id'])['status']==='waiting_tasks','Settled task failed to wake original run');
    });
    fixture(function()use($prefs){[$run,$p]=prepared($prefs);foreach([['text'=>' '],['text'=>str_repeat('字',501)],['text'=>'你好','reference_id'=>'other-voice']] as $bad){try{T::prepare($run,$bad);throw new \LogicException('Invalid speech input accepted');}catch(\InvalidArgumentException|\app\common\service\open_platform\OpenException){}}$run['preferences']=S::encode(['models'=>['voice'=>'speech_sku:0']]);try{T::prepare($run,['text'=>'你好']);throw new \LogicException('Unavailable selection fell back');}catch(\InvalidArgumentException){}});
    foreach(['tenant','user'] as $side)fixture(function()use($prefs,$side){
        [$run,$p]=prepared($prefs);$field=$side==='tenant'?'point_balance':'user_money';
        Db::name($side)->where('id',1)->update([$field=>0]);$before=AiConsumptionLog::count();
        try{T::submit($p);throw new \LogicException('Insufficient balance accepted');}catch(\RuntimeException $e){check(str_contains($e->getMessage(),'不足'),'Unexpected shortage error');}
        check(F::$calls===0&&AiConsumptionLog::count()===$before,'Shortage submitted or created a reservation');
    });
    fixture(function()use($prefs){
        [$run,$p]=prepared($prefs);$before=AiConsumptionLog::count();
        Db::name('aigc_llm_config')->where('tenant_id',1)->update(['status'=>0]);
        try{T::submit($p);throw new \LogicException('Revoked Agent permission accepted');}catch(\InvalidArgumentException){}
        check(F::$calls===0&&AiConsumptionLog::count()===$before,'Revocation submitted or reserved');
    });
    fixture(function()use($prefs){
        [$run,$p]=prepared($prefs);$first=T::submit($p);$paid=balance();
        Db::name('aigc_llm_config')->where('tenant_id',1)->update(['status'=>0]);
        $again=T::query(1,1,(int)$first['task_id']);
        check($again['task_id']===$first['task_id']&&F::$calls===1&&balance()===$paid,'Revocation blocked safe existing-task recovery or resubmitted');
    });
    $async=array_values(array_filter($models['models'],fn($m)=>$m['execution_mode']==='async'));
    check(count($async)>0,'An enabled asynchronous speech SKU is required');$asyncPrefs=$prefs;$asyncPrefs['models']['voice']=$async[0]['code'];
    function pollNow(int $cid):void{$summary=S::json(AiConsumptionLog::find($cid)['response_summary']);$summary['poll_after']=0;AiConsumptionLog::where('id',$cid)->update(['response_summary'=>S::encode($summary)]);}
    fixture(function()use($asyncPrefs){
        [$run,$p]=prepared($asyncPrefs);$long=T::prepare($run,['text'=>str_repeat('字',10000)]);check($long['params']['characters']===10000&&$long['params']['execution_mode']==='async','Long-text quote lost characters');
        try{T::prepare($run,['text'=>str_repeat('字',10001)]);throw new \LogicException('Long text limit not enforced');}catch(\InvalidArgumentException|\app\common\service\open_platform\OpenException){}
        $before=balance();$r=T::submit($p);$cid=(int)AiConsumptionLog::where('app_task_id',$r['task_id'])->value('id');
        check($r['status']==='running'&&F::$calls===1&&F::$queries===0,'Async acceptance did not wait');T::query(1,1,$r['task_id']);check(F::$queries===0,'Poll throttle ignored');
        F::$queryMode='pending';pollNow($cid);check(T::query(1,1,$r['task_id'])['status']==='running','Pending query failed');
        F::$queryMode='success';pollNow($cid);$done=T::query(1,1,$r['task_id']);check($done['status']==='success'&&count($done['results'])===1,'Async completion failed');
        T::submit($p);T::query(1,1,$r['task_id']);T::reconcile($cid,1);check(F::$calls===1&&F::$queries===2&&abs($before-balance()-$p['quote']['user'])<0.0001,'Async duplicate IO or charge');
    });
    foreach(['unavailable','timeout','mismatch'] as $mode)fixture(function()use($asyncPrefs,$mode){
        [$run,$p]=prepared($asyncPrefs);$before=balance();$r=T::submit($p);$cid=(int)AiConsumptionLog::where('app_task_id',$r['task_id'])->value('id');F::$queryMode=$mode;pollNow($cid);
        check(T::query(1,1,$r['task_id'])['status']==='needs_review','Uncertain query did not retain review');check(AiConsumptionLog::find($cid)['billing_status']==='reserved'&&F::$calls===1,'Query error refunded or resubmitted');
        F::$queryMode='success';pollNow($cid);check(T::query(1,1,$r['task_id'])['status']==='success'&&F::$calls===1,'Original async query did not recover');check(abs($before-balance()-$p['quote']['user'])<0.0001,'Recovered async charge incorrect');
    });
    fixture(function()use($asyncPrefs){[$run,$p]=prepared($asyncPrefs);$before=balance();$r=T::submit($p);$cid=(int)AiConsumptionLog::where('app_task_id',$r['task_id'])->value('id');F::$queryMode='failed';pollNow($cid);check(T::query(1,1,$r['task_id'])['status']==='failed'&&balance()===$before,'Terminal async failure not refunded');T::reconcile($cid,1);check(F::$calls===1&&F::$queries===1&&balance()===$before,'Async failure repeated charge');});
    fixture(function()use($asyncPrefs){[$run,$p]=prepared($asyncPrefs);$r=T::submit($p);$cid=(int)AiConsumptionLog::where('app_task_id',$r['task_id'])->value('id');F::$storageFail=true;pollNow($cid);check(T::query(1,1,$r['task_id'])['status']==='needs_review','Async storage failure lost state');
        check(AiConsumptionLog::find($cid)['error_code']==='speech_audio_storage_pending','Terminal async receipt classified as unknown');
        F::$storageFail=false;T::reconcile($cid,1);check(T::query(1,1,$r['task_id'])['status']==='success'&&F::$queries===1&&F::$calls===1,'Terminal receipt recovery did network IO again');});
    fixture(function()use($asyncPrefs){[$run,$p]=prepared($asyncPrefs);$r=T::submit($p);$cid=(int)AiConsumptionLog::where('app_task_id',$r['task_id'])->value('id');$summary=S::json(AiConsumptionLog::find($cid)['response_summary']);$summary['transport_fingerprint']='changed';$summary['poll_after']=0;AiConsumptionLog::where('id',$cid)->update(['response_summary'=>S::encode($summary)]);check(T::query(1,1,$r['task_id'])['status']==='needs_review'&&F::$queries===0,'Changed source received original task ID');});
    check(T::classify(['complete'=>true,'http_status'=>500,'body'=>'{"code":0}'])===null,'HTTP 500 must not refund');
    check(T::classify(['complete'=>true,'http_status'=>200,'body'=>'{"code":1,"data":{}}'])===null,'Missing output must not complete');
    $decision=new \ReflectionMethod(\app\common\service\ai\AiTaskOperationService::class,'decision');
    foreach(['agent_speech','agent_transcribe'] as $actionCode){
        $target=['app_code'=>'aigc_llm','action_code'=>$actionCode,'upstream_task_id'=>'','billing_status'=>'reserved','run_status'=>'needs_review'];
        foreach(['query','retry_query','complete_by_query'] as $action)check($decision->invoke(null,$target,$action)['allowed'],'Receipt query blocked without upstream ID');
        foreach(['fail','recover','delete','retry_transfer'] as $action)check(!$decision->invoke(null,$target,$action)['allowed'],'Unsafe generic operation accepted');
    }
    echo "Speech passed: real rollback billing, frozen character quote, success/refund/review, duplicate recovery, storage recovery, asset metadata, tenant isolation, no model fallback\n";
}
