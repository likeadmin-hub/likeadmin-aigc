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
        if ($client!=='pc-v2'||!empty($preferences['_workspace'])) return;
        $mode=self::mode($tenant,$config);
        if ($mode==='off') return;
        $preferences['_task_mode']=$mode;
        if ($mode==='pilot') $preferences['_guide_v2']=true;
    }

    /** Negotiate once at admission. Queued work keeps its original wire format. */
    public static function native(array $preferences, array $model, ?array $config=null): bool
    {
        if (($preferences['_task_mode']??'')!=='pilot' || !empty($preferences['_workspace'])
            || ($model['capabilities']['supports_tools']??true)===false) return false;
        $config??=(array)config('agent_engine');
        $protocols=preg_split('/[\s,]+/',trim((string)($config['native_protocols']??'')),-1,PREG_SPLIT_NO_EMPTY);
        $protocol=$model['protocol']??'';
        return in_array($protocol,['openai_chat','openai_responses','anthropic_messages'],true)
            && in_array($protocol,$protocols,true);
    }

    /** Transport and behavior are independent. Never recompute either on resume. */
    public static function configureDecision(array &$preferences,array $model,?array $config=null): void
    {
        if (($preferences['_task_mode']??'')!=='pilot'||!empty($preferences['_workspace'])) return;
        $config??=(array)config('agent_engine');
        if (self::native($preferences,$model,$config)) {
            $preferences['_decision_channel']='native';
            $preferences['_decision_version']=11;
            if ($model['protocol']==='openai_responses') $preferences['_tool_rounds']=2;
        }
        $version=(int)($config['decision_version']??11);
        if (in_array($version,[12,13,14,15,16,17,18],true)) $preferences['_decision_version']=$version;
    }

    /** Frozen at admission. Never infer a rollout from a model name or a client flag. */
    public static function creative(array $preferences): bool
    {
        return ($preferences['_task_mode']??'')==='pilot' && empty($preferences['_workspace'])
            && in_array($preferences['_decision_version']??0,[17,18],true);
    }

    /** This version changes the planner schema. Never upgrade a queued run in place. */
    public static function orchestrated(array $preferences): bool
    {
        return self::creative($preferences) && $preferences['_decision_version']===18;
    }

    /** A trial may stop at the remaining hundredth of a point. Never
     * round an authorization up. This is not a quote or a wallet credit. */
    public static function validLimit(mixed $limit): bool
    {
        return (is_int($limit) || is_float($limit)) && is_finite($limit)
            && $limit>=1 && $limit<=10000 && round($limit,2)==$limit;
    }

    public static function active(array $preferences): bool
    {
        return ($preferences['_task_mode']??'')==='pilot'
            || (!isset($preferences['_task_mode'])&&isset($preferences['_pilot_limit']));
    }
}
