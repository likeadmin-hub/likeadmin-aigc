<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_video {
    final class AigcVideoService {
        public static function creationConfig(int $t): array {
            $channels=[];
            foreach (['fixed','metered','high','missing'] as $name) {
                $channels[]=['value'=>$name,'name'=>$name,'billing_unit'=>'per_call','duration_options'=>[4,6],
                    'resolution_options'=>[['value'=>'720p']],'max_reference_images'=>1];
            }
            return ['option_config'=>['channels'=>$channels]];
        }
    }
}
namespace app\common\service\app\aigc_llm\agent {
    final class AgentCapabilityCatalog {
        public static int $price=2;
        public static function describe(array $run,string $code): array { return []; }
        public static function schema(string $code): array { return ['properties'=>['prompt'=>['type'=>'string'],'duration'=>['type'=>'integer']]]; }
        public static function prepare(array $run,string $code,array $inputs): array {
            $prefs=AgentStore::json($run['preferences']);
            $name=$prefs['models']['video'];
            if ($name==='missing') throw new \InvalidArgumentException('disabled');
            $inputs=array_replace($inputs,AgentComposerSettings::parameters($prefs,$code));
            $cost=$name==='high'?25:self::$price;
            $meter=['version'=>1,'unit'=>'per_call','basis'=>$name==='metered'?'output':'call'];
            $snapshot=['billing_unit'=>'per_call','settlement_mode'=>'reserved','quantity'=>1,'user_charge_points'=>$cost,
                'market_snapshot'=>['usage_unit'=>'per_call','quantity'=>1,'billing_meter'=>$meter]];
            return ['run_id'=>$run['id'],'capability'=>['code'=>$code,'version'=>'fixture'],'inputs'=>$inputs,
                'params'=>$inputs+['model_id'=>$name],'quote'=>['user'=>$cost,'tenant'=>1,'snapshot'=>['quote'=>$snapshot]]];
        }
    }
}
namespace {
 require dirname(__DIR__,2).'/vendor/autoload.php';(new \think\App())->initialize();
 set_exception_handler(static function(\Throwable $e){fwrite(STDERR,$e->getMessage()."\n".$e->getTraceAsString()."\n");exit(1);});
 use think\facade\Db;
 use app\common\service\app\aigc_llm\agent\{AgentStore as S,AgentExecutionService as E,AgentPlanService as P,AgentCapabilityCatalog as Fake};
 use app\common\model\app\aigc_llm\{AigcLlmSession,AigcLlmMessage};
 function check($ok,$why){if(!$ok)throw new \RuntimeException($why);}
 function denied(callable $f){try{$f();}catch(\InvalidArgumentException|\app\common\service\open_platform\OpenException){return;}throw new \RuntimeException('Expected rejection');}
 $db=config('database.connections.mysql');check(PHP_SAPI==='cli'&&$db['hostname']==='127.0.0.1'&&in_array($db['database'],['x_cn','z_cn'],true),'Local rollback only');
 require_once dirname(__DIR__).'/Support/HomeAgentFixture.php';
 HomeAgentFixture::isolatedWallets();
 Db::startTrans();try{
  $now=time();$session=AigcLlmSession::create(['tenant_id'=>1,'user_id'=>1,'title'=>'plan fixture','status'=>'idle','create_time'=>$now,'update_time'=>$now,'delete_time'=>0]);
  $message=AigcLlmMessage::create(['tenant_id'=>1,'user_id'=>1,'session_id'=>$session['id'],'role'=>'assistant','content'=>'方案','seq'=>1,'status'=>'done','token_usage_json'=>[],'finish_reason'=>'done','create_time'=>$now,'update_time'=>$now,'delete_time'=>0]);
  $prefs=['_decision_version'=>18,'_requirements_version'=>1,'_task_mode'=>'pilot','_task_limit'=>3,'mode'=>'auto','models'=>['video'=>'metered'],'generation'=>['mode'=>'custom','video'=>['resolution'=>'1080p','ratio'=>'16:9']]];
  \app\common\service\agent\TaskRequirements::seal($prefs,'original');
  $id=(int)S::table('run')->insertGetId(['tenant_id'=>1,'user_id'=>1,'session_id'=>$session['id'],'message_id'=>$message['id'],'request_id'=>'plan-'.bin2hex(random_bytes(12)),'payload_hash'=>str_repeat('a',64),'content'=>'视频','preferences'=>S::encode($prefs),'attachments'=>'[]','status'=>'awaiting_confirmation','phase'=>'chat','reply'=>'方案','approval_hash'=>'original','create_time'=>$now,'update_time'=>$now]);
  $inputs=['prompt'=>'雨后的书店','negative_prompt'=>'无字','reference_images'=>['of_'.str_repeat('b',32)],'duration'=>5];
  $prepared=Fake::prepare(S::run(1,1,$id),'aigc_video',$inputs);
  $step=(int)S::table('step')->insertGetId(['tenant_id'=>1,'user_id'=>1,'run_id'=>$id,'step_key'=>hash('sha256','video'),
      'title'=>'视频','tool_code'=>'aigc_video','prepared'=>S::encode($prepared),'result'=>'','status'=>'proposed','create_time'=>$now,'update_time'=>$now]);
  $load=static fn()=>P::editor(1,1,$id,$step,0)['video_options'];
  check(!isset(P::editor(1,1,$id,$step)['video_options']),'unsolicited repricing');
  denied(fn()=>P::editor(1,1,$id,$step,-3));
  denied(fn()=>P::editor(1,2,$id,$step,0));
  $first=$load();
  check(array_column($first['items'],'name')===['fixed'] && $first['next']===null,'only fixed options below limit');
  $change=['video_option'=>$first['items'][0]['token']];
  denied(fn()=>P::edit(1,1,$id,$step,'original',['video_option'=>['model'=>'fixed']]));
  denied(fn()=>P::edit(1,1,$id,$step,'original',$change+['prompt'=>'new']));
  Fake::$price=8;
  check(!$load()['items'],'no affordable options');
  denied(fn()=>P::edit(1,1,$id,$step,'original',$change));
  Fake::$price=1;
  denied(fn()=>P::edit(1,1,$id,$step,'original',$change));
  Fake::$price=2;
  $updated=P::edit(1,1,$id,$step,'original',$change);
  check($updated['approval_hash']!=='original' && $updated['status']==='awaiting_confirmation'
      && $updated['can_confirm'] && (float)$updated['task_limit']===3.0 && (float)$updated['pending_points']===2.0,'must reconfirm');
  denied(fn()=>P::edit(1,1,$id,$step,'original',$change));
  denied(fn()=>E::confirm(1,1,$id,'original'));
  $saved=S::run(1,1,$id);
  $p=S::json($saved['preferences']);
  $fresh=S::json(S::table('step')->where('id',$step)->value('prepared'));
  check($p['mode']==='ask' && $p['models']===$prefs['models'] && $p['generation']===$prefs['generation'],'affected other steps');
  check($fresh['params']['model_id']==='fixed' && $fresh['inputs']['resolution']==='720p' && $fresh['inputs']['duration']===4,'spec mismatch');
  foreach (['prompt','negative_prompt','reference_images'] as $key) check($fresh['inputs'][$key]===$inputs[$key],'lost '.$key);
  $next=P::edit(1,1,$id,$step,$updated['approval_hash'],['prompt'=>'雨后傍晚']);
  check($next['steps'][0]['params']['model_id']==='fixed' && !$next['steps'][0]['task_id'],'editing switched model or submitted');
  echo "PASS fixed step quote, no available option, metered exclusion, stale changes, immutable material and scope, manual approval only\n";
 }finally{Db::rollback();}
}
