<?php

declare(strict_types=1);

require dirname(__DIR__, 2).'/vendor/autoload.php';

use app\common\service\app\aigc_ppt\{PptCatalogCopyReview, PptCatalogStructure, PptPresentonRequest, PptSourcePassages, PptStandardPrompts, PptStandardSchema, PptStandardCopy};

function checkStandardRequest(bool $ok): void
{
    if (!$ok) throw new RuntimeException('Unexpected Standard request at line '.debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]['line']);
}

$schema = ['type'=>'object', 'properties'=>['name'=>['type'=>'string','maxLength'=>3], 'size'=>['type'=>'integer']], 'required'=>['name','size']];
$raw = "## 范围\n\n有引号 ' 和冒号: 1, 2";
$page = PptPresentonRequest::slide($schema, ['tone'=>'formal','verbosity'=>'concise'], $raw, 3, '2020-01-01 00:00:00');
checkStandardRequest(str_contains($page['content'], "# Slide Number:\n4\n\n# SLIDE CONTENT: START\n".$raw."\n# SLIDE CONTENT: END\n"));
checkStandardRequest(str_contains($page['system'], '"properties": {"name": {"type": "string", "maxLength": 3}'));
checkStandardRequest(!str_contains($page['system'], '{user_instructions}'));
$plan = PptCatalogStructure::messages([['id'=>'list','description'=>'Details']], [['title'=>"It's ready",'summary'=>"a\nb"]], '', '');
checkStandardRequest(str_contains($plan['content'], 'content="## It\'s ready\\n\\na\\nb"'));
checkStandardRequest(!str_contains($plan['system'], '{sp}'));
checkStandardRequest(str_ends_with($plan['content'], "\" \n"));
$outline = PptStandardPrompts::outline(['original_prompt'=>'主题', 'include_title'=>true, 'include_toc'=>true], 4, false, '主题', []);
checkStandardRequest(str_contains($outline['content'], "Language: auto-detect\n") && str_contains($outline['content'], "Include Table Of Contents: true\n"));
checkStandardRequest(!str_contains($outline['system'], 'otherwise add a small relevant dataset'));
$options = ['template'=>['catalog_key'=>'general'],'original_prompt'=>'Brief','language'=>'English',
    'include_title'=>true,'include_toc'=>false,'instructions'=>'No estimates'];
$catalog = PptStandardPrompts::outline($options, 3, false, "Brief\n\nAttachment", [], [], ['@1'=>'Attachment']);
checkStandardRequest(!str_contains(json_encode($catalog),'source_refs') && str_contains($catalog['content'],"Content: Brief\n"));
checkStandardRequest(substr_count($catalog['content'],'Attachment') === 1 && !str_contains($catalog['system'],'otherwise add a small relevant dataset'));
checkStandardRequest($catalog['schema']['$defs']['SlideOutlineModelWithNSlides']['properties']['content']['minLength']===100);
checkStandardRequest($catalog['schema']['properties']['slides']['minItems']===3 && $catalog['schema']['properties']['slides']['maxItems']===3);
$auto = PptStandardPrompts::outline($options, 12, true, 'Brief', []);
checkStandardRequest(!isset($auto['schema']['properties']['slides']['minItems']) && $auto['schema']['properties']['slides']['maxItems']===12);
$rows = PptPresentonRequest::outlines(json_encode(['slides'=>[str_repeat('字 ', 104),'next','extra']]), 2);
checkStandardRequest(count($rows)===2 && $rows[0]['content']===trim(str_repeat('字 ',100)) && $rows[1]['content']==='next');
checkStandardRequest(PptPresentonRequest::outlines('invalid',3)===[] && count(PptPresentonRequest::outlines(['one'],3))===1);
$selected = PptCatalogStructure::prepare([
    ['id'=>'a','description'=>'Cover'],['id'=>'b','description'=>'Agenda'],['id'=>'c','description'=>'List'],
], [['title'=>'First'],['title'=>'Reserved'],['title'=>'Last']], $options+['toc_count'=>1],
    static function (array $msg): array {
        checkStandardRequest(!str_contains($msg['content'],'Reserved') && str_contains($msg['system'],'Brief'));
        return ['slides'=>[2,0]];
    });
