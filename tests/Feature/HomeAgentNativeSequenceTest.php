<?php
declare(strict_types=1);

use app\common\service\agent\{TaskPlanner,TurnInput};
use app\common\service\app\aigc_llm\agent\{
    AgentExecutionService as E,AgentStore as S,AgentGuidance as G,AgentTextAdmission,
    AgentDocumentReader,AgentDialogueDecision,AgentContinuity,AgentRecovery,AgentReplyService,AgentSequenceService
};
use app\common\service\storage\Driver;
use think\facade\Db;

require dirname(__DIR__,2).'/vendor/autoload.php';
(new think\App())->initialize();
require dirname(__DIR__).'/Support/HomeAgentFixture.php';
set_exception_handler(static function(Throwable $error){
    fwrite(STDERR,$error->getMessage().' at line '.$error->getLine().PHP_EOL);
    exit(1);
});
function demand(bool $value,string $message): void { if (!$value) throw new RuntimeException($message); }
$db=config('database.connections.mysql');
demand(PHP_SAPI==='cli'&&$db['hostname']==='127.0.0.1'&&in_array($db['database'],['x_cn','z_cn'],true),'Local rollback only');
// Exercise the frozen v16 contract and the creative pilot independently of the local default.
$creative=in_array($argv[1]??'',['creative','v18'],true);
\think\facade\Config::set(['pilot'=>'1','observe'=>'','native_protocols'=>'openai_chat openai_responses anthropic_messages',
    'decision_version'=>($argv[1]??'')==='v18'?18:($creative?17:16)],'agent_engine');
request()->tenantId=1;
request()->userId=1;
request()->userInfo=['tenant_id'=>1,'user_id'=>1];

// Serialize and reopen actual DOCX files but never write to configured object storage.
final class WordSink
{
    public static array $texts=[];
    private string $path;
    public function setUploadFileByReal(string $path, ?string $downloadName=null): void { $this->path=$path; }
    public function upload(string $dir): bool
    {
        self::$texts[]=AgentDocumentReader::extract($this->path,'result.docx');
        return true;
    }
    public function getFileName(): string { return bin2hex(random_bytes(12)).'.docx'; }
}
final class ScriptedTurn
{
    public static array $calls=[];
    public static array $next=[];
    public static function generate(array $run,array $params,...$tail): array
    {
        self::$calls[]=$params;
        $result=array_shift(self::$next);
        if (is_callable($result)) $result=$result($run,$params,$tail[0]??null);
        if (!$result) throw new InvalidArgumentException('Unexpected additional model call');
        return $result;
    }
}
foreach ([AgentTextAdmission::class=>ScriptedTurn::class,Driver::class=>WordSink::class] as $actual=>$mock) {
    demand(!class_exists($actual,false)&&class_alias($mock,$actual),'Could not isolate '.$actual);
}
function callTurn(string $name,array $payload): array
{
    return ['content'=>'','finish_reason'=>'tool_calls','tool_calls'=>[
        ['id'=>bin2hex(random_bytes(5)),'type'=>'function','function'=>['name'=>$name,'arguments'=>S::encode($payload)]]
    ]];
}
function submitTurn(string $text,int $session=0,array $extra=[]): int
{
    static $prefs;
    $prefs??=HomeAgentFixture::preferences();
    return (int)E::submit(1,1,$extra+['task_client'=>'pc-v2','session_id'=>$session,'preferences'=>$prefs,
        'request_id'=>'v2-native-'.bin2hex(random_bytes(12)),'content'=>$text])['id'];
}
function guideTurn(array $run,string $text,int $stage=2): void
{
    G::request(1,1,['run_id'=>$run['id'],'session_id'=>$run['session_id'],'content'=>$text,
        'request_id'=>'v2-change-'.md5($text),'guide_stage'=>$stage]);
}
function workTurn(int $id,string $expected): array
{
    demand(E::tick(1,$id)===1,'run not claimed');
    $row=E::detail(1,1,$id);
    demand($row['status']===$expected,'turn at '.debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS,1)[0]['line'].' expected '.$expected.', got '.$row['status'].' '.$row['error']);
    demand($row['task']['charges']['calls']===0,'unexpected external call');
    return $row;
}
function nativeNames(array $params): array
{
    return array_column(array_column($params['tools']??[],'function'),'name');
}

