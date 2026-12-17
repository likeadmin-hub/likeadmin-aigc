<?php
declare(strict_types=1);
namespace app\common\service\agent;

/** Only local continuations with known outcomes can be replayed. No generic
 * retry of a model, paid effect or a partially returned tool call. */
final class RecoveryPoint
{
    public static function make(array $run,string $kind,array $data): array
    {
        return ['claim'=>hash('sha256',$run['lease_token']),'kind'=>$kind,
            'scope'=>self::scope($run),'data'=>$data];
    }

    public static function eligible(array $run,array $point,array $bill): bool
    {
        if (empty($run['lease_token'])||!empty($run['cancel_requested'])||$run['status']!=='running'
            ||!empty($bill['pending'])||!empty($bill['reserved'])
            ||($point['claim']??'')!==hash('sha256',$run['lease_token'])
            ||($point['scope']??'')!==self::scope($run)) return false;
        return match ($point['kind']??'') {
            'choice','final'=>$run['phase']==='chat',
            'continuation'=>$run['phase']==='chat' && is_int($point['data']['source']??null)
                && $point['data']['source']>0,
            'response'=>$run['phase']==='chat'&&(json_decode($run['preferences'],true)['_decision_channel']??'')==='native',
            'cursor','segment'=>$run['phase']==='reading',
            default=>false,
        };
    }

    /** A new worker, fresh lease or repeated snapshot is not progress.
     * Allow another takeover only beyond a committed stage or read segment.
     * This bounds retries by the actual work, with no reset on user edits. */
    public static function advanced(int $point,int $lastResume,int $lastProgress): bool
    {
        return $point>0 && ($lastResume===0 || ($lastResume<$lastProgress && $lastProgress<$point));
    }

    public static function scope(array $run): string
    {
        $prefs=json_decode($run['preferences'],true);
        $scope=[$run['tenant_id'],$run['user_id'],$run['session_id'],$run['id'],
            $run['message_id'],$run['phase'],$run['content'],$run['attachments'],$prefs['_guide_version']??0,
            $prefs['_topic']['root_run_id']??0,$prefs['_sequence']??null,$prefs['_long_reads']??null];
        // Extra authority belongs to the new channel only. Legacy checkpoints
        // have to keep matching while the worker fleet rolls forward.
        if (($prefs['_decision_channel']??'')==='native'||($prefs['_decision_version']??0)>=12) {
            foreach (['_decision_channel','_workspace','_task_mode','mode','models','generation',
                '_turn','_topic_focus','_pilot_limit','_ppt_client','_prior_plan'] as $key) {
                $scope[]=$prefs[$key]??null;
            }
            if (isset($prefs['_decision_version'])) $scope[]=$prefs['_decision_version'];
            if (isset($prefs['_tool_rounds'])) $scope[]=$prefs['_tool_rounds'];
            if (isset($prefs['_task_limit'])) $scope[]=['task_limit'=>$prefs['_task_limit']];
        }
        if (isset($prefs['_requirements_version'])) $scope[]=['requirements'=>TaskRequirements::fingerprint($prefs)];
        return hash('sha256',serialize($scope));
    }
}
