<?php
declare(strict_types=1);

namespace app\common\service\agent;

/**
 * Grants for one decision, not an intent classifier. Only the host can supply
 * these values. Transports and skill handoffs cannot widen them with a prompt,
 * previous receipt, attachment, pending approval or a second model call.
 */
final class TurnPolicy
{
    public function __construct(
        public readonly TurnInput $input,
        public readonly bool $readOnly,
        public readonly bool $automatic,
        public readonly bool $pending,
        public readonly string $stage = '',
        public readonly bool $revising = false,
        public readonly bool $draftOnly = false,
        public readonly bool $noTools = false,
        public readonly bool $explicitExecution = false,
        public readonly ?string $stageClause = null,
        private readonly string $methodPrefix = '',
        public readonly array $targets = [],
        public readonly bool $extended = false,
    ) {}

    public function offers(string $tool): bool
    {
        return !$this->readOnly && !$this->noTools && (!$this->draftOnly || $tool!=='document')
            && ($this->stage==='' || $this->revising || $this->stage===$tool);
    }

    public function stageLimits(): ?array
    {
        return $this->extended && !$this->pending && $this->stage==='' && count($this->input->utterances())===1
            ? CreativeOrder::stageLimits($this->input->current(),$this->targets) : null;
    }

    public function needsWriting(): bool
    {
        return $this->stageLimits()!==null && in_array('name',array_column($this->targets,'kind'),true);
    }

    public function canSubmit(): bool
    {
        return $this->automatic && !$this->readOnly && !$this->draftOnly && !$this->noTools
            && ($this->stage==='' || ($this->explicitExecution && !$this->revising && $this->stageClause!==null));
    }

    /** The extended tool loop must satisfy the same gate as one-shot decisions. */
    public function authorized(mixed $citation,string $tool=''): bool
    {
        if (!$this->canSubmit()||!is_string($citation)) return false;
        $text=$this->input->current();
        if (!$this->explicitExecution) return TurnInput::containsClause($text,$citation);
        if ($this->methodPrefix!=='' && str_starts_with($text,$this->methodPrefix)) {
            if (str_starts_with($citation,$this->methodPrefix)) $citation=substr($citation,strlen($this->methodPrefix));
            $text=substr($text,strlen($this->methodPrefix));
        }
        $quote=preg_replace('/[。！？；，,;!?]+$/u','',trim($citation));
        if ($quote==='' || (!TurnInput::containsClause($text,$quote)
            && !in_array($quote,CreativeAccess::clauses($text),true))) return false;
        if ($this->stage!=='') return $quote===$this->stageClause && ($tool===''||$this->stage===$tool)
            && CreativeAccess::executionClause($quote,$this->stage);
        // Do not let a model skip the first requested artifact and spend
        // on a dependent stage by citing a later, otherwise valid clause.
        if (!CreativeAccess::executionClause($quote,$tool)) return false;
        foreach (CreativeAccess::clauses($text) as $part) {
            if (CreativeAccess::executionClause($part)) return $part===(CreativeAccess::clauses($quote)[0]??'');
        }
        return false;
    }

    /** A recovered intent has not crossed the durable admission boundary. */
    public static function recovered(array $choice): array
    {
        if (($choice['action']??'')==='create') $choice['action']='draft';
        unset($choice['authorization']);
        return $choice;
    }

    /** Both JSON and native actions must cite the current human turn. A
     * missing citation leaves a reviewable draft, never a paid submission. */
    public function validate(array $choice): array
    {
        $action=$choice['action']??'';
        if ($this->noTools && (!in_array($action,['reply','clarify'],true) || isset($choice['goal']))) throw self::denied();
        // A media draft may describe its dependent stages. They only become
        // runnable after explicit approval and a real result for this draft.
        if ($this->draftOnly && (isset($choice['withdraw']) || isset($choice['replace']) || (isset($choice['then']) && $action!=='draft')
            || !in_array($action,['reply','clarify','draft','proposal','handoff','redirect'],true))) throw self::denied();
        if ($this->readOnly && (!in_array($action,['reply','clarify','handoff'],true)
            || ($action==='handoff' && ($choice['target']??'')!=='history'))) throw self::denied();
        if ($action==='document'&&!$this->offers('document')) throw self::denied();
        if (in_array($action,['draft','create','proposal'],true)
            && (!is_string($choice['tool']??null)||!$this->offers($choice['tool']))) throw self::denied();
        if ($this->needsWriting() && in_array($action,['draft','create','document','proposal'],true)
            && (!is_array($choice['writing']??null) || !in_array('name',array_column($choice['writing'],'kind'),true))) {
            throw new \InvalidArgumentException('请随方案一并提供用户要求的名称或命名说明。');
        }
        if (array_key_exists('withdraw',$choice)) {
            if ($this->readOnly || !$this->pending || $action!=='reply' || !is_string($choice['withdraw'])) throw self::denied();
            // "Cancel A, switch to B" is one request. A quote covering only
            // its first clause must neither retire A nor claim B was prepared.
            if (!$this->input->coversCurrent($choice['withdraw'])) {
                return ['action'=>'reply','text'=>'原方案已保留。这次没有完成替换，你仍可以继续修改。'];
            }
        }
        if ($action==='create') {
            if (!$this->canSubmit()) throw self::denied();
            if (!$this->authorized($choice['authorization']??null,$choice['tool'])) {
                $choice['action']='draft';
            }
            unset($choice['authorization']);
        }
        return $choice;
    }

    private static function denied(): \InvalidArgumentException
    {
        return new \InvalidArgumentException('这次操作超出了当前请求的权限，未执行。');
    }
}
