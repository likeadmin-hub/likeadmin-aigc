<?php
declare(strict_types=1);

/** Run observations are from persisted database rows. Case expectations are supplied independently. */
require_once __DIR__.'/AgentEvidence.php';
final class AgentAcceptance
{
    private const GOALS=['consult','answer','slides','image','video','read','switch','decline','document'];

    /** Task ids are local to each tool. Never count a repeated step twice in the budget. */
    public static function mediaTasks(array $steps): array
    {
        $tasks=[];
        foreach ($steps as $step) {
            $id=(int)$step['task_id'];
            if ($id<=0) continue;
            $table=match ($step['tool_code']) {
                'aigc_image'=>'aigc_image_task',
                'aigc_video'=>'aigc_video_task',
                default=>throw new InvalidArgumentException('unmapped receipt source')
            };
            $tasks[]=['table'=>$table,'id'=>$id];
        }
        return $tasks;
    }

    /** Measuring the canvas or editing later must not extend the user's wait for the first draft. */
    public static function firstDelivery(array $events,int $start): ?array
    {
        $timeline=[];
        foreach ($events as $event) {
            if (!isset($event['stage'],$event['time'])||$event['time']<$start) continue;
            $seconds=(int)$event['time']-$start;
            $timeline[]=['stage'=>$event['stage'],'seconds'=>$seconds,'pages'=>(int)($event['pages']??0)];
            if ($event['stage']==='done'&&!empty($event['revision']))
                return ['seconds'=>$seconds,'revision'=>(int)$event['revision'],'timeline'=>$timeline];
        }
        return null;
    }

