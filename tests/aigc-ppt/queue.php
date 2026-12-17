<?php
declare(strict_types=1);
// Explicit opt-in. All Studio tables are connection-local temporary tables, and
// external model, billing, access and queue implementations are replaced here.
if (PHP_SAPI!=='cli' || !in_array('--local-temp-tables',$argv,true)) exit(2);
use think\facade\Db;
use app\common\service\app\aigc_ppt\{Projects,ModelPolicy,StudioWorker,Deck};
use app\common\service\app\aigc_llm\agent\{AgentContinuity,AgentPresentation,AgentStore,AgentWorkspaceScope,AgentGuidance};
chdir(dirname(__DIR__,2));
require 'runtime-loader.php';
(new AigcRuntimeApp(getcwd()))->initialize();
if (!in_array(Db::connect()->getConfig('hostname'),['localhost','127.0.0.1','::1'],true)||Db::connect()->getConfig('prefix')!=='la_') throw new RuntimeException('local la_ database required');

class NoCharge {
    static ?array $writingFixture=null;
    static $outline=[],$pending=null,$pollFail=false,$textCalls=0;
    static $adviceAction='';
    static $layouts=[],$decisions=[],$inputs=[],$interrupt=null,$denied=false;
    static function assertCanConsumeAmounts(...$args) {if(self::$denied)throw new InvalidArgumentException('insufficient');}
    static function assertTenantCanUse(...$args){return null;}
    static $priorities=[];
    static function enqueue(...$args){self::$priorities[]=$args[4];self::$jobs[]=$args[3];return count(self::$jobs);}
    static $jobs=[];
    static function resolveModel(...$args){return ['protocol'=>'openai_responses'];}
    static function textOptions($t) {
        $side=['sku_id'=>34,'platform_price'=>1,'tenant_price'=>2,'usage_unit_size'=>100000];
        return [['name'=>'test','market_product_id'=>123,'model_code'=>'fake','protocol'=>'openai_chat','supports_vision'=>true,'input'=>$side,'output'=>$side]];
    }
    static function options($t){ return [['name'=>'photo','market_product_id'=>4,'skus'=>[['market_sku_id'=>5,'title'=>'png','quality'=>'high','ratio_options'=>['16:9'],'tenant_unit_price'=>2,'platform_unit_cost'=>1,'usage_unit_size'=>1,'settlement_mode'=>'reserved']]]]; }
    static function generate($t,$u,$params){
        ++self::$textCalls;
        if ($exception=self::$pending) {self::$pending=null;throw $exception;}
        if ($params['action_code']==='ppt_agent' && (isset($params['tools']) || ($params['response_format']['type']??'')!=='json_object')) throw new RuntimeException('Responses routing must be single-turn JSON');
        if (!empty($params['tools']) && empty($params['_agent_tool_history'])) throw new RuntimeException('Missing native tool continuation request');
        $data=json_decode($params['content'],true);
        echo 'model '.$params['action_code']."\n";
        if ($params['action_code']==='ppt_writing') self::$outline=$data['brief']['previous_outline']??[];
        if (isset($data['remaining_calls'])) {
            self::$adviceAction=$params['action_code'];
            self::$inputs[]=$data;
            if (self::$interrupt) { $call=self::$interrupt;self::$interrupt=null;$call(); }
            if (!self::$decisions) throw new Exception('unexpected extra generation');
            return ['content'=>json_encode(array_shift(self::$decisions))];
        }
        if ($params['action_code']==='ppt_agent'&&isset($data['old'])) {
            if (empty($data['correction'])) throw new Exception('missing feedback');
            return ['content'=>json_encode(['objects'=>[['t1',420,140,560,144,72,'#16131c'],['t2',420,350,528,80,35,'#16131c']]])];
        }
        if ($params['action_code']==='ppt_layout'&&isset($data['old'])) {
            $a=$b=[];
            foreach (array_keys($data['copy']) as $i=>$key) {
                $a[]=[$key,670,180+125*$i,531,100,$i===0?64:30,'#192233',700,'right'];
                $b[]=[$key,60,330+105*$i,810,97,$i===0?65:30,'#192233',400,'left'];
            }
            return ['content'=>json_encode(['candidates'=>[['objects'=>$a],['objects'=>$b]]])];
        }
        if (isset($data['page_task'])) self::$layouts[]=$data['page_task'];
        $value=match($params['action_code']){
          'ppt_agent'=>isset($data['instruction'])?['message'=>'优化','changes'=>[['object_id'=>$data['slides'][0]['objects'][1]['object_id'],'set'=>['color'=>'#cc3300']]]]:['tool'=>'clarify','message'=>'请确认','question'=>'受众？','choices'=>['管理层'],'direction'=>[]],
          'ppt_writing'=>['plan'=>self::$writingFixture??[['title'=>'复盘','summary'=>'汇报','visual'=>'建筑'],['title'=>'计划','summary'=>'总结']]],
          'ppt_layout'=>isset($data['story'])?['concepts'=>['散点','网格'],'choice'=>2,'reason'=>'可对照','shots'=>[['page'=>2,'scene'=>'楼宇']]]:
            ['candidates'=>[['background'=>'#ffffff','objects'=>array_merge([
              ['kind'=>'text','ref'=>'title','box'=>[50,40,430,100],'fontSize'=>45],
              ['kind'=>'text','ref'=>'summary','box'=>[51,250,450,120],'color'=>'#172021']
            ],isset($data['copy']['b1'])?[['kind'=>'text','ref'=>'b1','box'=>[51,500,450,120]]]:[],$data['scene']?[['kind'=>'photo','box'=>[600,0,665,720]]]:[])]]],
          'ppt_vision'=>self::inspect($params,$data)
        };
        return ['content'=>json_encode($value)];
    }
    static $invalid=false;
    static $reviews=0,$accept=true,$rebuild=false;
    static function inspect($args,$data){
        if(!str_starts_with($args['reference_images'][0]??'','data:image/jpeg;base64,'))throw new Exception('empty slide proof');
        if (isset($data['frames'])) {
            if (self::$invalid) return ['bad_response'=>true];
            if (count($args['reference_images'])!==3) throw new Exception('need 3 images');
            if (self::$rebuild&&self::$rebuild!==2) {
                self::$rebuild=2;
                return ['choice'=>0,'note'=>'读图顺序不清'];
            }
            return ['choice'=>self::$rebuild?1:2,'note'=>'留白更集中'];
        }
        if (self::$rebuild&&isset($data['prior'])) {
            if ($data['numbers']!==[2]||count($data['pages'])!==1) throw new Exception('unrelated page sent for verification');
            return ['accept'=>true,'note'=>'已复核指定页'];
        }
        if (self::$rebuild) return ['rebuild'=>[1,98],'note'=>'重新组织层次','changes'=>[
            ['object_id'=>$data['pages'][1]['objects'][1]['object_id'],'set'=>['bold'=>true]]]];
        self::$reviews++;
        if(isset($data['prior']))return ['accept'=>self::$accept,'note'=>'已复查'];
        return ['note'=>'调整字重','changes'=>[['object_id'=>$data['pages'][0]['objects'][1]['object_id'],'set'=>['bold'=>true,'text'=>'覆盖原文']]]];
    }
    static function quote(...$args){return ['market_product_id'=>4,'market_sku_id'=>5,'user_charge_points'=>2];}
    static function reserve(...$args){return ['consumption_id'=>7,'app_task_id'=>8];}
    static function linkBusinessTask(...$args){}
    static function submit(...$args){self::$count++;}
    static $count=0,$status=0;
    static function refresh(...$args){
        if (self::$pollFail) { self::$pollFail=false;throw new RuntimeException('test transient refresh'); }
        return ++self::$status===1?['status'=>'pending']:['status'=>'success','images'=>[['image_uri'=>'uploads/stub.png','storage_engine'=>'local']]];}
}
foreach(['ai\AiTaskJobService','point\PointService','app\AppAccessService','power\MarketTextModelRuntimeService','power\MarketImageModelRuntimeService'] as $type){
if(!class_alias(NoCharge::class,'app\\common\\service\\'.$type))throw new Exception('unable to use mocks');
}
$ddl=file_get_contents('app/apps/aigc_ppt/migrations/studio_2_0.sql').file_get_contents('app/apps/aigc_ppt/migrations/studio_memory.sql');
foreach(explode(';',trim($ddl)) as $sql) if(trim($sql)) Db::execute(str_replace('CREATE TABLE IF NOT EXISTS','CREATE TEMPORARY TABLE',$sql));
$t=(int)1; $u=999997;
$tenant=(int)1;
$u=999994;
$t=$tenant;
$cat=ModelPolicy::catalog($t);
$m=$cat['agent'][0];
$rules=array_fill_keys(array_keys(ModelPolicy::ROLES),['enabled'=>true]);
$rules['agent']['model']=$rules['vision']['model']=$m['id'];
$rules['image']=['enabled'=>true,'model'=>$cat['image'][0]['id'],'sku'=>$cat['image'][0]['skus'][0]['id']];
$payload=['expected_version'=>0,'status'=>1,'max_pages'=>20,'max_new_images'=>5,'max_user_points'=>50000,'roles'=>$rules];
echo 'save platform ';print_r(ModelPolicy::save(0,1,$payload));
$p=ModelPolicy::resolve($t);echo 'effective '.implode(',',array_keys($p['models']))."\n";
$new=['request_key'=>Deck::id(),'prompt'=>'汇报','pages'=>2,'images'=>1,'review_plan'=>true];
if (Projects::quote($t,$u,['prompt'=>'只做纯文字年报，不要配图']+$new)['images']!==0) throw new Exception('negative image instruction');
$quote=Projects::quote($t,$u,$new);
try {Projects::create($t,$u,['pages'=>1,'quote_id'=>$quote['quote_id']]+$new);throw new Exception('changed payload accepted');}catch(InvalidArgumentException){echo "PASS quote binding\n";}

function runNext($t,$u,$id){
    if(!$next=array_shift(NoCharge::$jobs))throw new Exception('no job');
    if(!StudioWorker::runQueue($next)&&!StudioWorker::runQueue($next))throw new Exception('refresh failed');
    StudioWorker::runQueue($next);
    $v=Projects::detail($t,$u,$id);
    echo $v['state'].':'.$v['revision'].' '.$v['error']."\n";
    if($v['state']==='failed')throw new Exception('unexpected failure');
    return $v;
}
function sendCommand($t,$u,$v,$action,$payload,$pay=false){
    $args=['project_id'=>$v['id'],'command_id'=>Deck::id(),'run_id'=>$v['run_id'],'base_revision'=>$v['revision'],'expected_state'=>$v['state'],'action'=>$action]+$payload;
    if($pay)$args['quote_id']=Projects::quote($t,$u,$args)['quote_id'];
    return Projects::command($t,$u,$args,[$action]);
}
$new['quote_id']=Projects::quote($t,$u,$new)['quote_id'];
// Opening reference image recognition must not invalidate a quote with no inputs.
$shared=$payload;
$shared['expected_version']=1;
$shared['roles']['vision']=['enabled'=>true,'inherit'=>'agent'];
$shared['roles']['document']=['enabled'=>true,'inherit'=>'vision'];
$shared['roles']['edit']=['enabled'=>true,'inherit'=>'image'];
ModelPolicy::save(0,1,$shared);
$inherited=ModelPolicy::resolve($t)['models'];
expectTurn($inherited['document']['id']===$m['id'] && $inherited['document']['source']==='vision'
    && $inherited['vision']['source']==='agent' && !isset($inherited['edit']),
    'shared models survive policy save and reload without unsupported image editing');
