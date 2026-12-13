<?php

declare(strict_types=1);

require dirname(__DIR__, 2).'/vendor/autoload.php';

use app\common\service\app\aigc_ppt\{PptCatalogCopyReview, PptCatalogStructure, PptPresentonRequest, PptSourcePassages, PptStandardPrompts, PptStandardSchema};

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
$outline = PptStandardPrompts::outline(['original_prompt'=>'主题', 'include_title'=>true, 'include_toc'=>true], 4, false, '主题', []);
checkStandardRequest(str_contains($outline['content'], "Language: auto-detect\n") && str_contains($outline['content'], "Include Table Of Contents: true\n"));
checkStandardRequest(!str_contains($outline['system'], 'otherwise add a small relevant dataset'));
$invalid = ['name'=>'长度不合规'];
$errors = PptStandardSchema::violations($invalid, $schema);
checkStandardRequest(count($errors) === 2 && str_contains(implode(' ', $errors), '$.name'));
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
$selected = $forPage($body);
checkStandardRequest(!array_diff_key($selected,$refs));
checkStandardRequest(in_array('甲 · 晚 0', $selected, true) && in_array('甲：早为10，晚为0。', $selected, true));
checkStandardRequest(!in_array('甲 · 早 99', $selected, true));
checkStandardRequest(!in_array('甲 · 晚 0', $forPage(str_replace('10','12',$body)), true));
echo "Standard model requests and page citations passed.\n";
