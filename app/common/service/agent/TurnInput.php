<?php
declare(strict_types=1);

namespace app\common\service\agent;

use InvalidArgumentException;

/**
 * One submitted message and the amendments actually accepted for it.
 * Only an event boundary can create another user turn. Quoted instructions,
 * separators in prose and attachment contents are never such boundaries.
 */
final class TurnInput
{
    private function __construct(private string $initial, private array $edits, private string $separator='') {}

    public static function fromEvents(string $source, ?array $timeline, string $separator): self
    {
        if ($timeline===null) return new self($source, []);
        $initial=$timeline['initial']??null;
        $rows=$timeline['items']??null;
        if (!is_string($initial)||!is_array($rows)||!array_is_list($rows)||!$rows) throw self::invalid();
        $assembled=$initial;
        $lastId=0;
        $stage=1;
        $edits=[];
        foreach ($rows as $row) {
            if (!is_int($row['stage']??null)||$row['stage']<$stage
                ||!is_int($row['id']??null)||$row['id']<=$lastId
                ||!is_string($row['text']??null)||trim($row['text'])==='') throw self::invalid();
            $lastId=$row['id'];
            $stage=$row['stage'];
            $edits[]=['stage'=>$stage,'text'=>$row['text']];
            $assembled.=$separator.$row['text'];
        }
        if ($assembled!==$source) throw self::invalid();
        return new self($initial,$edits,$separator);
    }

    public function current(): string
    {
        return $this->edits ? $this->edits[array_key_last($this->edits)]['text'] : $this->initial;
    }

    /** Ordered, verified user statements only. Quoted separators and
     * attachment content never create an amendment. */
    public function utterances(): array
    {
        return [$this->initial,...array_column($this->edits,'text')];
    }

    /** A cancellation-only decision must account for the entire last utterance.
     * A clause alone may precede a replacement goal or a condition. */
    public function coversCurrent(string $quote): bool
    {
        $normalize = static fn(string $s) => preg_replace('/[。.!！\s]+\z/u', '', trim($s));
        $text=$normalize($this->current());
        return is_string($text) && $text!=='' && $normalize($quote)===$text;
    }

    /** Byte coordinates in the stored message, excluding engine separators.
     * Prefer the last occurrence in an actual user utterance. */
    public function locate(string $quote): ?array
    {
        if (trim($quote)==='') return null;
        $offset = 0;
        $range = null;
        foreach ([$this->initial,...array_column($this->edits,'text')] as $text) {
            $at = strrpos($text,$quote);
            if ($at!==false) $range = [$offset+$at,strlen($quote)];
            $offset += strlen($text)+strlen($this->separator);
        }
        return $range;
    }

    public static function containsClause(string $request, string $quote): bool
    {
        $quote=trim($quote);
        if ($quote==='') return false;
        $boundary='[\r\n。！？；，,;!?]';
        $clause=preg_replace('/'.$boundary.'+\z/u','',$quote);
        if ($clause==='' || $clause===null || !str_contains($request,$clause)) return false;
        return preg_match('/(?:\A|'.$boundary.')\h*'.preg_quote($clause,'/').'\h*(?:\z|'.$boundary.')/u',
            $request)===1;
    }

    public function changes(int $stage): array
    {
        return array_column(array_filter($this->edits,static fn($edit)=>$edit['stage']===$stage),'text');
    }

    public function messages(): array
    {
        return $this->edits ? ['initial'=>$this->initial,'changes'=>$this->edits] : [];
    }

    private static function invalid(): InvalidArgumentException
    {
        return new InvalidArgumentException('无法核实最新补充，未执行旧要求。');
    }
}
