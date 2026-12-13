<?php

declare(strict_types=1);

require dirname(__DIR__, 2).'/vendor/autoload.php';

use app\common\service\app\aigc_ppt\{PptCatalogSlide, PptDeck, PptInput, PptOutlineReview, PptSmartGeneration, PptSmartHtml, PptTemplateCatalog, PptTemplateContent, PptWorkflow};

function verifyCreation(bool $valid, string $message): void
{
    if (!$valid) throw new RuntimeException($message);
}

$beforeEdit = ['title'=>'Evidence', 'summary'=>'Group A recorded 32 entries.', 'layout'=>'compare'];
$afterEdit = PptOutlineReview::replacement($beforeEdit, ['title'=>'Observation', 'summary'=>'Group A recorded 32 entries.'], '');
verifyCreation($afterEdit['layout'] === 'compare' && $afterEdit['title'] === 'Observation' && $afterEdit['summary'] === $beforeEdit['summary'], 'Outline edit lost structured fields');
foreach ([['title'=>'Unsourced 77', 'summary'=>''], ['title'=>'Oops', 'summary'=>['invalid']], ['title'=>'Oops', 'summary'=>'Collected 77 entries.']] as $invalid) {
    try {
        PptOutlineReview::replacement($beforeEdit, $invalid, '');
        throw new RuntimeException('Invalid outline edit was accepted');
    } catch (InvalidArgumentException) {}
}

foreach ([1, 50] as $count) {
    verifyCreation(count(PptDeck::outline(array_fill(0, $count, ['title'=>'Evidence']))) === $count, 'Invalid deck size');
}
foreach ([[true,2,'English',false], [false,3,'Auto (English)',true]] as [$toc,$pages,$language,$files]) {
    try { PptWorkflow::validateSubmission(['include_toc'=>$toc, 'language'=>$language], $pages, $files); }
    catch (InvalidArgumentException) { continue; }
    throw new RuntimeException('Submission validation accepted an invalid request');
}
PptWorkflow::validateSubmission(['include_toc'=>true,'language'=>'English'], 3, true);
verifyCreation(PptSmartGeneration::deckOutputLimit(['max_output_tokens'=>12000], 8) === 12000, 'Smart output ignored the selected channel');
$options = ['language'=>'English', 'include_title'=>false, 'include_toc'=>false, 'verbosity'=>'concise'];
$messages = PptSmartHtml::messages('How seed banks work', 8, $options, '', []);
verifyCreation(str_contains($messages['content'], 'Generate exactly 8 total slides.') && str_contains($messages['system_prompt'], 'entire production-ready deck'), 'Smart did not request a complete deck');
$resume = PptSmartHtml::messages('Seed banks', 8, $options, '', [['slide_type'=>'content','title'=>'Storage','html'=>'<section>Stored specimen</section>']], 'Truncated');
verifyCreation(str_contains($resume['content'], '7 remaining slide blocks') && str_contains($resume['content'], 'Stored specimen'), 'Continuation lost previous HTML or restarted the deck');

function schemaFixture(array $schema): mixed
{
    if (isset($schema['enum'])) return $schema['enum'][0];
    return match ($schema['type'] ?? '') {
        'array'=>array_fill(0, min(8, $schema['minItems'] ?? 1), schemaFixture($schema['items'] ?? [])),
        'object'=>array_map('schemaFixture', $schema['properties'] ?? []),
        'number','integer'=>1,
        'boolean'=>true,
        default=>'Reviewed evidence',
    };
}

$root = dirname(__DIR__,2).'/app/apps/aigc_ppt/resources/presenton/'.PptTemplateCatalog::VERSION;
$total = 0;
foreach (glob($root.'/*/template.json') as $file) {
    $key = basename(dirname($file));
    $template = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
    foreach ($template['layouts']['layouts'] ?? $template['layouts'] as $layout) {
        $contract = PptTemplateCatalog::contentContract($key, $layout['id']);
        $fixture = schemaFixture($contract['schema']);
        $hydrated = PptTemplateContent::hydrate($layout, $fixture, $contract);
        $profile = PptCatalogSlide::profile($hydrated);
        $filled = PptCatalogSlide::fill($hydrated, $profile, ['title'=>'Reviewed evidence','summary'=>''], [], 'Reviewed evidence', 0);
        verifyCreation($filled['presenton_layout']['id'] === $layout['id'] && !str_contains(json_encode($filled), '_generated_value'), 'Output layout or private bindings changed');
        $calls = 0;
        $options = ['template'=>['catalog_key'=>$key],'original_prompt'=>'Reviewed evidence','language'=>'English'];
        $actual = PptCatalogSlide::generate($layout, $contract, $options, ['title'=>'Reviewed evidence','summary'=>''], 0,
            "Reviewed evidence\nA document was supplied.", static function ($prompt) use ($fixture, $contract, &$calls) {
                ++$calls;
                $schema = $prompt['schema'];
                unset($schema['properties']['__speaker_note__']);
                array_pop($schema['required']);
                verifyCreation($schema === $contract['schema'], 'Template constraints changed before generation');
                verifyCreation(!str_contains($prompt['content'],'A document was supplied.'), 'Attachment was appended to page request');
                return $fixture;
            });
        verifyCreation($calls === 1 && $actual['layout_id'] === $layout['id'], 'Extra generation or layout switch');
        verifyCreation(array_column($actual['presenton_layout']['components'],'position') === array_column($layout['components'],'position'),
            'First draft moved components');
        ++$total;
    }
}
verifyCreation($total === 383, 'Missing built-in content schemas');
$id = 'title_image_bullet_points_1';
$layout = PptTemplateCatalog::layout('general', $id, true);
$contract = PptTemplateCatalog::contentContract('general', $id);
$items = array_map(static fn(int $n): array => ['feature_title'=>'Item '.$n, 'feature_description'=>'Source '.$n], range(1, 5));
$content = ['large_title_area'=>['slide_headline'=>'Testing'], 'feature_grid_area'=>['feature_grid'=>$items]];
$hydrated = PptTemplateContent::hydrate($layout, $content, $contract);
$slide = PptCatalogSlide::fill($hydrated, PptCatalogSlide::profile($hydrated), ['title'=>'Testing','summary'=>''], [], 'Item 1 2 3 4 5 Source 1 2 3 4 5', 0);
verifyCreation(str_contains(json_encode($slide), 'Item 5') && str_contains(json_encode($slide), 'Source 5'), 'Fifth repeated card was not generated and bound');
echo "Creation contract, Smart whole-deck checkpoint, 383 schemas and repeated component binding passed.\n";
