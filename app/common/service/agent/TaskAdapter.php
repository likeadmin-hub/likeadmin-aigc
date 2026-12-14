<?php
declare(strict_types=1);
namespace app\common\service\agent;

use Closure;
use InvalidArgumentException;
use LogicException;

/**
 * Resolve a single owner from persisted task facts for both observing and
 * acting. Client tool selections are not registrations or permissions.
 * A handler must recheck access and mutable state inside its own transaction.
 */
final readonly class TaskAdapter
{
    public function __construct(
        public string $name,
        private Closure $owns,
        private Closure $read,
        private array $actions=[],
        private ?Closure $execute=null,
    ) {
        if (!preg_match('/^[a-z][a-z0-9_]{0,47}$/D',$name) || (bool)$actions!==($execute!==null)) {
            throw new LogicException('Invalid task adapter');
        }
    }

    public static function resolve(array $root,self ...$adapters): ?self
    {
        $owner=null;
        foreach ($adapters as $adapter) {
            if (!($adapter->owns)($root)) continue;
            if ($owner!==null) throw new LogicException('Conflicting task owners');
            $owner=$adapter;
        }
        return $owner;
    }

    /** A partial or out-of-scope observation may not expose a stale card. */
    public function observe(array $root): ?array
    {
        $result=($this->read)($root);
        if (!$result||($result['task']['state']??'unavailable')==='unavailable') return null;
        $task=$result['task'];
        if (($task['id']??null)!==(int)$root['id']||($task['session_id']??null)!==(int)$root['session_id']||
            !is_array($result['card']??null)) throw new LogicException('Inconsistent task view');
        return ['task'=>['adapter'=>$this->name]+$task,'card'=>$result['card']];
    }

    public function command(array $root,array $input): array
    {
        foreach (['run_id'=>'id','session_id'=>'session_id'] as $param=>$field) {
            $value=$input[$param]??null;
            if ((!is_string($value)&&!is_int($value))||(string)$value!==(string)$root[$field])
                throw new InvalidArgumentException('会话不匹配');
        }
        if (!$this->execute||!in_array($input['action']??null,$this->actions,true)||
            (array_key_exists('adapter',$input)&&$input['adapter']!==$this->name)||!($this->owns)($root))
            throw new InvalidArgumentException('当前任务不支持此操作');
        return ($this->execute)($root,$input);
    }
}
