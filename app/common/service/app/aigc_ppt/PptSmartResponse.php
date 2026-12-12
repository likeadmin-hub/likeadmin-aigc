<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

/** One upstream response. Previously published slides are an immutable prefix. */
final class PptSmartResponse
{
    public const CONTENT_COMPLETE = '<!-- SLIDE_CONTENT_COMPLETE -->';
    private const VOID_TAGS = ['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr'];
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
    public function finish(string $body, string $finishReason = ''): array
    {
        if ($this->start + count($this->rows) === $this->count) return [];
        if ($body === '' || $this->buffer === '' || str_starts_with($body, $this->buffer)) {
            $added = $body === '' ? [] : $this->feed(substr($body, strlen($this->buffer)));
            return array_merge($added, $this->completeFinalBlock($finishReason));
        }
        $final = new self($this->start, $this->count, $this->options, $this->generationEvidence);
        $final->feed($body);
        $final->completeFinalBlock($finishReason);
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

    private function completeFinalBlock(string $finishReason): array
    {
        if ($this->generationEvidence === null || $this->failure || $this->start + count($this->rows) === $this->count) return [];
        $tail = trim(substr($this->buffer, $this->offset));
        if ($this->offset === 0) $tail = trim(preg_replace(PptSmartHtml::TITLE, '', $tail, 1));
        if (!preg_match('~\A<!--\s*SLIDE_START\s*-->\s*(<section\b.*)\z~is', $tail, $candidate)) return [];

        $end = '<!-- SLIDE_END -->';
        $html = null;
        if (preg_match('~\A(.*</section>)\s*(.*)\z~is', $candidate[1], $block)
            && str_starts_with($end, strtoupper(trim($block[2])))) {
            $html = $block[1];
        } elseif (in_array($finishReason, ['length', 'max_tokens'], true)) {
            $html = self::closeDeclaredContent($candidate[1]);
        }
        if ($html === null || preg_match_all('~<section\b~i', $html) !== 1 || preg_match('~<!--\s*SLIDE_(?:START|END)\b~i', $html)) return [];
        $this->buffer = substr($this->buffer, 0, $this->offset);
        return $this->feed('<!-- SLIDE_START -->'.$html.$end);
    }

    private static function closeDeclaredContent(string $html): ?string
    {
        $marker = strrpos($html, self::CONTENT_COMPLETE);
        if ($marker === false || !str_starts_with('</SECTION>', strtoupper(trim(substr($html, $marker + strlen(self::CONTENT_COMPLETE)))))) return null;
        $body = substr($html, 0, $marker);
        // The marker certifies that the model finished authoring the page. A
        // strict lexical check must still prove it is at the section's root.
        $stack = [];
        $offset = 0;
        while ($offset < strlen($body)) {
            if (!preg_match(<<<'TOKEN'
~\G(?:<!--.*?-->|<(/?)([a-z][a-z0-9:_-]*)((?:\s+[^\s<>/"'=]+(?:\s*=\s*(?:"[^"]*"|'[^']*'|[^\s"'=<>`]+))?)*)\s*(/?)>|[^<]+)~is
TOKEN, $body, $token, PREG_UNMATCHED_AS_NULL, $offset)) return null;
            $offset += strlen($token[0]);
            if (!isset($token[2])) continue;
            $tag = strtolower($token[2]);
            if ($token[1] === '/') {
                if ($token[3] !== '' || $token[4] !== '' || array_pop($stack) !== $tag) return null;
            } elseif (in_array($tag, ['script', 'style'], true)) {
                if (!preg_match('~</'.$tag.'(?=[\s/>])[^>]*>~i', $body, $close, PREG_OFFSET_CAPTURE, $offset)
                    || !preg_match('~^</'.$tag.'\s*>$~i', $close[0][0])) return null;
                $offset = $close[0][1] + strlen($close[0][0]);
            } elseif (!in_array($tag, self::VOID_TAGS, true)) {
                if ($token[4] === '') {
                    $stack[] = $tag;
                } elseif ($tag !== 'svg' && (!in_array('svg', $stack, true) || in_array('foreignobject', $stack, true))) {
                    return null;
                }
            }
        }
        return $stack === ['section'] ? $body.self::CONTENT_COMPLETE.'</section>' : null;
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
