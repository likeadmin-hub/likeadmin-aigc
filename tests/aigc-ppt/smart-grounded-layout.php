<?php

declare(strict_types=1);

require dirname(__DIR__, 2).'/vendor/autoload.php';

use app\common\service\app\aigc_ppt\PptSmartGroundedLayout;

function checkedGrid(string $classes, string $style = ''): DOMElement
{
    $document = new DOMDocument();
    @$document->loadHTML('<section><div class="'.$classes.'" style="'.$style.'">'
        .'<div><h3>Input</h3></div>'
        .'<div><h3>Preview</h3><p>Short description.</p></div>'
        .'<div><h3>Review</h3><p>Keep the longer grounded explanation available beside the short display labels.</p></div>'
        .'<div><h3>Return</h3></div>'
        .'</div></section>');
    $root = $document->getElementsByTagName('section')->item(0);
    $grid = $root->getElementsByTagName('div')->item(0);
    if (!PptSmartGroundedLayout::compact($root, [$grid->getElementsByTagName('div')->item(0)])) {
        throw new RuntimeException('A group with removed copy was not compacted.');
    }
    return $grid;
}

$literal = checkedGrid('grid grid-cols-1 md:grid-cols-2 2xl:grid-cols-4');
$rules = $literal->getAttribute('style');
if (!preg_match('~grid-template-columns:minmax\(0,1\.70fr\) minmax\(0,0\.[0-9]{2}fr\)$~', $rules)
    || $literal->getElementsByTagName('h3')->length !== 4) {
    throw new RuntimeException('Responsive two-column grid lost its tracks or content.');
}

$explicit = checkedGrid('grid grid-cols-2', 'grid-template-columns:1fr 2fr');
if (substr_count($explicit->getAttribute('style'), 'grid-template-columns:') !== 1) {
    throw new RuntimeException('An explicit grid template was overridden.');
}

function pruneFixture(string $size, string $extra = '', string $placement = ''): array
{
    $document = new DOMDocument();
    @$document->loadHTML('<section><div class="grid grid-cols-2">'
        .'<article class="'.$placement.'"><h3>Surviving explanation</h3><p>Keep this copy.</p></article>'
        .'<article class="border"><div><svg class="'.$size.'"><path d="M0 0"></path></svg></div></article>'
        .$extra.'<article class="col-span-2"><h3>Authored summary</h3></article></div></section>');
    $root = $document->getElementsByTagName('section')->item(0);
    $cards = $root->getElementsByTagName('article');
    $affected = $cards->item(1)->getElementsByTagName('div')->item(0);
    return [PptSmartGroundedLayout::compact($root, [$affected]), $cards];
}

[$pruned, $cards] = pruneFixture('w-6 h-6');
if (!$pruned || $cards->length !== 2 || !str_contains($cards->item(0)->getAttribute('style'), 'grid-column:1 / -1')
    || $cards->item(1)->getAttribute('class') !== 'col-span-2') {
    throw new RuntimeException('An empty affected card should release its track while preserving the full-span band.');
}

[$pruned, $cards] = pruneFixture('size-6', '<article><svg class="size-6"><rect width="1" height="1"></rect></svg></article>');
if (!$pruned || $cards->length !== 3 || $cards->item(1)->getElementsByTagName('rect')->length !== 1
    || $cards->item(0)->hasAttribute('style')) {
    throw new RuntimeException('An unaffected graphic should keep its own track.');
}

foreach ([pruneFixture('w-40 h-40'), pruneFixture('w-6 h-6', '', 'col-start-2')] as [$pruned, $cards]) {
    if ($pruned || $cards->length !== 3) {
        throw new RuntimeException('A large visual or uncertain grid placement was discarded.');
    }
}

echo "Grounded card compaction preserves authored grid columns.\n";
