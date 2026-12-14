<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_llm\agent;

/** Read-only presentation of persisted images. Never hide a separate requested output. */
final class AgentImageResult
{
    public static function fromSteps(array $run,array $views,array $rows): ?array
    {
        if ($run['status']!=='success'||count($views)!==count($rows)||!in_array(count($views),[1,2],true)) return null;
        foreach ($views as $i=>$view) {
            if ($view['tool_code']!=='aigc_image'||$view['status']!=='success'||(int)$view['task_id']<1
                ||(int)$rows[$i]['run_id']!==(int)$run['id']||(int)$rows[$i]['id']!==(int)$view['id']
                ||empty($view['artifact_ids'])) return null;
        }
        $result=['step_id'=>(int)end($views)['id']];
        if (count($views)===2) {
            // Only historical versions linked by the server may share a version switcher.
            if (!hash_equals(hash('sha256','repair:'.$views[0]['id']),(string)$rows[1]['step_key'])) return null;
            $result['previous_step_id']=(int)$views[0]['id'];
        }
        return $result;
    }
}