$b=Projects::create($t,$u,$new);
expectTurn($b['id']>0,'unrelated optional capability does not invalidate a pending quote');
$payload['expected_version']=2;
ModelPolicy::save(0,1,$payload);
$v=runNext($t,$u,$b['id']);
expectTurn($v['state']!=='failed','unrelated policy update does not interrupt work already accepted');
$v=runNext($t,$u,$b['id']);
sendCommand($t,$u,$v,'answer',['answer'=>'管理层']);
$v=runNext($t,$u,$b['id']);
$changed=$v['plan'];$changed[0]['summary']='汇报';$changed[0]['blocks']=['修改后的正文'];
$approve=sendCommand($t,$u,$v,'approve_plan',['plan'=>$changed]);
if($approve['plan'][0]['blocks']!==['修改后的正文']) throw new Exception('outline lost');
$v=runNext($t,$u,$b['id']);
$v=runNext($t,$u,$b['id']);
expectTurn(in_array('repair',array_column($v['work_plan'],'key'),true)&&$v['guide_from']===2,'insert a repair task when the designer omits the approved extra block');
$v=runNext($t,$u,$b['id']);
expectTurn($v['state']==='compose'&&$v['guide_from']===2&&array_column($v['work_plan'],'status')===['done','done','done','active','next'],
    'show the next editable page from the committed cursor');
try {sendCommand($t,$u,$v,'guide',['instruction'=>'重做第一页','from_page'=>1]);throw new Exception('stale guide');}
catch(InvalidArgumentException $e){echo "PASS reject obsolete page boundary\n";}
$v=sendCommand($t,$u,$v,'guide',['from_page'=>2,'instruction'=>'用对比构图，白底、深蓝标题']);
expectTurn($v['state']==='compose'&&count(NoCharge::$jobs)===1&&$v['work_plan'][3]['intent']==='comparison',
    'adapt future tasks without a new run or a pause');
while(NoCharge::$jobs)$v=runNext($t,$u,$b['id']);
expectTurn(!isset(NoCharge::$layouts[0]['layout_updates'])&&end(NoCharge::$layouts)['intent']==='comparison'&&
    !empty(end(NoCharge::$layouts)['layout_updates'])&&end($v['work_plan'])['status']==='done','only unstarted pages receive guidance and checks finish');
if (NoCharge::$count!==1||$v['state']!=='done'||count($v['document']['slides'])!==2)throw new Exception('generation');
expectTurn(count($v['quality']['slides'])===2&&!$v['quality']['measured'],'automatic native check also runs without paid vision');
$target=$v['document']['slides'][0]['objects'][0];
try{sendCommand($t,$u,$v,'layout_check',['measurements'=>[['object_id'=>'foreign','size'=>18]]]);throw new Exception('foreign id accepted');}catch(InvalidArgumentException $e){}
$resized=sendCommand($t,$u,$v,'layout_check',['verify_changes'=>true,'measurements'=>[['object_id'=>$target['object_id'],'size'=>40]]]);
expectTurn($resized['revision']===$v['revision']+1&&$resized['quality']['fitted']===1&&!$resized['quality']['measured']&&$resized['document']['slides'][0]['objects'][0]['fontSize']==40,'a browser adjustment must be measured at its saved revision');
try{sendCommand($t,$u,$v,'layout_check',['measurements'=>[]]);throw new Exception('accepted stale browser results');}catch(InvalidArgumentException $e){}
Db::startTrans();
try {
    $calls=[NoCharge::$textCalls,NoCharge::$count];
    $needsReview=sendCommand($t,$u,$resized,'layout_check',['verify_changes'=>true,'measurements'=>[['object_id'=>$target['object_id'],'size'=>30]]]);
    expectTurn($needsReview['revision']===$resized['revision']&&$needsReview['quality']['review_pending']&&$needsReview['quality']['unresolved']===[1],
        'an unresolved saved page requests review without repeatedly shrinking its text');
    $review=['project_id'=>$needsReview['id'],'command_id'=>Deck::id(),'expected_state'=>'done','action'=>'layout_review',
        'base_revision'=>$needsReview['revision'],'run_id'=>$needsReview['run_id']];
    $native=Projects::command($t,$u,$review,['layout_review']);
    $again=Projects::command($t,$u,$review,['layout_review']);
    expectTurn(!$native['quality']['review_pending']&&!$native['quality']['measured']&&$native['revision']===$again['revision']&&
        $native['events']===$again['events'],'replaying a lost review response neither edits twice nor puts the page back in the queue');
    $finalCheck=sendCommand($t,$u,$native,'layout_check',['verify_changes'=>true,'measurements'=>[['object_id'=>$target['object_id'],'size'=>0]]]);
    expectTurn($finalCheck['quality']['measured']&&!$finalCheck['quality']['review_pending']&&$finalCheck['quality']['unresolved']===[1]&&
        !NoCharge::$jobs&&$calls===[NoCharge::$textCalls,NoCharge::$count],'a persistent defect stays visible after the automatic review limit without starting another model task');
} finally { Db::rollback(); }
$measured=sendCommand($t,$u,$resized,'layout_check',['verify_changes'=>true,'measurements'=>[]]);
expectTurn($measured['revision']===$resized['revision']&&$measured['quality']['measured']&&$measured['quality']['fitted']===1&&!$measured['quality']['unresolved'],'the final check confirms saved geometry without writing another revision');
try{sendCommand($t,$u,$measured,'layout_check',['measurements'=>[]]);throw new Exception('duplicate pass accepted');}
catch(InvalidArgumentException $e){expectTurn(!NoCharge::$jobs,'no repeated check, model charge or job');}
$v=$measured;
sendCommand($t,$u,$v,'assist',['instruction'=>'换颜色','slide_id'=>$v['document']['slides'][0]['slide_id']],true);
$v=runNext($t,$u,$b['id']);
$v=sendCommand($t,$u,$v,'apply_proposal',['digest'=>$v['proposal']['digest']]);
echo $v['state'].' '.$v['document']['slides'][0]['objects'][1]['color'].' images='.NoCharge::$count."\n";
if ($v['state']!=='done'||$v['document']['slides'][0]['objects'][1]['color']!=='#cc3300') throw new Exception('proposal not applied');
$before=$v['revision'];
$other=sendCommand($t,$u,$v,'assist',['instruction'=>'换颜色','slide_id'=>$v['document']['slides'][0]['slide_id']],true);
sendCommand($t,$u,$other,'cancel',[]);
$stale=runNext($t,$u,$b['id']);
if ($stale['revision']!==$before||$stale['state']!=='canceled') throw new Exception('late queue result');
if (\app\common\service\app\aigc_ppt\SlideProof::available()) {
    $v=$stale;
    $source=$v['document'];
    sendCommand($t,$u,$v,'redesign',['pages'=>1,'instruction'=>'重新设计当前页面','slide_id'=>$source['slides'][0]['slide_id']],true);
    while(NoCharge::$jobs) $v=runNext($t,$u,$v['id']);
    if ($v['state']!=='proposal'||$v['proposal']['choice']!==2||$v['document']!==$source) throw new Exception('unapproved redesign');
    $option=$v['proposal']['variants'][0];
    $v=sendCommand($t,$u,$v,'apply_proposal',['digest'=>$option['digest']]);
    if (end($v['audits'])['user_choice']!==1||$v['document']['slides'][0]!==$option['slide']||$v['document']['slides'][1]!==$source['slides'][1]) throw new Exception('wrong candidate applied');
    echo "PASS compare three rendered frames, preserve original, apply alternative only on target page\n";
    NoCharge::$invalid=true;
    sendCommand($t,$u,$v,'redesign',['pages'=>1,'instruction'=>'重新设计当前页','slide_id'=>$v['document']['slides'][0]['slide_id']],true);
    while(NoCharge::$jobs) $v=runNext($t,$u,$v['id']);
    if ($v['state']!=='proposal'||$v['proposal']['visual']||$v['proposal']['choice']!==0) throw new Exception('invalid review should not choose a winner');
    $v=sendCommand($t,$u,$v,'patch',['document'=>$v['document']]);
    if ($v['state']!=='done'||$v['proposal']) throw new Exception('stale proposal');
    NoCharge::$invalid=false;
    echo "PASS malformed verdict exposes candidates without endorsing a winner and subsequent edits expire them\n";
    foreach([true,false,'rebuild'] as $accept){
        NoCharge::$rebuild=$accept==='rebuild';
        NoCharge::$accept=$accept;
        $request=['prompt'=>'无图','request_key'=>Deck::id(),'pages'=>5,'images'=>0,'auto_pages'=>true,'auto_review'=>true];
        $offer=Projects::quote($t,$u,$request);
        $v=Projects::create($t,$u,$request+['quote_id'=>$offer['quote_id']]);
        runNext($t,$u,$v['id']);
        $v=runNext($t,$u,$v['id']);
        sendCommand($t,$u,$v,'answer',['answer'=>'内部']);
        while(NoCharge::$jobs)$v=runNext($t,$u,$v['id']);
        if (NoCharge::$rebuild) {
            if ($v['state']!=='done'||end($v['audits'])['applied']!==1||$v['document']['slides'][0]['objects'][0]['box'][0]!=420) throw new Exception('rebuild not applied');
            echo "PASS automatic full composition after proof\n";
            continue;
        }
        $object=$v['document']['slides'][0]['objects'][1];
        if($v['state']!=='done'||count($v['audits'])!==2||$v['planned_pages']!==2||!empty($object['bold'])!==$accept||$object['text']!=='汇报')throw new Exception('review safety');
    }
    if(NoCharge::$reviews!==4)throw new Exception('visual loop exceeded call budget');
    echo "PASS approve and reject re-rendered visual changes\n";
}
$doc=Deck::EMPTY; $doc['slides'][]=['slide_id'=>'s1','objects'=>[['object_id'=>'t1','kind'=>'text','box'=>[10,10,210,35],'text'=>'文稿']]];
$p=['title'=>'测试','request_key'=>'studio_testing_'.bin2hex(random_bytes(6)),'document'=>$doc];
$b=Projects::create($t,$u,$p); echo "create v".$b['revision']."\n";
if($b['id']!==Projects::create($t,$u,$p)['id']) throw new Exception("duplicated");
$doc['slides'][0]['objects'][0]['text']='保存';
$arg=['project_id'=>$b['id'],'command_id'=>Deck::id(),'base_revision'=>1,'action'=>'patch','document'=>$doc];
foreach ([1,2] as $i) { $v=Projects::command($t,$u,$arg,['patch']);echo 'commit '.$v['revision']."\n"; }
foreach ([[$t+1,$u],[$t,$u+1]] as [$tt,$uu]) {
try{Projects::detail($tt,$uu,$b['id']);throw new Exception('isolation');}catch(InvalidArgumentException){echo "isolated\n";}}
$arg['command_id']=Deck::id();
try{Projects::command($t,$u,$arg,['patch']);throw new Exception('revision');}catch(InvalidArgumentException $e){echo $e->getMessage()."\n";}
$arg['base_revision']=2;$arg['action']='restore';$arg['target']=1; $v=Projects::command($t,$u,$arg,['restore']);echo "restore v".$v['revision']." ".$v['document']['slides'][0]['objects'][0]['text']."\n";
if (count(Projects::history($t,$u,$b['id']))!==3) throw new Exception('revision count');
echo "PASS history and restore\n";
$historyList=Projects::history($t,$u,$b['id'],['before_revision'=>3]);
$old=Projects::history($t,$u,$b['id'],['revision'=>'2']);
$downloadOld=['project_id'=>$b['id'],'history_revision'=>2];
$historyExport=Projects::export($t,$u,$downloadOld);
expectTurn(array_map('intval',array_column($historyList,'revision'))===[2,1]&&!isset($historyList[0]['document'])&&
    $old['document']['slides'][0]['objects'][0]['text']==='保存'&&$historyExport['document']===$old['document']&&
    (int)$historyExport['revision']===2&&Projects::detail($t,$u,$b['id'])['document']===$v['document']&&
    count(Projects::history($t,$u,$b['id']))===3,'older revisions can be paged, previewed and exported without changing the live document');