checkStandardRequest($selected === ['c','b','a']);
$native = ['capabilities'=>['supports_json_schema'=>true]];
checkStandardRequest(PptPresentonRequest::responseFormat($schema,$native,true)['json_schema']===['name'=>'response','schema'=>$schema,'strict'=>true]);
checkStandardRequest(PptPresentonRequest::responseFormat($schema,[])===['type'=>'json_object']);
$invalid = ['name'=>'长度不合规'];
$errors = PptStandardSchema::violations($invalid, $schema);
checkStandardRequest(count($errors) === 2 && str_contains(implode(' ', $errors), '$.name'));
checkStandardRequest(in_array("$.name: '长度不合规' is too long",$errors,true));
checkStandardRequest(PptStandardSchema::violations(['name'=>'对','size'=>0,'extra'=>1],$schema)===[]);
checkStandardRequest(count(PptStandardSchema::violations(['name'=>'对','size'=>0,'extra'=>1],$schema+['additionalProperties'=>false]))===1);
$first = PptPresentonRequest::feedback($invalid, $errors);
$second = PptPresentonRequest::feedback(['name'=>str_repeat('长', 6100)], array_fill(0, 14, 'unusable'));
checkStandardRequest(str_contains($second, '... (truncated)') && str_contains($second, '...and 4 more'));
$plain = PptPresentonRequest::turns($page, ['type'=>'json_object'], [$first,$second]);
checkStandardRequest(array_column($plain, 'role') === ['user','user','user'] && $plain[0]['content']===$page['content'] && $plain[1]['content']===$first);
checkStandardRequest(substr_count(implode('', array_column($plain,'content')), 'Return JSON with this schema:')===1);
checkStandardRequest(PptPresentonRequest::turns($page, ['type'=>'json_schema'], [$first])[1]['content'] === $first);
checkStandardRequest(PptStandardSchema::violations(['name'=>'对','size'=>0], $schema)===[]);

$source = "地点\t早\t晚\n甲\t10\t0\n乙\t7\t8\n\n地点\t早\t晚\n甲\t99\t95\n乙\t76\t89";
$refs = PptCatalogCopyReview::passages(PptSourcePassages::collect([], $source), $source);
$forPage = static fn(string $body)=>PptCatalogCopyReview::forPage($refs, ['title'=>'变化','summary'=>$body], $source);
$body = "| 地点 | 甲 | 乙 |\n| --- | --- | --- |\n| 早 | 10 | 7 |\n| 晚 | 0 | 8 |";
$pivot = static fn(string $markdown)=>PptStandardCopy::reviewedOutline(
    ['content'=>"## 地点对比\n\n".$markdown], $source, $refs
)['summary'];
checkStandardRequest(str_contains($pivot($body), $body));
checkStandardRequest(!str_contains($pivot(str_replace('10','12',$body)), '| 早 | 12 |'));
$unitSource = "地点\t工作日\t周末\n甲（次）\t7\t8\n乙（次）\t2\t0";
$unitDraft = "## 到访次数\n|地点|工作日（次）|周末（次）|\n|甲|7|8|\n|乙|2|0|";
$unitPage = static fn(string $draft, string $source) => PptStandardCopy::reviewedOutline(['content'=>$draft],
    $source, PptSourcePassages::collect([], $source))['summary'];
checkStandardRequest(str_contains($unitPage($unitDraft, $unitSource),'| 乙（次） | 2 | 0 |'));
checkStandardRequest(!str_contains($unitPage(str_replace('（次）','（人）',$unitDraft), $unitSource),'|'));
checkStandardRequest(!str_contains($unitPage(str_replace('2|0','0|2',$unitDraft), $unitSource),'|'));
checkStandardRequest(!str_contains($unitPage($unitDraft, $unitSource."\n\n".$unitSource),'|'));
$selected = $forPage($body);
$sourceOnly = "地点\t早\t晚\n甲\t10\t0\n乙\t7\t8";
$sourceRef = PptSourcePassages::collect([], $sourceOnly);
$projected = PptStandardCopy::reviewedOutline(['content'=>"## 地点对比\n".$body], $sourceOnly, $sourceRef);
checkStandardRequest(substr_count($projected['summary'],'| 地点 |')===1 && str_contains($projected['summary'], $body));
$breaks = PptCatalogStructure::headingBreaks([['content'=>"## 地点对比\n".$body]], [$projected]);
checkStandardRequest(PptCatalogStructure::markdown($projected,$breaks)==="## 地点对比\n".$body);
checkStandardRequest(PptCatalogStructure::markdown(['title'=>'Changed','summary'=>'Edited'],$breaks)==="## Changed\n\nEdited");
$scoped = PptCatalogCopyReview::forPage(['@1'=>'北站', '@2'=>'更新北站标识。', '@3'=>'不要引用。'],
    ['title'=>'工作','summary'=>'更新北站标识。'], '');
