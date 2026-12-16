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
        public readonly bool $boundImage = false,
    ) {}

    public function offers(string $tool): bool
    {
        if (($bounds=$this->restrictedOutputs())!==null && !isset($bounds[$tool])) return false;
        return !$this->readOnly && !$this->noTools && (!$this->draftOnly || $tool!=='document')
            && (!$this->boundImage || $tool==='aigc_image')
            && ($this->stage==='' || $this->revising || $this->stage===$tool);
    }

    public function restrictedOutputs(): ?array
    {
        return $this->extended && CreativeOrder::restricted($this->input->current()) ? $this->stageLimits() : null;
    }

    public function stageLimits(): ?array
    {
        if (!$this->extended || $this->pending || $this->stage!=='' || count($this->input->utterances())!==1) return null;
        // The server has verified one input and one output. Mentioning the
        // source logo must not make the poster an open-ended commission.
        if ($this->boundImage && count($this->targets)===1 && $this->targets[0]['tool']==='aigc_image'
            && $this->targets[0]['count']===1) return ['aigc_image'=>1];
        return CreativeOrder::stageLimits($this->input->current(),$this->targets);
    }

    /** A concrete media order with an explicit approval point needs a real
     * draft or a question. Never force a call for advice or text-only plans. */
    public function reviewTool(): ?string
    {
        if (!$this->extended || $this->readOnly || $this->noTools || $this->canSubmit()) return null;
        $limits=$this->stageLimits();
        if (!$limits || array_sum($limits)!==1 || !in_array(array_key_first($limits),['aigc_image','aigc_video','aigc_music'],true)) return null;
        $text=CreativeAccess::unquoted($this->input->current());
        if (preg_match('/[?？]|只(?:要|用|给|看|想看)(?:文字|思路|建议|方向)|(?:不要|不用|不需要|别|无需)(?:出|做|创建|提交|保存|准备|生成)?(?:方案|卡片|任务)|假如|如果|例如|举例|示例|咨询|讨论|\b(?:example|text only|if|advice)\b/iu',$text)) return null;
        return preg_match('/(?:等我|经我|待我|让我|我来|由我)(?:审核|确认|批准)(?:之后|后|再|完|$|[，。！,.;；])|(?:待确认|可确认)的?(?:制作|生成)?方案|(?:制作|生成)方案卡|\b(?:await my approval|after i confirm)\b/iu',$text)
            ? array_key_first($limits) : null;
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
        if ($action==='reply' && isset($choice['replace'])
            && (!is_string($choice['replace']) || !$this->input->coversCurrent($choice['replace'])
                || !PlanRevision::stopsAll($this->input->current()))) {
            return ['action'=>'reply','text'=>'已保留原计划。请说明要调整的成品，其他步骤会继续保留。'];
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