foreach ([[$t+1,$u],[$t,$u+1]] as [$tt,$uu]) {
    try { Projects::history($tt,$uu,$b['id'],['revision'=>2]);throw new Exception('foreign revision'); } catch(InvalidArgumentException) {}
    try { Projects::export($tt,$uu,$downloadOld);throw new Exception('foreign export'); } catch(InvalidArgumentException) {}
}
foreach ([0,4,'2.1','2junk',[],null] as $bad) {
    try { Projects::history($t,$u,$b['id'],['revision'=>$bad]);throw new Exception('invalid revision'); } catch(InvalidArgumentException) {}
}
try { Projects::export($t,$u,['project_id'=>$b['id'],'revision'=>2]);throw new Exception('stale export'); } catch(InvalidArgumentException) {}
echo "PASS history keeps owner, tenant, version and stale live export guards\n";

Projects::command($t,$u,['project_id'=>$b['id'],'command_id'=>Deck::id(),'action'=>'delete'],['delete']);
try { Projects::history($t,$u,$b['id'],['revision'=>2]);throw new Exception('deleted version'); } catch(InvalidArgumentException) {}
try { Projects::export($t,$u,$downloadOld);throw new Exception('deleted download'); } catch(InvalidArgumentException) {}
echo "PASS deleted presentations reject history previews and historical downloads\n";

// Agent turns use the same queues, pricing and ownership checks as real edits.
function expectTurn(bool $valid,string $message): void{
    if (!$valid) throw new RuntimeException($message);
    echo "PASS $message\n";
}
// Existing blank drafts still support discussion and outline editing. No new
// project endpoint should be able to start a discussion with a raw prompt.
function discussDraft(int $t,int $u,array $ids=[]):array {
    $brief=['prompt'=>'先讨论，不生成','asset_ids'=>$ids,'style'=>'','language'=>'zh-CN','review_plan'=>false];
    $id=Db::name(Projects::BOOK)->insertGetId(Projects::owner($t,$u)+[
        'request_key'=>Deck::id(),'fingerprint'=>hash('sha256',Deck::encode($brief)),'title'=>'已有草稿',
        'document'=>Deck::encode(Deck::EMPTY),'brief'=>Deck::encode($brief),'create_time'=>time(),'update_time'=>time()]);
    $request=['action'=>'collaborate','project_id'=>$id,'command_id'=>Deck::id(),'run_id'=>0,
        'base_revision'=>0,'expected_state'=>'done','pages'=>1,'images'=>0,'instruction'=>'先讨论，不生成'];
    $q=Projects::quote($t,$u,$request);
    expectTurn($q['conversation_turns']===4,'existing draft discussion has its own quote');
    return Projects::command($t,$u,$request+['quote_id'=>$q['quote_id']],['collaborate']);
}
$asset=\app\common\service\app\aigc_ppt\Assets::add($t,$u,'document','门店记录',['text'=>'南店到店180人，成交27人']);
NoCharge::$decisions=[['tool'=>'read_source','asset'=>$asset['id']],['tool'=>'answer','message'=>'南店成交率为15%。']];
$v=discussDraft($t,$u,[$asset['id']]);
while (NoCharge::$jobs) $v=runNext($t,$u,$v['id']);
expectTurn(!$v['document']['slides']&&$v['turns']===2&&
    end(NoCharge::$inputs)['observations'][0]['text']==='南店到店180人，成交27人'&&end($v['chat'])['kind']==='readonly','source tool returns evidence without writing a slide');
sendCommand($t,$u,$v,'outline',['pages'=>2,'images'=>0,'instruction'=>'给店长讲两页'],true);
while (NoCharge::$jobs) $v=runNext($t,$u,$v['id']);
expectTurn($v['state']==='await_plan'&&count($v['plan'])===2,'move from discussion to a reviewable outline');
$edited=$v['plan'];$edited[1]['title']='手工调整的大纲标题';
sendCommand($t,$u,$v,'outline',['pages'=>2,'images'=>0,'plan'=>$edited,'instruction'=>'增加行动建议'],true);
while (NoCharge::$jobs) $v=runNext($t,$u,$v['id']);
expectTurn($v['state']==='await_plan'&&NoCharge::$outline[1]['title']===$edited[1]['title'],'replanning includes unsaved outline edits');
sendCommand($t,$u,$v,'approve_plan',['plan'=>$v['plan']]);
while (NoCharge::$jobs) $v=runNext($t,$u,$v['id']);
$source=$v['document'];
$first=$source['slides'][0];$second=$source['slides'][1];
$payload=['pages'=>1,'images'=>0,'instruction'=>'参考第一页，只改第二页','slide_id'=>$first['slide_id']];
$patch=['tool'=>'propose','message'=>'已保存到正式版本','changes'=>[
    ['object_id'=>$first['objects'][0]['object_id'],'set'=>['color'=>'#cc3300']],
    ['object_id'=>$second['objects'][0]['object_id'],'set'=>['color'=>'#cc3300']]]];
NoCharge::$decisions=[['tool'=>'read_pages','pages'=>[2]],['tool'=>'inspect','page'=>2],$patch];
sendCommand($t,$u,$v,'collaborate',$payload,true);
while (NoCharge::$jobs) $v=runNext($t,$u,$v['id']);
expectTurn($v['state']==='proposal'&&$v['document']===$source&&count($v['proposal']['operations'])===1&&
    $v['proposal']['operations'][0]['slide_id']===$second['slide_id']&&end(NoCharge::$inputs)['writable']===[2]&&
    !str_contains(json_encode($v['chat'],JSON_UNESCAPED_UNICODE),'已保存到正式版本'),'read reference, inspect and propose only on allowed page');
$context=['selected'=>[$second['objects'][0]['object_id']],'instruction'=>'和上一页对齐'];
$block=\app\common\service\app\aigc_ppt\Collaboration::proposal(['tenant_id'=>$t,'user_id'=>$u,'document'=>$source],
    $context,[$second['slide_id']],[['object_id'=>$context['selected'][0],'set'=>['box'=>$second['objects'][1]['box']]]]);
expectTurn($block==='done'&&!isset($context['proposal'])&&!empty($context['warnings']),'do not offer an alignment that hides existing text');
$digest=$v['proposal']['digest'];
$question=['instruction'=>'为什么要改成这个颜色？']+$payload;
NoCharge::$decisions=[['tool'=>'answer','message'=>'建议用强调色来突出第二页的主标题。']];
sendCommand($t,$u,$v,'collaborate',$question,true);
$v=runNext($t,$u,$v['id']);
expectTurn($v['state']==='proposal'&&$v['proposal']['digest']===$digest&&end(NoCharge::$inputs)['writable']===[]
    &&end(NoCharge::$inputs)['pending_proposal']['changes']===1,'read-only question keeps pending proposal and explains real diff');
NoCharge::$decisions=[];
sendCommand($t,$u,$v,'collaborate',$question,true);
$failedQuestion=array_shift(NoCharge::$jobs);
StudioWorker::runQueue($failedQuestion);
$v=Projects::detail($t,$u,$v['id']);
expectTurn($v['state']==='proposal'&&$v['proposal']['digest']===$digest&&$v['error']!==''&&$v['document']===$source,
    'failed question preserves pending proposal');
$v=sendCommand($t,$u,$v,'apply_proposal',['digest'=>$v['proposal']['digest']]);
expectTurn(end($v['chat'])['revision']===$v['revision']&&$v['document']['slides'][0]===$first,'only persisted change gets applied receipt');
$before=$v['revision'];
NoCharge::$decisions=[$patch];
sendCommand($t,$u,$v,'collaborate',$payload+['read_only'=>true],true);
$v=runNext($t,$u,$v['id']);
expectTurn(!$v['proposal']&&$v['revision']===$before&&end($v['chat'])['kind']==='unchanged'&&
    end(NoCharge::$inputs)['decisions'][0]['revision']===$before&&end(NoCharge::$inputs)['decisions'][0]['instruction']===$payload['instruction'],'read-only discussion, remember accepted decision');
NoCharge::$decisions=[['tool'=>'read_source','asset'=>9999999],['tool'=>'read_source','asset'=>9999999]];
sendCommand($t,$u,$v,'collaborate',$payload,true);
while (NoCharge::$jobs) $v=runNext($t,$u,$v['id']);
expectTurn(end($v['chat'])['kind']==='stalled'&&$v['turns']===2,'reject unavailable source and stop repeated calls');
NoCharge::$decisions=[['tool'=>'answer','message'=>'stale reply']];
$active=sendCommand($t,$u,$v,'collaborate',$payload,true);
NoCharge::$interrupt=static function()use($t,$u,$active){
    sendCommand($t,$u,$active,'steer',['instruction'=>'改为只分析']);
};
$v=runNext($t,$u,$v['id']);
expectTurn($v['state']==='paused'&&$v['revision']===$before&&!str_contains(json_encode($v['chat']),'stale reply')&&!NoCharge::$jobs,'steering fences late output');
NoCharge::$decisions=[['tool'=>'answer','message'=>'只分析']];
sendCommand($t,$u,$v,'retry',['pages'=>1,'images'=>0],true);
$v=runNext($t,$u,$v['id']);
expectTurn(end(NoCharge::$inputs)['latest_user_update']==='改为只分析'&&end(NoCharge::$inputs)['writable']===[]&&$v['revision']===$before,'resume honors correction');
NoCharge::$decisions=[['tool'=>'answer','message'=>'已保存修改']];
sendCommand($t,$u,$v,'collaborate',$payload,true);
$v=runNext($t,$u,$v['id']);
expectTurn(end($v['chat'])['kind']==='stalled'&&$v['revision']===$before,'reject false confirmation even on answer path');

