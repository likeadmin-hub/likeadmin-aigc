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
// This fixture emulates a JSON-only model. Native transport is covered separately.
\think\facade\Config::set(['pilot'=>'1','observe'=>'','native_protocols'=>'','decision_version'=>13],'agent_engine');
$t=$u=1;
HomeAgentFixture::isolatedWallets();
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
      foreach (['简短问题简短答','约 100 字','两三句','简单事实直接答','一两句话'] as $limit) {
          if (str_contains($params['system_prompt'],$limit)) throw new RuntimeException('imposed a default answer style');
      }
      if ($names||($params['response_format']['type']??'')!=='json_object') throw new RuntimeException('expected one non-executing decision');
      if (isset(self::$calls[$turn])) throw new RuntimeException('duplicate discovery or completion');
      self::$calls[$turn]=true;
      $messages=array_column($params['messages'],'content');
      $answer=static fn(string $text,string $action='reply')=>['content'=>S::encode(compact('action','text'))];
      if ($turn<=1) {
          if (!str_contains($params['system_prompt'],'图片生成')||!str_contains($params['system_prompt'],'本轮只回答'))
              throw new RuntimeException('missing live capability facts or read-only scope');
          return $answer('模型答复'.($turn+1));
      }
      $draft=static fn(string $tool,string $prompt)=>['content'=>S::encode([
          'action'=>'draft','tool'=>$tool,'title'=>'开业活动','prompt'=>$prompt
      ])];
      if ($turn===4) {
          $tail[0]('delta',['delta'=>'{"action":"reply","text":"星期五']);
          $preview=S::run((int)$run['tenant_id'],(int)$run['user_id'],(int)$run['id']);
          if ($preview['reply']!=='星期五') throw new RuntimeException('lost preview or exposed envelope');
          return $answer('星期五读书会');
      }
      if ($turn===5) return $answer('周五共读');
      if ($turn===2) return $answer('这张海报想宣传什么？','clarify');
      if ($turn===3) return $draft('aigc_image','周六开业的咖啡店，暖色调海报');
      if ($turn===6) {
          if (!str_contains(implode("\n",$messages),'暖色调海报')) throw new RuntimeException('missing prior proposal');
          return $draft('aigc_video','暖色调咖啡店周日开业，店门缓缓打开');
      }
      if ($turn===7) return $answer('周日');
      if ($turn===8) {
          \app\common\service\app\aigc_llm\agent\AgentGuidance::request((int)$run['tenant_id'],(int)$run['user_id'],[
              'run_id'=>$run['id'],'session_id'=>$run['session_id'],'request_id'=>'changed-before-draft-20','content'=>'取消图片，只用一句话写出店名。'
          ]);
          return $draft('aigc_image','已被撤回的创作目标');
      }
      if ($turn===9) {
         if (!str_contains(end($messages),'取消图片')) throw new RuntimeException('lost correction');
         return $answer('雨巷');
      }
      if ($turn===10) return $draft('aigc_image','不允许跨工具');
      if ($turn===11) return ['content'=>'{"action":"draft","tool":"aigc_image"'];
      if ($turn===12) {
          if (!str_contains(implode("\n",$messages),'开业灵感')) throw new RuntimeException('lost original words');
          return $answer('开业灵感');
      }
      if ($turn===13) return $answer(str_repeat("有层次的解释和示例。\n",40)."\n    return data;\n");
      if ($turn>=14&&$turn<=22) {
          $menuLine=explode("\n",explode('本轮菜单：',$params['system_prompt'],2)[1],2)[0];
          $menu=json_decode($menuLine,true,32,JSON_THROW_ON_ERROR);
          if (in_array('slides',$menu['suggest_only'],true)) throw new RuntimeException('slide client assumed');
          if ($menu['automatic']!==in_array($turn,[14,15,17,18,21,22],true)) throw new RuntimeException('wrong execution scope');
          if ($turn===14) return $answer('短视频是以较短时长讲述内容的视频形式。');
          if ($turn===17) return ['content'=>S::encode(['action'=>'redirect','target'=>'video','text'=>'请切换到视频生成。'])];
          if ($turn===20) return $answer('{"城市":"贵阳","活动":"开业"}');
          $result=$draft('aigc_image','黑胶唱片，红色圆心，米白底');
          if (in_array($turn,[18,19,21,22],true)) {
              $choice=S::json($result['content']);
              $choice['action']='create';
              if ($turn===18) $choice['authorization']='直接生成一张黑胶唱片海报';
              $result['content']=S::encode($choice);
          }
          return $result;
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
  if ($index<2) expectFlow($d['reply']==='模型答复'.($index+1)&&in_array('capability.requested',$events,true)
      &&!in_array('capability.answered',$events,true),'capability answer must come from the model');
  if ($index===3) {
   expectFlow(count($d['steps'])===1&&$d['steps'][0]['status']==='proposed'&&!(int)$d['steps'][0]['task_id']&&$d['steps'][0]['tool_code']==='aigc_image','requires explicit confirmation');
   expectFlow((int)E::submit($t,$u,$in)['id']===$id,'replay changed identity');
  }else expectFlow(!$d['steps']&&$d['reply']!=='','non-empty direct answer');
 }
 expectFlow(count(OfflineMediaTransport::$calls)===4,'one model call per turn including questions');
 // An ordinary second message must keep both sides of the exchange, with one answer call only.
 $creativeSession=$sid;$oldCard=$id;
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
 $probe=function(int $i,int $session,string $text,string $tool)use($prefix,$t,$u,$settings):array {
    OfflineMediaTransport::$index=$i;
    $in=['session_id'=>$session,'request_id'=>$prefix.$i,'presentation_client'=>'pc-v1','task_client'=>'pc-v2',
        'content'=>$text,'preferences'=>$settings];
    if ($tool!=='') $in['creation_intent']=['id'=>$tool];
    $r=E::submit($t,$u,$in);
    $id=(int)$r['id'];
    expectFlow(E::tick($t,$id)===1,'missed probe');
    $d=E::detail($t,$u,$id);
    $events=S::owner('event',$t,$u)->where('run_id',$id)->column('event_type');
    expectFlow(!in_array('topic.resolving',$events,true)&&!$d['task']['charges']['calls'],'unexpected second pass');
    return $d;
 };
 $movie=$probe(6,$creativeSession,'同家店改到周日，别做图了，开门的镜头出短片方案。','video');
 expectFlow($movie['status']==='awaiting_confirmation'&&count($movie['steps'])===1
    &&$movie['steps'][0]['tool_code']==='aigc_video'&&!$movie['steps'][0]['task_id'],'switching to video');
 expectFlow(S::run($t,$u,$oldCard)['status']==='canceled','superseded draft remained actionable');
 $text=$probe(7,$creativeSession,'先不创作，改成了哪天？','chat');
 expectFlow($text['reply']==='周日'&&!$text['steps']&&$text['status']==='success','return to text');
 $changed=$probe(8,0,'给雨巷做一张开业海报。','');
 expectFlow($changed['status']==='queued'&&!$changed['steps']&&$changed['reply']==='','old draft published before steering');
 OfflineMediaTransport::$index=9;
 expectFlow(E::tick($t,(int)$changed['id'])===1,'steered not ticked');
 $done=E::detail($t,$u,(int)$changed['id']);
 expectFlow($done['status']==='success'&&$done['reply']==='雨巷'&&!$done['steps'],'steering did not replace original goal');
 foreach([10=>'video',11=>''] as $i=>$tool) {
    $bad=$probe($i,0,'给我一些开业灵感',$tool);
    expectFlow($bad['status']==='failed'&&!$bad['steps']&&$bad['reply']==='','unauthorized draft or partial payload escaped');
 }
 $interrupted=S::run($t,$u,(int)$bad['id']);
 $recovery=$probe(12,(int)$interrupted['session_id'],'我刚才问的是什么？','');
 expectFlow($recovery['reply']==='开业灵感'&&!$recovery['steps'],'lost context after interruption');
 expectFlow(S::run($t,$u,(int)$bad['id'])['status']==='failed','replayed old request');
 $long=$probe(13,0,'为什么会这样？','chat');
 expectFlow($long['reply']===str_repeat("有层次的解释和示例。\n",40)."\n    return data;\n",'rewrote or truncated assistant text');
 echo "PASS tool switching, canceled draft, in-flight correction, invalid scope and truncated response\n";
 // No slide client. Run the queue decision only, never the native media worker.
 foreach ([
   14=>['写一篇文章，聊聊什么是短视频','success'],
   15=>['设计一张黑胶唱片海报','awaiting_confirmation'],
   16=>['先看方案，给唱片店设计海报','awaiting_confirmation'],
   17=>['做一条进店的视频','success'],
   18=>['直接生成一张黑胶唱片海报','queued'],
   19=>['给唱片店做海报，先看方案','failed'],
   20=>['只输出一个 JSON，城市贵阳，活动开业','success'],
   21=>['直接生成一张黑胶唱片海报','awaiting_confirmation'], // v13, missing evidence
   22=>['直接生成一张黑胶唱片海报','queued'] // v11 compatibility
 ] as $i=>[$text,$expected]) {
    if ($i===22) \think\facade\Config::set(['decision_version'=>11],'agent_engine');
    OfflineMediaTransport::$index=$i;
    $in=['request_id'=>$prefix.$i,'task_client'=>'pc-v2','content'=>$text,'creation_intent'=>['id'=>'image'],
        'preferences'=>['mode'=>$i===20?'ask':'auto']+$settings];
    $id=(int)E::submit($t,$u,$in)['id'];
    expectFlow(E::tick($t,$id)===1,'task-only decision not ticked');
    $d=E::detail($t,$u,$id);
    expectFlow($d['status']===$expected&&isset(OfflineMediaTransport::$calls[$i]),'task-only case '.$i.' got '.$d['status'].' expected '.$expected.': '.($d['error']??''));
    expectFlow(!$d['task']['charges']['calls']&&!array_filter(array_column($d['steps'],'task_id')),'side effect before execution');
    $planned=in_array($i,[15,16,18,21,22],true);
    expectFlow(count($d['steps'])===($planned?1:0),'unexpected proposal');
    if ($planned) expectFlow($d['steps'][0]['tool_code']==='aigc_image'&&$d['steps'][0]['status']==='proposed','wrong delivery target');
    if ($i===17) expectFlow(($d['suggested_tool']??null)==='video','no redirect');
    if ($i===20) expectFlow($d['reply']==='{"城市":"贵阳","活动":"开业"}','changed authored JSON');
    expectFlow((int)E::submit($t,$u,$in)['id']===$id,'duplicate submission');
 }
 echo "PASS task-only client, unrelated prose, approval, redirect, auto scheduling and replay\n";
}finally{Db::rollback();}
expectFlow(!S::owner('run',$t,$u)->whereLike('request_id',$prefix.'%')->count(),'rollback failed');
echo "PASS single-pass optional proposal, no submission, transaction rolled back\n";
