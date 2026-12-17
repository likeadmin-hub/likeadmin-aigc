<?php
declare(strict_types=1);
namespace app\common\service\agent;

use LogicException;

/**
 * One decision and at most one tool per durable step. The owning app supplies
 * capabilities, authorization, the budget and a transaction to commit state.
 * No provider, document schema, billing model or prompt is assumed here.
 */
final class AgentKernel
{
    /**
     * Tools are registered by trusted code. A terminal tool may still reject a
     * draft: the next decision receives feedback, never the uncommitted draft.
     *
     * @param array<string,callable> $tools
     * @param array<string,callable> $terminal
     * @return array{status:string,tool:string,feedback?:array,route?:string}
     */
    public static function turn(array &$state,int $limit,array $tools,array $terminal,callable $decide): array
    {
        $remaining=$limit-($state['used']??0);
        if ($remaining<1||!$terminal) throw new LogicException('No decision budget or finishing action');
        $available=$terminal+($remaining>1?$tools:[]);
        $request=$decide([
            'available_tools'=>array_keys($available),'remaining_calls'=>$remaining,
            'last_result'=>$state['last']??null,'finish_now'=>$remaining===1
        ]);
        $name=is_string($request['tool']??null)?$request['tool']:'';
        $state['used']=$limit-$remaining+1;
        $known=isset($available[$name]);
        $args=is_array($request)?$request:[];
        // Explanations cannot turn a repeated read into new evidence.
        unset($args['message'],$args['reason'],$args['tool']);
        ksort($args);
        $key=hash('sha256',serialize([$name,$args]));
        if (isset($state['seen'][$key])) {
            $result=['status'=>'stopped','feedback'=>['code'=>'repeated_action']];
        } elseif (!$known) {
            $result=['status'=>'blocked','feedback'=>['code'=>'unavailable']];
        } else {
            $result=$available[$name]($request);
        }
        $status=$result['status']??'';
        if (!in_array($status,['observed','blocked','finished','stopped'],true)) throw new LogicException('Invalid tool outcome');
        if ($status==='finished'&&!isset($terminal[$name])) throw new LogicException('Only a finishing tool can complete a turn');
        if ($status==='blocked') {
            $state['rejections']=($state['rejections']??0)+1;
            if ($state['rejections']>=2) $result['status']='stopped';
        }
        if ($remaining===1&&$result['status']!=='finished') $result['status']='stopped';
        $state['seen'][$key]=true;
        $state['last']=['tool'=>$known?$name:'unavailable','status'=>$result['status']]+
            array_intersect_key($result,['feedback'=>true]);
        return $state['last']+array_intersect_key($result,['route'=>true]);
    }

    /** A model preference is evidence, not authority to bypass an invariant. */
    public static function choose(array $options,?int $preferred=null): ?int
    {
        $best=null;
        foreach ($options as $id=>$option) {
            if (!is_int($id)||!empty($option['blocked'])) continue;
            if ($best===null||$option['cost']<$options[$best]['cost']||
                ($option['cost']===$options[$best]['cost']&&$preferred===$id)) $best=$id;
        }
        return $best;
    }

    /** Keep a bounded public log of committed facts, never tool arguments or model reasoning. */
    public static function record(array &$state,string $action,string $outcome,array $targets=[],int $count=0): void
    {
        $targets=array_values(array_unique(array_filter($targets,static fn($n)=>is_int($n)&&$n>0)));
        $entry=['action'=>$action,'outcome'=>$outcome,'targets'=>array_slice($targets,0,50),'count'=>max(0,$count)];
        $entries=$state['log']??[];
        if ($entries&&end($entries)===$entry) return;
        $entries[]=$entry;
        $state['log']=array_slice($entries,-24);
    }
}