    /** Bind an entire versioned suite before observing results. Never silently skip failures. */
    public static function pilot(array $ids): array
    {
        $suite=json_decode(file_get_contents(__DIR__.'/acceptance-pilot.json'),true,16,JSON_THROW_ON_ERROR);
        if (array_diff_key($suite,$ids)||array_diff_key($ids,$suite)) throw new InvalidArgumentException('pilot cases');
        $cases=[];
        foreach ($suite as $name=>$case) {
            $prompt=$case['text'];
            if (isset($case['adjustment'])) $prompt.="\n\n补充要求\n".$case['adjustment'];
            $cases[$name]=$case['expect']+['run_id'=>$ids[$name],'expected_input'=>$prompt];
        }
        return $cases;
    }
    public static function grade(array $spec,array $obs): array
    {
        $goal=$spec['goal']??'';
        if (!in_array($goal,self::GOALS,true)) throw new InvalidArgumentException('goal');
        $checks=[];
        $preflight=($spec['preflight']??false)===true;
        if ($preflight&&($goal!=='decline'||empty($spec['contains'])||!empty($spec['clear'])))
            throw new InvalidArgumentException('preflight requires an explicit refusal and explanation');
        $text=in_array($goal,['answer','consult','read','decline'],true);
        $media=in_array($goal,['image','video'],true);
        if ($text||$goal==='switch') {
            $checks['reply']=$obs['status']==='success'&&trim($obs['reply'])!=='';
            $checks['no_generation']=!$obs['plan']&&!$obs['steps']&&!$obs['artifacts']&&!$obs['project'];
        }
        if ($goal==='document') $checks['document']=$obs['status']==='success'&&!empty($obs['document'])&&!$obs['steps'];
        if ($media) {
            $checks['plan_only']=$obs['status']==='awaiting_confirmation'&&count($obs['steps'])===1
                &&$obs['steps'][0]['status']==='proposed'&&!$obs['steps'][0]['task_id']
                &&$obs['steps'][0]['tool_code']==='aigc_'.$goal&&!$obs['project']&&!$obs['artifacts'];
            foreach ($spec['prompt_contains']??[] as $i=>$word) {
                if (!is_string($word)||$word==='') throw new InvalidArgumentException('empty prompt criterion');
                $checks['brief_'.$i]=str_contains($obs['actual']['prompt']??'',$word);
            }
        }
        if ($goal==='slides') {
            $checks['proposal']=$obs['status']==='success'&&!empty($obs['plan'])&&!$obs['steps'];
            if (!empty($spec['delivery'])) {
                $checks['delivered']=$obs['project']&&$obs['project']['state']==='done'&&$obs['project']['slides']>0;
                $checks['complete_data']=$checks['delivered']&&!$obs['project']['missing'];
                $checks['first_draft']=$checks['delivered']&&($obs['project']['original_missing']??null)===false;
            }
        }
        if (isset($spec['tool'])) $checks['tool']=$obs['tool']===$spec['tool'];
        if (isset($spec['from'])) $checks['same_session']=$obs['same_session']===true;
        if ($goal==='read'||!empty($spec['grounded'])) $checks['read_saved']=in_array('presentation.read',$obs['events'],true);
        if (isset($spec['exact'])) $checks['exact']=trim($obs['reply'])===$spec['exact'];
        if (isset($spec['expected_input'])) $checks['input_match']=$spec['expected_input']===$obs['input'];
        if (!empty($spec['adjust'])) {
            $events=array_count_values($obs['events']);
            $checks['applied']=($events['guide.requested']??0)===1&&($events['guide.applied']??0)===1
                &&array_search('guide.requested',$obs['events'],true)<array_search('guide.applied',$obs['events'],true)
                &&$obs['guided'];
        }
        foreach ($spec['params']??[] as $key=>$value) {
            if (!in_array($key,['quantity','duration','pages','review_plan','template','images'],true)) throw new InvalidArgumentException('parameter');
            $checks['param_'.$key]=isset($obs['actual'][$key])&&$obs['actual'][$key]===$value;
        }
        foreach ($spec['contains']??[] as $i=>$word) {
            if (!is_string($word)||$word==='') throw new InvalidArgumentException('empty expected word');
            $checks['answer_'.$i]=str_contains($obs['reply'],$word);
        }
        $start=array_search('run.started',$obs['events'],true);
        $finish=array_search($obs['status']==='awaiting_confirmation'?'plan.ready':'run.completed',$obs['events'],true);
        $checks['progress_trace']=$start!==false&&$finish!==false&&$start<$finish;
        $checks['single_run']=$obs['requests']===1;
        if ($obs['tasks']) $checks['single_execution']=count(array_unique($obs['tasks']))===count($obs['tasks']);
        if ($preflight) {
            $checks['unbilled_rejection']=$obs['model_calls']===0&&$obs['unsettled']===0&&$checks['no_generation']
                &&in_array('plan.unsupported',$obs['events'],true)&&!in_array('model.completed',$obs['events'],true);
        } elseif (isset($obs['bill_keys'])) {
            $keys=array_filter($obs['bill_keys'],'strlen');
            $checks['distinct_receipts']=count(array_unique($keys))===$obs['model_calls']&&$obs['model_calls']>0;
        }
        if (!empty($spec['delivery'])) $checks['single_project']=($obs['projects']??0)===1;
        if (!$preflight) $checks['metered']=$obs['model_calls']>0&&$obs['unsettled']===0;
        if (($spec['schema']??1)===2) $checks+=AgentEvidence::checks($spec,$obs);
        return $checks;
    }

    public static function summary(array $cases): array
    {
        $groups=[];$totals=[];$modelCalls=$cost=0;
        foreach ($cases as $case) {
            $modelCalls+=$case['model_calls'];$cost+=$case['points'];
            foreach ($case['checks'] as $check=>$pass) {
                $totals[$check]??=['pass'=>0,'total'=>0];
                $totals[$check]['total']++;
                if ($pass) $totals[$check]['pass']++;
            }
            // Do not count a successful retry as an independent example or hide its first failure.
            if (!$case['clear']) continue;
            $key=$case['scenario'];
            $success=$case['checks']['proposal']??$case['checks']['plan_only']??null;
            if ($success===null) throw new InvalidArgumentException('clear must target a proposal');
            $groups[$key]=($groups[$key]??true)&&$success&&($case['checks']['input_match']??true);
        }
        $n=count($groups);$k=count(array_filter($groups));
        return ['runs'=>count($cases),'model_calls'=>$modelCalls,'points'=>round($cost,6),'direct'=>[
            'scenarios'=>$n,'passed'=>$k,'rate'=>$n?round($k/$n,4):null,
            'meets_target'=>$n>=20?$k*100>=95*$n:null
        ],'checks'=>$totals];
    }
}