// Hold the original image receipt across an interruption, then reconcile without submitting twice.
$new['request_key']=Deck::id();
$new['quote_id']=Projects::quote($t,$u,$new)['quote_id'];
$art=Projects::create($t,$u,$new);
while (NoCharge::$jobs) {
    $art=runNext($t,$u,$art['id']);
    if ($art['state']==='await_answer') sendCommand($t,$u,$art,'answer',['answer'=>'店长']);
    if ($art['state']==='await_plan') sendCommand($t,$u,$art,'approve_plan',['plan'=>$art['plan']]);
    if ($art['state']==='illustrate') break;
}
$job=array_shift(NoCharge::$jobs);
$submitted=NoCharge::$count;
NoCharge::$status=0;
NoCharge::$pollFail=true;
expectTurn(!StudioWorker::runQueue($job)&&NoCharge::$count===$submitted+1&&Projects::detail($t,$u,$art['id'])['recovery']['state']==='image','temporary refresh failure keeps original image receipt');
expectTurn(!StudioWorker::runQueue($job)&&NoCharge::$count===$submitted+1,'one billed image pending');
expectTurn(Projects::detail($t,$u,$art['id'])['activity']==='receipt','pending image shown as awaiting receipt');
$waiting=sendCommand($t,$u,$art,'steer',['instruction'=>'不要配图']);
expectTurn($waiting['pending']===['不要配图']&&$waiting['state']==='illustrate','steering remains visible while reconciling');
StudioWorker::runQueue($job);
$paused=Projects::detail($t,$u,$art['id']);
expectTurn($paused['state']==='paused'&&$paused['document']===$art['document']&&$paused['remaining_images']===0&&
    in_array('late_image',array_column($paused['chat'],'kind'),true),'late image left out of document');
$resumed=sendCommand($t,$u,$paused,'retry',['pages'=>2,'images'=>1],true);
while (NoCharge::$jobs) $resumed=runNext($t,$u,$art['id']);
expectTurn($resumed['images']===0&&$resumed['state']==='done'&&NoCharge::$count===$submitted+1,'no repeated image charge or stale write on resume');
// Individual editor commands are independent of chat generation and use a single image receipt.
$sample=Projects::create($t,$u,['request_key'=>Deck::id(),'document'=>$art['document']]);
$marked=sendCommand($t,$u,$resumed,'pin',['pinned'=>true]);
$library=Projects::lists($t,$u,1,true);
expectTurn($marked['pinned']&&$marked['revision']===$resumed['revision']&&$library['lists'][0]['pinned']
    &&$library['lists'][0]['id']==$resumed['id']&&!empty($library['lists'][0]['cover']),'pinned document leads library without a new version or lost cover');
expectTurn(!sendCommand($t,$u,$marked,'pin',['pinned'=>false])['pinned'],'unpin document');
$intent=['instruction'=>'第1页提到的城市夜景','slide_id'=>$sample['document']['slides'][1]['slide_id'],'images'=>1,'pages'=>1];
foreach ([[$t,$u+1],[$t+1,$u]] as [$tt,$uu]) {
    foreach (['pin','insert_image'] as $act) {
        try { sendCommand($tt,$uu,$sample,$act,['pinned'=>true]+$intent,$act==='insert_image');throw new Exception('cross-owner action'); }
        catch (InvalidArgumentException) { echo "PASS owner only $act\n"; }
    }
}
foreach ([['slide_id'=>'missing'],['pages'=>2,'images'=>2],['instruction'=>'  '],['selected'=>['x']]] as $bad) {
    try { sendCommand($t,$u,$sample,'insert_image',$bad+$intent,true);throw new Exception('invalid image slot'); }
    catch (InvalidArgumentException) { echo "PASS invalid slot rejected\n"; }
}
$imgArgs=['action'=>'insert_image','project_id'=>$sample['id'],'command_id'=>Deck::id(),'run_id'=>$sample['run_id'],
    'expected_state'=>$sample['state'],'base_revision'=>$sample['revision']]+$intent;
$single=Projects::quote($t,$u,$imgArgs);
expectTurn($single['points']==2&&$single['images']===1,'charge for exactly one illustration without a text generation');
$imgArgs['quote_id']=$single['quote_id'];
NoCharge::$denied=true;
try { Projects::command($t,$u,$imgArgs,['insert_image']);throw new Exception('skipped balance'); }
catch (InvalidArgumentException $e) {expectTurn($e->getMessage()==='insufficient'&&!NoCharge::$jobs,'balance checked before dispatch');}
NoCharge::$denied=false;
$beforeText=NoCharge::$textCalls;
$beforeArt=NoCharge::$count;
Projects::command($t,$u,$imgArgs,['insert_image']);
Projects::command($t,$u,$imgArgs,['insert_image']);
expectTurn(count(NoCharge::$jobs)===1,'one illustration command id queues one job');
while (NoCharge::$jobs) $inserted=runNext($t,$u,$sample['id']);
$pagesAfter=$inserted['document']['slides'];
$newImage=array_pop($pagesAfter[1]['objects']);
expectTurn($inserted['state']==='done'&&$newImage['kind']==='image'&&$newImage['asset_id']&&$pagesAfter===$sample['document']['slides']
    &&NoCharge::$count===$beforeArt+1&&NoCharge::$textCalls===$beforeText,'insert only on selected slide despite a different page number in prompt, once');
// The kernel should use genuine observations to fix a rejected draft in the same quote.
$base=$v['revision'];
$target=$v['document']['slides'][1]['objects'][0]['object_id'];
$unsafe=['tool'=>'propose','message'=>'建议位置调整','changes'=>[['object_id'=>$target,'set'=>['box'=>[-8,12,650,80]]]]];
$correct=['tool'=>'propose','message'=>'建议突出标题','changes'=>[['object_id'=>$target,'set'=>['color'=>'#125060']]]];
NoCharge::$decisions=[['tool'=>'scan_deck','message'=>'对照每页的字号和图层。'],$unsafe,$correct];
sendCommand($t,$u,$v,'collaborate',$payload,true);
while (NoCharge::$jobs) $v=runNext($t,$u,$v['id']);
$last=end(NoCharge::$inputs);
expectTurn($v['state']==='proposal'&&$v['revision']===$base&&$v['turns']===3&&
    $last['last_result']['feedback']['skipped']['invalid']===1&&isset($last['observations'][1]['design_scan'])&&
    $v['proposal']['operations'][0]['field']==='color'&&count($v['execution'])===2&&
    !str_contains(json_encode($v['execution']),'object_id'),'inspect deck, reject bad box, adapt and propose safely within the original quote');
$v=sendCommand($t,$u,$v,'cancel',[]);
NoCharge::$decisions=[['tool'=>'invented_action'],['tool'=>'answer','message'=>'我会保留原稿。']];
$pending=sendCommand($t,$u,$v,'collaborate',$payload+['read_only'=>true],true);
while (NoCharge::$jobs) $v=runNext($t,$u,$v['id']);
expectTurn($pending['focus']==='discuss'&&$v['focus']===null&&$v['turns']===2&&$v['revision']===$base&&
    end(NoCharge::$inputs)['units']['fontSize']==='px'&&end($v['chat'])['kind']==='readonly','recover invalid decision into a grounded answer without write access');
// A reconnect can replay the same command. No second enqueue or extra model turn.
$cmd=['project_id'=>$v['id'],'command_id'=>Deck::id(),'action'=>'collaborate','expected_state'=>$v['state'],
    'base_revision'=>$v['revision'],'run_id'=>$v['run_id']]+$payload;
$cmd['quote_id']=Projects::quote($t,$u,$cmd)['quote_id'];
$start=Projects::command($t,$u,$cmd,['collaborate']);
$again=Projects::command($t,$u,$cmd,['collaborate']);
$events=['revision'=>$v['revision'],'run_id'=>$start['run_id'],'since'=>0];
$poll=Projects::events($t,$u,$v['id'],$events);
expectTurn($poll['activity']==='waiting','queued work does not advertise a running model');
expectTurn($start['run_id']===$again['run_id']&&count(NoCharge::$jobs)===1&&
    !isset($poll['document'])&&$poll===Projects::events($t,$u,$v['id'],$events),'repeated command and polling preserve a single job');
NoCharge::$decisions=[['tool'=>'read_pages','pages'=>[2]],['tool'=>'inspect','page'=>2],
    ['tool'=>'inspect','page'=>1],['tool'=>'read_pages','pages'=>[1]]];
while (NoCharge::$jobs) $v=runNext($t,$u,$v['id']);
$poll=Projects::events($t,$u,$v['id'],['since'=>3]+$events);
expectTurn($v['turns']===4&&count($poll['events'])===1&&$poll['events'][0]['seq']===4&&
    $poll['state']==='done'&&end($poll['chat'])['kind']==='stalled','hard stop at four calls and incremental event replay');

$history=array_fill(0,8,['role'=>'assistant','text'=>str_repeat('长对话',1000)]);
$context=['instruction'=>'给店长汇报','current'=>$first['slide_id'],'selected'=>[$first['objects'][0]['object_id']],
    'scope'=>[$first['slide_id']],'chat'=>$history,'decisions'=>[['revision'=>3,'instruction'=>'保留标题']]];
$book=Projects::book($t,$u,$v['id']);
$numbersBook=$book;
$numbersBook['document']['slides']=[
    ['slide_id'=>'title','objects'=>[['kind'=>'text','text'=>'东店 30%，南店 15%']]],
    ['slide_id'=>'detail','objects'=>[['kind'=>'text','text'=>'明细'],['kind'=>'table','rows'=>[['店','到店','成交'],['南','180','27']]]]],
    ['slide_id'=>'trend','objects'=>[['kind'=>'chart','rows'=>[['店','比率'],['南','0.15']]]],'notes'=>'上周差距 15 个百分点'],
];
$inspect=['instruction'=>'南店成交实际为 36 人，先看影响，别改。','current'=>'trend','selected'=>[],'scope'=>[],'chat'=>[]];
$route=\app\common\service\app\aigc_ppt\Collaboration::step($numbersBook,$inspect,static function($prompt,$data) {
    $refs=$data['numeric_index']['references'];
    expectTurn(array_column($refs,'page')===[1,2,3]&&$refs[1]['table'][0][1][2]==='27'&&$refs[2]['chart'][0][1][1]==='0.15'&&
        str_contains($refs[2]['speaker_notes'],'15'),'read references beyond titles, including tables, charts and speaker notes, on the first call');
    expectTurn($data['seen_pages']===[3]&&!$data['writable']&&!in_array('propose',$data['available_tools'],true),'numeric evidence cannot authorize writes');
    return ['tool'=>'answer','message'=>'成交率应为20%。'];
});
expectTurn($route==='done'&&$inspect['turns']===1&&$inspect['chat'][0]['kind']==='index_numbers','record the scope of the numeric check without an extra model round');
$limited=\app\common\service\app\aigc_ppt\Collaboration::numericReferences($numbersBook['document']['slides'],20);
expectTurn(!$limited['references']&&$limited['omitted_pages']===[1,2,3],'report omitted pages rather than silently truncating evidence');
\app\common\service\app\aigc_ppt\Collaboration::step($book,$context,static function($prompt,$data)use($context){
    expectTurn(!empty($data['history_shortened'])&&count($data['history'])<8&&$data['instruction']===$context['instruction']
        &&$data['decisions']===$context['decisions']&&$data['selection']===$context['selected'],'trim old messages before active scope or accepted decisions');
    return ['tool'=>'answer','message'=>'建议保留标题'];
});
$context=['instruction'=>'核对上传的原始材料，给我两句话。不用改稿。','current'=>$first['slide_id'],'selected'=>[],'scope'=>[],'chat'=>[]];
$prepare=static function($book,&$context) {
    $stage=\app\common\service\app\aigc_ppt\Collaboration::step($book,$context,static function(){ throw new RuntimeException('premature model call'); });
    expectTurn($stage==='assist'&&!empty($context['kernel']['log'])&&!$context['kernel']['used'],'commit evidence before spending a model turn');
};
$prepare($book,$context);
\app\common\service\app\aigc_ppt\Collaboration::step($book,$context,static function($prompt,$data){
    expectTurn($data['sentence_count']===2&&($data['observations'][0]['text']??'')==='南店到店180人，成交27人'&&
        !array_intersect(['read_source','propose','redesign'],$data['available_tools']),'read the single short original document before the answer without a paid search');
    return ['tool'=>'answer','sentences'=>['南店到店180人。','成交27人。'],'message'=>'多余的前言'];
});
expectTurn($context['chat'][1]['text']==="南店到店180人。\n成交27人。",'deliver only the requested spoken sentences');
$oral=['instruction'=>'请给我两句口播。','current'=>'','selected'=>[],'scope'=>[],'chat'=>[],'live_snapshot'=>['completed'=>0]];
$emptyBook=$book;
$emptyBook['document']=Deck::EMPTY;
$emptyBook['brief']['asset_ids']=[];
$route=\app\common\service\app\aigc_ppt\Collaboration::step($emptyBook,$oral,static function($system,$data){
    expectTurn($data['available_tools']===['answer']&&str_contains($system,'"tool":"answer","sentences"'),'expose only a direct response when no evidence tools remain');
    return ['sentences'=>['观察了一次。','要再验证。']];
});
expectTurn($route==='done'&&$oral['turns']===1&&$oral['chat'][0]['text']==="观察了一次。\n要再验证。",'accept bare sentences without granting modification tools');
$classroom=['instruction'=>'给我一句开放式提问。','current'=>'','selected'=>[],'scope'=>[],'chat'=>[],'live_snapshot'=>['completed'=>0]];
$route=\app\common\service\app\aigc_ppt\Collaboration::step($emptyBook,$classroom,static function($system,$data){
    expectTurn($data['sentence_count']===1&&str_contains($system,'只给一个能直接说出口的问句'),'brief the live answer model on the exact classroom question format');
    return ['tool'=>'answer','sentences'=>['你觉得水去哪儿了？请提出几种猜想。']];
});
expectTurn($route==='done'&&$classroom['turns']===1&&$classroom['chat'][0]['text']==='你觉得水去哪儿了？','deliver only the single requested question without a second provider turn');
$status=['instruction'=>'为什么先排第三页？画布上能看到哪几页？用两句话解释。','current'=>'','selected'=>[],'scope'=>[],'chat'=>[],
    'live_snapshot'=>['visible_pages'=>1,'prepared_not_published'=>[3],'prepared_reasons'=>[3=>'requested']]];
