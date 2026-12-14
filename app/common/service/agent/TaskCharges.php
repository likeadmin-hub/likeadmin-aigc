<?php
declare(strict_types=1);
namespace app\common\service\agent;
use think\facade\Db;

/** Read the existing ledger once per owned business id. Never issue or settle a payment here. */
final class TaskCharges
{
    public static function read(int $tenant,int $user,array $links,bool $requireSuccess=false): array
    {
        $owner=['tenant_id'=>$tenant,'user_id'=>$user];
        $tasks=[];
        foreach ($links as $table=>$ids) {
            $ids=array_values(array_unique(array_filter(array_map('intval',$ids))));
            if (!$ids) continue;
            $rows=Db::name('ai_app_task')->where($owner+['business_table'=>$table])
                ->whereIn('business_id',$ids)->field('id,business_id,status,actual_user_price,action_code')->select();
            if ($requireSuccess && array_diff($ids,array_column($rows->toArray(),'business_id'))) {
                throw new \InvalidArgumentException('缺少任务回执');
            }
            foreach ($rows as $row) $tasks[(int)$row['id']]=$row;
        }
        $reservations=[];
        if ($tasks) {
            $balances=Db::name('ai_consumption_log')->where($owner)->whereIn('app_task_id',array_keys($tasks))
                ->whereNotIn('billing_status',['settled','refunded'])->field('app_task_id,reserved_user_price')->select();
            foreach ($balances as $balance) {
                $id=(int)$balance['app_task_id'];
                $reservations[$id]=($reservations[$id]??0)+(int)round((float)$balance['reserved_user_price']*1000000);
            }
        }
        $ledger=self::summarize($tasks,$reservations);
        if ($requireSuccess && (!$tasks||$ledger['pending']||array_diff(array_column($tasks,'status'),['success']))) {
            throw new \InvalidArgumentException('任务或费用待核对');
        }
        return $ledger;
    }

    /** Unsettled prices are in millionths. Never present the proposal price as a hold. */
    public static function summarize(array $tasks,array $reservations=[]): array
    {
        $paid=0;$pending=0;$reserved=0;$breakdown=[];
        foreach ($tasks as $id=>$row) {
            if (isset($reservations[$id])||$row['actual_user_price']===null||
                !in_array($row['status'],['success','failed','canceled'],true)) {
                $reserved+=$reservations[$id]??0;
                ++$pending;
                continue;
            }
            $value=(int)round((float)$row['actual_user_price']*1000000);
            $paid+=$value;
            $key=$row['action_code'];
            $breakdown[$key]=($breakdown[$key]??0)+$value;
        }
        return ['points'=>$paid/1000000,'reserved'=>$reserved/1000000,'pending'=>$pending,'calls'=>count($tasks),
            'actions'=>array_map(static fn($v)=>$v/1000000,$breakdown)];
    }

    public static function remaining(array $ledger,float $limit): float
    {
        if ($ledger['pending']||$limit<=0||$ledger['points']>=$limit)
            throw new \InvalidArgumentException('费用待核对或已达到任务上限，请检查账单');
        return round($limit-$ledger['points'],6);
    }
}
