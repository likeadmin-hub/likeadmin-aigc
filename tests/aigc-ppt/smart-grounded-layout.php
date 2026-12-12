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

echo "Grounded card compaction preserves authored grid columns.\n";
