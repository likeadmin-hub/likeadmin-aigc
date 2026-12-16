<?php
declare(strict_types=1);

use app\common\model\app\aigc_llm\{AigcLlmSession,AigcLlmMessage};
use app\common\service\app\aigc_llm\agent\{AgentStore as S,AgentExecutionService,AgentRunHistory,AgentArtifactService};
use think\facade\{Config,Db};

require dirname(__DIR__,2).'/vendor/autoload.php';
(new think\App())->initialize();
set_exception_handler(static function(Throwable $error){
    fwrite(STDERR,basename($error->getFile()).':'.$error->getLine().' '.$error->getMessage().PHP_EOL);
    exit(1);
});
function checkHistory(bool $condition,string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
function rejectHistory(Closure $attempt): void {
    try { $attempt(); } catch (InvalidArgumentException) { return; }
    throw new RuntimeException('unexpected history access');
}

$db=config('database.connections.mysql');
checkHistory(PHP_SAPI==='cli' && $db['hostname']==='127.0.0.1' && in_array($db['database'],['x_cn','z_cn'],true),'local rollback only');
$config=Db::getConfig();
$config['connections']['mysql']['trigger_sql']=true;
Config::set($config,'database');
Db::connect('mysql',true);
request()->tenantId=1;
request()->userId=1;
$count=0;
Db::listen(static function($sql)use(&$count){
    if (preg_match('/^(SELECT|SHOW|DESCRIBE)/i',trim($sql))) ++$count;
});
Db::startTrans();
try {
    $base=['tenant_id'=>1,'user_id'=>1,'create_time'=>time(),'update_time'=>time()];
    $session=static fn()=>(int)AigcLlmSession::create($base+['title'=>'历史回放','status'=>'idle','delete_time'=>0])['id'];
    $sid=$session();
    $another=$session();
    $insert=static function(int $n,int $session)use($base):array {
        $msg=$base+['session_id'=>$session,'status'=>'done','token_usage_json'=>[],'finish_reason'=>'done','delete_time'=>0];
        $pair=[];
        foreach (['user','assistant'] as $i=>$role) {
            $pair[]=(int)AigcLlmMessage::create($msg+['role'=>$role,'seq'=>2*$n+$i,
                'parent_user_message_id'=>$pair[0]??0,'content'=>$role.$n])['id'];
        }
        $prefs=['_decision_version'=>18,'_task_mode'=>'pilot','_turn'=>['id'=>'chat','guide'=>'private']];
        $id=(int)S::table('run')->insertGetId($base+['session_id'=>$session,'message_id'=>$pair[1],
            'request_id'=>'index-'.bin2hex(random_bytes(12)),'payload_hash'=>str_repeat('a',64),'content'=>'user'.$n,
            'preferences'=>S::encode($prefs),'status'=>'success','phase'=>'chat','reply'=>'assistant'.$n,
            'approval_hash'=>'private','attachments'=>'[]']);
        return [$id,$pair[0],$pair[1]];
    };
    $expected=[];
    for ($n=1;$n<=65;++$n) $expected[]=$insert($n,$sid);
    $outside=$insert(1,$another);
    $expected=array_reverse($expected);
    $count=0;
    $started=microtime(true);
    $first=AgentRunHistory::page(1,1,$sid);
    $ms=round((microtime(true)-$started)*1000,2);
    $queries=$count;
    checkHistory($queries>0 && $queries<=30,'history query budget '.$queries);
    checkHistory(count($first['items'])===30 && $first['next_before_id']===$expected[29][0],'index cursor');
    checkHistory(!str_contains(S::encode($first),'private') && !array_column($first['items'],'reply'),'leaked preferences or repeated messages');
    $count=0;
    $window=AgentRunHistory::page(1,1,$sid,0,true);
    $windowQueries=$count;
    checkHistory($windowQueries>0 && $windowQueries<=30 && count($window['messages'])===60
        && $window['messages'][0]['content']==='user36' && $window['messages'][59]['content']==='assistant65'
        && !str_contains(S::encode($window),'private') && !isset($first['messages']),'invalid first transcript page');
    $insert(66,$sid);
    $second=AgentRunHistory::page(1,1,$sid,(string)$first['next_before_id']);
    $third=AgentRunHistory::page(1,1,$sid,$second['next_before_id']);
    $middle=AgentRunHistory::page(1,1,$sid,$window['next_before_id'],true);
    $end=AgentRunHistory::page(1,1,$sid,$middle['next_before_id'],true);
    $messages=[...$end['messages'],...$middle['messages'],...$window['messages']];
    $pairs=[];
    foreach (array_reverse($expected) as [$run,$user,$answer]) array_push($pairs,$user,$answer);
    checkHistory(array_map('intval',array_column($messages,'id'))===$pairs && count($end['messages'])===10,'message overlap or lost pair');
    printf("PASS 30 summaries plus 60 messages %d SQL, 130 messages preserved across concurrent insert\n",$windowQueries);
    $all=[...$first['items'],...$second['items'],...$third['items']];
    checkHistory($third['next_before_id']===null && count($all)===65,'missing or extra history');
    foreach ($all as $i=>$item) {
        checkHistory([$item['id'],$item['user_message_id'],$item['message_id']]===$expected[$i] && $item['session_id']===$sid,'crossed message pairs');
    }
    $legacy=$session();
    AigcLlmMessage::create($base+['session_id'=>$legacy,'status'=>'done','token_usage_json'=>[],'finish_reason'=>'done','delete_time'=>0,
        'role'=>'user','seq'=>1,'parent_user_message_id'=>0,'content'=>'历史文字']);
    $plain=AgentRunHistory::page(1,1,$legacy,0,true);
    checkHistory(!$plain['items'] && count($plain['messages'])===1 && $plain['messages'][0]['content']==='历史文字','lost pre-agent history');
    $count=0;
    $start=microtime(true);
    foreach ($first['items'] as $item) {
        $details=AgentExecutionService::detail(1,1,$item['id']);
        checkHistory((int)$details['user_message_id']===$item['user_message_id'],'detail diverged');
    }
    $full=$count;
    checkHistory($queries<$full,'no improvement');
    printf("PASS 30 summaries %d SQL %.2f ms vs 30 details %d SQL %.2f ms\n",$queries,$ms,$full,(microtime(true)-$start)*1000);
    $oldest=$expected[64][0];
    $key='home_ppt_'.bin2hex(random_bytes(20));
    $book=(int)Db::name(\app\common\service\app\aigc_ppt\Projects::BOOK)->insertGetId($base+[
        'request_key'=>$key,'title'=>'旧文稿','fingerprint'=>str_repeat('d',64),'document'=>'{}','brief'=>'{}']);
    S::table('run')->where('id',$oldest)->update(['preferences'=>S::encode(['_presentation_v1'=>['key'=>$key]])]);
    S::table('run')->where('id',$expected[63][0])->update(['preferences'=>S::encode(['_presentation_source'=>['key'=>$key]])]);
    $source=AgentRunHistory::bookSource(1,1,(string)$sid,(string)$book);
    checkHistory(($source['run_id']??0)===$oldest && $source['book_id']===$book && $source['session_id']===$sid
        && array_column($source['messages'],'content')===['user1','assistant1'] && !str_contains(S::encode($source),$key),'wrong origin or key leaked');
    checkHistory(!AgentRunHistory::bookSource(1,1,$another,$book),'book belongs to another conversation');
    foreach (['1a',0,[],true] as $bad) rejectHistory(fn()=>AgentRunHistory::bookSource(1,1,$sid,$bad));
    rejectHistory(fn()=>AgentRunHistory::bookSource(1,2,$sid,$book));
    rejectHistory(fn()=>AgentRunHistory::bookSource(2,1,$sid,$book));
    Db::name(\app\common\service\app\aigc_ppt\Projects::BOOK)->where('id',$book)->update(['delete_time'=>time()]);
    checkHistory(!AgentRunHistory::bookSource(1,1,$sid,$book),'deleted book');
    echo "PASS direct source beyond page 2, reference vs owner, no private key, deleted and foreign books\n";
    rejectHistory(fn()=>AgentRunHistory::page(2,1,$sid));
    rejectHistory(fn()=>AgentRunHistory::page(1,2,$sid));
    foreach ([-1,[],'1e3','123junk'] as $bad) rejectHistory(fn()=>AgentRunHistory::page(1,1,$sid,$bad));
    rejectHistory(fn()=>AgentArtifactService::lists(1,1,$sid,runId:$outside[0]));
    checkHistory(AgentArtifactService::lists(1,1,$sid,runId:$expected[64][0])===[],'unrelated artifacts');
    S::table('run')->where('id',$expected[0][0])->update(['preferences'=>S::encode(['_workspace'=>['app'=>'aigc_canvas','project_id'=>1,'page_id'=>'canvas_1']])]);
    rejectHistory(fn()=>AgentRunHistory::page(1,1,$sid));
    AigcLlmSession::where('id',$another)->update(['delete_time'=>time()]);
    rejectHistory(fn()=>AgentRunHistory::page(1,1,$another));
    echo "PASS 65 pairs, concurrent insert, scoped artifacts, cursor validation, user/tenant/workspace and deleted-session boundaries\n";
} finally { Db::rollback(); }
