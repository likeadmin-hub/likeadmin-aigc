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

$document = new DOMDocument();
@$document->loadHTML('<section><ul>'
    .'<li class="flex"><svg width="16" height="16"><path d="M5 13l4 4L19 7"></path></svg></li>'
    .'<li class="flex"><svg width="16" height="16"><path d="M5 13l4 4L19 7"></path></svg><span>Verified status</span></li>'
    .'<li class="flex"><svg width="16" height="16" aria-label="Passed"><path d="M5 13l4 4L19 7"></path></svg></li>'
    .'<li class="flex"><svg width="16" height="16"><path d="M5 13l4 4L19 7"></path></svg></li>'
    .'</ul></section>');
$root = $document->getElementsByTagName('section')->item(0);
$items = $root->getElementsByTagName('li');
$unaffected = $items->item(3);
if (!PptSmartGroundedLayout::compact($root, [$items->item(0), $items->item(2)])
    || $items->length !== 3 || trim($items->item(0)->textContent) !== 'Verified status'
    || $items->item(1)->getElementsByTagName('svg')->item(0)->getAttribute('aria-label') !== 'Passed'
    || $items->item(2) !== $unaffected) {
    throw new RuntimeException('Only an affected, unlabelled icon row should be removed.');
}

$document = new DOMDocument();
@$document->loadHTML('<section><main class="grid grid-cols-1 md:grid-cols-3">'
    .'<article><h3>Read</h3><p>Use verified source material.</p></article>'
    .'<div class="hidden items-center md:flex"><div class="h-px w-full"></div></div>'
    .'<article><h3>Review</h3></article>'
    .'<div class="hidden items-center md:flex -mx-4 pointer-events-none">'
    .'<svg width="48" height="24" aria-hidden="true"><path d="M2 12H46"></path></svg></div>'
    .'<article><h3>Export</h3><p>Keep the remaining content editable for the audience.</p></article>'
    .'</main><div class="grid grid-cols-2">'
    .'<article><h3>Input</h3></article><div class="h-px w-full" aria-label="Stages between input and output"></div>'
    .'<article><h3>Output</h3></article></div></section>');
$root = $document->getElementsByTagName('section')->item(0);
$process = $root->getElementsByTagName('main')->item(0);
$preserved = $root->lastElementChild;
if (!PptSmartGroundedLayout::compact($root, [$process->getElementsByTagName('article')->item(1), $preserved->firstElementChild])
    || $process->childElementCount !== 3 || $process->getElementsByTagName('h3')->length !== 3
    || !str_contains($process->getAttribute('style'), 'grid-template-columns:')
    || $preserved->childElementCount !== 3 || $preserved->getElementsByTagName('div')->item(0)->getAttribute('aria-label') === '') {
    throw new RuntimeException('Only decorative separators causing affected cards to wrap should release their grid cells.');
}

$document = new DOMDocument();
@$document->loadHTML('<section><main>'
    .'<div class="min-h-[320px]"><svg viewBox="0 0 400 200">Orphan label</svg><div><span>North range 83 km</span></div></div>'
    .'<div class="min-h-[320px]"><svg>Another orphan</svg><svg><rect width="10" height="10"></rect></svg><p>Range 27 km</p></div>'
    .'<div><svg aria-label="Retained accessibility text">Legacy shape</svg><span>North range 83 km</span></div>'
    .'<div><div><h3>Why is this useful?</h3><ul><!-- grounded copy removed --></ul></div>'
    .'<p>Use the available measurements.</p><div><h3>Reference material</h3><ol></ol></div>'
    .'<div><h3>What is your plan?</h3><ul aria-label="User plan notes"></ul></div></div>'
    .'</main></section>');
$root = $document->getElementsByTagName('section')->item(0);
$grid = $root->getElementsByTagName('main')->item(0);
if (!PptSmartGroundedLayout::compact($root, [])
    || $root->getElementsByTagName('svg')->length !== 2
    || $root->getElementsByTagName('rect')->length !== 1
    || !str_contains($grid->firstElementChild->getAttribute('style'), 'min-height:0')
    || $grid->firstElementChild->nextElementSibling->hasAttribute('style')
    || $root->getElementsByTagName('ul')->length !== 1 || $root->getElementsByTagName('ol')->length !== 0
    || $root->getElementsByTagName('h3')->length !== 2 || !str_contains($root->textContent, 'Reference material')) {
    throw new RuntimeException('Legacy blank sections and diagrams should compact without losing surviving copy or graphics.');
}

$document = new DOMDocument();
@$document->loadHTML('<section><div class="grid grid-cols-3" style="align-items:center;height:auto;min-height:0;flex:none;'
    .'grid-template-columns:minmax(0,1.05fr) minmax(0,0.70fr) minmax(0,1.70fr)">'
    .'<article><h3>Opening</h3><p>Keep the first point.</p></article><article><div></div></article>'
    .'<article><h3>Conclusion</h3><div class="font-mono"><br><br></div><p>Keep the final point rather than a status decoration.</p></article>'
    .'</div></section>');
$root = $document->getElementsByTagName('section')->item(0);
$row = $root->firstElementChild;
if (!PptSmartGroundedLayout::compact($root, []) || $row->childElementCount !== 2
    || !str_ends_with($row->getAttribute('style'), 'grid-template-columns:repeat(2,minmax(0,1fr))')
    || $root->getElementsByTagName('br')->length !== 0
    || PptSmartGroundedLayout::compact($root, [])) {
    throw new RuntimeException('Revisiting a grounded slide must release the empty track and empty status box exactly once.');
}

echo "Grounded reflow preserves authored copy and meaningful graphics.\n";
