<?php
declare(strict_types=1);
namespace app\common\service\agent;

use InvalidArgumentException;
use LogicException;

/**
 * One durable step per dispatch. Registrations and handlers are application code.
 * The caller owns the lease, authorization, billing and atomic checkpoint.
 */
final class AgentRuntime
{
    public function __construct(private array $routes) {}

    public function owner(string $stage): ?string
    {
        return $this->routes[$stage]['agent']??null;
    }

    /** Use the same capability declaration for discovery and execution. */
    public function allows(string $stage,string $tool): bool
    {
        return in_array($tool,$this->routes[$stage]['tools']??[],true);
    }

    public function authorize(string $stage,string $tool): void
    {
        if (!$this->allows($stage,$tool)) {
            throw new InvalidArgumentException('当前任务不支持此操作');
        }
    }

    /** The handler may use model decisions to select a declared successor only. */
    public function dispatch(string $stage,array $handlers): string
    {
        $route=$this->routes[$stage]??null;
        if (!$route||!isset($handlers[$route['handler']])) throw new LogicException('Unregistered agent step');
        $next=$handlers[$route['handler']]();
        if (!in_array($next,$route['next'],true)) throw new LogicException('Invalid agent handoff');
        return $next;
    }

    /** Summarize committed work only. No tool parameters, private reasoning or inferred successes. */
    public function activity(string $skill,string $stage,array $events): array
    {
        $history=[];
        foreach ($events as $event) {
            $agent=$this->owner($event['finished']??'');
            if (!$agent||($event['agent']??null)!==$agent) continue;
            $last=array_key_last($history);
            if ($last===null||$agent!==$history[$last]['agent']) {
                $history[]=['agent'=>$agent,'steps'=>1];
            } else ++$history[$last]['steps'];
        }
        return ['version'=>1,'skill'=>$skill,'active'=>$this->owner($stage),'history'=>array_slice($history,-12)];
    }

    /** Internal work notes stay available for inspection without becoming dialogue. */
    public static function dialogue(array $messages): array
    {
        return array_values(array_filter($messages,static fn($m)=>
            ($m['text']??'')!==''&&empty($m['transient'])&&($m['channel']??'dialogue')==='dialogue'));
    }
}
