<?php
declare(strict_types=1);
namespace app\common\service\agent;

use InvalidArgumentException;
use JsonException;

/**
 * A single decision made from the current conversation and a server-owned menu.
 * The model can request immediate creation only in an authorized automatic
 * turn. Both forms go through the domain validator and normal admission.
 * A redirect suggests a different entry without delegating authority.
 */
final class TurnDecision
{
    public function __construct(private array $offers, private array $handoffs = [], private array $redirects = [], private bool $automatic = false,
        private array $followups = [], private bool $document = false, private bool $continuity = false,
        private string $revising = '') {}

    public function menu(): array
    {
        $actions=['reply','clarify'];
        if ($this->offers) $actions[]='draft';
        if ($this->automatic&&$this->offers&&!$this->revising) $actions[]='create';
        if ($this->handoffs) $actions[]='handoff';
        if ($this->redirects) $actions[]='redirect';
        if ($this->document&&!$this->revising) $actions[]='document';
        return ['actions'=>$actions,'drafts'=>(object)$this->offers, 'handoffs'=>array_values($this->handoffs),
            'suggest_only'=>array_values($this->redirects),'automatic'=>$this->automatic]
            +($this->followups?['then'=>$this->followups]:[])+($this->document?['document'=>true]:[]);
    }

    /**
     * Preview only the open text string of an answer or clarification. The JSON decoder
     * handles escaping, split Unicode and control characters. A preview cannot
     * supply a tool, parameter, handoff or even a final decision.
     */
    public static function replyPrefix(string $buffer): ?string
    {
        $prefix=json_decode($buffer.'"}',true,4);
        if (!is_array($prefix)||array_keys($prefix)!==['action','text']
            ||!in_array($prefix['action'],['reply','clarify'],true)||!is_string($prefix['text'])) return null;
        return $prefix['text'];
    }

    /** Use the entire final object only. Never interpret free text, a stream
     * fragment, an assistant example or an assistant-supplied tool definition. */
    public function decode(string $content): array
    {
        // Some transports repeat the closing delimiter. Accept only an
        // independently complete object followed by redundant end markers.
        // Never add missing bytes, extract an embedded object or join fragments.
        $json=trim($content);
        for ($i=0; ; ++$i) {
            try {
                $value=json_decode($json,false,32,JSON_THROW_ON_ERROR);
                break;
            } catch (JsonException $e) {
                if ($i>=2||$e->getCode()!==JSON_ERROR_SYNTAX||!str_ends_with($json,'}}')) {
                    throw new InvalidArgumentException('回复格式不完整，未提交任何任务。请重新发送这条消息。',0,$e);
                }
                $json=substr($json,0,-1);
            }
        }
        if (!$value instanceof \stdClass) throw self::invalid();
        $object=(array)$value;
        $action=$object['action']??null;
        if (!in_array($action,$this->menu()['actions'],true)) throw self::invalid();
        $notes=[];
        if ($this->revising!=='') {
            if (array_key_exists('replace',$object)) {
                if (!in_array($action,['reply','draft'],true)||!is_string($object['replace'])||trim($object['replace'])==='') throw self::invalid();
                $notes['replace']=trim($object['replace']);
                unset($object['replace']);
            } elseif (($action==='draft'&&($object['tool']??'')!==$this->revising)||isset($object['then'])) {
                throw self::invalid();
            }
        }
        if ($this->continuity) {
            if (($object['goal']??null) instanceof \stdClass) {
                $notes['goal']=(array)$object['goal'];
            }
            if ($action==='reply'&&is_string($object['withdraw']??null)) $notes['withdraw']=$object['withdraw'];
            unset($object['goal'],$object['withdraw']);
            if ($action==='draft'&&is_string($object['summary']??null)) {
                $notes['summary']=trim($object['summary']);
                unset($object['summary']);
            }
        }
        $keys=match ($action) {
            'reply','clarify'=>['action','text'],
            'draft','create'=>['action','tool','title','parameters'],
            'document'=>['action','title','text'],
            'redirect'=>['action','target','text'],
            'handoff'=>['action','target'],
            default=>throw self::invalid()
        };
        if (array_key_exists('then',$object)) {
            if (!in_array($action,['draft','create','document'],true)||!is_array($object['then'])) throw self::invalid();
            $stages=isset($notes['replace'])&&$object['then']===[]
                ?[]:TaskPlanner::continuations($object['then'],$this->followups);
            unset($object['then']);
        }
        if ($action==='draft'||$action==='create') {
            $offer=is_string($object['tool']??null)?($this->offers[$object['tool']]??null):null;
            if (!$offer) throw self::invalid();
            // The model contract is flat. Normalize to the existing nested
            // service contract by schema, accepting older nested responses too.
            // No unknown property, duplicate location or implicit precedence.
            $fields=array_diff_key($object,array_flip($keys));
            $nested=array_key_exists('parameters',$object)?$object['parameters']:(object)[];
            if (!$nested instanceof \stdClass||array_intersect_key($fields,(array)$nested)) throw self::invalid();
            $params=$fields+(array)$nested;
            if (!$params||array_diff_key($params,$offer['fields'])) throw self::invalid();
            foreach ($params as $param) if (!is_scalar($param)) throw self::invalid();
            $object=array_diff_key($object,$fields);
            // Stable key order keeps the same proposal identical across wire formats.
            $object['parameters']=[];
            foreach ($offer['fields'] as $key=>$_) {
                if (array_key_exists($key,$params)) $object['parameters'][$key]=$params[$key];
            }
        }
        if (count($object)!==count($keys)||array_diff($keys,array_keys($object))) throw self::invalid();
        foreach ($keys as $key) {
            if ($key==='parameters') continue;
            if (!is_string($object[$key])||trim($object[$key])==='') throw self::invalid();
        }
        if ($action==='handoff'&&!in_array($object['target'],$this->handoffs,true)) throw self::invalid();
        if ($action==='redirect'&&!in_array($object['target'],$this->redirects,true)) throw self::invalid();
        if (isset($object['title'])&&mb_strlen($object['title'])>120) throw self::invalid();
        if (isset($stages)) $object['then']=$stages;
        return $object+$notes;
    }

    private static function invalid(): InvalidArgumentException
    {
        return new InvalidArgumentException('无法核实这次回复或操作范围，未创建也未提交任务。');
    }
}