$route=\app\common\service\app\aigc_ppt\Collaboration::step($emptyBook,$status,static function($system,$data){
    return ['tool'=>'answer','sentences'=>['已经修改并导出整份文件。','现在三页都已保存。']];
});
expectTurn($route==='done'&&$status['turns']===1&&str_contains($status['chat'][0]['text'],'按你的优先排版要求')&&
    str_contains($status['chat'][0]['text'],'只有第 1 页')&&!str_contains($status['chat'][0]['text'],'导出'),'use confirmed schedule facts if a status answer incorrectly claims a write');
$book['document']['slides'][1]['objects'][0]['fontSize']=16;
$book['document']['slides'][1]['objects'][0]['color']=$book['document']['slides'][1]['background'];
$context=['instruction'=>'请检查整稿，自己选一页给我预览，只改字号和文字颜色。','current'=>$first['slide_id'],'selected'=>[],
    'scope'=>array_column($book['document']['slides'],'slide_id'),'chat'=>[]];
$prepare($book,$context);
$flow=\app\common\service\app\aigc_ppt\Collaboration::step($book,$context,static function($prompt,$data){
    expectTurn(isset($data['readability_options'][2])&&in_array('preview_readability',$data['available_tools'],true)&&
        !in_array('redesign',$data['available_tools'],true),'expose authorized preview from the actual scan');
    return ['tool'=>'preview_readability','page'=>2,'message'=>'建议加强第二页标题。'];
});
expectTurn($flow==='proposal'&&!array_diff(array_column($context['proposal']['operations'],'field'),['fontSize','color']),
    'produce a real preview for the chosen slide without changing content or layout');

// Persisted preferences are deliberate user choices, never copied from generated text.
$other=Projects::create($t,$u,['request_key'=>Deck::id(),'document'=>$v['document']]);
$initial=$v['revision'];
$v=sendCommand($t,$u,$v,'memory',['scope'=>'personal','note'=>'简明表达','memory_version'=>0]);
$v=sendCommand($t,$u,$v,'memory',['scope'=>'project','note'=>'现场主管','memory_version'=>0]);
$read=Projects::detail($t,$u,$other['id']);
expectTurn($v['revision']===$initial&&$read['memory']['personal']['note']==='简明表达'&&$read['memory']['project']['note']==='',
    'personal preferences persist across books and project notes stay private');
foreach ([[$t,$u+1],[$t+1,$u]] as [$tt,$uu]) {
    expectTurn(!\app\common\service\app\aigc_ppt\PptMemory::notes(Projects::owner($tt,$uu)+['id'=>$v['id']]),'scope preferences by both tenant and user');
}
NoCharge::$decisions=[['tool'=>'answer','message'=>'给主管简明汇报。']];
sendCommand($t,$u,$v,'collaborate',$payload+['read_only'=>true],true);
while (NoCharge::$jobs) $v=runNext($t,$u,$v['id']);
expectTurn(end(NoCharge::$inputs)['preferences']===['personal'=>'简明表达','project'=>'现场主管'],'inject saved preferences independently of chat truncation');
$v=sendCommand($t,$u,$v,'memory',['scope'=>'project','note'=>'','memory_version'=>1]);
$v=sendCommand($t,$u,$v,'memory',['scope'=>'personal','note'=>'','memory_version'=>1]);
try {sendCommand($t,$u,$other,'memory',['scope'=>'personal','note'=>'过期','memory_version'=>1]);throw new Exception('stale preference');}
catch(InvalidArgumentException $e){expectTurn(!\app\common\service\app\aigc_ppt\PptMemory::notes(Projects::book($t,$u,$v['id'])),'forget preferences and reject stale writes');}

// Interleave a side question with an independent primary model step, then replay the exact same job.
$main=sendCommand($t,$u,$v,'collaborate',$payload+['read_only'=>true],true);
$question=['project_id'=>$main['id'],'run_id'=>$main['run_id'],'expected_state'=>'assist','action'=>'ask_live',
    'command_id'=>Deck::id(),'base_revision'=>$main['revision'],'instruction'=>'为什么先看这页？','pages'=>1,'images'=>0];
$question['quote_id']=Projects::quote($t,$u,$question)['quote_id'];
$asked=Projects::command($t,$u,$question,['ask_live']);
Projects::command($t,$u,$question,['ask_live']);
expectTurn(count(NoCharge::$jobs)===2&&$asked['asking']&&$asked['run_id']===$main['run_id'],'idempotent side question retains primary cursor and quote');
expectTurn(array_slice(NoCharge::$priorities,-2)===[0,1]&&$asked['live_reply']['phase']==='queued','prioritize a read-only question without changing ordinary job priority');
$listener=\app\common\service\app\aigc_ppt\LiveReply::listener(['tenant_id'=>$t,'user_id'=>$u,'project_id'=>$main['id'],'id'=>999999991,'step'=>0]);
$listener('heartbeat',[]);
$prefix='{"tool":"answer","sentences":["观察只能说明现象。","接下来';
expectTurn(\app\common\service\app\aigc_ppt\LiveReply::preview($prefix)==="观察只能说明现象。\n接下来",'display only answer fields as they arrive');
foreach (['{"tool":"inspect","message":"隐藏"}','{"tool":"answer","message":"已保存修改"}',
    '{"reasoning":"hidden","tool":"answer","message":"hidden"}','{"tool":"answer","message":"<think>"}'] as $raw) {
    expectTurn(\app\common\service\app\aigc_ppt\LiveReply::preview($raw)==='','ignore unsafe live fragments');
}
$side=array_pop(NoCharge::$jobs);
NoCharge::$decisions=[['tool'=>'answer','message'=>'这是主要结论。'],['tool'=>'answer','message'=>'用于对照。']];
$v=runNext($t,$u,$v['id']);
$revision=$v['revision'];
expectTurn($v['asking']&&$v['state']==='done','main job completes without waiting for a read-only question');
$old=$v['document'];
$v=sendCommand($t,$u,$v,'patch',['document'=>$old]);
$call=NoCharge::$textCalls;
StudioWorker::runQueue($side);StudioWorker::runQueue($side);
$v=Projects::detail($t,$u,$v['id']);
$input=end(NoCharge::$inputs);
expectTurn(!$v['asking']&&end($v['conversation'])['answer']==='用于对照。'&&$input['revision']===$revision&&
    $input['writable']===[]&&isset($input['live_snapshot'])&&$v['revision']===$revision+1&&$v['run_id']===$main['run_id']&&
    NoCharge::$textCalls===$call+1,'answer a late question against its own snapshot without writing, replay or reverting the primary');
$main=sendCommand($t,$u,$v,'collaborate',$payload+['read_only'=>true],true);
$v=sendCommand($t,$u,$main,'ask_live',['pages'=>1,'images'=>0,'instruction'=>'这页能展示什么？'],true);
NoCharge::$decisions=[['tool'=>'answer','message'=>'完成核对。'],['tool'=>'bad_read'],['tool'=>'bad_retry']];
for ($i=0;$i<3;$i++) $v=runNext($t,$u,$v['id']);
expectTurn(!$v['asking']&&end($v['conversation'])['status']==='stopped'&&end($v['conversation'])['answer']==='',
    'an exhausted question cannot record a generic fallback as an answer');
$main=sendCommand($t,$u,$v,'collaborate',$payload+['read_only'=>true],true);
$v=sendCommand($t,$u,$main,'ask_live',['pages'=>1,'images'=>0,'instruction'=>'还有其他建议吗？'],true);
$v=sendCommand($t,$u,$v,'cancel',[]);
$call=NoCharge::$textCalls;
while(NoCharge::$jobs) $v=runNext($t,$u,$v['id']);
expectTurn(!$v['asking']&&end($v['conversation'])['status']==='stopped'&&NoCharge::$textCalls===$call,'cancel queued questions before any unused charge');
NoCharge::$denied=true;
try{sendCommand($t,$u,$v,'collaborate',$payload,true);throw new Exception('missing balance check');}
catch(InvalidArgumentException $e){expectTurn($e->getMessage()==='insufficient'&&!NoCharge::$jobs,'insufficient balance creates no run');}
$old=$art['document'];
$old['slides'][1]['background']='#10243A';
$oid='';
foreach ($old['slides'][1]['objects'] as &$o) {
    if (($o['name']??'')==='配图') $oid=$o['object_id'];
    if ($o['kind']==='text') $o['color']='#EEEEEE';
}
unset($o);
$book=['tenant_id'=>$t,'user_id'=>$u,'document'=>$old];
$context=['active_update'=>'后面的图都不要了，改为白底，封面保留','generated'=>array_column($old['slides'],'slide_id'),
    'skipped_slots'=>[['slide_id'=>$old['slides'][1]['slide_id'],'object_id'=>$oid]]];
