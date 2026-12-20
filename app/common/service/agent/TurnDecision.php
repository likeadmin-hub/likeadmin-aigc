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
        private string $revising = '', private ?string $userRequest = null, public readonly bool $documentReply = false,
        public readonly ?TurnPolicy $policy = null, public readonly bool $pairedPreview = false,
        private readonly bool $explainSelections = false, public readonly array $proposals = [], public readonly int $preceding = 1,
        public readonly bool $requiresProposal = false) {}

    /**
     * Supporting evidence for an automatic action, never a grant on its own.
     * A substring taken out of a negative clause must not pass as a citation.
     * Only the current human turn can supply it, never an asset or a past turn.
     */
    public function citesRequest(string $quote): bool
    {
        return $this->automatic && $this->userRequest!==null
            && TurnInput::containsClause($this->userRequest,$quote);
    }

    public function menu(): array
    {
        $actions=$this->requiresProposal?['clarify']:['reply','clarify'];
        if ($this->offers) $actions[]='draft';
        if ($this->automatic&&$this->offers&&!$this->revising) $actions[]='create';
        if ($this->handoffs) $actions[]='handoff';
        if ($this->redirects) $actions[]='redirect';
        if ($this->document) $actions[]='document';
        if ($this->proposals) $actions[]='proposal';
        return ['actions'=>$actions,'drafts'=>(object)$this->offers, 'handoffs'=>array_values($this->handoffs),
            'suggest_only'=>array_values($this->redirects),'automatic'=>$this->automatic]
            +($this->followups?['then'=>$this->followups]:[])+($this->document?['document'=>true]:[])
            +($this->proposals?['proposals'=>$this->proposals]:[]);
    }

    /** The executor, not the model, binds the selected channel's settings. */
    public function modelMenu(): array
    {
        $menu=$this->menu();
        $drafts=$this->offers;
        foreach ($drafts as $key=>$offer) {
            $fixed=$offer['selected']??[];
            if (!$fixed) continue;
            // The selected values must remain read-only. Omitting their
            // catalogue choices altogether made a preference look like a
            // capability limit. Do not invent alternatives for free text.
            if ($this->explainSelections) {
                $drafts[$key]['selected_options']=array_filter(array_intersect_key($offer['fields'],$fixed),'is_array');
            }
            $drafts[$key]['fields']=array_diff_key($offer['fields'],$fixed);
            $drafts[$key]['required']=array_values(array_diff($offer['required']??[],array_keys($fixed)));
        }
        $menu['drafts']=(object)$drafts;
        return $menu;
    }

    /** A preview may echo a read-only enum from an unrelated offer. Only
     * discard exact server-owned echoes absent from the user's instructions.
     * Never relax the schema of an executable action or a shared field. */
    private function isForeignSetting(string $tool,string $key,mixed $value): bool
    {
        if ($this->userRequest===null||$this->automatic||!is_scalar($value)||trim((string)$value)===''
            ||mb_stripos($this->userRequest,(string)$value)!==false) return false;
        foreach ($this->offers as $code=>$offer) {
            if ($code===$tool||($offer['selected'][$key]??null)!==$value) continue;
            $choices=$offer['fields'][$key]??null;
            if (is_array($choices)&&in_array($value,$choices,true)) return true;
        }
        return false;
    }

    /** Recognise only a complete first action field from this turn's menu.
     * The hint is transient. It never carries free text or tool arguments. */
    public function streamAction(string $buffer): ?string
    {
        if (!preg_match('/^\s*\{\s*"action"\s*:\s*"([a-z]+)"\s*[,}]/D',substr($buffer,0,256),$match)) return null;
        return in_array($match[1],$this->menu()['actions'],true)?$match[1]:null;
    }

    /** Both transports announce only work declared in the current menu.
     * This does not publish a draft, grant permission or imply submission. */
    public static function activityFor(string $action): ?string
    {
        return match ($action) {
            'draft','create','proposal'=>'proposal',
            'document'=>'document',
            default=>null,
        };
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
        return $this->accept($value);
    }

    /** A second deliverable can be prepared as content only. Its typed
     * parameters stay in the private receipt, never in the task plan. */
    private function preview(mixed $value): array
    {
        if (!$this->pairedPreview || !$value instanceof \stdClass || !$this->policy
            || $this->policy->pending || $this->policy->stage!=='' || $this->policy->canSubmit()
            || $this->revising!=='' || !$this->continuity) throw self::invalid();
        $draft=(array)$value;
        $title=$draft['title']??null;
        $summary=$draft['summary']??null;
        unset($draft['title'],$draft['summary']);
        if (count($draft)!==1 || !is_string($summary) || trim($summary)==='' || mb_strlen($summary)>2000) throw self::invalid();
        $tool=array_key_first($draft);
        if (!in_array($tool,$this->followups,true) || !isset($this->offers[$tool])) throw self::invalid();
        $review=$this->accept((object)['action'=>'draft','tool'=>$tool,'title'=>$title,
            'parameters'=>$draft[$tool],'summary'=>$summary]);
        // Match the canonical continuation saved by TaskPlanner.
        $review['title']=trim($review['title']);
        $review['summary']=trim($review['summary']);
        return $review;
    }

    /** The same action, entry and continuation rules apply to every transport. */
    public function accept(\stdClass $value): array
    {
        $object=$this->policy?->validate((array)$value)??(array)$value;
        $action=$object['action']??null;
        if (!in_array($action,$this->menu()['actions'],true)) throw self::invalid();
        if ($action==='proposal') {
            // A proposal is an unsubmitted artifact. Its schema cannot carry
            // execution authority, a cancellation or additional stages.
            $tool=$object['tool']??null;
            if (!is_string($tool)||!isset($this->proposals[$tool])||$this->revising!=='') throw self::invalid();
            unset($object['action'],$object['tool']);
            $notes=[];
            if ($this->policy?->extended && array_key_exists('writing',$object)) {
                $notes['writing']=CreativeOrder::writing($this->policy->targets,$object['writing']);
                unset($object['writing']);
            }
            DecisionTools::validate((object)$object,$this->proposals[$tool]);
            return ['action'=>'proposal','tool'=>$tool,'parameters'=>$object]+$notes;
        }
        $notes=[];
        if (array_key_exists('writing',$object)) {
            if (!$this->policy?->explicitExecution || !in_array($action,['draft','create','document'],true)) throw self::invalid();
            $notes['writing']=CreativeOrder::writing($this->policy->targets,$object['writing']);
            unset($object['writing']);
        }
        if ($this->revising!=='') {
            if (array_key_exists('replace',$object)) {
                if (!in_array($action,['reply','draft','document'],true)||!is_string($object['replace'])||trim($object['replace'])==='') throw self::invalid();
                $notes['replace']=trim($object['replace']);
                unset($object['replace']);
            } elseif (($action==='draft'&&($object['tool']??'')!==$this->revising)
                ||($action==='document'&&$this->revising!=='document')||isset($object['then'])) {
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
            if ($this->documentReply && $action==='document' && !isset($object['then']) && is_string($object['reply_on_success']??null)) {
                $notes['reply_on_success']=$object['reply_on_success'];
                unset($object['reply_on_success']);
            }
        }
        if ($action==='document' && array_key_exists('format',$object)) {
            if (!in_array($object['format'],['docx','txt'],true)) throw self::invalid();
            $notes['format']=$object['format'];
            unset($object['format']);
        }
        if ($action==='document' && isset($object['layout'])) {
            DecisionTools::validate($object['layout'], \app\common\service\app\aigc_llm\agent\WordLayout::SCHEMA);
            $notes['layout']=(array)$object['layout'];
            unset($object['layout']);
        }
        if (array_key_exists('preview',$object)) {
            if ($action!=='document' || array_key_exists('then',$object)) throw self::invalid();
            $draft=$this->preview($object['preview']);
            unset($object['preview']);
            $object['then']=[['tool_code'=>$draft['tool'],'title'=>$draft['title'],'instruction'=>$draft['summary']]];
            $notes['preview']=$draft;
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
                ?[]:TaskPlanner::continuations($object['then'],$this->followups,$this->policy?->explicitExecution===true,$this->preceding,$this->policy?->extended===true);
            CreativeOrder::assertStages($this->policy?->stageLimits(),$action==='document'?'document':(string)($object['tool']??''),$stages);
            unset($object['then']);
        }
        if ($action==='draft'||$action==='create') {
            $offer=is_string($object['tool']??null)?($this->offers[$object['tool']]??null):null;
            if (!$offer) throw self::invalid();
            // Normalize legacy flat responses without accepting duplicate locations.
            $fields=array_diff_key($object,array_flip($keys));
            $nested=array_key_exists('parameters',$object)?$object['parameters']:(object)[];
            if (!$nested instanceof \stdClass||array_intersect_key($fields,(array)$nested)) throw self::invalid();
            $params=$fields+(array)$nested;
            foreach (array_diff_key($params,$offer['fields']) as $key=>$value) {
                if ($action!=='draft'||!is_string($key)||!$this->isForeignSetting($object['tool'],$key,$value)) throw self::invalid();
                unset($params[$key]);
            }
            if (!$params) throw self::invalid();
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
