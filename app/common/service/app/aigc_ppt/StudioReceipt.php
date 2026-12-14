<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_ppt;

use app\common\service\power\TextSettlementPending;
use think\facade\Db;

/** Observe the original ledger. No provider submission, repricing, wallet write or refund here. */
final class StudioReceipt
{
    private static function find(array $run,int $cid): ?array
    {
        if ($cid<=0) return null;
        return Db::name('ai_app_task')->alias('a')->join('ai_consumption_log l',
            'a.id=l.app_task_id AND a.tenant_id=l.tenant_id AND a.user_id=l.user_id AND a.app_code=l.app_code')
            ->where(['a.tenant_id'=>$run['tenant_id'],'a.user_id'=>$run['user_id'],'a.app_code'=>'aigc_ppt',
                'a.business_table'=>Projects::RUN,'a.business_id'=>$run['id'],'l.id'=>$cid])
            ->field('l.run_status,l.billing_status,l.error_code,l.action_code')->find()?:null;
    }

    /** A local release alone does not prove the provider rejected the request. */
    public static function released(array $run): bool
    {
        $since=(int)($run['context']['working']??0);
        if (!$since) return false;
        $rows=Db::name('ai_app_task')->alias('a')->join('ai_consumption_log l',
            'a.id=l.app_task_id AND a.tenant_id=l.tenant_id AND a.user_id=l.user_id AND a.app_code=l.app_code')
            ->where(['a.tenant_id'=>$run['tenant_id'],'a.user_id'=>$run['user_id'],'a.app_code'=>'aigc_ppt',
                'a.business_table'=>Projects::RUN,'a.business_id'=>$run['id']])
            ->where('l.create_time','>=',$since)->field('l.billing_status,l.run_status')->limit(2)->select()->toArray();
        return count($rows)===1&&$rows[0]['billing_status']==='refunded'&&$rows[0]['run_status']==='failed';
    }

    public static function capture(array $book,array $run,TextSettlementPending $e): array
    {
        $row=self::find($run,$e->consumptionId);
        $complete=$row&&$row['run_status']==='success'&&$row['error_code']!=='provider_stream_incomplete'
            &&($e->usage['usage_complete']??true)!==false;
        $saved=['id'=>$e->consumptionId,'pending'=>true,'start'=>time(),'checks'=>0,'step'=>(int)$run['step'],
            'revision'=>(int)$book['revision'],'role'=>$row['action_code']??'','partial'=>$row&&$row['error_code']==='provider_stream_incomplete'];
        if ($saved['partial'] && self::failedBeforeOutput($e->result)) $saved['no_output_failure']=true;
        if ($complete) {
            $fn=$e->result['tool_calls'][0]['function']??[];
            $result=['content'=>(string)($e->result['content']??'')];
            if ($fn) $result['tool_calls']=[['function'=>array_intersect_key($fn,['name'=>1,'arguments'=>1])]];
            if (strlen(Deck::encode($result))<=256000) $saved['response']=$result;
        }
        return $saved;
    }

    /** Presentation only. A failed terminal is not a zero-usage or refund receipt. */
    public static function failedBeforeOutput(array $result): bool
    {
        $proof=$result['protocol_evidence']??[];
        $diagnostic=$result['protocol_diagnostic']??[];
        if (($proof['branch']??'')!=='native_responses'||($proof['terminal_seen']??false)!==true
            ||($proof['terminal_status']??'')!=='failed'||($proof['legacy_output_event_count']??0)!==0
            ||($diagnostic['last_event']??'')!=='response.failed'||($diagnostic['response_status']??'')!=='failed'
            ||!empty($result['tool_calls'])||($result['content']??'')!=='') return false;
        foreach (['output_items','visible_chars','reasoning_chars','delta_count','reasoning_delta_count','function_delta_count'] as $key)
            if (($diagnostic[$key]??null)!==0) return false;
        return true;
    }

    public static function status(array $run,array $saved): string
    {
        $row=self::find($run,$saved['id']);
        if (!$row||$saved['step']!=(int)$run['step']||$row['action_code']!==$saved['role']) return 'unknown';
        if ($row['billing_status']==='refunded') return 'refunded';
        if ($row['billing_status']==='settled'&&$row['run_status']==='success'&&isset($saved['response'])&&!$saved['partial']) return 'ready';
        if ($saved['partial']) return 'partial';
        return $saved['checks']>=8||time()-$saved['start']>100?'unknown':'waiting';
    }

    /** A partial reply is never parsed. Finish remaining approved copy locally without new paid steps. */
    public static function salvage(array &$book,array &$ctx): int
    {
        $doc=$book['document'];$added=[];
        for ($i=(int)($ctx['cursor']??0);$i<count($ctx['plan']??[]);++$i) {
            if (isset($ctx['agenda']['held'][$i+1])) {
                $slide=$ctx['agenda']['held'][$i+1];
                $doc['slides'][]=$slide;
                $added[]=$slide['slide_id'];
                unset($ctx['agenda']['held'][$i+1]);
                continue;
            }
            try {
                $layout=ArtDirection::recover($ctx['plan'][$i],false,0,$ctx['direction']??[]);
            } catch (\InvalidArgumentException) { break; }
            $doc['slides'][]=$layout['slide'];
            $added[]=$layout['slide']['slide_id'];
        }
        if ($added) {
            $assets=Assets::imageIds($book['tenant_id'],$book['user_id'],$doc);
            Projects::write($book,Deck::check($doc,count($doc['slides']),$assets,$book['document']),'local_recovery');
            $ctx['generated']=array_merge($ctx['generated']??[],$added);
            $ctx['cursor']=($ctx['cursor']??0)+count($added);
            StudioCheck::finish($book,$ctx);
        }
        return count($added);
    }
}
