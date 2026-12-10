<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

/** Extract complete array entries from market SSE deltas, including nested objects and escaped quotes. */
final class PptSlideStream
{
    private string $buffer = '';
    private bool $started = false;
    private bool $quoted = false;
    private bool $escaped = false;
    private int $depth = 0;
    private int $size = 0;

    public function append(string $delta): array
    {
        $this->size += strlen($delta);
        if ($this->size > 1024 * 1024) throw new \RuntimeException('模型输出过长');
        if (!$this->started) {
            $this->buffer .= $delta;
            if (!preg_match('/"slides"\s*:\s*\[/', $this->buffer, $match, PREG_OFFSET_CAPTURE)) return [];
            $delta = substr($this->buffer, $match[0][1] + strlen($match[0][0]));
            $this->buffer = '';
            $this->started = true;
        }
        $rows = [];
        for ($i = 0, $end = strlen($delta); $i < $end; ++$i) {
            $ch = $delta[$i];
            if (!$this->depth && $ch !== '{') continue;
            $this->buffer .= $ch;
            if ($this->quoted) {
                if ($this->escaped) $this->escaped = false;
                elseif ($ch === '\\') $this->escaped = true;
                elseif ($ch === '"') $this->quoted = false;
            } elseif ($ch === '"') $this->quoted = true;
            elseif ($ch === '{') ++$this->depth;
            elseif ($ch === '}' && --$this->depth === 0) {
                $row = json_decode($this->buffer,true);
                if (is_array($row)) $rows[] = $row;
                $this->buffer = '';
            }
        }
        return $rows;
    }
}
