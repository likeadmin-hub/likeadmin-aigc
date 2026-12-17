<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_ppt;

use think\facade\Db;

/** Derive the agent status from the same durable events, policy and revision used by Studio. */
final class PresentationProgress
{
    public static function observe(int $t,int $u,array $book): array
    {
        $row=Db::name(Projects::RUN)->where(Projects::owner($t,$u)+
            ['project_id'=>$book['id'],'id'=>$book['active_run']])->field('id,state,step,context,events,policy')->find();
        if (!$row) return ['state'=>'unavailable','phase'=>'unavailable'];
        $ctx=json_decode($row['context'],true,64,JSON_THROW_ON_ERROR);
        $policy=json_decode($row['policy'],true,64,JSON_THROW_ON_ERROR);
        return self::describe($book,$row,$ctx,$policy,json_decode($row['events'],true,64,JSON_THROW_ON_ERROR));
    }

    public static function describe(array $b,array $row,array $ctx,array $policy,array $events): array
    {
        $rev=(int)$b['revision'];
        $q=$ctx['quality']??[];
        if ((int)($q['revision']??-1)!==$rev) $q=[];
        $metrics=$q['benchmark']??[];
        $total=(int)($policy['pages']??0);
        $written=(int)$b['page_count'];
        $audit=!empty($policy['auto_review']);
        $proof=[];
        foreach ($ctx['audits']??[] as $auditRow) {
            if (($auditRow['stage']??'')!=='proof') continue;
            foreach ($auditRow['pages']??[] as $page) {
                if (is_int($page)&&$page>0&&$page<=$written) $proof[$page]=$page;
            }
        }
        ksort($proof);
        $reviewed=count($proof);
        $unreviewed=$audit&&$total>0?array_values(array_diff(range(1,$total),$proof)):[];
        $deferred=[];
        foreach ($ctx['agenda']['deferred']??[] as $page) {
            if (is_int($page)&&$page>0&&$page<=$written&&isset($proof[$page])) $deferred[$page]=$page;
        }
        ksort($deferred);
        // Give the consumer page numbers only. Keep model feedback and source text private.
        $issuesByPage=[];
        foreach (array_merge(array_column($q['issues']??[],'page'),$q['unresolved']??[]) as $page) {
            if (is_int($page)&&$page>0&&$page<=$written) $issuesByPage[$page]=$page;
        }
        ksort($issuesByPage);
        $pending=[];
        foreach ($ctx['pending_verification']??[] as $page) {
            if (is_int($page)&&isset($proof[$page])) $pending[$page]=$page;
        }
        ksort($pending);
        $missed=!empty($q['review_interrupted'])||!empty($metrics['review_interrupted'])||!empty($metrics['deferred'])||$deferred||$pending;
        $incomplete=$audit&&($missed||$unreviewed||($metrics['reviewed']??-1)!==$written);
        $unfinished=$row['state']==='await_plan'?($ctx['copy_stops']??[]):($metrics['unfinished_copy']??[]);
        foreach ($ctx['plan']??[] as $index=>$page) {
            if (!empty($page['missing'])&&$index<$written) $unfinished[]=$index+1;
        }
        $unfinished=array_values(array_unique($unfinished));
        $issues=!empty($q['unresolved'])||!empty($q['issues'])||$unfinished
            ||!empty($metrics['missing_media'])||!empty($metrics['overflow']);
        $verified=$written>0&&$total===$written&&!empty($q['measured'])&&($metrics['pages']??-1)===$written
            &&array_key_exists('overflow',$metrics)&&$metrics['overflow']===0&&!$issues&&!$incomplete;
        $phase=$row['state'];
        $state=match ($phase) {
            'await_plan','await_answer','proposal'=>'waiting',
            'paused','failed','canceled'=>$phase,
            'proof','verify','reflow','jury','review'=>'checking',
            'done'=>$issues||$incomplete?'attention':($verified?'delivered':'draft'),
            default=>in_array($phase,Projects::ACTIVE,true)?'running':'attention'
        };
        $timeline=[];
        // Keep early milestones visible on a long deck. Collapse only contiguous events
        // for the same stage and always preserve the most recent progress tick.
        foreach ($events as $e) {
            $last=array_key_last($timeline);
            if ($last!==null&&$timeline[$last]['phase']===($e['stage']??'')) array_pop($timeline);
            $timeline[]=['seq'=>(int)($e['seq']??0),'phase'=>(string)($e['stage']??''),'planned'=>(int)($e['planned']??0),
                'time_ms'=>(int)($e['time_ms']??0),'time'=>(int)($e['time']??0),'completed'=>(int)($e['pages']??0),'revision'=>(int)($e['revision']??0)];
        }
        return ['state'=>$state,'phase'=>$phase,'run_id'=>(int)$row['id'],'seq'=>(int)$row['step'],
            'artifact_id'=>(int)$b['id'],'revision'=>$rev,'verified_revision'=>$verified?$rev:null,
            'estimate'=>(float)($policy['estimate_points']??0),'limit'=>(float)($policy['max_user_points']??0),
            'planned'=>isset($ctx['writing'])?count($ctx['writing']['pages']):count($ctx['plan']??[]),
            'remaining_images'=>$phase==='illustrate'?count($ctx['slots']??[]):0,
            'total'=>$total,'completed'=>$written,'timeline'=>count($timeline)>64?array_merge(array_slice($timeline,0,8),array_slice($timeline,-56)):$timeline,'uncertain'=>!empty($ctx['uncertain'])||!empty($ctx['reconcile']['pending']),
            'applied_commands'=>array_keys(array_filter($ctx['applied_copy']??[],static fn($page)=>$page<=$written)),
            'guide_from'=>WorkPlan::fromPage(['state'=>$phase,'policy'=>$policy,'context'=>$ctx]),
            'quality'=>['measured'=>!empty($q['measured']),'review_pending'=>StudioCheck::reviewPending($q,$audit),'auto_review'=>$audit,'reviewed'=>$reviewed,
                'review_pages'=>array_values($proof),'unreviewed'=>$unreviewed,'deferred_pages'=>array_values($deferred),
                'pending_verification'=>array_values($pending),'issue_pages'=>array_values($issuesByPage),
                'interrupted'=>$missed,'unfinished'=>$unfinished,
                'missing_media'=>array_values($metrics['missing_media']??[]),'overflow'=>$metrics['overflow']??null,
                'repairs'=>(int)($q['repaired']??0)]];
    }
}