expectTurn($oid!==''&&\app\common\service\app\aigc_ppt\PaperRevision::propose($book,$context),'interrupted images can transfer into a native revision');
$revised=$context['proposal']['document']['slides'];
expectTurn($old['slides'][0]==$revised[0]&&$revised[1]['background']==='#FFFFFF'&&$book['document']===$old&&
    !in_array($oid,array_column($revised[1]['objects'],'object_id'))&&
    !in_array('文字对比度不足',\app\common\service\app\aigc_ppt\ArtDirection::inspect($revised[1])),'preview changes only the requested sheet and preserves contrast');
$book['document']['slides'][1]['objects'][0]['locked']=true;
expectTurn(!\app\common\service\app\aigc_ppt\PaperRevision::propose($book,$context),'skip locked slides on interrupted background edits');

// Provider and ledger isolation. Only these connection-local tables receive test receipts.
NoCharge::$denied=false;
Db::execute('CREATE TEMPORARY TABLE la_ai_app_task(id INT, tenant_id INT, user_id INT,app_code VARCHAR(40),business_table VARCHAR(80),business_id INT)');
Db::execute('CREATE TEMPORARY TABLE la_ai_consumption_log(create_time INT DEFAULT 0,id INT,app_task_id INT,tenant_id INT,user_id INT,app_code VARCHAR(40),action_code VARCHAR(40),run_status VARCHAR(40),billing_status VARCHAR(40),actual_user_price DECIMAL(12,6),error_code VARCHAR(80))');
foreach (['late','partial','foreign','refunded','timeout'] as $n=>$mode) {
    $partial=$mode==='partial';
    // A discussion no longer authorizes layout calls. Simulate an interrupted
    // composition only on a generation run with its own confirmed quote.
    if ($partial) {
        $request=['request_key'=>Deck::id(),'prompt'=>'制作单页汇报','pages'=>1,'images'=>0];
        $v=Projects::create($t,$u,$request+['quote_id'=>Projects::quote($t,$u,$request)['quote_id']]);
        $run=Projects::run(Projects::book($t,$u,$v['id']));
        expectTurn(isset($run['policy']['models']['layout']),'partial layout has its own authorized model');
    } else $v=discussDraft($t,$u);
    $job=array_shift(NoCharge::$jobs);
    $id=$n+100;
    if($partial){
        $page=['title'=>'批准的原文','summary'=>'结论','notes'=>'','evidence'=>'','rows'=>[],'blocks'=>[]];
        $ctx=['chat'=>[],'plan'=>[$page],'cursor'=>0,'direction'=>[],'design'=>[]];
        Db::name(Projects::RUN)->where('id',$v['run_id'])->update(['context'=>Deck::encode($ctx),'state'=>'compose']);
    }
    $owner=['tenant_id'=>$t,'user_id'=>$u,'app_code'=>'aigc_ppt'];
    Db::name('ai_app_task')->insert($owner+['id'=>$id,'business_table'=>Projects::RUN,'business_id'=>$v['run_id']+($mode==='foreign'?5:0)]);
    Db::name('ai_consumption_log')->insert($owner+['id'=>$id,'app_task_id'=>$id,'action_code'=>$partial?'ppt_layout':'ppt_agent','run_status'=>$partial?'failed':'success','billing_status'=>'settlement_failed','actual_user_price'=>0,'error_code'=>$partial?'provider_stream_incomplete':'settlement_failed']);
    NoCharge::$pending=new \app\common\service\power\TextSettlementPending($id,['content'=>'{"tool":"answer","message":"已核对的回答"}'],['usage_complete'=>!$partial],new RuntimeException('fixture'));
    $calls=NoCharge::$textCalls;
    expectTurn(!StudioWorker::runQueue($job)&&Projects::detail($t,$u,$v['id'])['activity']==='reconciling','hold original receipt '.$mode);
    if($mode==='late'){
        expectTurn(!StudioWorker::runQueue($job),'pending receipt cannot trigger another model turn');
        Db::name('ai_consumption_log')->where('id',$id)->update(['billing_status'=>'settled']);
    }
    if($mode==='refunded')Db::name('ai_consumption_log')->where('id',$id)->update(['billing_status'=>'refunded']);
    for ($k=0;$k<12;++$k) if (StudioWorker::runQueue($job)) break;
    StudioWorker::runQueue($job);
    $v=Projects::detail($t,$u,$v['id']);
    $ok=match($mode){
        'late'=>$v['state']==='done'&&end($v['chat'])['kind']==='readonly'&&in_array('已核对的回答',array_column($v['chat'],'text'),true),
        'partial'=>$v['state']==='failed'&&$v['recovery']['local_pages']===1&&$v['document']['slides'][0]['objects'][0]['text']==='批准的原文'&&!$v['retryable'],
        'refunded'=>$v['state']==='failed'&&$v['retryable'],
        default=>$v['state']==='failed'&&!$v['retryable']&&!$v['document']['slides']
    };
    expectTurn($ok&&NoCharge::$textCalls===$calls+1&&!NoCharge::$jobs,'reconcile without replaying submission '.$mode);
}

$receiptRun=['id'=>97001,'tenant_id'=>$t,'user_id'=>$u,'context'=>['working'=>900]];
Db::name('ai_app_task')->insert($owner+['id'=>210,'business_table'=>Projects::RUN,'business_id'=>97001]);
$entry=$owner+['app_task_id'=>210,'action_code'=>'ppt_writing','run_status'=>'failed','billing_status'=>'refunded','actual_user_price'=>0,'error_code'=>'provider_error'];
Db::name('ai_consumption_log')->insert($entry+['id'=>211,'create_time'=>899]);
expectTurn(!\app\common\service\app\aigc_ppt\StudioReceipt::released($receiptRun),'older refund is unrelated');
Db::name('ai_consumption_log')->insert($entry+['id'=>212,'create_time'=>901]);
expectTurn(\app\common\service\app\aigc_ppt\StudioReceipt::released($receiptRun),'report release only on current scoped step');
Db::name('ai_consumption_log')->insert($entry+['id'=>213,'create_time'=>901]);
expectTurn(!\app\common\service\app\aigc_ppt\StudioReceipt::released($receiptRun),'ambiguous ledger does not authorize replay');

$draft=['prompt'=>"按逐页定稿排版\n开场｜观察池塘\n画面|找一株水草|叶片|纹理",'request_key'=>Deck::id()]+$new;
$calls=NoCharge::$textCalls;
$draft['quote_id']=Projects::quote($t,$u,$draft)['quote_id'];
$v=Projects::create($t,$u,$draft);
$v=runNext($t,$u,$v['id']);
expectTurn($v['state']==='await_plan'&&$v['plan'][1]['blocks']===['叶片','纹理']&&NoCharge::$textCalls===$calls,'respect supplied copy and approval without another writing call');

expectTurn($v['title']==='开场','approved copy uses its heading as project title');
$run=Projects::run(Projects::book($t,$u,$v['id']));
$draftContext=$run['context'];
$draftContext['agenda']=['version'=>1,'held'=>[],'trail'=>[],'nodes'=>[],'attempts'=>['split'=>[1,1]]];
$draftContext['director']=[1=>'split',2=>'split'];
\app\common\service\app\aigc_ppt\PptPlanner::strategy($draftContext,1);
expectTurn(empty($draftContext['agenda']['adapted']),'scheduling alone does not count as adaptation');
\app\common\service\app\aigc_ppt\PptPlanner::observe($draftContext,1,false);
expectTurn(isset($draftContext['agenda']['adapted'][1]),'count only executed adaptations');

$doneBook=Projects::book($t,$u,$v['id']);
$doc=Deck::EMPTY;
foreach ($draftContext['plan'] as $item) $doc['slides'][]=\app\common\service\app\aigc_ppt\ArtDirection::recover($item,false,0,[])['slide'];
Projects::write($doneBook,$doc,'test');
$draftContext['generated']=array_column($doc['slides'],'slide_id');
$draftContext['reflow']=$draftContext['generated'];
$draftContext['resume']='reflow';
$draftContext['recovery']=['state'=>'released','checks'=>1];
$draftContext['uncertain']=true;
$run['policy']['auto_review']=true;
Db::name(Projects::RUN)->where('id',$run['id'])->update(['policy'=>Deck::encode($run['policy'])]);
$run['state']='reflow';
Projects::advance($doneBook,$run,'failed',$draftContext);
$v=Projects::detail($t,$u,$v['id']);
expectTurn($v['can_finish_review']&&!$v['retryable'],'completed pages can be checked without a paid replay');
$stale=$v;$stale['revision']--;
try { sendCommand($t,$u,$stale,'finish_review',[]);throw new RuntimeException('stale accepted'); }
catch (InvalidArgumentException) {expectTurn(true,'stale review finish cannot touch a newer revision');}
$count=NoCharge::$textCalls;
$v=sendCommand($t,$u,$v,'finish_review',[]);
expectTurn($v['agent']['artifact']['interrupted']&&$v['agent']['artifact']['revision']===$v['revision'],'report an interrupted artifact without claiming full review');
expectTurn($v['state']==='done'&&$v['quality']['review_interrupted']&&$v['quality']['benchmark']['deferred']===2&&
    $v['recovery']['state']==='released'&&!NoCharge::$jobs&&$count===NoCharge::$textCalls,'finish locally with deferred list and original receipt');

// A terminal partial verdict on an otherwise complete deck must not send a second request.
$b=Projects::book($t,$u,$v['id']);
$run=Projects::run($b);
$partialCtx=$draftContext;
unset($partialCtx['resume'],$partialCtx['recovery'],$partialCtx['uncertain']);
$partialCtx['reconcile']=['id'=>221,'step'=>$run['step']+1,'checks'=>0,'revision'=>$b['revision'],'role'=>'ppt_vision',
    'start'=>time(),'partial'=>true,'pending'=>true];
Db::name('ai_app_task')->insert($owner+['id'=>221,'business_table'=>Projects::RUN,'business_id'=>$run['id']]);
Db::name('ai_consumption_log')->insert($owner+['id'=>221,'app_task_id'=>221,'action_code'=>'ppt_vision','run_status'=>'failed',
    'billing_status'=>'settlement_failed','actual_user_price'=>0,'error_code'=>'provider_stream_incomplete']);
Projects::advance($b,$run,'jury',$partialCtx);
$job=array_shift(NoCharge::$jobs);
StudioWorker::runQueue($job);StudioWorker::runQueue($job);
$v=Projects::detail($t,$u,$b['id']);
expectTurn($v['state']==='done'&&$v['quality']['review_interrupted']&&$v['recovery']['state']==='partial'&&
    !$v['retryable']&&!NoCharge::$jobs&&$count===NoCharge::$textCalls,'auto finish after an interrupted jury exactly once without retrying the original charge');
$run=Projects::run(Projects::book($t,$u,$b['id']));
$run['state']='jury';
foreach (['receipt'=>1,'working'=>time(),'redesign'=>true,'generated'=>['x']] as $field=>$value) {
    expectTurn(!\app\common\service\app\aigc_ppt\StudioCheck::canFinishReview($b,$run,[$field=>$value]+$draftContext),'local review finish excludes '.$field);
}

$main=sendCommand($t,$u,$v,'collaborate',['pages'=>1,'images'=>0,'slide_id'=>$doc['slides'][0]['slide_id'],'instruction'=>'评价这页的构图','read_only'=>true],true);
$question=['project_id'=>$main['id'],'run_id'=>$main['run_id'],'expected_state'=>'assist','action'=>'ask_live',
    'command_id'=>Deck::id(),'base_revision'=>$main['revision'],'pages'=>1,'images'=>0,'instruction'=>'为什么要用两栏？'];
