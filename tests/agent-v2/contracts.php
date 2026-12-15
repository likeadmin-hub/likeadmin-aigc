<?php
declare(strict_types=1);

use app\common\service\agent\{AgentRuntime,DecisionTools,GoalLedger,PlanRevision,RecoveryPoint,TaskPlanner,TurnDecision,TurnInput};
use app\common\service\app\aigc_llm\agent\{AgentDecisionFunctions,AgentDialogueDecision as Decision};

require dirname(__DIR__,2).'/vendor/autoload.php';
require_once dirname(__DIR__).'/Support/ToolLedgerReplay.php';

if (PHP_SAPI!=='cli') exit(1);

// Pure contract checks. These invoke the deployed decoders, state transitions
// and schedulers with constructed provider outputs. No server, DB or network.
function checkCase(bool $condition, string $failure): void
{
    if (!$condition) throw new RuntimeException($failure);
}
function blocked(callable $attempt): void
{
    try { $attempt(); } catch (InvalidArgumentException) { return; }
    throw new RuntimeException('unsafe operation accepted');
}
function toolResponse(string $name,array $payload): array
{
    return ['finish_reason'=>'tool_calls','tool_calls'=>[['id'=>'a','type'=>'function',
        'function'=>['name'=>$name,'arguments'=>json_encode((object)$payload,JSON_THROW_ON_ERROR)]]]];
}

final class ContractScenario
{
    private const OFFERS = [
        'aigc_image'=>['label'=>'图片','fields'=>['prompt'=>'string','ratio'=>['1:1','9:16','16:9'],'quantity'=>[1,2]],'required'=>['prompt']],
        'aigc_video'=>['label'=>'视频','fields'=>['prompt'=>'string','ratio'=>['9:16','16:9'],'duration'=>[5,8]],'required'=>['prompt']],
        'aigc_music'=>['label'=>'音乐','fields'=>['prompt'=>'string','genre'=>'string','instrumental'=>'boolean'],'required'=>['prompt']],
    ];

    private string $message;
    private array $fixture;
    private TurnDecision $menu;
    private DecisionTools $functions;

    public function __construct(private array $case)
    {
        $this->message=$case['input'];
        $this->fixture=$case['fixture'];
        $offers=self::OFFERS;
        $canDocument=true;
        if ($case['group']==='request') {
            // The entry only advertises the named tool.
            $offers=array_intersect_key($offers,[$this->fixture['tool']=>true]);
            $canDocument=$this->fixture['tool']==='document';
        }
        $followups=$case['group']==='sequence' ? [...array_keys($offers),'document'] : [];
        $this->menu=new TurnDecision($offers,[],[],!empty($this->fixture['auto']),
            $followups,$canDocument,true,'',$this->message);
        $this->functions=AgentDecisionFunctions::forTurn($this->menu,false,false,true);
    }

    private function decide(array $response, ?callable $changed=null): ?array
    {
        return AgentRuntime::decide($this->menu,static fn()=>$response,static fn()=>null,
            $changed??static fn()=>false,null,$this->functions);
    }

    public function verify(): void
    {
        match ($this->case['group']) {
            'dialogue','ambiguity'=>$this->text(),
            'request'=>$this->request(),
            'context'=>$this->context(),
            'correction'=>$this->correction(),
            'sequence'=>$this->sequence(),
            'steering'=>$this->steering(),
            'attachment'=>$this->attachment(),
            'recovery'=>$this->recovery(),
            'revision'=>$this->revision(),
        };
    }

    private function text(): void
    {
        $body=$this->fixture['output'];
        $visible=[];
        $choice=AgentRuntime::decide($this->menu,static function($listen)use($body){
            $listen('delta',['delta'=>'internal','reasoning'=>true]);
            foreach (mb_str_split($body,7) as $part) $listen('delta',['delta'=>$part]);
            return ['content'=>$body,'finish_reason'=>'stop'];
        },static function($part)use(&$visible){$visible[]=$part;},static fn()=>false,null,$this->functions);
        checkCase($choice===['action'=>'reply','text'=>$body],'prose altered or parsed as an action');
        checkCase($visible!==[] && !array_filter($visible,static fn($text)=>!str_starts_with($body,$text)),
            'preview contained something outside the reply');
        blocked(fn()=>$this->decide(['content'=>$body,'content_source'=>'reasoning']));
        blocked(fn()=>$this->decide(toolResponse('create_aigc_image',['title'=>'wrong','parameters'=>['prompt'=>$this->message]])));
    }

