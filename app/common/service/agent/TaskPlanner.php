<?php
declare(strict_types=1);
namespace app\common\service\agent;

/** Pick a ready task from trusted nodes. Provider hints never introduce work or bypass dependencies. */
final class TaskPlanner
{
    public static function ready(array $nodes,array $finished): array
    {
        $done=array_fill_keys($finished,true);
        $ready=[];
        foreach ($nodes as $id=>$node) {
            if (isset($done[$id])||array_diff_key(array_fill_keys($node['requires']??[],true),$done)) continue;
            $ready[$id]=(int)($node['priority']??0);
        }
        arsort($ready,SORT_NUMERIC);
        return array_keys($ready);
    }

    /**
     * Plan the next operation against a bounded window. A second attempt must
     * leave room for all the remaining first attempts. Estimates never
     * authorize an extra call, extend a deadline or replace the billing gate.
     *
     * @return array{capacity:int,remaining:int,spare:bool}
     */
    public static function window(int $seconds,int $stepSeconds,int $pending): array
    {
        if ($stepSeconds<1||$pending<0) throw new \InvalidArgumentException('Invalid work estimate');
        $slots=intdiv(max(0,$seconds),$stepSeconds);
        return ['capacity'=>min($slots,$pending),'remaining'=>max(0,$pending-$slots),'spare'=>$slots>$pending];
    }

    /** Validate a complete dependency proposal first. A cyclic plan must not partially execute. */
    public static function valid(array $nodes): bool
    {
        $done=[];
        while (count($done)<count($nodes)) {
            $ready=self::ready($nodes,$done);
            if (!$ready) return false;
            array_push($done,...$ready);
        }
        return true;
    }
}
