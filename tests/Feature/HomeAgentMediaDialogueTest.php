<?php
declare(strict_types=1);
// CLI rollback fixture. Replace only model transport; exercise the real queue turn,
// context, allowed schema, parameter checks, estimate, reply and confirmation boundary.
use think\facade\Db;
use app\common\service\app\aigc_llm\agent\{AgentExecutionService as E,AgentStore as S,AgentTextAdmission};

require dirname(__DIR__,2).'/vendor/autoload.php';
(new think\App())->initialize();
require dirname(__DIR__).'/Support/HomeAgentFixture.php';
set_exception_handler(static function(Throwable $error){fwrite(STDERR,$error->getMessage().PHP_EOL);exit(1);});
$db=config('database.connections.mysql');
if (PHP_SAPI!=='cli'||$db['hostname']!=='127.0.0.1'||!in_array($db['database'],['x_cn','z_cn'],true)) throw new RuntimeException('Local rollback only');
\think\facade\Config::set(['pilot'=>'1','observe'=>''],'agent_engine');
$t=$u=1;
request()->tenantId=$t;
request()->userId=$u;
request()->userInfo=['tenant_id'=>$t,'user_id'=>$u];

class OfflineMediaTransport {
    public static array $calls=[];
    public static int $index=0;
    public static function generate(array $run,array $params,...$tail):array {
      $names=array_column(array_column($params['tools']??[],'function'),'name');
      $turn=self::$index;
      if ($turn===5) {
          $dialogue=array_column($params['messages'],'content');
          if (!in_array('帮我给读书栏目取个名字',$dialogue,true)||!in_array('星期五读书会',$dialogue,true))
              throw new RuntimeException('ordinary follow-up lost the first exchange');
      }
      if ($turn===3) {
          $dialogue=array_column($params['messages'],'content');
          if (!in_array('我想创作一张海报',$dialogue,true)||!in_array('这张海报想宣传什么？',$dialogue,true))
              throw new RuntimeException('lost previous brief');
      }
      if (in_array($turn,[2,3],true)&&($names!==['plan_creation']||($params['tool_choice']??'')!=='auto')) throw new RuntimeException('must have exactly one optional proposal action');
      if (isset(self::$calls[$turn])) throw new RuntimeException('duplicate discovery or completion');
      self::$calls[$turn]=$names;
      if ($turn===4) return ['content'=>'星期五读书会'];
      if ($turn===5) return ['content'=>'周五共读'];
      if ($turn===2) return ['content'=>'这张海报想宣传什么？'];
      if ($turn===3) {
        $body=['payload'=>['title'=>'开业海报','parameters'=>['prompt'=>'周六开业的咖啡店，暖色调海报']]];
        return ['content'=>'','tool_calls'=>[['id'=>'offline_fixture','type'=>'function','function'=>['name'=>'plan_creation','arguments'=>json_encode($body,JSON_UNESCAPED_UNICODE)]]]];
      }
      throw new RuntimeException('unexpected provider request');
    }
}
if(class_exists(AgentTextAdmission::class,false)||!class_alias(OfflineMediaTransport::class,AgentTextAdmission::class)) throw new Exception('cannot guarantee local transport');
function expectFlow(bool $check,string $msg):void { if(!$check) throw new RuntimeException($msg); }
$prefix='agent-media-fixture-'.bin2hex(random_bytes(6));
Db::startTrans();
try {
 $sid=0;$settings=HomeAgentFixture::preferences($t);
 foreach(['你会什么','能帮我生图吗？','我想创作一张海报','咖啡店周六开业，暖色调'] as $index=>$text) {
  OfflineMediaTransport::$index=$index;
  $in=['session_id'=>$sid,'request_id'=>$prefix.$index,'presentation_client'=>'pc-v1','task_client'=>'pc-v2','content'=>$text,'preferences'=>$settings];
  $r=E::submit($t,$u,$in);
  $sid=$r['session_id'];$id=(int)$r['id'];
  expectFlow(S::json(S::run($t,$u,$id)['preferences'])['mode']==='ask','auto disabled');
  expectFlow(E::tick($t,$id)===1,'not ticked');
  $d=E::detail($t,$u,$id);$bill=$d['task']['charges'];
  $events=S::owner('event',$t,$u)->where('run_id',$id)->column('event_type');
  echo S::encode(['turn'=>$index+1,'text'=>$text,'status'=>$d['status'],'reply'=>$d['reply'],'error'=>$d['error'],'schemas'=>OfflineMediaTransport::$calls[$index]??null,'events'=>$events,'cost'=>$bill,'steps'=>array_column($d['steps'],'status')]),"\n";
  expectFlow($bill['calls']===0&&!$bill['pending']&&!array_intersect(['topic.resolving','task.reserved'],$events),'unexpected charge or topic model');
  expectFlow($d['status']===($index===3?'awaiting_confirmation':'success'),'expected a reply or a confirmable plan');
  if ($index===3) {
   expectFlow(count($d['steps'])===1&&$d['steps'][0]['status']==='proposed'&&!(int)$d['steps'][0]['task_id']&&$d['steps'][0]['tool_code']==='aigc_image','requires explicit confirmation');
   expectFlow((int)E::submit($t,$u,$in)['id']===$id,'replay changed identity');
  }else expectFlow(!$d['steps']&&$d['reply']!=='','non-empty direct answer');
 }
 expectFlow(count(OfflineMediaTransport::$calls)===2,'should need exactly two single calls');
 // An ordinary second message must keep both sides of the exchange, with one answer call only.
 $sid=0;
 foreach ([4=>'帮我给读书栏目取个名字',5=>'再短一点'] as $index=>$text) {
  OfflineMediaTransport::$index=$index;
  $r=E::submit($t,$u,['session_id'=>$sid,'request_id'=>$prefix.$index,'presentation_client'=>'pc-v1','task_client'=>'pc-v2','content'=>$text,'preferences'=>$settings]);
  $sid=$r['session_id'];$id=(int)$r['id'];
  expectFlow(E::tick($t,$id)===1,'text turn not ticked');
  $d=E::detail($t,$u,$id);
  $events=S::owner('event',$t,$u)->where('run_id',$id)->column('event_type');
  expectFlow($d['status']==='success'&&!$d['steps']&&$d['reply']===($index===4?'星期五读书会':'周五共读'),'text follow-up failed');
  expectFlow(!in_array('topic.resolving',$events,true)&&isset(OfflineMediaTransport::$calls[$index]),'ordinary text should skip topic resolution');
  echo S::encode(['turn'=>$index-3,'text'=>$text,'reply'=>$d['reply'],'events'=>$events,'model_calls'=>1]),"\n";
 }
}finally{Db::rollback();}
expectFlow(!S::owner('run',$t,$u)->whereLike('request_id',$prefix.'%')->count(),'rollback failed');
echo "PASS single-pass optional proposal, no submission, transaction rolled back\n";
