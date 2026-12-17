<?php
declare(strict_types=1);

/** Only grade evidence from the requested stage. Missing observations never count as a pass. */
final class AgentEvidence
{
    public static function checks(array $spec, array $obs): array
    {
        $checks=[];
        if (!empty($spec['clear'])) {
            $topics=$spec['subjects']??[];
            if (!$topics || !is_array($topics)) throw new InvalidArgumentException('missing subject tests');
            $plan=$obs['plan']??[];
            $body=match ($spec['goal']) {
                'slides'=>($plan['title']??'').' '.($plan['approach']??''),
                'image','video'=>$obs['actual']['prompt']??'',
                'document'=>$obs['document']??'',
                default=>throw new InvalidArgumentException('unsupported clear goal')
            };
            $checks['subject_match']=false;
            foreach ($topics as $token) {
                if (!is_string($token)||trim($token)==='') throw new InvalidArgumentException('empty subject');
                if (mb_stripos($body,$token)!==false) $checks['subject_match']=true;
            }
            $checks['no_reask']=!preg_match('/(?:请问|请(?:再|先)?(?:告知|提供|补充|问一下)|(?:几|多少)页|什么(?:风格|主题)|how many slides|could you (?:provide|specify)|[?？]\s*$)/iu',trim($obs['reply']??''));
            $checks['route']=($obs['tool']??'')===($spec['tool']??'');
            if ($spec['goal']==='slides') {
                if (empty($spec['delivery'])) {
                    $checks['plan_only']=($obs['projects']??-1)===0&&empty($obs['project'])&&empty($obs['artifacts'])&&empty($obs['tasks']);
                }
                if (!empty($spec['require_summary'])) {
                    $summary=trim((string)($plan['approach']??''));
                    $checks['summary']=$summary!==''&&!preg_match('/(?:每页|[，、：,])$/u',$summary);
                }
                $checks['usable']=trim((string)($plan['title']??''))!=='' && ($plan['pages']??0)>0
                    && isset($plan['images']) && $plan['images']>=0 && !empty($plan['key']);
            }
        }
        // Inspect the requested artifact, not an optimistic chat acknowledgment.
        foreach (['must_include'=>true,'must_exclude'=>false] as $field=>$required) {
            if (!array_key_exists($field,$spec)) continue;
            $source=match ($spec['goal']) {
                'slides'=>$obs['plan']['approach']??'',
                'image','video'=>$obs['actual']['prompt']??'',
                'document'=>$obs['document']??'',
                default=>$obs['reply']??''
            };
            if (!is_array($spec[$field])||!array_is_list($spec[$field])||!$spec[$field]) throw new InvalidArgumentException($field);
            foreach ($spec[$field] as $i=>$phrase) {
                if (!is_string($phrase)||trim($phrase)==='') throw new InvalidArgumentException('empty phrase');
                $checks[$field.'_'.$i]=is_string($source)&&trim($source)!==''&&(mb_stripos($source,$phrase)!==false)===$required;
            }
        }
        if (!empty($spec['delivery'])) {
            $p=$obs['project']??[];
            $stages=array_column($p['timeline']??[],'stage');
            foreach (['pages','images','review_plan'] as $param) {
                if (isset($spec['params'][$param])) $checks['proposed_'.$param]=($obs['plan'][$param]??null)===$spec['params'][$param];
            }
            $checks['child_progress']=in_array('compose',$stages,true)&&end($stages)==='done';
            $checks['first_clean']=($p['original_missing']??null)===false;
            // Opt-in so a stricter diagnostic never silently changes a frozen baseline.
            if (!empty($spec['verify_snapshot'])) {
                $checks['verified_snapshot']=($p['delivery_state']??null)==='delivered'
                    &&($p['verified_revision']??null)===($p['revision']??-1)
                    &&($p['verified_revision']??0)>0&&($p['unfinished_pages']??null)===[];
            }
            foreach (['pages'=>'slides','images'=>'images'] as $key=>$field) {
                if (isset($spec['params'][$key])) {
                    $checks['executed_'.$key]=($p[$field]??null)===$spec['params'][$key];
                }
            }
            if (!empty($spec['auto_review'])) {
                $checks['visual_coverage']=!empty($p['slides'])&&($p['reviewed']??null)===$p['slides']
                    &&($p['review_pages']??null)===range(1,$p['slides'])
                    &&($p['review_interrupted']??null)===false&&($p['deferred']??null)===0
                    &&($p['quality_revision']??null)===($p['revision']??-1);
            }
        }
        foreach (['reference','changed_copy','export','submissions','visible_events'] as $field) {
            if (!isset($spec[$field])) continue;
            $actual=$obs['evidence'][$field]??null;
            $checks[$field]=match ($field) {
                'changed_copy'=>is_string($actual)&&trim($spec[$field])!==''&&str_contains($actual,$spec[$field]),
                'export'=>!empty($spec[$field])&&($actual['reopened']??null)===true&&($actual['editable']??null)===true
                    &&($actual['revision']??null)===($obs['project']['revision']??-1),
                'submissions'=>is_array($actual)&&$actual!==[]&&count($actual)===count(array_unique($actual))
                    &&count($actual)===$spec[$field],
                'visible_events'=>is_array($actual)&&count($actual)>=3&&$actual===array_values(array_unique($actual))
                    &&!array_diff($spec[$field],$actual)&&!array_diff($actual,$obs['events']??[])
                    &&array_values(array_intersect($obs['events']??[],$actual))===$actual,
                default=>$actual===$spec[$field]
            };
        }
        if (!empty($spec['office_check'])) {
            $export=$obs['evidence']['export']??[];
            $render=$export['audit']??[];
            $total=(int)($obs['project']['slides']??0);
            $checks['office_check']=!empty($spec['export'])&&$total>0&&$total<=50&&
                preg_match('/^[a-f0-9]{64}$/D',(string)($export['sha256']??''))===1&&
                ($render['sha256']??null)===$export['sha256']&&
                preg_match('/^[a-f0-9]{64}$/D',(string)($render['pdf_sha256']??''))===1&&
                ($render['revision']??null)===($export['revision']??-1)&&
                ($render['slides']??null)===$total&&($render['flags']??null)===[]&&
                is_array($render['pages']??null)&&count($render['pages'])===$total&&
                array_column($render['pages'],'page')===range(1,$total);
            if ($checks['office_check']) foreach ($render['pages'] as $page) {
                if (($page['outside']??null)!==0||($page['overlap']??null)!==0||
                    !is_int($page['text']??null)||$page['text']<=0) $checks['office_check']=false;
            }
        }
        return $checks;
    }

