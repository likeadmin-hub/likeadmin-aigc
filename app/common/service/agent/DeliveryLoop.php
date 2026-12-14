<?php
declare(strict_types=1);
namespace app\common\service\agent;

use InvalidArgumentException;

/**
 * A provider receipt proves execution, not acceptance. Each inspection must
 * refer to a new owned revision. Only the host can enqueue the permitted effect.
 */
final class DeliveryLoop
{
    public static function start(int $step, int $repairs): array
    {
        if ($step<1 || !in_array($repairs,[0,1],true)) throw new InvalidArgumentException('Invalid delivery policy');
        return ['step'=>$step,'limit'=>$repairs,'phase'=>'waiting','checks'=>[],'kernel'=>[]];
    }

    public static function begin(array $state,int $step,int $artifact): array
    {
        if ($state['step']!==$step || $artifact<1 || !in_array($state['phase'],['waiting','repairing'],true)
            || count($state['checks'])>$state['limit'] || in_array($artifact,array_column($state['checks'],'artifact'),true))
            throw new InvalidArgumentException('Duplicate or stale inspection');
        $state['phase']='checking';
        $state['artifact']=$artifact;
        return $state;
    }

    /** No prices, tools, artifact identities or execution parameters are accepted from the reviewer. */
    public static function observe(array $state,array $report): array
    {
        if ($state['phase']!=='checking' || array_diff(array_keys($report),['checks','revision','decision'])
            || !in_array($report['decision']??null,['accept','revise','defer'],true)
            || !is_array($report['checks']??null) || !array_is_list($report['checks'])
            || count($report['checks'])<1 || count($report['checks'])>12)
            throw new InvalidArgumentException('Invalid review');
        $fail=false;
        $unknown=false;
        foreach ($report['checks'] as $row) {
            if (!is_array($row) || array_diff(array_keys($row),['criterion','evidence','result'])
                || !in_array($row['result']??null,['pass','fail','unknown'],true))
                throw new InvalidArgumentException('Invalid evidence');
            foreach (['criterion','evidence'] as $key) {
                if (!is_string($row[$key]??null)||trim($row[$key])===''||mb_strlen($row[$key])>400)
                    throw new InvalidArgumentException('Missing evidence');
            }
            $fail=$fail||$row['result']==='fail';
            $unknown=$unknown||$row['result']==='unknown';
        }
        $change=$report['revision']??'';
        if (!is_string($change)||mb_strlen($change)>3000) throw new InvalidArgumentException('Invalid revision');
        $action=match(true){
            $unknown=>'defer',
            !$fail&&$report['decision']==='accept'=>'accept',
            $fail&&$report['decision']==='revise'&&trim($change)!==''=>'revise',
            default=>'defer',
        };
        $finish=static fn()=>['status'=>'finished'];
        $turn=AgentKernel::turn($state['kernel'],$state['limit']+1,
            ['revise'=>static fn()=>['status'=>'observed']],
            ['accept'=>$finish,'defer'=>$finish],
            static fn($menu)=>['tool'=>in_array($action,$menu['available_tools'],true)?$action:'defer',
                'artifact'=>$state['artifact']]);
        $state['phase']=match ($turn['tool']) {
            'accept'=>'passed','revise'=>'replan',default=>'attention'
        };
        $state['checks'][]=['artifact'=>$state['artifact'],'step'=>$state['step'],
            'items'=>$report['checks'],'accepted'=>$state['phase']==='passed'];
        return $state;
    }

    public static function scheduled(array $state,int $next): array
    {
        if ($state['phase']!=='replan'||$next<=$state['step']) throw new InvalidArgumentException('Invalid next step');
        $state['step']=$next;
        $state['phase']='repairing';
        return $state;
    }
}