$separator="\n\n补充要求\n";
$literal='第一行'.$separator.'这些是原文';
$edit=['stage'=>1,'id'=>42,'text'=>'保留原文'];
$input=TurnInput::fromEvents($literal.$separator.'保留原文',['initial'=>$literal,'items'=>[$edit]],$separator);
demand($input->current()==='保留原文'&&$input->changes(1)===['保留原文']&&$input->changes(2)===[],'split a literal separator');
foreach ([[$edit,$edit],[['stage'=>0]+$edit],[['text'=>'伪造']+$edit]] as $bad) {
    try {
        TurnInput::fromEvents($literal.$separator.'保留原文',['initial'=>$literal,'items'=>$bad],$separator);
        throw new RuntimeException('accepted unverified history');
    } catch (InvalidArgumentException) {}
}
$stage=['tool_code'=>'aigc_image','title'=>'海报','instruction'=>'根据通知准备海报'];
$later=['tool_code'=>'aigc_video','title'=>'片头','instruction'=>'以第二件作品为准准备片头'];
$first=['title'=>'内部安排','text'=>'原始排班表。周五在南门。'];
$replacement=['title'=>'对外通知','text'=>'周日在西门集合。','replace'=>'第二步换成 Word 通知'];
$video=callTurn('draft_aigc_video',['title'=>'片头','parameters'=>['prompt'=>'周日西门开场，暖色','ratio'=>'16:9']]);
Db::startTrans();
try {
    if (($argv[1]??'')==='v18') {
        $request='给我做一份元旦节放假通知。';
        $intent=['creation_intent'=>['id'=>'document','word_template'=>'holiday-v1']];
        $wordRun=submitTurn($request,0,$intent);
        ScriptedTurn::$next[]=static function($run,$params) {
            $names=nativeNames($params);
            demand(in_array('save_document',$names,true) && $params['tool_choice']==='required','template order allowed a text-only reply');
            $schema=$params['tools'][array_search('save_document',$names,true)]['function']['parameters'];
            $props=(array)$schema['properties'];
            $fields=((array)$props['layout']['properties'])['fields']['required'];
            $values=array_fill_keys($fields,'');
            $values['标题']='元旦节放假通知';
            $values['通知正文']='现将元旦假期安排通知如下。';
            return callTurn('save_document',['title'=>$values['标题'],'text'=>$values['通知正文'],
                'layout'=>['fields'=>$values],'reply_on_success'=>'Word 草稿已生成，放假时间和值班安排可继续填写。']);
        };
        $done=workTurn($wordRun,'success');
        $files=S::owner('artifact',1,1)->where(['run_id'=>$wordRun,'kind'=>'document'])->select()->toArray();
        demand(count($files)===1 && str_contains(WordSink::$texts[0],'现将元旦假期安排通知如下'),'no readable template document');
        $data=S::json($files[0]['data']);
        demand($data['format']==='docx' && $data['word_template']['values']['放假时间']==='' && $data['file_id'],'missing facts or file identity');
        foreach (['这个放假通知怎么写？','如果要做一份放假通知，需要什么资料？','先别生成，只解释放假通知'] as $query) {
            $id=submitTurn($query,0,$intent);
            ScriptedTurn::$next[]=static function($run,$params) {
                $answer='可以先了解模板的填写位置。';
                return in_array('answer_document_question',nativeNames($params),true)
                    ?callTurn('answer_document_question',['text'=>$answer]):['content'=>$answer,'finish_reason'=>'stop'];
            };
            workTurn($id,'success');
            demand(S::owner('artifact',1,1)->where('run_id',$id)->count()===0,'template consultation created a file');
        }
        // Resume a thread with a focused artifact through the multi-round reader, as happens
        // after a longer exchange. The contract does not depend on the wording or template name.
        $continueWord=static function(string $text)use($done,$wordRun): int {
            $id=submitTurn($text,(int)$done['session_id'],['creation_intent'=>['id'=>'document']]);
            $prefs=S::json(S::run(1,1,$id)['preferences']);
            $prefs['_topic']=['version'=>1,'decision'=>'continue','root_run_id'=>$wordRun];
            S::table('run')->where('id',$id)->update(['preferences'=>S::encode($prefs)]);
            return $id;
        };
        foreach (['重新给我创建一个','没看到文件啊','Send the editable copy again.'] as $i=>$followup) {
            $id=$continueWord($followup);
            ScriptedTurn::$next[]=static function($run,$params)use($i) {
                demand($params['tool_choice']==='required' && in_array('create_document',nativeNames($params),true),'reader allowed prose to finish a Word turn');
                $patch=$i===0?['落款单位'=>'行政部']:(object)[];
                return callTurn('create_document',['payload'=>['title'=>'放假安排','content'=>'见模板正文','layout'=>['fields'=>$patch]],
                    'reply_on_success'=>'文档已保存。']);
            };
            $view=workTurn($id,'success');
            $file=S::owner('artifact',1,1)->where(['run_id'=>$id,'kind'=>'document'])->find();
            demand($file && S::json($file['data'])['file_id']!==$data['file_id']
                && in_array((int)$file['id'],$view['stages'][0]['artifact_ids'],true),'new reply missing its own file card');
            $body=end(WordSink::$texts);
            demand(str_contains($body,'行政部') && str_contains($body,'现将元旦假期安排通知如下'),'lost prior fields on re-export');
        }
        $newTopic=submitTurn('换个话题，给我做一份供应商交接清单。',(int)$done['session_id'],['creation_intent'=>['id'=>'document']]);
        ScriptedTurn::$next[]=static function($run,$params) {
            demand(!isset(S::json($run['preferences'])['_word_template']),'new topic inherited a prior template');
            demand(!in_array('answer_document_question',nativeNames($params),true),'receipt-free answer offered for a file order');
            return callTurn('answer_document_question',['text'=>'文件给你做好了，直接下载《交接清单.docx》。']);
        };
        $rejected=workTurn($newTopic,'failed');
        demand(!$rejected['stages'][0]['artifact_ids'] && !str_contains($rejected['reply'],'交接清单.docx'),'ungrounded file delivery');
        $id=$continueWord('请把这一版留给我');
        $claim='已重新创建 Word 文档《通知.docx》。';
        ScriptedTurn::$next[]=['content'=>$claim,'finish_reason'=>'stop'];
        $failed=workTurn($id,'failed');
        demand(!str_contains($failed['reply'],$claim) && !S::owner('artifact',1,1)->where('run_id',$id)->count(),'prose became an attachment');
        $id=submitTurn('Draft a supplier onboarding checklist.',0,['creation_intent'=>['id'=>'document']]);
        ScriptedTurn::$next[]=static function($run,$params) {
            demand($params['tool_choice']==='required','untemplated request allowed an unverified completion');
            return callTurn('save_document',['title'=>'Supplier checklist','text'=>'Confirm the delivery address.']);
        };
        $blank=workTurn($id,'success');
        demand(count($blank['stages'][0]['artifact_ids'])===1 && str_contains(end(WordSink::$texts),'Confirm the delivery address.'),'missing untemplated Word');
        // A text-only transport receives structured JSON decisions. A fabricated reply still
        // cannot stand in for the document action or leak through an incremental preview.
        $id=submitTurn('请整理一份内部指南',0,['creation_intent'=>['id'=>'document']]);
        $prefs=S::json(S::run(1,1,$id)['preferences']);
        unset($prefs['_decision_channel']);
        S::table('run')->where('id',$id)->update(['preferences'=>S::encode($prefs)]);
        ScriptedTurn::$next[]=static function($run,$params,$listen)use($claim) {
            $body=S::encode(['action'=>'reply','text'=>$claim]);
            $listen('delta',['delta'=>substr($body,0,-2)]);
            return ['content'=>$body,'finish_reason'=>'stop'];
        };
        $failed=workTurn($id,'failed');
        demand(!str_contains($failed['reply'],$claim) && !$failed['stages'][0]['artifact_ids'],'unverified JSON reply survived');
        echo "PASS first draft, consultations and three follow-ups with new receipt-backed cards; ignored tool choice rejected\n";
        if (in_array('--word-draft',$argv,true)) return;
        WordSink::$texts=[];
        ScriptedTurn::$calls=[];
    }
    $id=submitTurn('先导出一份周五南门的内部排班 Word，然后制作海报，最后用第二件作品做视频。');
    ScriptedTurn::$next[] = callTurn('save_document',$first+['then'=>[$stage,$later]]);
    $initial=workTurn($id,'queued');
    demand($initial['sequence']['progress']===['completed'=>1,'current'=>2,'total'=>3],'first receipt count');
    demand(count(WordSink::$texts)===1&&str_contains(WordSink::$texts[0],'周五在南门'),'document 1 not readable');
    demand($initial['reply_version']>0,'missing reply revision');
    try {
        guideTurn($initial,'这条来自过期页面',1);
        demand(false,'accepted stale stage');
    } catch (InvalidArgumentException $e) {
        demand(str_contains($e->getMessage(),'已过本次调整时机'),'unexpected stage rejection');
    }
    ScriptedTurn::$next[]=static function($run)use($stage){
        foreach (['第二步换成 Word 通知，改到周六','改到周日西门，第三步照旧','改到周日西门，第三步照旧'] as $text) guideTurn($run,$text);
        return callTurn('draft_aigc_image',['title'=>$stage['title'],'parameters'=>['prompt'=>'过期的海报']]);
    };
    $merged=workTurn($id,'queued');
    demand(!$merged['steps']&&$merged['guide_version']===1,'superseded proposal persisted');
    demand($merged['reply_version']>$initial['reply_version'],'stale reset');
    // Stage two is still active. An edit for the previous version of
    // that same stage must not overwrite the newly accepted instructions.
    foreach ([0,'0',true,[],null] as $stale) {
        try {
            G::request(1,1,['run_id'=>$id,'session_id'=>$merged['session_id'],'content'=>'周二见',
                'request_id'=>'v2-old-'.bin2hex(random_bytes(10)),'guide_stage'=>2,'guide_version'=>$stale]);
            demand(false,'accepted stale guide version');
        } catch (InvalidArgumentException $e) {
            demand(str_contains($e->getMessage(),'已有新的修改'),'unexpected version rejection');
        }
    }
    demand(count($merged['guide_thread']['items'])===2,'lost or duplicated edits');
    ScriptedTurn::$next[]=callTurn('save_document',$replacement);
    $changed=workTurn($id,'queued');
    $request=end(ScriptedTurn::$calls);
    $policy=$creative?'你是用户的创作搭档。':AgentDialogueDecision::authoringInstructions(['_decision_channel'=>'native','_decision_version'=>6],'');
    demand(trim($policy)!==''&&substr_count($request['system_prompt'],$policy)===1,'missing or duplicate authoring guidance');
    demand(AgentDialogueDecision::authoringInstructions(['_decision_channel'=>'native','_decision_version'=>5],'old')==='old'
        &&AgentDialogueDecision::authoringInstructions([],'legacy')==='legacy','changed a prior model request');
    $words=implode("\n",array_column($request['messages'],'content'));
    demand(in_array('save_document',nativeNames($request),true)&&str_contains($words,'"stage":2')
        &&str_contains($words,'原始排班表')&&str_contains($words,'改到周日西门，第三步照旧'),'no editable stage evidence');
    demand($changed['sequence']['progress']===['completed'=>2,'current'=>3,'total'=>3]
        &&$changed['sequence']['completed']===['对外通知']&&$changed['sequence']['active']==='片头','replaced wrong part of plan');
    demand(count(WordSink::$texts)===2&&str_contains(WordSink::$texts[1],'周日在西门集合'),'document 2 not readable');
    demand($changed['reply_version']>$merged['reply_version'],'stale replacement');
    guideTurn($changed,'改到周日西门，第三步照旧',2);
    demand(empty(E::detail(1,1,$id)['guide_pending']),'retry moved an accepted edit to the next stage');
    ScriptedTurn::$next[]=$video;
    $review=workTurn($id,'awaiting_confirmation');
    $request=end(ScriptedTurn::$calls);
    $words=implode("\n",array_column($request['messages'],'content'));
    demand(!in_array('save_document',nativeNames($request),true)&&!in_array('draft_aigc_image',nativeNames($request),true)
        &&str_contains($words,'周日在西门集合')&&!str_contains($words,'原始排班表'),'stage reused old document or inherited authority');
    demand(count($review['steps'])===1&&$review['steps'][0]['tool_code']==='aigc_video'&&!(int)$review['steps'][0]['task_id'],'unapproved generation');
    demand(count($review['stages'])===3&&count(ScriptedTurn::$calls)===4,'stage replay');
    demand($review['can_confirm']===true,'normal proposal cannot be confirmed');
    $limited=submitTurn('先看一份周日西门片头的横屏视频方案。',0,['pilot_limit'=>1]);
    ScriptedTurn::$next[]=$video;
    $preview=workTurn($limited,'awaiting_confirmation');
    demand($preview['can_confirm']===false,'a preview offered to charge for media');
    demand(str_contains(end(ScriptedTurn::$calls)['system_prompt'],'本轮有输出限额')===$creative
        && !str_contains($request['system_prompt'],'本轮有输出限额'),'limited prompt escaped the pilot boundary');
    if ($creative) {
        $short=submitTurn('请写一份社团活动的文字提纲。',0,['pilot_limit'=>1]);
        $n=count(ScriptedTurn::$calls);
        ScriptedTurn::$next[]=static function($run,$params,$listen){
            $listen('delta',['delta'=>'一、开场，二、']);
            return ['finish_reason'=>'length','content'=>'一、开场，二、'];
        };
        $truncated=workTurn($short,'failed');
        demand(count(ScriptedTurn::$calls)===$n+1 && empty($truncated['steps'])
            && $truncated['reply']==='' && str_contains($truncated['error'],'输出上限'),'cut-off text was accepted or retried');
    }
    try {
        E::confirm(1,1,$limited,$preview['approval_hash']);
        throw new RuntimeException('limited plan was submitted');
    } catch (InvalidArgumentException $e) {
        demand($e->getMessage()==='限额试点仅允许查看媒体方案','unexpected confirmation guard');
    }
    demand(S::run(1,1,$limited)['status']==='awaiting_confirmation','rejected confirmation changed the draft');
    $id=submitTurn('导出一个值班日期的 Word 文件');
    ScriptedTurn::$next[]=callTurn('save_document',$first);
    $word=workTurn($id,'success');
    $sid=(int)$word['session_id'];
    $id=submitTurn('那份文件里是什么时间？',$sid);
    $n=count(ScriptedTurn::$calls);
    ScriptedTurn::$next[]=['finish_reason'=>'stop','content'=>'周五。'];
    $answer=workTurn($id,'success');
    $request=end(ScriptedTurn::$calls);
    demand(count(ScriptedTurn::$calls)===$n+1&&$answer['reply']==='周五。'
        &&str_contains(S::encode($request['messages']),'原始排班表'),'single saved Word forced routing or lost body');
    demand(str_contains(implode("\n",array_column($request['messages'],'content')),S::encode(['kind'=>'document']+$first)),
        'a saved document lost the distinction between title and body');
    $newId=submitTurn('换个话题，解释一下什么是留白。',$sid);
    ScriptedTurn::$next[]=['finish_reason'=>'stop','content'=>'留白让主体更清晰。'];
    workTurn($newId,'success');
    demand(!str_contains(S::encode(end(ScriptedTurn::$calls)['messages']),'原始排班表'),'new topic saw previous file');
    $id=submitTurn('先把通知保存为 Word，再把摘要导出成第二份 Word。');
    ScriptedTurn::$next[]=callTurn('save_document',$first+['then'=>[['tool_code'=>'document','title'=>'摘要','instruction'=>'把第一份压缩成摘要']]]);
    workTurn($id,'queued');
    ScriptedTurn::$next[]=callTurn('save_document',['title'=>'摘要','text'=>'周五南门']);
    $done=workTurn($id,'success');
    demand($done['sequence']['state']==='completed'&&$done['sequence']['progress']===['completed'=>2,'current'=>null,'total'=>2],'document continuation');
    demand(count(WordSink::$texts)===5,'duplicate write');
    // A clarification finishes its chat turn only. The new user message
    // supplies the missing detail. Do not recreate the already saved Word.
    $pausedId=submitTurn('把排班存成一份 Word，然后根据它做海报，最后拿海报做视频。');
    ScriptedTurn::$next[]=callTurn('save_document',$first+['then'=>[$stage,$later]]);
    workTurn($pausedId,'queued');
    ScriptedTurn::$next[]=['finish_reason'=>'stop','content'=>'海报用哪个品牌色？'];
    $pause=workTurn($pausedId,'success');
    demand($pause['sequence']['state']==='needs_input'&&count(WordSink::$texts)===6,'clarification consumed a step');
    $sid=(int)$pause['session_id'];
    $resumedId=submitTurn('用冷蓝色，继续做海报，后面的安排不变。先给我看方案。',$sid);
    $priorCalls=count(ScriptedTurn::$calls);
    ScriptedTurn::$next[]=callTurn('draft_aigc_image',['title'=>'海报','parameters'=>['prompt'=>'冷蓝色，周五南门'],'then'=>[$later]]);
    $continued=workTurn($resumedId,'awaiting_confirmation');
    if (($argv[1]??'')==='v18') {
        $resumedPrefs=S::json(S::run(1,1,$resumedId)['preferences']);
        demand(array_column($resumedPrefs['_deliverables'],'kind')===['poster','video'],'lost unfinished deliverables or repeated Word');
    }
    $wire=S::encode(end(ScriptedTurn::$calls)['messages']);
    demand(str_contains($wire,'unfinished'),'lost basis for handoff');
    demand(count(ScriptedTurn::$calls)===$priorCalls+1&&str_contains($wire,'needs_input')&&str_contains($wire,'以第二件作品为准准备片头')
        &&str_contains($wire,'原始排班表')&&str_contains($wire,'冷蓝色'),'did not project an unfinished and authorized plan');
    demand(count(WordSink::$texts)===6&&count($continued['steps'])===1
        &&$continued['sequence']['pending']===['片头']&&!$continued['steps'][0]['task_id'],'restarted delivered work or charged for media');
    $question=submitTurn('冷蓝和暖色哪种更容易看清？只讨论。',$sid);
    ScriptedTurn::$next[]=['finish_reason'=>'stop','content'=>'要看文字和底色的明暗对比。'];
    workTurn($question,'success');
    $unchanged=E::detail(1,1,$resumedId);
    demand($unchanged['status']==='awaiting_confirmation'&&$unchanged['approval_hash']===$continued['approval_hash']
        &&$unchanged['sequence']['pending']===['片头']&&!$unchanged['steps'][0]['task_id'],'side question consumed or retired a live plan');
    $reset=submitTurn('换个话题，推荐一本植物图鉴。',$sid);
    ScriptedTurn::$next[]=['finish_reason'=>'stop','content'=>'可以先从本地植物图鉴读起。'];
    workTurn($reset,'success');
    $wire=S::encode(end(ScriptedTurn::$calls)['messages']);
    demand(!str_contains($wire,'unfinished')&&!str_contains($wire,'冷蓝色')&&!str_contains($wire,'原始排班表'),'new topic inherited unfinished steps');
    $videoId=submitTurn('为旧书交流会设计一个蓝色海浪短视频，先给我方案。');
    ScriptedTurn::$next[]=$video;
    $old=workTurn($videoId,'awaiting_confirmation');
    $sid=(int)$old['session_id'];
    $change='视频不做了，改为单张插图，先看方案。';
    // A preview-only turn cannot even offer cancellation on v17.
    $incomplete=submitTurn($creative?'视频不做了，改为单张插图。':$change,$sid);
    ScriptedTurn::$next[]=callTurn('cancel_draft_only',['withdraw'=>'视频不做了']);
    $refused=workTurn($incomplete,'success');
    $names=nativeNames(end(ScriptedTurn::$calls));
    demand(end(ScriptedTurn::$calls)['tool_choice']===($creative?'auto':'required')&&in_array('keep_draft_and_answer',$names,true)===!$creative
        &&in_array('cancel_draft_only',$names,true)&&!in_array('withdraw_draft',$names,true)
        &&in_array('draft_aigc_image',$names,true),'incorrect pending-decision contract');
    demand($refused['prior_plan']['status']==='awaiting_confirmation'&&
        E::detail(1,1,$videoId)['approval_hash']===$old['approval_hash'],'partial cancellation destroyed the plan');
    $aside=submitTurn('蓝色为什么适合这次活动？',$sid);
    ScriptedTurn::$next[]=$creative?['finish_reason'=>'stop','content'=>'它呼应翻开的书浪。']:callTurn('keep_draft_and_answer',['text'=>'它呼应翻开的书浪。']);
    $kept=workTurn($aside,'success');
    demand($kept['prior_plan']['status']==='awaiting_confirmation'&&$kept['reply']==='它呼应翻开的书浪。'
        &&E::detail(1,1,$videoId)['approval_hash']===$old['approval_hash'],'reply altered a real pending proposal');
    $swap=submitTurn($change,$sid);
    ScriptedTurn::$next[]=callTurn('draft_aigc_image',['title'=>'交流会','parameters'=>['prompt'=>'书页化为海浪']]);
    $replacementPlan=workTurn($swap,'awaiting_confirmation');
    if ($creative) demand(!in_array('cancel_draft_only',nativeNames(end(ScriptedTurn::$calls)),true),'preview allowed cancellation');
    demand($replacementPlan['prior_plan']['status']==='canceled'&&count($replacementPlan['steps'])===1
        &&$replacementPlan['steps'][0]['tool_code']==='aigc_image'&&!$replacementPlan['steps'][0]['task_id']
        &&!E::detail(1,1,$videoId)['steps'][0]['task_id'],'failed atomic replacement');
    $cancel=submitTurn('撤销刚才的插图方案。',$sid);
    ScriptedTurn::$next[]=callTurn('cancel_draft_only',['withdraw'=>'撤销刚才的插图方案']);
    demand(workTurn($cancel,'success')['prior_plan']['status']==='canceled','standalone cancellation failed');
    foreach (['needs_review','failed'] as $failure) {
        $initial=submitTurn('周末读书会做一张橙色小船的图，先出方案。');
        ScriptedTurn::$next[]=callTurn('draft_aigc_image',['title'=>'读书会','parameters'=>['prompt'=>'橙色纸船']]);
        $proposal=workTurn($initial,'awaiting_confirmation');
        $scope=['run_id'=>$initial,'id'=>$proposal['steps'][0]['id']];
        S::owner('step',1,1)->where($scope)->update(['status'=>$failure]);
        S::owner('run',1,1)->where('id',$initial)->update(['status'=>$failure,'phase'=>'tools']);
        $base=count(ScriptedTurn::$calls);
        $id=submitTurn('先放下图，用刚才选的元素写一份邀请函导出 Word。',(int)$proposal['session_id'],
            ['creation_intent'=>['id'=>'document'],'preferences'=>array_replace(HomeAgentFixture::preferences(),['mode'=>'ask'])]);
        ScriptedTurn::$next[]=callTurn('save_document',['title'=>'邀请函','text'=>'橙色的小船邀请你来读书会。']);
        $doc=workTurn($id,'success');
        $request=end(ScriptedTurn::$calls);
        demand(count(ScriptedTurn::$calls)===$base+1&&str_contains(S::encode($request['messages']),'橙色小船')
            &&!in_array('create_aigc_image',nativeNames($request),true)
            &&S::owner('step',1,1)->where($scope)->value('status')===$failure
            &&$doc['task']['state']==='delivered'&&$doc['task']['delivery']['completed']===1,
            'failed tool poisoned the next turn or granted authority');
    }
    // Two versions in one topic must not force a separate topic call or
    // discard the older source when the next request names it.
    $id=submitTurn('排班表另存为 Word。');
    ScriptedTurn::$next[]=callTurn('save_document',$first);
    $sid=(int)workTurn($id,'success')['session_id'];
    $id=submitTurn('集合时间改为周日，保留标题，另存。',$sid);
    $second=['title'=>$first['title'],'text'=>'改期排班表。周日在南门。'];
    ScriptedTurn::$next[]=callTurn('save_document',$second);
    workTurn($id,'success');
    $n=count(ScriptedTurn::$calls);
    $id=submitTurn('用原版的时间准备方形海报，先给我方案。',$sid,['creation_intent'=>['id'=>'image']]);
    ScriptedTurn::$next[]=callTurn('draft_aigc_image',['title'=>'海报','parameters'=>['prompt'=>'周五南门']]);
    $row=workTurn($id,'awaiting_confirmation');
    $req=end(ScriptedTurn::$calls);
    $text=implode("\n",array_column($req['messages'],'content'));
    $versions=[['kind'=>'document']+$first+['focused'=>false],['kind'=>'document']+$second+['focused'=>true]];
    demand(count(ScriptedTurn::$calls)===$n+1&&str_contains($text,S::encode($versions))
        &&!str_contains($text,'of_')&&!in_array('save_document',nativeNames($req),true)
        &&count($row['steps'])===1&&!$row['steps'][0]['task_id'],'wrong source order, leaked file credentials or granted authority');
    $r=S::run(1,1,$id);
    $c=\app\common\service\app\aigc_llm\agent\AgentContextService::build($r);
    $prefs=S::json($r['preferences']);
    $legacy=$r;
    $legacy['preferences']=S::encode(['_decision_version'=>9]+$prefs);
    demand(!AgentDialogueDecision::prepare($legacy,S::json($legacy['preferences']),$c,$c['focus_assets']),'changed the protocol of an older run');
    array_pop($c['artifacts']);
    demand(!AgentDialogueDecision::prepare($r,$prefs,$c,$c['focus_assets']),'used a partial version list');
    // The order in the composer can differ from the storage order. Keep one
    // copy of each text, associate it with the right selection and grant no
    // file or media authority to the document turn.
    $sources=S::owner('artifact',1,1)->where('session_id',$sid)->order('id','desc')->column('data');
    $ids=array_map(static fn($row)=>S::json($row)['file_id'],$sources);
    $n=count(ScriptedTurn::$calls);
    $id=submitTurn('按第二个附件写一份活动单，另存为 Word。',$sid,[
        'creation_intent'=>['id'=>'document'],'attachments'=>$ids]);
    $words=['title'=>'活动单','text'=>'周五在南门。','reply_on_success'=>'活动单已另存，沿用第二份的周五场次。'];
    ScriptedTurn::$next[]=callTurn('save_document',$words);
    $row=workTurn($id,'success');
    $req=end(ScriptedTurn::$calls);
    $text=implode("\n",array_column($req['messages'],'content'));
    $ordered=[['kind'=>'document']+$first+['attachment_order'=>2],['kind'=>'document']+$second+['attachment_order'=>1]];
    demand(count(ScriptedTurn::$calls)===$n+1 && str_contains($text,S::encode($ordered)) && !str_contains($text,'of_')
        && !in_array('draft_aigc_image',nativeNames($req),true) && $row['reply']===$words['reply_on_success']
        && $row['task']['delivery']['completed']===1,'reattachment changed the order, scope or verified answer');
    $r=S::run(1,1,$id);
    $c=\app\common\service\app\aigc_llm\agent\AgentContextService::build($r);
    $prefs=S::json($r['preferences']);
    $old=$r;
    $old['preferences']=S::encode(['_decision_version'=>10]+$prefs);
    demand(!AgentDialogueDecision::prepare($old,S::json($old['preferences']),$c,$c['focus_assets']),'legacy request changed');
    array_pop($c['focus_assets']);
    array_pop($c['focus']['file_ids']);
    demand(!AgentDialogueDecision::prepare($r,$prefs,$c,$c['focus_assets']),'served an incomplete attachment list');
    // One attached turn can deliver a file AND stop on a later proposal.
    // An unanswered question or the replacement of that proposal must not
    // replay the uploads, lose the saved file or revive an old approval.
    \think\facade\Config::set(['pilot'=>'1','native_protocols'=>'openai_chat openai_responses anthropic_messages',
        'decision_version'=>13],'agent_engine');
    $n=count(ScriptedTurn::$calls);
    $draft=submitTurn('用第二份材料写活动通知另存 Word，然后给我海报方案。',$sid,['attachments'=>$ids]);
    ScriptedTurn::$next[]=callTurn('save_document',['title'=>'交换通知','text'=>'周日两点，每人两本。','then'=>[$stage]]);
    workTurn($draft,'queued');
    $request=end(ScriptedTurn::$calls);
    demand(str_contains(S::encode($request['messages']),'"attachment_order')&&in_array('save_document',nativeNames($request),true),'missing attachments');
    demand(str_contains($request['system_prompt'],'then') && !str_contains($request['system_prompt'],'authorization'),'wrong first-turn menu');
    ScriptedTurn::$next[]=callTurn('draft_aigc_image',['title'=>'海报','parameters'=>['prompt'=>'周日两点，橙色纸船']]);
    $card=workTurn($draft,'awaiting_confirmation');
    $progress=end(ScriptedTurn::$calls)['system_prompt'];
    demand(str_contains($progress,'stage')&&!str_contains($progress,'主标题'),'irrelevant document instructions retained');
    $plan=S::run(1,1,$draft);
    demand(S::json($plan['preferences'])['_topic_focus']['source']==='generated_artifact','uploads stole document focus');
    $question=submitTurn('视频会更合适吗？',$sid);
    ScriptedTurn::$next[]=callTurn('keep_draft_and_answer',['text'=>'短视频能展示过程，海报更利于转发。']);
    workTurn($question,'success');
    demand(str_contains(end(ScriptedTurn::$calls)['system_prompt'],'keep_draft_and_answer'),'prior proposal context lost');
    demand(S::run(1,1,$draft)['status']==='awaiting_confirmation','question canceled draft');
    $switch=submitTurn('改成横屏视频，先看方案。',$sid);
    ScriptedTurn::$next[]=$video;
    $card2=workTurn($switch,'awaiting_confirmation');
    demand(S::run(1,1,$draft)['status']==='canceled'&&count($card2['steps'])===1
        &&$card2['steps'][0]['tool_code']==='aigc_video'&&!$card2['steps'][0]['task_id'],'old plan remained actionable');
    try { E::confirm(1,1,$draft,$card['approval_hash']); } catch (InvalidArgumentException) {}
    demand(S::run(1,1,$draft)['status']==='canceled'&&!S::owner('step',1,1)->where('run_id',$draft)->value('task_id'),'stale approval');
    $revision=submitTurn('通知另存一份，换回周六。',$sid);
    ScriptedTurn::$next[]=callTurn('save_document',['title'=>'交换通知','text'=>'周六两点，每人两本。']);
    workTurn($revision,'success');
    demand(str_contains(S::encode(end(ScriptedTurn::$calls)['messages']),'周日两点，每人两本')
        &&count(ScriptedTurn::$calls)===$n+5,'lost delivered document or routed through second model');
    demand(S::owner('artifact',1,1)->whereIn('run_id',[$draft,$revision])->count()===2
        &&S::run(1,1,$switch)['status']==='awaiting_confirmation','independent revision changed other work');
    // A provider refusal while preparing stage two cannot undo a delivered file.
    $n=count(ScriptedTurn::$calls);
    $savedCount=count(WordSink::$texts);
    $mixed=submitTurn('先保存活动通知为 Word，再准备海报。');
    ScriptedTurn::$next[]=callTurn('save_document',['title'=>'周末活动','text'=>'每人带两本旧书。','then'=>[$stage]]);
    workTurn($mixed,'queued');
    $owned=S::run(1,1,$mixed);
    demand(AgentSequenceService::hasPriorDelivery($owned),'no owned delivery before follow-up');
    $foreign=$owned;
    $foreign['id']=$revision;
    demand(!AgentSequenceService::hasPriorDelivery($foreign),'credited another run for a referenced file');
    ScriptedTurn::$next[]=static function(){throw new InvalidArgumentException('后续模型暂不可用');};
    $mixedResult=workTurn($mixed,'partial_success');
    demand($mixedResult['task']['state']==='attention'&&$mixedResult['error']!==''&&!$mixedResult['steps']
        &&count(WordSink::$texts)===$savedCount+1&&E::tick(1,$mixed)===0
        &&count(ScriptedTurn::$calls)===$n+2&&S::owner('artifact',1,1)->where('run_id',$mixed)->count()===1,
        'provider refusal lost or repeated a document');
    echo "PASS independent Word preserved once after a failed follow-up; foreign receipts ignored\n";
    // An expired lease between a valid model answer and durable admission
    // must restore one draft, never turn an old citation into a new charge.
    foreach (['choice','final'] as $checkpoint) {
        $n=count(ScriptedTurn::$calls);
        $auto=submitTurn('立即生成一张手绘纸船。',0,['preferences'=>['mode'=>'auto']+HomeAgentFixture::preferences()]);
        ScriptedTurn::$next[]=static function(array $run)use($checkpoint){
            $r=S::run(1,1,(int)$run['id']);
            demand(S::json($r['preferences'])['mode']==='auto','missing automatic fixture');
            G::handoff($r,true);
            $choice=['action'=>'create','tool'=>'aigc_image','title'=>'手绘纸船','parameters'=>['prompt'=>'手绘一只纸船']];
            if ($checkpoint==='choice') AgentRecovery::mark($r,'choice',['choice'=>$choice]);
            else {
                E::propose($r,AgentDialogueDecision::proposal($r,$choice));
                AgentRecovery::mark($r,'final',['text'=>'纸船创作方案','floor'=>0]);
            }
            S::update($r,['lease_until'=>time()-1]);
            demand(AgentRecovery::requeue(S::run(1,1,(int)$r['id'])),'lost crash marker');
            throw new RuntimeException('Simulate an interrupted worker after requeue');
        };
        workTurn($auto,'queued');
        $view=workTurn($auto,'awaiting_confirmation');
        demand($view['mode']==='ask'&&count($view['steps'])===1&&!$view['steps'][0]['task_id']
            &&count(ScriptedTurn::$calls)===$n+1,'recovery repeated a call or submitted a draft');
    }
    echo "PASS recovered auto choices and unpublished proposals require a fresh confirmation\n";
    \think\facade\Config::set(['pilot'=>'1','native_protocols'=>'openai_chat openai_responses anthropic_messages',
        'decision_version'=>14],'agent_engine');
    foreach (['unchanged','revised','source_gone','conflict','changed_receipt','lost_before_claim','resume','resume_open','resume_edit','lost_receipt','second_crash'] as $path) {
        $source=submitTurn('保存一份排班 Word。');
        ScriptedTurn::$next[]=callTurn('save_document',$first);
        $sid=(int)workTurn($source,'success')['session_id'];
        demand(!str_contains(end(ScriptedTurn::$calls)['system_prompt'],'preview'),'ordinary menu expanded');
        $fid=S::json(S::owner('artifact',1,1)->where('run_id',$source)->value('data'))['file_id'];
        $n=count(ScriptedTurn::$calls);
        $paired=submitTurn('按这份资料写通知，另存 Word，然后给海报方案，画幅 16:9。',$sid,['attachments'=>[$fid]]);
        $preview=['title'=>' 纸船海报 ','summary'=>"周五南门，海报以橙色纸船为主角。\n",'aigc_image'=>['prompt'=>'周五南门的橙色纸船']];
        if ($path==='conflict') $preview['aigc_image']['ratio']='1:1';
        ScriptedTurn::$next[]=callTurn('save_document',['title'=>'通知','text'=>'周五南门集合。','preview'=>$preview]);
        $firstStage=workTurn($paired,'queued');
        $issued=S::run(1,1,$paired);
        demand($firstStage['sequence']['progress']===['completed'=>1,'current'=>2,'total'=>2]
            &&!$firstStage['steps']&&AgentSequenceService::hasPriorDelivery($issued)
            &&!str_contains(S::encode(AgentSequenceService::state($issued)),'parameters'),'draft before receipt');
        demand(!str_contains(S::encode(E::events(1,1,$paired,0)),'周五南门的橙色纸船'),'private preview leaked');
        if ($path==='source_gone') {
            S::owner('artifact',1,1)->where('run_id',$paired)->delete();
            $unavailable=workTurn($paired,'success');
            demand(!$unavailable['steps']&&str_contains($unavailable['reply'],'不可用')
                &&count(ScriptedTurn::$calls)===$n+1,'missing document produced preview');
            continue;
        }
        if ($path==='conflict') {
            $blocked=workTurn($paired,'success');
            demand(!$blocked['steps'] && str_contains($blocked['reply'],'16:9') && str_contains($blocked['reply'],'1:1')
                && S::owner('artifact',1,1)->where('run_id',$paired)->count()===1 && count(ScriptedTurn::$calls)===$n+1,
                'mismatched preview was priced, or the delivered document was lost');
            continue;
        }
        if (in_array($path,['changed_receipt','lost_before_claim'],true)) {
            $event=S::owner('event',1,1)->where(['run_id'=>$paired,'event_type'=>'checkpoint.saved'])->order('id','desc')->find();
            $receipt=S::json($event['payload']);
            demand($receipt['kind']==='final' && isset($receipt['data']['preview']),'missing test receipt');
            if ($path==='lost_before_claim') {
                S::owner('event',1,1)->where('id',$event['id'])->delete();
            } else {
                $receipt['data']['preview_scope']='stale';
                S::owner('event',1,1)->where('id',$event['id'])->update(['payload'=>S::encode($receipt)]);
            }
            $review=workTurn($paired,'needs_review');
            demand(!$review['steps']&&count(ScriptedTurn::$calls)===$n+1&&E::tick(1,$paired)===0
                &&$review['stages'][0]===$firstStage['stages'][0],'invalid continuation fell back to a new call');
            continue;
        }
        if (in_array($path,['resume','resume_open','resume_edit','lost_receipt','second_crash'],true)) {
            // Claim and immediately lose the worker, before it reads the
            // document or seals a choice. No model answer is queued here.
            $lease=static fn()=>(new ReflectionMethod(E::class,'claimNextRun'))->invoke(null,1,$paired);
            $worker=$lease();
            $point=S::json(S::owner('event',1,1)->where(['run_id'=>$paired,'event_type'=>'checkpoint.saved'])
                ->order('id','desc')->value('payload'));
            demand($point['kind']==='continuation' && array_keys($point['data'])===['source']
                &&$worker['_resume']===$point,'no local cursor at claim');
            if ($path==='resume_open') AgentReplyService::begin($worker);
            if ($path==='resume_edit') guideTurn($worker,'海报改用蓝色风筝，画幅 1:1。');
            S::update($worker,['lease_until'=>time()-2]);
            if ($path==='lost_receipt') {
                S::owner('event',1,1)->where(['run_id'=>$paired,'id'=>$point['data']['source']])->delete();
                $review=workTurn($paired,'needs_review');
                demand(!$review['steps']&&count(ScriptedTurn::$calls)===$n+1&&E::tick(1,$paired)===0,
                    'missing receipt triggered a paid retry');
                continue;
            }
            if ($path==='second_crash') {
                $takeover=$lease();
                demand(($takeover['_resume']['kind']??null)==='continuation','unexpected recovery');
                S::update($takeover,['lease_until'=>time()-2]);
                demand(E::tick(1,$paired)===0&&S::run(1,1,$paired)['status']==='needs_review'
                    &&count(ScriptedTurn::$calls)===$n+1,'same stage retried repeatedly');
                continue;
            }
        }
        $edited=in_array($path,['revised','resume_edit'],true);
        if ($edited) {
            if ($path==='revised') guideTurn($issued,'海报改用蓝色风筝，画幅 1:1。');
            workTurn($paired,'queued');
            ScriptedTurn::$next[]=callTurn('draft_aigc_image',['title'=>'蓝色风筝','summary'=>'海报改用蓝色风筝。',
                'parameters'=>['prompt'=>'蓝色风筝']]);
        }
        $finished=workTurn($paired,'awaiting_confirmation');
        demand(count($finished['stages'])===2 && $finished['stages'][0]===$firstStage['stages'][0]
            && count($finished['stages'][0]['artifact_ids'])===1 && !$finished['stages'][0]['step_ids']
            && str_contains($finished['stages'][0]['reply'],'Word')
            && $finished['stages'][1]['step_ids']===[$finished['steps'][0]['id']] && !$finished['stages'][1]['artifact_ids']
            && !$finished['stages'][1]['streaming'],'lost or duplicated a user-visible delivery at '.$path);
        demand($finished['steps'][0]['params']['ratio']===($edited?'1:1':'16:9'),'lost user format when resuming');
        demand(count(ScriptedTurn::$calls)===$n+($edited?2:1)
            &&str_contains($finished['reply'],$edited?'蓝色风筝':'橙色纸船')
            &&count($finished['steps'])===1&&!$finished['steps'][0]['task_id']&&E::tick(1,$paired)===0
            &&S::owner('artifact',1,1)->where('run_id',$paired)->count()===1,'paired preview duplicated work, ignored an edit or submitted');
    }
    echo "PASS distinct deliveries across lease loss before and after opening a reply, edits and unverifiable receipts\n";
    echo "PASS one decision for document + review only, edited and missing source fences\n";
    echo "PASS native decisions, ordered steering, changed plan, receipt-only continuations, Word reopen, scoped history and preview\n";
} finally {
    Db::rollback();
}
