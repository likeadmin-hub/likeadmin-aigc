<?php
declare(strict_types=1);
namespace app\common\service\agent;

/** Scope enrollment to new actions only. The originating run owns its lifecycle across a rollout change. */
final class AgentPilot
{
    public static function mode(int $tenant,?array $config=null): string
    {
        if ($tenant<1) return 'off';
        $config??=(array)config('agent_engine');
        foreach (['pilot','observe'] as $mode) {
            $list=preg_split('/[\s,]+/',trim((string)($config[$mode]??'')),-1,PREG_SPLIT_NO_EMPTY);
            if (in_array((string)$tenant,$list,true)) return $mode;
        }
        return 'off';
    }

    public static function enroll(int $tenant,string $client,array &$preferences,?array $config=null): void
    {
        if ($client!=='pc-v2'||empty($preferences['_ppt_client'])||!empty($preferences['_workspace'])) return;
        $mode=self::mode($tenant,$config);
        if ($mode==='off') return;
        $preferences['_task_mode']=$mode;
        if ($mode==='pilot') $preferences['_guide_v2']=true;
    }

    public static function active(array $preferences): bool
    {
        return ($preferences['_task_mode']??'')==='pilot'
            || (!isset($preferences['_task_mode'])&&isset($preferences['_pilot_limit']));
    }
}
