<?php
declare(strict_types=1);
namespace app\common\service\agent;
use think\facade\Db;

/** Read the existing ledger once per owned business id. Never issue or settle a payment here. */
final class TaskCharges
{
    public static function read(int $tenant,int $user,array $links): array
    {
        $paid=0;$pending=0;$calls=0;$breakdown=[];
        foreach ($links as $table=>$ids) {
            $ids=array_unique(array_filter(array_map('intval',$ids)));
            if (!$ids) continue;
            $rows=Db::name('ai_app_task')->where(['tenant_id'=>$tenant,'user_id'=>$user,'business_table'=>$table])
                ->whereIn('business_id',$ids)->field('status,actual_user_price,action_code')->select();
            foreach ($rows as $row) {
                $calls++;
                if ($row['actual_user_price']===null||!in_array($row['status'],['success','failed','canceled'],true)) {
                    $pending++;continue;
                }
                $value=(int)round((float)$row['actual_user_price']*1000000);
                $paid+=$value;
                $key=$row['action_code'];
                $breakdown[$key]=($breakdown[$key]??0)+$value;
            }
        }
        return ['points'=>$paid/1000000,'pending'=>$pending,'calls'=>$calls,
            'actions'=>array_map(static fn($v)=>$v/1000000,$breakdown)];
    }

    public static function remaining(array $ledger,float $limit): float
    {
        if ($ledger['pending']||$limit<=0||$ledger['points']>=$limit)
            throw new \InvalidArgumentException('费用待核对或已达到任务上限，请检查账单');
        return round($limit-$ledger['points'],6);
    }
}
