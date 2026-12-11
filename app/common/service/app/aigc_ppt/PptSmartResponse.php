<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

/** One upstream response. Previously published slides are an immutable prefix. */
final class PptSmartResponse
{
    private string $buffer = '';
    private int $offset = 0;
    private array $rows = [];
    private string $title = '';
    private ?PptSmartValidation $failure = null;

    public function __construct(
        private readonly int $start,
        private readonly int $count,
        private readonly array $options,
        private readonly ?string $generationEvidence = null
    ) {
    }

    public function feed(string $delta): array
    {
        if ($this->failure || $delta === '' || $this->start + count($this->rows) === $this->count) return [];
        $this->buffer .= $delta;
        if ($this->title === '' && preg_match(PptSmartHtml::TITLE, $this->buffer, $title)) {
            $this->title = PptDeck::text($title[1], 92);
            if ($this->generationEvidence !== null) {
                $this->title = PptSmartHtmlGrounding::deckTitle($this->title, $this->generationEvidence);
            }
        }
        $added = [];
        while ($this->start + count($this->rows) < $this->count
            && preg_match(PptSmartHtml::BLOCK, $this->buffer, $block, PREG_OFFSET_CAPTURE, $this->offset)) {
            $this->offset = $block[0][1] + strlen($block[0][0]);
            try {
                if (preg_match('~<!--\s*SLIDE_START\s*-->~i', $block[1][0])) {
                    throw new PptSmartValidation('slide_boundary', 'Close each slide block before starting the next one.');
                }
                $slide = PptSmartHtml::slide($block[1][0], $this->start + count($this->rows), $this->options, $this->generationEvidence);
            } catch (PptSmartValidation $error) {
                $this->failure = $error;
                break;
            }
            $this->rows[] = $slide;
            $added[] = $slide;
        }
        return $added;
    }

    /** Buffered providers may return the final body with different whitespace from their deltas. */
    public function finish(string $body): array
    {
        if ($this->start + count($this->rows) === $this->count) return [];
        if ($body === '' || $this->buffer === '' || str_starts_with($body, $this->buffer)) {
            $added = $body === '' ? [] : $this->feed(substr($body, strlen($this->buffer)));
            return array_merge($added, $this->completeFinalBlock());
        }
        $final = new self($this->start, $this->count, $this->options, $this->generationEvidence);
        $final->feed($body);
        $final->completeFinalBlock();
        $accepted = count($this->rows);
        if (array_slice($final->rows, 0, $accepted) !== $this->rows) {
            if (count($final->rows) >= $accepted) {
                $this->failure = new PptSmartValidation('stream_mismatch', 'Keep previously accepted slides unchanged.');
            }
            return [];
        }
        $this->title = $this->title ?: $final->title;
        $this->rows = $final->rows;
        $this->buffer = $final->buffer;
        $this->offset = $final->offset;
        $this->failure = $final->failure;
        return array_slice($this->rows, $accepted);
    }

    private function completeFinalBlock(): array
    {
        if ($this->generationEvidence === null || $this->failure || $this->start + count($this->rows) === $this->count) return [];
        $tail = trim(substr($this->buffer, $this->offset));
        if ($this->offset === 0) $tail = trim(preg_replace(PptSmartHtml::TITLE, '', $tail, 1));
        if (!preg_match('~\A<!--\s*SLIDE_START\s*-->\s*(<section\b.*</section>)\s*(.*)\z~is', $tail, $block)
            || preg_match_all('~<section\b~i', $block[1]) !== 1 || preg_match('~<!--\s*SLIDE_(?:START|END)\b~i', $block[1])) return [];

        // Accept the final page only when its HTML is physically complete and the
        // missing or truncated text is exclusively the closing protocol marker.
        $end = '<!-- SLIDE_END -->';
        $prefix = strtoupper(trim($block[2]));
        if (!str_starts_with($end, $prefix)) return [];
        $this->buffer = substr($this->buffer, 0, $this->offset);
        return $this->feed('<!-- SLIDE_START -->'.$block[1].$end);
    }

    public function title(): string
    {
        return $this->title;
    }

    public function issue(string $finishReason): PptSmartValidation
    {
        if ($this->failure) return $this->failure;
        if (in_array($finishReason, ['length', 'max_tokens'], true)) {
            return new PptSmartValidation('output_limit', 'The response reached the output token limit. Continue only with the missing slides and keep the HTML concise.');
        }
        $tail = substr($this->buffer, $this->offset);
        if (preg_match('~<!--\s*SLIDE_(?:START|END)\s*-->~i', $tail)) {
            return new PptSmartValidation('slide_boundary', 'Complete the remaining slide blocks with matching SLIDE_START and SLIDE_END markers.');
        }
        return new PptSmartValidation('missing_pages', 'The model returned fewer slide blocks than requested.');
    }
}
