<?php
declare(strict_types=1);

namespace app\common\service\agent;

use app\common\service\power\ModelToolObserver;

/** Incremental presentation is deliberately separate from final authorization. */
final class DecisionStream implements ModelToolObserver
{
    private string $buffer = '';
    private string $visible = '';
    private float $last = 0.0;
    private ?string $action = null;
    private bool $announced = false;

    public function __construct(
        private TurnDecision $menu,
        private ?DecisionTools $native,
        private \Closure $preview,
        private ?\Closure $activity
    ) {}

    public function isTerminalDecision(): bool
    {
        // A handoff starts an independent exchange from the persisted context.
        return $this->native !== null;
    }

    public function observeTool(string $name): void
    {
        if (!$this->native) return;
        $this->action = 'tool';
        $this->clear(false);
        $this->announce($this->native->activity($name));
    }

    public function __invoke(string $event, array $data): void
    {
        if ($this->native && $event==='tool_calls' && !empty($data['tool_calls'])) {
            // Mixed preambles are provisional. Once a call starts only the
            // verified receipt or model-authored summary may speak for it.
            $this->action = 'tool';
            $this->clear(false);
            $calls = $data['tool_calls'];
            if (is_array($calls) && count($calls)===1) {
                $name = reset($calls)['function']['name']??null;
                if (is_string($name)) $this->announce($this->native->activity($name));
            }
            return;
        }
        // Native prose can still be followed by a tool call. Expose it only
        // once the final decision is known. Text-only menus can stream immediately.
        if (($this->native && ($this->native->requiresChoice || $this->native->schemas())) || $event!=='delta' || !empty($data['reasoning']) || !is_string($data['delta']??null)
            || !in_array($this->action, [null,'reply','clarify'], true)) return;
        $this->buffer .= $data['delta'];
        if ($this->native) {
            $this->action = 'reply';
        } elseif ($this->action===null) {
            $this->action = $this->menu->streamAction($this->buffer);
            if ($this->action===null) {
                if (strlen($this->buffer)>256) $this->action = 'unknown';
                return;
            }
            if (!in_array($this->action,['reply','clarify'],true)) {
                $this->announce(TurnDecision::activityFor($this->action));
                $this->buffer = '';
                return;
            }
        }
        if (microtime(true)-$this->last < 0.15) return;
        $text = $this->native ? $this->buffer : TurnDecision::replyPrefix($this->buffer);
        if ($text!==null && $this->menu->policy?->extended) {
            $text=self::body($text,$this->menu->policy->input->current(),true);
        }
        if ($text===null || trim($text)==='' || !mb_check_encoding($text,'UTF-8')
            || $text===$this->visible || !str_starts_with($text,$this->visible)) return;
        if ($this->internalReply($text,true)) return;
        $this->last = microtime(true);
        ($this->preview)($text,false);
        $this->visible = $text;
    }

    /** Some providers prepend a context recap as ordinary content. Keep
     * examples intact, withhold split markers, and never expose a partial recap. */
    public static function body(string $text,string $input,bool $streaming=false): string
    {
        $opening='[上下文摘要]';
        $closing='[/上下文摘要]';
        if (str_contains($input,$opening)) return $text;
        while (str_starts_with(ltrim($text),$opening)) {
            $end=strpos($text,$closing);
            if ($end===false) return '';
            $text=ltrim(substr($text,$end+strlen($closing)));
        }
        if ($streaming && str_starts_with($opening,ltrim($text))) return '';
        // A model cannot see the settlement for its own response. Correct
        // explicit first-person claims about the current preview, without
        // changing quoted copy, examples, or claims about media fees only.
        if (preg_match('/方案|方向|预览|估价|报价|等我确认/u',CreativeAccess::unquoted($input))) {
            $text=preg_replace('/(^|[。！？\n])(\h*我(?:没有|尚未|未)(?:提交|启动|执行)(?:任何|本次)?(?:媒体|图片|视频)?(?:生成|制作)(?:任务)?)[，,]\h*(?:也|并且|且)?(?:没有|未)(?:扣费|产生任何费用)(?=[。！\n]|$)/u',
                '$1$2。对话费用以账单为准',$text);
            $text=preg_replace('/(^|[。！？\n])\h*(?:本轮对话|本次预览|本轮预览|本条回复|本次对话)(?:完全免费|免费|没有扣费|不收取任何费用|未扣费)(?=[。！\n]|$)/u',
                '$1对话费用以账单为准',$text);
        }
        return $text;
    }

    /** A provider can return its routing notes as ordinary assistant text.
     * Suppress these envelopes, not user-requested examples, quotes or code. */
    private function internalReply(string $text,bool $partial): bool
    {
        if (!$this->menu->policy?->extended) return false;
        $text=ltrim($text);
        foreach (['【当前阶段指令】','【本轮要求｜仅判断这一步】','【当前工具指令】'] as $prefix) {
            if (str_contains($this->menu->policy->input->current(),$prefix)) continue;
            if (str_starts_with($text,$prefix) || ($partial && str_starts_with($prefix,$text))) return true;
        }
        return false;
    }

    private function announce(?string $kind): void
    {
        if ($kind && $this->activity && !$this->announced) {
            $this->announced = true;
            ($this->activity)($kind);
        }
    }

    private function clear(bool $final): void
    {
        if ($this->visible!=='') ($this->preview)('', $final);
        $this->visible = $this->buffer = '';
    }

    public function resolve(array $result): array
    {
        try {
            if ($this->native) {
                // A disappearing call is an incomplete transport, not prose.
                if ($this->action==='tool' && empty($result['tool_calls'])) {
                    throw new \InvalidArgumentException('操作未完整返回，未提交任务。');
                }
                $choice = $this->native->decode($this->menu,$result);
            } else {
                DecisionTools::requireComplete($result);
                if (!empty($result['tool_calls']) || ($result['content_source']??'content')!=='content'
                    || !is_string($result['content']??null)) {
                    throw new \InvalidArgumentException('未收到有效的正式回复，没有执行操作。');
                }
                $choice = $this->menu->decode($result['content']);
            }
            foreach (['text','summary'] as $field) {
                if (!isset($choice[$field]) || !is_string($choice[$field])) continue;
                $value=$choice[$field];
                if ($this->menu->policy?->extended) {
                    $choice[$field]=self::body($value,$this->menu->policy->input->current());
                }
                if (($value!=='' && $choice[$field]==='') || $this->internalReply($choice[$field],false)) {
                    throw new \InvalidArgumentException('未收到可用的创作结果，本次没有提交制作。');
                }
            }
        } catch (\InvalidArgumentException $error) {
            $this->clear(true);
            throw $error;
        }
        if (!in_array($choice['action'],['reply','clarify'],true) || !str_starts_with($choice['text'],$this->visible)) {
            $this->clear(false);
        }
        return $choice;
    }
}