$question['quote_id']=Projects::quote($t,$u,$question)['quote_id'];
$question['design_advice']=true;
try {Projects::command($t,$u,$question,['ask_live']);throw new RuntimeException('reused quote');}
catch(InvalidArgumentException) { expectTurn(true,'switching to design advice requires fresh pricing'); }
$question['quote_id']=Projects::quote($t,$u,$question)['quote_id'];
Projects::command($t,$u,$question,['ask_live']);
NoCharge::$decisions=[['tool'=>'answer','message'=>'两栏便于比较实验条件。']];
StudioWorker::runQueue(array_pop(NoCharge::$jobs));
$row=Projects::detail($t,$u,$v['id']);
expectTurn(NoCharge::$adviceAction==='ppt_layout'&&end($row['conversation'])['design_advice']&&
    end($row['conversation'])['answer']==='两栏便于比较实验条件。'&&$row['run_id']===$main['run_id']&&
    $row['revision']===$main['revision'],'opted-in design question uses the configured layout role without a write');
try {Projects::quote($t,$u,['action'=>'collaborate']+$question);throw new RuntimeException('routed a write');}
catch(InvalidArgumentException) { expectTurn(true,'do not reroute ordinary collaboration'); }

// The same connection shadows all Agent tables used in this test. No real chat, queue or payment.
class PresentationChatConfig {
    public static function config(int $t):array { return ['status'=>1]; }
    public static function executionConfig(int $t):array { return self::config($t); }
}
if(!class_alias(PresentationChatConfig::class,'app\common\service\app\aigc_llm\AigcLlmService')) throw new RuntimeException('Unable to isolate chat configuration');
Db::execute("CREATE TEMPORARY TABLE la_aigc_llm_session (id INT PRIMARY KEY,tenant_id INT,user_id INT,workspace_key VARCHAR(50),delete_time INT DEFAULT 0)");
Db::execute("CREATE TEMPORARY TABLE la_aigc_llm_agent_run (id INT PRIMARY KEY,tenant_id INT,user_id INT,session_id INT,content TEXT,preferences TEXT,attachments TEXT,status VARCHAR(30),lease_token VARCHAR(40),cancel_requested INT,update_time INT DEFAULT 0,phase VARCHAR(30),message_id INT,reply TEXT,lease_until INT,next_run_time INT)");
Db::execute("CREATE TEMPORARY TABLE la_aigc_llm_agent_event (id INT AUTO_INCREMENT PRIMARY KEY,tenant_id INT,user_id INT,run_id INT,event_type VARCHAR(60),payload TEXT,create_time INT)");
Db::execute("CREATE TEMPORARY TABLE la_aigc_llm_message (id INT PRIMARY KEY,tenant_id INT,user_id INT,session_id INT,role VARCHAR(20),parent_user_message_id INT,content TEXT,delete_time INT DEFAULT 0,update_time INT)");
Db::execute("CREATE TEMPORARY TABLE la_aigc_llm_sensitive_word (tenant_id INT,status INT,word VARCHAR(80),delete_time INT DEFAULT 0)");
Db::execute("CREATE TEMPORARY TABLE la_aigc_llm_agent_step (id INT,tenant_id INT,user_id INT,run_id INT)");
$home=['tenant_id'=>$t,'user_id'=>$u];
Db::name('aigc_llm_session')->insert($home+['id'=>71,'workspace_key'=>'home']);
$brand=\app\common\service\app\aigc_ppt\Assets::add($t,$u,'brand','品牌规范',['text'=>'使用深蓝色']);
$reference=\app\common\service\app\aigc_ppt\Assets::add($t,$u,'reference','设计参考',['text'=>'使用网格布局']);
$sources=[(int)$asset['id'],$brand['id'],$reference['id']];
$opts=AgentPresentation::options($t,$u,['template'=>'report','pages'=>2,'asset_ids'=>$sources,'review_plan'=>true]);
$parent=$home+['id'=>91,'session_id'=>71,'status'=>'running','lease_token'=>'fixture','cancel_requested'=>0,
    'preferences'=>Deck::encode(['_ppt_client'=>true,'_ppt_options'=>$opts]),'attachments'=>'[]','content'=>'给店长做两页汇报，不配图'];
AgentStore::table('run')->insert($parent);
$count=count(NoCharge::$jobs);
$input=['agent_run_id'=>91];
$deny=static function(callable $action,string $case){
    try {$action();throw new RuntimeException('Unexpected success: '.$case);}
    catch(InvalidArgumentException){expectTurn(true,$case);}
};
$import=['request_key'=>Deck::id(),'document'=>$doc,'title'=>'门店演示'];
$calls=NoCharge::$textCalls;
$imported=AgentPresentation::importDeck($t,$u,$import);
expectTurn($imported['title']==='门店演示'&&$imported['revision']===1&&$imported['run_id']===0
    &&AgentPresentation::importDeck($t,$u,$import)['id']===$imported['id']
    &&NoCharge::$textCalls===$calls&&count(NoCharge::$jobs)===$count,'PPTX import is idempotent and never queues a generation');
$deny(fn()=>AgentPresentation::importDeck($t,$u,['document'=>Deck::EMPTY,'request_key'=>Deck::id()]),'empty import cannot create a blank draft');
$deny(fn()=>AgentPresentation::options($t,$u+1,['asset_ids'=>[$brand['id']]]),'another user cannot select a brand');
$deny(fn()=>AgentPresentation::options($t+1,$u,['asset_ids'=>[$reference['id']]]),'another tenant cannot select a reference');
expectTurn(!AgentPresentation::eligible(['attachments'=>'[{}]']+$parent)&&!AgentPresentation::eligible(['preferences'=>'{}']+$parent),'preserve legacy and attachment workflows');
expectTurn(!AgentWorkspaceScope::within(['app'=>'aigc_canvas','project_id'=>1,'page_id'=>'1'],fn()=>AgentPresentation::eligible($parent)),'canvas cannot request a PPT');
foreach ([['template'=>'other'],['style'=>'injected'],['pages'=>-1],['asset_ids'=>['1']],['asset_ids'=>[PHP_INT_MAX]]] as $invalid)
    $deny(fn()=>AgentPresentation::options($t,$u,$invalid),'invalid options or unrelated source');
$args=['title'=>'店长汇报','pages'=>3,'images'=>1,'approach'=>'先比较实际成交率，再列出复核动作。'];
$receipt=AgentPresentation::prepare($parent,$args);
AgentPresentation::prepare($parent,$args);
$call=['id'=>'fixture-call','function'=>['name'=>'prepare_presentation']];
$request=['role'=>'assistant','tool_calls'=>[$call]];
$result=['role'=>'tool','tool_call_id'=>'fixture-call','content'=>AgentStore::encode($receipt)];
$prepared=AgentStore::table('run')->where('id',91)->find();
expectTurn(AgentPresentation::closingReply($prepared,[$request,$result])===$args['approach'],'finish a verified standalone proposal without another model round');
$staleSettings=AgentStore::json($prepared['preferences']);
$staleSettings['_presentation_v1']['pages']=4;
$staleSettings['_presentation_v1']['approach']='第一页开场，第四页结论。';
$oldResult=['content'=>AgentStore::encode(['pages'=>4]+$receipt)]+$result;
$oldRun=['preferences'=>AgentStore::encode($staleSettings)]+$prepared;
expectTurn(str_contains(AgentPresentation::closingReply($oldRun,[$request,$oldResult]),'2 页'),'old worker summary cannot contradict the chosen page count');
expectTurn(AgentPresentation::closingReply($parent,[$request,$result])===null,'no close without a saved proposal');
expectTurn(AgentPresentation::closingReply($prepared,[$request,['content'=>'failed']+$result])===null,'no close on tool error');
expectTurn(AgentPresentation::closingReply($prepared,[$request,['tool_call_id'=>'other']+$result])===null,'match the current tool response');
expectTurn(AgentPresentation::closingReply($prepared,[['tool_calls'=>[$call,$call]]+$request,$result])===null,'mixed actions continue');
expectTurn(AgentPresentation::closingReply(['cancel_requested'=>1]+$prepared,[$request,$result])===null,'cannot complete after cancellation');
$deny(fn()=>AgentPresentation::dispatch($t,$u,$input,false),'no premature confirmation');
AgentStore::update($parent,['status'=>'success']);
$deny(fn()=>AgentPresentation::dispatch($t,$u+1,$input,false),'another user cannot quote');
$deny(fn()=>AgentPresentation::dispatch($t+1,$u,$input,false),'another tenant cannot quote');
$deny(fn()=>AgentPresentation::dispatch($t,$u,$input+['prompt'=>'changed'],false),'client cannot override the prompt');
$proposal=AgentPresentation::view(AgentStore::run($t,$u,91));
expectTurn($proposal['template']==='report'&&$proposal['source_count']===count($sources)&&!isset($proposal['asset_ids']),'legacy worker proposal uses original settings without exposing file IDs');
$quote=AgentPresentation::dispatch($t,$u,$input,false);
expectTurn($quote['images']===0&&$quote['pages']===2&&count(NoCharge::$jobs)===$count,'PPT proposal uses original image constraint and queues nothing');
$deny(fn()=>AgentPresentation::dispatch($t,$u,$input+['quote_id'=>str_repeat('a',32)],true),'reject a stale quote');
$confirmed=$input+['quote_id'=>$quote['quote_id']];
$book=AgentPresentation::dispatch($t,$u,$confirmed,true);
$again=AgentPresentation::dispatch($t,$u,$confirmed,true);
$card=AgentPresentation::view(AgentStore::run($t,$u,91));
$brief=Projects::book($t,$u,(int)$book['id'])['brief'];
expectTurn($brief['style']===$opts['style']&&$brief['asset_ids']===$sources&&$card['review_plan']&&$card['source_count']===count($sources),'owned document, brand, reference, preset and review survive confirmation');
$listed=Projects::lists($t,$u,1,true,'店长汇报')['lists'];
expectTurn($listed&&array_key_exists('cover',$listed[0])&&!isset($listed[0]['document']),'only the cover is returned for the matching library item');
expectTurn($book['id']===$again['id']&&$card['project_id']===$book['id']&&$card['title']==='店长汇报'
    &&!isset($card['key'])&&count(NoCharge::$jobs)===$count+1,'retry and reload retain one owned deck and a single job');
AgentStore::table('run')->insert(['id'=>92]+$parent);
AgentPresentation::prepare(['id'=>92]+$parent,$args);
AgentStore::update(['id'=>92]+$parent,['status'=>'success']);
AgentStore::table('run')->insert(['id'=>93]+$parent);
$deny(fn()=>AgentPresentation::dispatch($t,$u,['agent_run_id'=>92],false),'cannot charge an obsolete unsubmitted proposal');
// A proposal is already a successful chat. Carry its identity across
// non-creating turns without granting any new permission or duplicating jobs.
Db::name('aigc_llm_session')->insert($home+['id'=>72,'workspace_key'=>'home']);
$pilotPrefs=['_task_mode'=>'pilot','_ppt_client'=>true,'_decision_version'=>16];
$sample=['id'=>110,'session_id'=>72,'phase'=>'chat','preferences'=>Deck::encode($pilotPrefs),
    'content'=>'给店长做一份汇报，不配图']+$parent;
