<?php
declare(strict_types=1);

use think\facade\Db;
use app\common\service\app\aigc_llm\agent\AgentStore as Store;
use app\common\service\app\aigc_ppt\{Projects,Deck,PresentationProgress};

// No provider, execution service, callbacks or production writes. No prompts in stdout.
if (PHP_SAPI!=='cli'||$argc!==2||$argv[1]!=='--local-read-only') exit(2);
require __DIR__.'/AgentAcceptance.php';
require dirname(__DIR__,2).'/runtime-loader.php';
(new AigcRuntimeApp(dirname(__DIR__,2)))->initialize();
if (!in_array(Db::connect()->getConfig('hostname'),['localhost','127.0.0.1','::1'],true)) exit(2);
function positiveId(mixed $n):int{
    if (!is_int($n)||$n<1) throw new InvalidArgumentException('id');
    return $n;
}
try {
    $in=json_decode(stream_get_contents(STDIN,131072),true,32,JSON_THROW_ON_ERROR);
    $t=positiveId($in['tenant_id']);$u=positiveId($in['user_id']);
    $owner=Projects::owner($t,$u);
    if (isset($in['suite'])) {
        if ($in['suite']!=='pilot-v1'||isset($in['cases'])) throw new InvalidArgumentException('suite');
        $in['cases']=AgentAcceptance::pilot($in['runs']);
    }
    if (!is_array($in['cases'])||!$in['cases']||count($in['cases'])>250) throw new InvalidArgumentException('cases');
    $cases=$sessions=$seen=$scenarioKeys=[];
    foreach ($in['cases'] as $name=>$spec) {
        if (!is_array($spec)||!preg_match('/^[a-z][a-z0-9_-]{0,47}$/D',(string)$name)) throw new InvalidArgumentException('case name');
        $id=positiveId($spec['run_id']);
        if (isset($seen[$id])) throw new InvalidArgumentException('duplicate run');
        $seen[$id]=true;
        $run=Store::run($t,$u,$id);
        $sessions[$name]=$run['session_id'];
        if (!Db::name('aigc_llm_session')->where($owner+['id'=>$run['session_id'],'delete_time'=>0,'workspace_key'=>'home'])->count())
            throw new InvalidArgumentException('session');
        $prefs=Store::json($run['preferences']);
        $plan=$prefs['_presentation_v1']??[];
        $events=[];$timeline=[];
        foreach (Store::owner('event',$t,$u)->where('run_id',$id)->order('id')->field('event_type,create_time')->select() as $record) {
            $events[]=$record['event_type'];
            if ($record['event_type']!=='message.snapshot')
                $timeline[]=['event'=>$record['event_type'],'seconds'=>max(0,$record['create_time']-$run['create_time'])];
        }
        $steps=Store::owner('step',$t,$u)->where('run_id',$id)->order('id')->select()->toArray();
        $tasks=$media=[];
        foreach (AgentAcceptance::mediaTasks($steps) as $task) {
            $table=$task['table'];$taskId=$task['id'];
            $tasks[]=$table.':'.$taskId;
            if (isset($media[$table.':'.$taskId])) continue;
            $appTask=(int)Db::name($table)->where($owner+['id'=>$taskId])->value('app_task_id');
            if (!$appTask) throw new InvalidArgumentException('missing media billing link');
            $media[$table.':'.$taskId]=['business_table'=>$table,'id'=>$appTask];
        }
        $project=null;$actual=[];$projects=0;$billKeys=[];
        $pairs=[['business_table'=>'aigc_llm_agent_run','business_id'=>$id]];
        if (!empty($plan['key'])) {
            $actual=array_intersect_key($plan,array_flip(['pages','review_plan','images']));
            $actual['template']=$prefs['_ppt_options']['template']??'';
            $projects=Db::name(Projects::BOOK)->where($owner+['request_key'=>$plan['key']])->count();
            $b=Db::name(Projects::BOOK)->where($owner+['request_key'=>$plan['key'],'delete_time'=>0])->find();
            if ($b) {
                $v2=($spec['schema']??1)===2;
                // Preserve the old first-run metric. V2 attributes all receipts to the project
                // while reading current quality only from the exact active child.
                $rows=Db::name(Projects::RUN)->where($owner+['project_id'=>$b['id']])->order('id')
                    ->field('id,state,create_time,events')->select()->toArray();
                if (!$rows) throw new InvalidArgumentException('missing project run');
                $trail=[];$attempts=[];
                foreach ($rows as $child) {
                    $pairs[]=['business_table'=>Projects::RUN,'business_id'=>(int)$child['id']];
                    $attempts[]=['id'=>(int)$child['id'],'state'=>$child['state']];
                    array_push($trail,...Store::json($child['events']));
                    if (!$v2) break;
                }
                $childId=$v2?(int)$b['active_run']:(int)$rows[0]['id'];
                $r=Db::name(Projects::RUN)->where($owner+['project_id'=>$b['id'],'id'=>$childId])->field('state,context')->find();
                if (!$r) throw new InvalidArgumentException('missing active project run');
                $slides=Store::json($b['document'])['slides']??[];
                $images=0;$missing=false;
                foreach ($slides as $page) {
                    if (Deck::unresolvedCopy($page)) $missing=true;
                    foreach ($page['objects'] as $o) if ($o['kind']==='image') $images++;
                }
                $delivery=AgentAcceptance::firstDelivery($trail,(int)$rows[0]['create_time']);
                $originalMissing=null;
                if ($delivery) {
                    $first=Db::name(Projects::CHANGE)->where($owner+['project_id'=>$b['id'],'revision'=>$delivery['revision']])
                        ->whereNotNull('document')->order('id')->value('document');
                    $initial=Store::json($first)['slides']??[];
                    if ($initial) $originalMissing=(bool)array_filter($initial,[Deck::class,'unresolvedCopy']);
                }
                $project=['state'=>$r['state'],'slides'=>count($slides),'images'=>$images,'revision'=>(int)$b['revision'],
                    'seconds'=>$delivery['seconds']??null,'timeline'=>$delivery['timeline']??[],
                    'original_revision'=>$delivery['revision']??null,'original_missing'=>$originalMissing,'missing'=>$missing];
                $ctx=Store::json($r['context']);
                $quality=$ctx['quality']??[];
                $project+=array_intersect_key($quality['benchmark']??[],array_flip(['reviewed','review_interrupted','deferred']));
                $project['quality_revision']=$quality['revision']??null;
                if ($v2) {
                    $numbers=[];
                    foreach ($ctx['audits']??[] as $audit) if (($audit['stage']??'')==='proof') {
                        foreach (($audit['pages']??[]) as $page) if (is_int($page)) $numbers[$page]=$page;
                    }
                    ksort($numbers);
                    $project['review_pages']=array_values($numbers);
                    $project['attempts']=$attempts;
                    if (!empty($spec['delivery'])&&!empty($spec['verify_snapshot'])) {
                        $view=PresentationProgress::observe($t,$u,$b);
                        $project['delivery_state']=$view['state']??null;
                        $project['verified_revision']=$view['verified_revision']??null;
                        $project['unfinished_pages']=$view['quality']['unfinished']??null;
                    }
                } else {
                    $actual['pages']=count($slides);$actual['images']=$images;
                }
            }
        } elseif ($steps) {
            $actual=Store::json($steps[0]['prepared'])['params']??[];
        }
        $calls=$unsettled=0;$points=0.;$receipts=[];
        $seenReceipts=[];
        foreach (array_merge($pairs,array_values($media)) as $link) {
            $bills=Db::name('ai_app_task')->where($owner+$link)
                ->field('status,action_code,actual_user_price,idempotency_key,create_time,update_time')->order('id')->select()->toArray();
            if (isset($link['id'])) {
                if (!$bills||isset($seenReceipts[$link['id']])) throw new InvalidArgumentException('unverified media receipt');
                $seenReceipts[$link['id']]=true;
            }
            foreach ($bills as $bill) {
                $receipts[]=['source'=>$link['business_table'],'action'=>$bill['action_code'],'status'=>$bill['status'],'points'=>(float)$bill['actual_user_price'],
                    'seconds'=>max(0,$bill['update_time']-$bill['create_time'])];
                $billKeys[]=(string)$bill['idempotency_key'];
                $calls++;$points+=(float)$bill['actual_user_price'];
                if ($bill['status']!=='success'||$bill['actual_user_price']===null) $unsettled++;
            }
        }
        $from=$spec['from']??'';
        $same=$from!==$name&&isset($sessions[$from])&&$sessions[$from]===$run['session_id'];
        $tool=$prefs['_turn']['id']??'auto';
        $obs=['input'=>$run['content'],'projects'=>$projects,'bill_keys'=>$billKeys,
            'steps'=>$steps,'project'=>$project,'events'=>$events,'reply'=>$run['reply'],'status'=>$run['status'],
            'artifacts'=>Store::owner('artifact',$t,$u)->where('run_id',$id)->count(),
            'guided'=>!empty($prefs['_guided']),'plan'=>$plan,'tasks'=>$tasks,'tool'=>$tool,'actual'=>$actual,
            'requests'=>Store::owner('run',$t,$u)->where('request_id',$run['request_id'])->count(),
            'same_session'=>$same,'model_calls'=>$calls,'unsettled'=>$unsettled];
        if (($spec['schema']??1)===2) {
            if (!empty($spec['clear'])&&empty($spec['expected_input'])) throw new InvalidArgumentException('missing frozen input');
            $obs['evidence']=$in['observations'][$id]??[];
            if ($spec['goal']==='document') {
                $asset=Store::owner('artifact',$t,$u)->where(['run_id'=>$id,'kind'=>'document'])->value('data');
                $file=Store::json($asset??'')['file_id']??null;
                $doc=$obs['evidence']['document']??[];
                $obs['document']=$file&&($doc['file_id']??null)===$file?($doc['reopened_body']??''):'';
            }
        }
        $checks=AgentAcceptance::grade($spec,$obs);
        $key=hash('sha256',Store::encode([$tool,preg_replace('/\s+/u','',$run['content']),$prefs['_ppt_options']??[]]));
        if (($spec['schema']??1)===2&&!empty($spec['clear'])) {
            $key=hash('sha256',preg_replace('/\s+/u','',$spec['expected_input']));
        }
        $scenarioKeys[$key]??=count($scenarioKeys)+1;
        $cases[$name]=(($spec['schema']??1)===2?['expected_tool'=>$spec['tool']??$tool]:[])+['scenario'=>$scenarioKeys[$key],'clear'=>($spec['clear']??false)===true,'tool'=>$tool,
            'status'=>$run['status'],'events'=>array_column($timeline,'event'),'timeline'=>$timeline,'receipts'=>$receipts,
            'seconds'=>max(0,$run['update_time']-$run['create_time']),'points'=>round($points,6),'model_calls'=>$calls,
            'project'=>$project,'checks'=>$checks,'failed'=>array_keys(array_filter($checks,static fn($ok)=>!$ok))];
    }
    if (($in['schema']??1)===2) {
        foreach ($in['cases'] as $case) if (($case['schema']??1)!==2) throw new InvalidArgumentException('mixed versions');
        $report=AgentEvidence::report($cases);
        $report['paired']=AgentEvidence::paired($cases,$sessions);
        echo Store::encode(['schema'=>2,'utc'=>gmdate('c'),'structural'=>$report,'cases'=>$cases]),"\n";
        exit(array_filter(array_column($cases,'failed'))||$report['auto']['gate']!==true||$report['selected']['gate']!==true||!$report['paired']['comparable']?1:0);
    }
    $summary=AgentAcceptance::summary($cases);
    echo Store::encode(['schema'=>1,'utc'=>gmdate('c'),'summary'=>$summary,'cases'=>$cases]),"\n";
    exit(array_filter(array_column($cases,'failed'))||$summary['direct']['meets_target']!==true?1:0);
} catch (Throwable $e) {
    fwrite(STDERR,'Invalid or inaccessible sample: '.get_class($e).' at '.basename($e->getFile()).':'.$e->getLine()."\n");
    exit(2);
}
