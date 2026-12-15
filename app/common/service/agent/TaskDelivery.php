<?php
declare(strict_types=1);
namespace app\common\service\agent;

/** Local receipt policy. A recovery decision may read an existing task, never submit a new one. */
final class TaskDelivery
{
    public static function status(array $receipt): string
    {
        return match($receipt['status']??(!empty($receipt['results'])?'success':'running')) {
            'success','completed','succeeded','partial_success'=>'success',
            'failed','error','canceled','cancelled'=>'failed',
            'needs_review'=>'needs_review',
            default=>'running',
        };
    }

    public static function missingOutput(int $attempts,bool $manual): string
    {
        return $manual || $attempts>=3 ? 'needs_review' : 'running';
    }

    /** File-bearing actions and documents are distinct from text-only stages.
     * The caller supplies only scoped, registered artifact ids. */
    public static function snapshot(array $files, array $documents): ?array
    {
        $ids=$documents;
        $total=$ready=count($documents);
        $saving=false;
        foreach ($files as $file) {
            if (!empty($file['removed'])||!empty($file['superseded'])||$file['status']==='canceled') continue;
            ++$total;
            $saving=$saving||!empty($file['saving']);
            if ($file['status']!=='success'||empty($file['artifact_ids'])||empty($file['task_id'])) continue;
            if (empty($file['delivery_issue'])) ++$ready;
            array_push($ids,...$file['artifact_ids']);
        }
        if (!$total) return null;
        return ['total'=>$total,'completed'=>$ready,'artifact_ids'=>array_values(array_unique($ids)),
            'phase'=>$saving?'saving':($ready===$total?'ready':'pending')];
    }
}