checkStandardRequest($scoped === ['@2'=>'更新北站标识。']);
$titleOnly = ['title'=>'地点汇总','summary'=>''];
checkStandardRequest(PptCatalogCopyReview::forPage($sourceRef, $titleOnly, $sourceOnly)===[]);
checkStandardRequest(PptCatalogCopyReview::forPage(['@1'=>'地点汇总','@2'=>'甲 · 早 10'], $titleOnly, "地点汇总\n".$sourceOnly)===['@1'=>'地点汇总']);
$readings = PptCatalogCopyReview::readings($sourceOnly);
checkStandardRequest(PptCatalogCopyReview::numericCopy('甲从10变为0，增长率为99%。',$readings,100)==='甲：早为10，晚为0。');
checkStandardRequest(PptCatalogCopyReview::numericCopy('甲从10变为9。',$readings,100)==='');
checkStandardRequest(!array_diff_key($selected,$refs));
checkStandardRequest(in_array('甲 · 晚 0', $selected, true) && in_array('甲：早为10，晚为0。', $selected, true));
checkStandardRequest(!in_array('甲 · 早 99', $selected, true));
checkStandardRequest(!in_array('甲 · 晚 0', $forPage(str_replace('10','12',$body)), true));
$reading = '甲：早为10，晚为0。';
$field = ['draft'=>$reading,'max'=>60,'name'=>'comparison'];
$review = ['refs'=>[array_search('甲',$selected,true)], 'text'=>'甲'];
$readings = PptCatalogCopyReview::readings($source);
checkStandardRequest(PptCatalogCopyReview::checked($review,$field,$selected,$readings)===$reading);
$field['draft'] = '甲：早为99，晚为95。';
checkStandardRequest(PptCatalogCopyReview::checked($review,$field,$selected,$readings)==='甲');

// Exercise the actual bounded correction loop, with no transport or credentials.
final class StandardRequestRecorder
{
    public static array $calls = [];

    public static function resolveModel(int $tenant, string $model): array { return []; }

    public static function generate(int $tenant, int $user, array $params, callable $event): array
    {
        self::$calls[] = $params;
        $result = count(self::$calls) === 3 ? ['name'=>'短','size'=>0] : ['name'=>'超出字段长度'];
        return ['content'=>json_encode($result), 'usage'=>['provider_reported'=>true,
            'token_fields'=>['valid'=>true,'input'=>true,'output'=>true], 'prompt_tokens'=>30, 'completion_tokens'=>12]];
    }
}

checkStandardRequest(class_alias(StandardRequestRecorder::class, \app\common\service\power\MarketTextModelRuntimeService::class));
$usage = [];
$project = ['tenant_id'=>1, 'user_id'=>2, 'id'=>3, 'model'=>'test'];
$generate = new ReflectionMethod(\app\common\service\app\aigc_ppt\PptStudio::class, 'catalogResponse');
$result = $generate->invokeArgs(null, [$project, $page, static function () {}, &$usage]);
checkStandardRequest($result === ['name'=>'短','size'=>0] && $usage === ['input'=>90,'output'=>36]);
checkStandardRequest(count(StandardRequestRecorder::$calls) === 3);
foreach (StandardRequestRecorder::$calls as $i=>$record) {
    checkStandardRequest($record['action_code']==='ppt_content' && $record['_disable_transient_retry'] && $record['_disable_model_fallback']);
    checkStandardRequest(count($record['messages']) === $i + 1 && $record['content'] === $record['messages'][$i]['content']);
    checkStandardRequest(substr_count(implode('', array_column($record['messages'], 'content')), 'Return JSON with this schema:') === 1);
}
echo "Standard model requests and page citations passed.\n";
