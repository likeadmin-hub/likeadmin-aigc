<?php
declare(strict_types=1);

/** Run observations are from persisted database rows. Case expectations are supplied independently. */
final class AgentAcceptance
{
    private const GOALS=['consult','answer','slides','image','video','read','switch','decline'];
    public static function grade(array $spec,array $obs): array
    {
        $goal=$spec['goal']??'';
        if (!in_array($goal,self::GOALS,true)) throw new InvalidArgumentException('goal');
        $checks=[];
        $text=in_array($goal,['answer','consult','read','decline'],true);
        $media=in_array($goal,['image','video'],true);
        if ($text||$goal==='switch') {
            $checks['reply']=$obs['status']==='success'&&trim($obs['reply'])!=='';
            $checks['no_generation']=!$obs['plan']&&!$obs['steps']&&!$obs['artifacts']&&!$obs['project'];
        }
        if ($media) {
            $checks['plan_only']=$obs['status']==='awaiting_confirmation'&&count($obs['steps'])===1
                &&$obs['steps'][0]['status']==='proposed'&&!$obs['steps'][0]['task_id']
                &&$obs['steps'][0]['tool_code']==='aigc_'.$goal&&!$obs['project']&&!$obs['artifacts'];
        }
        if ($goal==='slides') {
            $checks['proposal']=$obs['status']==='success'&&!empty($obs['plan'])&&!$obs['steps'];
            if (!empty($spec['delivery'])) {
                $checks['delivered']=$obs['project']&&$obs['project']['state']==='done'&&$obs['project']['slides']>0;
                $checks['complete_data']=$checks['delivered']&&!$obs['project']['missing'];
            }
        }
        if (isset($spec['tool'])) $checks['tool']=$obs['tool']===$spec['tool'];
        if (isset($spec['from'])) $checks['same_session']=$obs['same_session']===true;
        if ($goal==='read') $checks['read_saved']=in_array('presentation.read',$obs['events'],true);
        if (!empty($spec['adjust'])) $checks['applied']=in_array('guide.applied',$obs['events'],true)&&$obs['guided'];
        foreach ($spec['params']??[] as $key=>$value) {
            if (!in_array($key,['quantity','duration','pages','review_plan','template','images'],true)) throw new InvalidArgumentException('parameter');
            $checks['param_'.$key]=isset($obs['actual'][$key])&&$obs['actual'][$key]===$value;
        }
        foreach ($spec['contains']??[] as $i=>$word) {
            if (!is_string($word)||$word==='') throw new InvalidArgumentException('empty expected word');
            $checks['answer_'.$i]=str_contains($obs['reply'],$word);
        }
        $checks['progress_trace']=in_array('run.started',$obs['events'],true)&&
            in_array($obs['status']==='awaiting_confirmation'?'plan.ready':'run.completed',$obs['events'],true);
        $checks['single_run']=$obs['requests']===1;
        $checks['single_execution']=count(array_unique($obs['tasks']))===count($obs['tasks']);
        $checks['metered']=$obs['model_calls']>0&&$obs['unsettled']===0;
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
            $groups[$key]=($groups[$key]??true)&&$success;
        }
        $n=count($groups);$k=count(array_filter($groups));
        return ['runs'=>count($cases),'model_calls'=>$modelCalls,'points'=>round($cost,6),'direct'=>[
            'scenarios'=>$n,'passed'=>$k,'rate'=>$n?round($k/$n,4):null,
            'meets_target'=>$n>=20?$k*100>=95*$n:null
        ],'checks'=>$totals];
    }
}