    /** Compare the same frozen request in independent sessions. Different UI
     * settings and retries never manufacture an additional test subject. */
    public static function paired(array $cases,array $sessions): array
    {
        $buckets=$seen=[];
        $reused=$duplicates=0;
        foreach ($cases as $name=>$case) {
            if (!$case['clear']) continue;
            $mode=$case['expected_tool']==='auto'?'auto':'selected';
            $key=$case['scenario'];
            $session=(int)($sessions[$name]??0);
            if (!$session||isset($seen[$session])) ++$reused;
            $seen[$session]=true;
            if (isset($buckets[$key][$mode])) ++$duplicates;
            $buckets[$key][$mode]=true;
        }
        $matched=count(array_filter($buckets,static fn($row)=>count($row)===2));
        $missing=count($buckets)-$matched;
        return ['matched'=>$matched,'incomplete'=>$missing,'repeated_arms'=>$duplicates,'session_reuse'=>$reused,
            'comparable'=>$matched>=20&&!$missing&&!$reused&&!$duplicates];
    }

    /** Compare entry modes separately. Never replace the original observation with its retry. */
    public static function report(array $cases): array
    {
        $groups=[];
        foreach ($cases as $c) {
            if (!$c['clear']) continue;
            $mode=($c['expected_tool']??$c['tool'])==='auto'?'auto':'selected';
            $id=$c['scenario'];
            $ok=$c['checks'] && !in_array(false,$c['checks'],true)
                &&!empty($c['checks']['subject_match'])&&!empty($c['checks']['no_reask'])
                &&!empty($c['checks']['input_match'])&&!empty($c['checks']['route']);
            $groups[$mode][$id]=($groups[$mode][$id]??true)&&$ok;
        }
        $result=[];
        foreach (['auto','selected'] as $mode) {
            $values=$groups[$mode]??[];
            $n=count($values);$k=count(array_filter($values));
            $result[$mode]=['total'=>$n,'passed'=>$k,'gate'=>$n>=20?$k*100>=95*$n:null];
        }
        return $result;
    }
}
