<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_llm\agent;

use app\common\service\agent\{AgentPilot,TaskDelivery};

/** The existing job is the only source of files. Verification never grants
 * a retry. Do I/O before taking the step lock; persist with its usual fence. */
final class CreativeMediaEvidence
{
    public static function inspect(array $run,array $step,array $result): array
    {
        $code=$step['tool_code'];
        $task=(int)($result['task_id']??$result['id']??$step['task_id']??0);
        if (!AgentPilot::orchestrated(AgentStore::json($run['preferences']??[]))
            || !in_array($code,['aigc_image','aigc_video'],true) || TaskDelivery::status($result)!=='success'
            || $task<1 || (!empty($step['task_id']) && $task!==(int)$step['task_id'])
            || !is_array($result['results']??null)) return $result;
        $end=microtime(true)+12;
        foreach ($result['results'] as $i=>$row) {
            if (!is_array($row)) continue;
            unset($result['results'][$i]['_agent_readable']);
            if (($row['stored']??true)===false) continue;
            // Even a correctly sized supplier response is not proof that
            // the result file can be opened by its owner.
            $result['results'][$i]['_agent_readable']=false;
            if (empty($row['id']) || microtime(true)>$end) continue;
            try {
                $facts=AgentMediaReader::measureOutput((int)$run['tenant_id'],(int)$run['user_id'],$task,$code,$row);
                if (!$facts) continue;
                $result['results'][$i]=['_agent_readable'=>true]+$facts+$row;
            } catch (\Throwable $e) {
                // Unavailable decoder, large object, or expired access: keep
                // the receipt intact and require review. No supplier retry.
                \app\common\service\open_platform\OpenCallContext::rethrowLostAuthority($e);
            }
        }
        return $result;
    }

    /** Project measured values only. Storage locations, prices and supplier
     * payloads must never appear in the public measurement. */
    public static function project(int $step,string $code,array $rows,int $files): array
    {
        $found=[];
        if (count($rows)!==$files || !in_array($code,['aigc_image','aigc_video'],true)) return [];
        foreach (array_values($rows) as $i=>$row) {
            if (!is_array($row) || ($row['_agent_readable']??false)!==true) continue;
            $m=['step_id'=>$step,'position'=>$i+1,'width'=>(int)$row['width'],'height'=>(int)$row['height']];
            if ($code==='aigc_video') $m+=['duration_seconds'=>(float)$row['duration_seconds'],'first_frame'=>true];
            $found[]=$m;
        }
        return $found;
    }
}