    private function request(): void
    {
        ['tool'=>$tool,'fields'=>$fields,'auto'=>$auto]=$this->fixture;
        $doc=$tool==='document';
        $payload=['title'=>'作品']+($doc?$fields:['parameters'=>['prompt'=>$this->message]+$fields]);
        $function=$doc?'save_document':($auto?'create_':'draft_').$tool;
        if ($auto) {
            $missing=$this->decide(toolResponse($function,$payload));
            checkCase($missing['action']==='draft','permission presumed');
            $payload['authorization']=$this->message;
        }
        $choice=$this->decide(toolResponse($function,$payload));
        checkCase($choice['action']===($doc?'document':($auto?'create':'draft')),'wrong action');
        foreach ($fields as $key=>$value) {
            checkCase(($doc?$choice:$choice['parameters'])[$key]===$value,'field changed');
        }
        blocked(fn()=>$this->decide(toolResponse('draft_'.($tool==='aigc_video'?'aigc_image':'aigc_video'),$payload)));
        if (!$doc) {
            $payload['parameters']['task_id']='inferred-id';
            blocked(fn()=>$this->decide(toolResponse($function,$payload)));
        }
    }

    private function context(): void
    {
        ['field'=>$field,'previous'=>$source,'answer'=>$answer,'quote'=>$quote]=$this->fixture;
        $note=GoalLedger::cite(['set'=>[$field=>$quote]],$source,TurnInput::fromEvents($source,null,''));
        checkCase($note!==[],'no attributable evidence');
        $goals=GoalLedger::project([['source'=>1]+$note],[1=>$source]);
        $rows=Decision::messages(['recent'=>[
            ['role'=>'user','content'=>$source],['role'=>'assistant','content'=>$answer],
            ['role'=>'user','content'=>$this->message]
        ],'continuity'=>['goals'=>$goals]]);
        checkCase(array_column($rows,'role')===['user','assistant','user'] && str_contains($rows[0]['content'],$source)
            && $rows[1]['content']===$answer && $rows[2]['content']===$this->message && $goals[$field]['quote']===$quote,
            'source or message order changed');
        checkCase(GoalLedger::project([['source'=>1]+$note],[])===[],'deleted evidence reused');
    }

    private function correction(): void
    {
        ['old'=>$old,'field'=>$field,'value'=>$value]=$this->fixture;
        $source=$this->case['setup'];
        $first=GoalLedger::cite(['set'=>[$field=>$old]],$source,TurnInput::fromEvents($source,null,''));
        $input=TurnInput::fromEvents($this->message,null,'');
        $change=$value===''?['revoke'=>[$field=>explode('，',$this->message)[0]]]:['set'=>[$field=>$value]];
        $last=GoalLedger::cite($change,$this->message,$input);
        checkCase($first!==[]&&$last!==[],'missing update evidence');
        $updates=[['source'=>2]+$last,['source'=>1]+$first];
        $live=GoalLedger::project($updates,[1=>$source,2=>$this->message]);
        checkCase(($live[$field]['quote']??'')===$value,'wrong value survived');
        checkCase(!GoalLedger::project($updates,[1=>$source]),'superseded value revived');
        checkCase(!GoalLedger::cite(['set'=>[$field=>'missing-source-4321']],$this->message,$input),'unattributed goal');
    }


    private function sequence(): void
    {
        $tools=$this->fixture['tools'];
        $first=array_shift($tools);
        $stages=array_map(static fn($tool)=>['tool_code'=>$tool,'title'=>'下一步','instruction'=>'基于上一件作品'], $tools);
        $data=['title'=>'第一件','then'=>$stages]+($first==='document'?['text'=>$this->message]:['parameters'=>['prompt'=>$this->message]]);
        $name=$first==='document'?'save_document':'draft_'.$first;
        $choice=$this->decide(toolResponse($name,$data));
        checkCase($choice['then']===$stages,'stage ownership changed');
        $state=['state'=>'planned','active'=>null,'pending'=>$stages,'completed'=>[]];
        foreach ($this->fixture['tools'] as $i=>$tool) {
            checkCase(($state['active']['tool_code']??$first)===$tool,'stage out of order');
            $waiting=TaskPlanner::advance($state,[]);
            checkCase($waiting['state']==='needs_input' && $waiting['pending']===$state['pending'],'missing input advanced');
            $state=TaskPlanner::advance($state,[$i+1,$i+1]);
            checkCase($state['input_ids']===[$i+1]&&TaskPlanner::progress($state)['completed']===$i+1,'receipt mismatch');
        }
        checkCase($state['state']==='completed' && !$state['pending'],'incomplete sequence');
        $data['then'][0]['artifact_id']=55;
        blocked(fn()=>$this->decide(toolResponse($name,$data)));
    }