AgentStore::table('run')->insert($sample);
AgentPresentation::prepare($sample,['images'=>0]+$args);
AgentStore::update($sample,['status'=>'success']);
$ask=['id'=>111,'status'=>'success','preferences'=>Deck::encode(['_decision_version'=>15]+$pilotPrefs),'content'=>'你会什么']+$sample;
AgentStore::table('run')->insert($ask);
$lookup=static fn()=>AgentContinuity::pendingPresentation($t,$u,72);
expectTurn($lookup()===null,'old text alone is not an authority to restore a quote');
AgentStore::event($ask,'capability.answered',['target'=>'overview']);
expectTurn($lookup()===110,'recover legacy informational follow-up from durable evidence');
$discussion=['id'=>112,'preferences'=>Deck::encode(['_prior_plan'=>110]+$pilotPrefs)] + $sample;
AgentStore::table('run')->insert($discussion);
$source=['agent_run_id'=>110];
$deny(fn()=>AgentPresentation::dispatch($t,$u,$source,false),'cannot confirm during a change');
AgentStore::update($discussion,['status'=>'success']);
expectTurn($lookup()===110&&AgentContinuity::pendingPresentation($t,$u,72,111)===null,'only the session head may relay a proposal');
expectTurn(AgentContinuity::pendingPresentation($t,$u+1,72)===null&&AgentContinuity::pendingPresentation($t+1,$u,72)===null,'scoped pointers');
$quoteBefore=AgentPresentation::dispatch($t,$u,$source,false);
expectTurn($quoteBefore['pages']===3,'follow-up uses original page count');
$replacement=['id'=>113,'content'=>'重新做一份']+$discussion;
AgentStore::table('run')->insert($replacement);
AgentPresentation::prepare($replacement,['title'=>'培训新版','pages'=>2,'images'=>0,'approach'=>'按值班的一天安排培训。']);
AgentContinuity::retire($replacement);
AgentStore::update($replacement,['status'=>'success']);
expectTurn($lookup()===113,'only replacement is current');
$deny(fn()=>AgentPresentation::dispatch($t,$u,$source+['quote_id'=>$quoteBefore['quote_id']],true),'old quote cannot create after replacement');
$withdrawal=['id'=>114,'status'=>'success','preferences'=>Deck::encode(['_prior_plan'=>113]+$pilotPrefs)]+$sample;
AgentStore::table('run')->insert($withdrawal);
AgentContinuity::retire($withdrawal);
expectTurn($lookup()===null&&AgentStore::run($t,$u,113)['status']==='success','withdraw without rewriting prior messages');
$deny(fn()=>AgentPresentation::dispatch($t,$u,['agent_run_id'=>113],false),'no quote after withdrawal');
$accepted=['id'=>115]+$sample;
AgentStore::table('run')->insert($accepted);
AgentPresentation::prepare($accepted,['images'=>0]+$args);
AgentStore::update($accepted,['status'=>'success']);
$followup=['id'=>116,'status'=>'success','preferences'=>Deck::encode(['_prior_plan'=>115]+$pilotPrefs)]+$sample;
AgentStore::table('run')->insert($followup);
$latest=['agent_run_id'=>115];
$estimate=AgentPresentation::dispatch($t,$u,$latest,false);
$verify=$latest+['quote_id'=>$estimate['quote_id']];
$firstJob=AgentPresentation::dispatch($t,$u,$verify,true);
expectTurn($lookup()===null&&str_contains(Projects::book($t,$u,(int)$firstJob['id'])['brief']['prompt'],$args['approach']),'approved structure reaches the work; no open draft remains');
expectTurn(AgentPresentation::dispatch($t,$u,$verify,true)['id']===$firstJob['id']&&count(NoCharge::$jobs)===$count+2,'one new job despite repeat confirmation after a discussion');
// Exercise the real lock, immutable request, stale completion and duplicate delivery boundaries.
$agentPrefs=['_allow_guide'=>true,'_ppt_client'=>true,'_turn'=>['id'=>'image','output'=>'aigc_image'],'mode'=>'auto'];
$active=['id'=>95,'message_id'=>82,'phase'=>'chat','preferences'=>Deck::encode($agentPrefs)]+$parent;
AgentStore::table('run')->insert($active);
foreach ([81=>'user',82=>'assistant'] as $id=>$role)
    Db::name('aigc_llm_message')->insert($home+['id'=>$id,'session_id'=>71,'role'=>$role,'parent_user_message_id'=>81]);
$edit=['run_id'=>95,'session_id'=>71,'content'=>'只写海报标题，暂时别出图','request_id'=>'pilot_revision_12345'];
expectTurn(AgentGuidance::view($active)===['can_guide'=>true],'planning accepts a correction');
$deny(fn()=>AgentGuidance::request($t,$u,['session_id'=>72]+$edit),'reject a different session');
$deny(fn()=>AgentGuidance::request($t,$u+1,$edit),'reject a different owner');
Db::name('aigc_llm_sensitive_word')->insert(['tenant_id'=>$t,'status'=>1,'word'=>'blocked-phrase']);
$deny(fn()=>AgentGuidance::request($t,$u,['content'=>'blocked-phrase']+$edit),'guidance uses the same sensitive word policy');
AgentGuidance::request($t,$u,$edit);
AgentGuidance::request($t,$u,$edit);
expectTurn(AgentGuidance::view($active)===['guide_pending'=>true]&&AgentStore::table('event')->where('run_id',95)->count()===1,'one correction on repeated delivery');
foreach (['failed','needs_review','canceled'] as $status) {
    expectTurn(AgentGuidance::view(['status'=>$status]+$active)===['unapplied_guide'=>$edit['content']],
        'preserve unapplied correction without retry after '.$status);
}
expectTurn(!AgentGuidance::view(['status'=>'failed','user_id'=>$u+1]+$active),'never expose another owner correction');
$deny(fn()=>AgentGuidance::request($t,$u,['content'=>'重复指令']+$edit),'reject changed correction payload');
$deny(fn()=>AgentGuidance::handoff(['lease_token'=>'old']+$active,true),'old worker cannot apply a correction');
expectTurn(AgentGuidance::handoff($active,true),'discard old action before first tool');
$revised=AgentStore::run($t,$u,95);
$settings=AgentStore::json($revised['preferences']);
expectTurn($revised['status']==='queued'&&$revised['lease_token']===''&&$settings['mode']==='ask'&&$settings['_turn']===$agentPrefs['_turn']
    &&str_ends_with($revised['content'],$edit['content'])&&Db::name('aigc_llm_message')->where('id',81)->value('content')===$revised['content'],'retain original turn, selected tool and amended goal with automatic generation disabled');
AgentGuidance::request($t,$u,$edit);
expectTurn(!AgentGuidance::handoff($revised,true)&&AgentStore::table('event')->where('run_id',95)->count()===2,'one replan even after reconnect');
expectTurn(AgentGuidance::view(['status'=>'failed']+$revised)===['guided_content'=>$revised['content']],'already applied corrections never ask for a duplicate submission');
$many=['id'=>97,'preferences'=>Deck::encode(['_guide_v2'=>true]+$agentPrefs)]+$active;
AgentStore::table('run')->insert($many);
$one=['run_id'=>97,'request_id'=>'pilot_revision_67890','content'=>'只做三页']+$edit;
$two=['run_id'=>97,'request_id'=>'pilot_revision_67891','content'=>'把最后一页改为行动建议']+$edit;
AgentGuidance::request($t,$u,$one);
expectTurn(AgentGuidance::handoff($many,true),'first adjustment wins before seal');
$next=AgentStore::run($t,$u,97);
expectTurn(AgentGuidance::view($next)['can_guide']&&AgentGuidance::view($next)['guide_version']===1,'next correction offered');
AgentGuidance::request($t,$u,$two);
AgentGuidance::request($t,$u,$one);
expectTurn(AgentGuidance::view(['status'=>'canceled']+$next)['unapplied_guide']===$two['content'],'cancellation keeps pending second correction');
expectTurn(AgentGuidance::handoff($next,true),'second adjustment wins before seal');
$next=AgentStore::run($t,$u,97);
expectTurn(AgentGuidance::view($next)['guide_version']===2&&str_ends_with($next['content'],$two['content'])&&substr_count($next['content'],$one['content'])===1,'ordered versions after delayed duplicate');
expectTurn(!AgentGuidance::handoff($next,true)&&empty(AgentGuidance::view($next)['can_guide']),'sealed decision remains final');
AgentGuidance::request($t,$u,$one);
$deny(fn()=>AgentGuidance::request($t,$u,['request_id'=>'pilot_revision_67892']+$one),'sealed decision rejects new adjustments');
$deny(fn()=>AgentGuidance::request($t,$u,['content'=>'篡改']+$one),'stale identity cannot carry a different payload');
$sealed=['id'=>96]+$active;
AgentStore::table('run')->insert($sealed);
expectTurn(!AgentGuidance::handoff($sealed,true)&&!AgentGuidance::view($sealed),'first tool decision closes the adjustment window');
$deny(fn()=>AgentGuidance::request($t,$u,['run_id'=>96]+$edit),'never replace a committed tool decision');
expectTurn(!AgentGuidance::view(['cancel_requested'=>1]+$active)&&!AgentGuidance::view(['status'=>'success']+$active),'stop and terminal states cannot be amended');
Db::name('aigc_llm_session')->where('id',71)->update(['delete_time'=>time()]);
$deny(fn()=>AgentPresentation::dispatch($t,$u,$confirmed,true),'deleted session cannot reopen a delegated project');

// The confirmed chat brief goes through every actual queue stage. The model
// fixture deliberately invents one number and numbers its list captions.
NoCharge::$writingFixture=[
    ['title'=>'新人入职培训','summary'=>'从准备到实践'],
    ['title'=>'入职准备','blocks'=>['01 账号与设备','02 办公环境','03 制度与流程','04 资料清单']],
    ['title'=>'团队协作','summary'=>'先对齐分工。成功率提升99%。','notes'=>'介绍各岗位。平均节省99小时。'],
    ['title'=>'首周行动','blocks'=>['了解团队目标','和同事复盘进展']]
];
$brief=['request_key'=>Deck::id(),'prompt'=>'制作四页新人培训PPT，不生图。','pages'=>4,'images'=>0,'brief_confirmed'=>true,'review_plan'=>false];
$admission=Projects::quote($t,$u,$brief);
$result=Projects::create($t,$u,$brief+['quote_id'=>$admission['quote_id']],$brief['prompt']);
$states=[];
while (NoCharge::$jobs&&count($states)<32) {
    $result=runNext($t,$u,$result['id']);
    $states[]=$result['state'];
}
expectTurn($result['state']==='done'&&!array_intersect(['brief','await_plan','await_answer'],$states)
    &&count($result['document']['slides'])===4&&count($result['quality']['slides'])===4,
    'four editable pages pass native quality checks with no intake, outline or review interruption');
$content=Deck::encode($result['document']);
foreach (['账号与设备','办公环境','制度与流程','资料清单','先对齐分工'] as $caption)
    expectTurn(str_contains($content,$caption),'the finished deck retains '.$caption);
expectTurn(!str_contains($content,'[XX]')&&!str_contains($content,'99%')&&!str_contains($content,'99小时'),
    'unverified generated figures are omitted from visible copy and speaker notes');
