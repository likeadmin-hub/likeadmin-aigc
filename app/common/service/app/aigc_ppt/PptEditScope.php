<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

/** Scope comes from the current editor turn, never from a source document or a prior turn. */
final class PptEditScope
{
    public static function requestsImage(string $instruction, bool $selectedImage = false): bool
    {
        $image = '(?:图片|圖片|图像|圖像|照片|插画|插畫|主图|主圖|封面图|封面圖|效果图|效果圖|配图|配圖|[图圖](?![片像表形示标標例注]))';
        if (preg_match('/(?:不要|無需|无需|不用|不需要|取消|禁止|勿|别|別)[^，。；!?\n]{0,14}'.$image
            .'|\b(?:do not|don.t|without|no new)\b.{0,28}\b(?:images?|photos?|illustrations?|pictures?)\b/iu', $instruction)) {
            return false;
        }
        // User-owned inputs are placed or reused; changing a caption or visual styling does not buy a generated asset.
        if (preg_match('/(?:上传|上傳|提供|现有|現有|已有|原有|自带|自帶|附件|素材库|素材庫).{0,8}'.$image
            .'|\b(?:uploaded|attached|supplied|provided|existing|original)\s+(?:images?|photos?|illustrations?|pictures?)\b/iu', $instruction)) {
            return false;
        }
        $explicit = '(?:重新生成|生成|新增|添加|加上|加一?张|加一?張|插入|补上|補上|补一张|補一張|补充|補充|更换|更換|换掉|換掉|换一?张|換一?張|替换|替換|重做|绘制|繪製|画一张|畫一張|配一?张|配一?張)';
        if (preg_match('/(?:'.$explicit.')[^，。；!?\n]{0,14}'.$image.'(?!\s*(?:的?(?:说明|說明|注释|註釋|图注|圖注|标题|標題|文字|尺寸|比例|边框|邊框|样式|樣式)|表))'
            .'|'.$image.'\s*(?:重新生成|重做|换一张|換一張|换掉|換掉)'
            .'|(?:给|給|为|為|替)[^，。；!?\n]{0,14}(?:配图|配圖)(?=$|[\s，。！？!?])'
            .'|(?:^|[\s，请請帮幫])(?:生图|生圖|配图|配圖)(?=$|[\s，。！？!?])'
            .'|\b(?:generate|create|replace|add|insert|draw)\b.{0,35}\b(?:images?|photos?|illustrations?|pictures?)\b(?!\s+(?:caption|description|label|border|size|layout))'
            .'/iu', $instruction)) {
            return true;
        }
        return $selectedImage && preg_match('/^\s*(?:(?:请|請|帮我|幫我)\s*)?(?:换一张|換一張|重新生成|重做)(?:吧|。|！|!)?\s*$|^\s*(?:please\s+)?(?:replace it|regenerate it|draw another one)[.!]?\s*$/iu', $instruction) === 1;
    }

    public static function requestedPages(array $slides, string $instruction, int $selected): array
    {
        $all = array_keys($slides);
        $wholeDeck = preg_match('/整[份个個](?:演示文稿|幻灯片|幻燈片|简报|簡報|PPT)|整稿|全稿|所有页(?:面)?|所有頁(?:面)?|每[一]?[页頁]|\b(?:all|every)\s+slides?\b|\b(?:whole|entire)\s+(?:deck|presentation)\b/iu', $instruction)
            && !preg_match('/(?:不要|别|別|不必|无需|無需).{0,12}(?:整份|整稿|全稿|所有[页頁]|每[一]?[页頁])|\b(?:don.t|do not|without)\b.{0,24}\b(?:all|every|whole|entire)\b/iu', $instruction);
        $instruction = preg_replace('/最后一[页頁]|最後一頁|末页|末頁|尾页|尾頁|last slide/iu','第'.count($slides).'页',$instruction);
        $instruction = preg_replace('/封面|首页|首頁|first slide/iu','第1页',$instruction);
        if (preg_match('/除(?:了)?第.+?[页頁](?:以)?外/u',$instruction)) $wholeDeck=true;
        $pattern = '/第\s*([\d一二三四五六七八九十两兩]+(?:\s*(?:到|至|[-–—、,，]|和|及|与|與)\s*第?\s*[\d一二三四五六七八九十两兩]+)*)\s*[页頁]|\bslides?\s+(\d+(?:\s*(?:to|and|[-–—,])\s*\d+)*)/iu';
        preg_match_all($pattern, $instruction, $references, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL | PREG_OFFSET_CAPTURE);
        $pages = [];
        $excluded = [];
        foreach ($references as [[$reference, $offset], [$chinese], [$english]]) {
            $parts = preg_split('/\s*(到|至|[-–—]|to|[、,，]|和|及|与|與|and)\s*第?\s*/iu', $chinese ?? $english, -1, PREG_SPLIT_DELIM_CAPTURE);
            $start = self::pageNumber(array_shift($parts)) - 1;
            $group = [$start];
            foreach (array_chunk($parts, 2) as [$separator, $value]) {
                $end = self::pageNumber($value) - 1;
                $group[] = $end;
                if (in_array(mb_strtolower($separator), ['到','至','-','–','—','to'], true)) {
                    foreach ($all as $index) {
                        if ($index > min($start, $end) && $index < max($start, $end)) $group[] = $index;
                    }
                }
                $start = $end;
            }
            $prefix = mb_substr(substr($instruction, 0, $offset), -24);
            $suffix = substr($instruction, $offset + strlen($reference));
            if (preg_match('/(?:除了|除去|除|保留|(?:别|別|不要|不得)(?:修改|改|动|動)?|\bexcept(?:\s+for)?|\bexcluding)\s*$/iu', $prefix)
                || preg_match('/^\s*(?:以外|(?:保持|维持|維持)?不变|(?:保持|維持)?不變|不用改|别动|別動|(?:保持)?原样|(?:保持)?原樣|\bunchanged\b)/iu', $suffix)) {
                $excluded = [...$excluded, ...$group];
            } else {
                $pages = [...$pages, ...$group];
            }
        }
        if ($wholeDeck) $pages = $all;
        elseif ($references && !$pages && $excluded) $pages = [$selected];
        if ($wholeDeck || $references) return array_values(array_diff(array_intersect($all, $pages), $excluded));

        $titles = array_column($slides, 'title');
        $counts = array_count_values($titles);
        foreach ($titles as $index=>$title) {
            if ($counts[$title] === 1 && mb_strlen($title) >= 2 && mb_stripos($instruction, $title) !== false) $pages[] = $index;
        }
        return $pages ?: [$selected];
    }

    private static function pageNumber(string $value): int
    {
        if (ctype_digit($value)) return (int)$value;
        $digits = [''=>0,'一'=>1,'二'=>2,'两'=>2,'兩'=>2,'三'=>3,'四'=>4,'五'=>5,'六'=>6,'七'=>7,'八'=>8,'九'=>9];
        if (!str_contains($value, '十')) return $digits[$value] ?? 0;
        [$tens, $ones] = explode('十', $value, 2);
        return ($tens === '' ? 1 : ($digits[$tens] ?? 0)) * 10 + ($digits[$ones] ?? 0);
    }
}