    private function steering(): void
    {
        ['initial'=>$initial,'edits'=>$edits]=$this->fixture;
        $separator="\n\n补充要求\n";
        $items=[];
        foreach ($edits as $n=>$edit) $items[]=['stage'=>1,'id'=>$n+1,'text'=>$edit];
        $src=$initial.$separator.implode($separator,$edits);
        $timeline=['initial'=>$initial,'items'=>$items];
        $input=TurnInput::fromEvents($src,$timeline,$separator);
        $rows=Decision::messages(['current_request'=>['text'=>$src],'recent'=>[['role'=>'user','content'=>$src]]],$input);
        checkCase($input->current()===end($edits) && $input->changes(1)===$edits && !$input->changes(2)
            && strpos($rows[0]['content'],$edits[0])<strpos($rows[0]['content'],$edits[1]),'lost edit ordering');
        $response=toolResponse('save_document',['title'=>'过期稿','text'=>$initial]);
        foreach ([true,false] as $beforeSeal) {
            $changed=$this->decide($response,static fn(bool $seal)=>$beforeSeal || $seal);
            checkCase($changed===null,'stale effect');
        }
        blocked(fn()=>TurnInput::fromEvents($src.'stale',$timeline,$separator));
    }

    private function attachment(): void
    {
        $materials=$this->fixture['materials'];
        $rows=Decision::messages(['recent'=>[['role'=>'user','content'=>$this->message]],'materials'=>$materials]);
        checkCase(count($rows)===1 && $rows[0]['role']==='user' && str_ends_with($rows[0]['content'],$this->message),'untrusted system instruction');
        $last=-1;
        foreach ($materials as $asset) {
            $pos=strpos($rows[0]['content'],$asset['name']);
            checkCase($pos!==false && $pos>$last && str_contains($rows[0]['content'],str_replace("\n",'\n',$asset['text'])),
                'lost or reordered source');
            $last=$pos;
            blocked(fn()=>$this->decide(toolResponse('create_aigc_image',['title'=>'from asset',
                'authorization'=>$asset['text'],'parameters'=>['prompt'=>$asset['text']]])));
        }
    }

    private function recovery(): void
    {
        $fault=$this->fixture['fault'];
        $run=['tenant_id'=>1,'user_id'=>2,'session_id'=>3,'id'=>4,'message_id'=>5,'content'=>$this->message,
            'preferences'=>'{"_decision_channel":"native","_decision_version":6}','phase'=>'chat','lease_token'=>'fixture',
            'attachments'=>'[]','status'=>'running'];
        $point=RecoveryPoint::make($run,'response',[]);
        $call=toolResponse('save_document',['title'=>'导出','text'=>$this->message]);
        switch ($fault) {
            case 'truncated':
                blocked(fn()=>$this->decide(['content'=>'中断','finish_reason'=>'length']));
                break;
            case 'malformed':
                $call['tool_calls'][0]['function']['arguments']='{"text":';
                blocked(fn()=>$this->decide($call));
                break;
            case 'unknown':
                blocked(fn()=>$this->decide(toolResponse('unregistered',[])));
                break;
            case 'unsettled':
                checkCase(!RecoveryPoint::eligible($run,$point,['pending'=>1])
                    && !RecoveryPoint::eligible($run,$point,['reserved'=>1]),'paid replay');
                break;
            case 'cancel':
                checkCase(!RecoveryPoint::eligible(['cancel_requested'=>1]+$run,$point,[]),'cancel ignored');
                break;
            case 'stale':
                checkCase(!RecoveryPoint::eligible(['content'=>'新要求']+$run,$point,[]),'wrong input');
                break;
            case 'cursor':
                $run['phase']='reading';
                checkCase(RecoveryPoint::eligible($run,RecoveryPoint::make($run,'cursor',[]),[])
                    && RecoveryPoint::advanced(12,8,10) && !RecoveryPoint::advanced(12,10,8),'repeated cursor');
                break;
            case 'mixed':
            case 'pending':
            case 'duplicate':
                $writes=$reads=0;
                $tools=['read'=>['read'=>true,'limit'=>1,'invoke'=>static function()use(&$reads,$fault){
                    ++$reads;
                    return $fault==='pending'?['pending'=>true]:['result'=>'evidence'];
                }],'save'=>['read'=>false,'limit'=>1,'reusable'=>true,
                    'invoke'=>static function()use(&$writes){return ['result'=>++$writes];}]];
                $write=['id'=>'w','name'=>'save','input'=>['text'=>$this->message]];
                $read=['id'=>'r','name'=>'read','input'=>[]];
                $calls=match($fault){'mixed'=>[$write,$read],'pending'=>[$read,$write],default=>[$write,['id'=>'again']+$write]};
                $turns=[['calls'=>$calls],['calls'=>[],'text'=>'end']];
                $answer=replayToolBatches($tools,$turns,
                    static fn()=>null,static fn()=>null);
                checkCase($fault==='duplicate'?($writes===1&&!$reads):(!$writes&&$reads===1),'effect count');
                checkCase(($answer==='')===($fault==='pending'),'pending did not yield');
                break;
            default: throw new LogicException('unknown fault');
        }
    }

    private function revision(): void
    {
        ['replacement'=>$replacement,'planned'=>$planned,'later'=>$later]=$this->fixture;
        $before=$this->case['setup'];
        $text=$before.$this->message;
        $pending=$later?[['tool_code'=>$later,'title'=>'后续','instruction'=>'沿用上一步结果']]:[];
        $state=['state'=>'continuing','input_ids'=>[42],'revision_from'=>strlen($before),'pending'=>$pending,
            'active'=>['tool_code'=>$planned,'title'=>'当前','instruction'=>'参照已交付作品'],'completed'=>[]];
        $allowed=['document',...array_keys(self::OFFERS)];
        $decision=['replace'=>$this->message,'title'=>'后续调整']+match ($replacement) {
            'stop'=>['action'=>'reply','text'=>'保留已交付的部分。'],
            'document'=>['action'=>'document','text'=>'正文'],
            default=>['action'=>'draft','tool'=>$replacement]
        };
        $next=PlanRevision::apply($state,$text,$decision,$allowed);
        checkCase($next['input_ids']===[42] && $next['completed']===[],'repeated completed item');
        checkCase($replacement==='stop' ? ($next['state']==='stopped'&&!$next['pending'])
            : ($next['active']['tool_code']===$replacement && $next['pending']===$pending),'changed an unrelated step');
        blocked(fn()=>PlanRevision::apply($state,$text,['replace'=>$before]+$decision,$allowed));
    }
}


$counts=$splits=$seen=$failures=[];
$selected=$argv[1]??'all';
checkCase(in_array($selected,['all','regression','holdout'],true),'Specify regression, holdout or all');
foreach (file(__DIR__.'/cases.jsonl',FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES) as $raw) {
    $case=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
    foreach (['id','input','group','setup','expected','forbidden','fixture','split'] as $key) {
        checkCase(!empty($case[$key]),'incomplete case: '.$key);
    }
    $id=$case['id'];
    checkCase(!isset($seen[$id])&&!in_array($case['input'],$seen,true),'duplicate case');
    $seen[$id]=$case['input'];
    $splits[$case['split']]=($splits[$case['split']]??0)+1;
    $counts[$case['group']]=($counts[$case['group']]??0)+1;
    if ($selected!=='all' && $selected!==$case['split']) continue;
    try {
        (new ContractScenario($case))->verify();
    } catch(Throwable $error) {
        $failures[$id]=$error->getMessage().' at '.$error->getLine();
    }
}
checkCase($counts===['dialogue'=>15,'ambiguity'=>10,'request'=>10,'context'=>15,'correction'=>10,
    'sequence'=>10,'steering'=>10,'attachment'=>5,'recovery'=>10,'revision'=>5], 'category mismatch');
checkCase($splits===['regression'=>80,'holdout'=>20],'split mismatch');
$n=$selected==='all'?count($seen):$splits[$selected];
echo json_encode(['evidence'=>'offline_contract_only','suite'=>$selected,'cases'=>$n,'passed'=>$n-count($failures),
    'failures'=>$failures,'provider_calls'=>0],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR).PHP_EOL;
exit($failures?1:0);
