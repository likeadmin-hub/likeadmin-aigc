<?php

declare(strict_types=1);

namespace Tests\Feature;

use app\common\service\app\aigc_short_drama\AigcShortDramaService;
use app\common\service\app\aigc_short_drama\ShortDramaEpisodeService;
use app\common\service\app\aigc_short_drama\ShortDramaImportedScript;
use app\common\service\app\aigc_short_drama\ShortDramaLocalScriptParseService;
use app\common\service\app\aigc_short_drama\ShortDramaSourceBoundary;
use app\common\service\app\aigc_short_drama\ShortDramaStoryWorkflow;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class ShortDramaLocalScriptParseTest extends TestCase
{
    public function testDecodeJsonObjectToleratesThinkBlocksFencesAndTrailingCommas(): void
    {
        $raw = "<think>正在分析剧本</think>\n```json\n{\n  \"title\": \"雨夜旧宅\",\n  \"episodes\": [\n    {\"episode_number\": 1, \"title\": \"第一集\",},\n  ],\n}\n```";
        $decoded = ShortDramaLocalScriptParseService::decodeJsonObject($raw);

        self::assertSame('雨夜旧宅', $decoded['title'] ?? '');
        self::assertCount(1, $decoded['episodes'] ?? []);
        self::assertSame('第一集', $decoded['episodes'][0]['title'] ?? '');
    }

    public function testFallbackMergeFromChunksUnifiesEntitiesAndContinuations(): void
    {
        $chunks = [
            [
                'chunk_index' => 1,
                'start_line' => 1,
                'end_line' => 20,
                'title_candidate' => '雨夜旧宅',
                'type_candidate' => '悬疑短剧',
                'theme_candidate' => '寻找失踪真相',
                'chunk_summary' => '林夕重返老宅调查十年前旧案。',
                'subjects' => [['name' => '林夕', 'role' => '女记者', 'description' => '冷静果敢']],
                'locations' => [['name' => '老宅书房', 'description' => '昏暗潮湿的书房']],
                'episodes' => [[
                    'explicit_episode_no' => 1,
                    'is_continuation' => false,
                    'title' => '暴雨旧信',
                    'source_range' => ['start_line' => 1, 'end_line' => 20],
                    'story_outline' => '林夕发现烧焦的旧合影。',
                    'conflict_point' => '书房外出现神秘脚步声。',
                    'ending_hook' => '抽屉夹层露出钥匙。',
                ]],
            ],
            [
                'chunk_index' => 2,
                'start_line' => 21,
                'end_line' => 45,
                'chunk_summary' => '顾沉现身老宅，与林夕共同揭开暗室秘密。',
                'subjects' => [
                    ['name' => '林夕', 'role' => '女记者', 'description' => '冷静果敢，手持旧怀表的调查记者'],
                    ['name' => '顾沉', 'role' => '神秘访客', 'description' => '穿着黑色风衣的知情人'],
                ],
                'locations' => [['name' => '老宅暗室', 'description' => '尘封十年的地下室']],
                'episodes' => [
                    [
                        'explicit_episode_no' => 1,
                        'is_continuation' => true,
                        'title' => '暴雨旧信',
                        'source_range' => ['start_line' => 21, 'end_line' => 28],
                        'story_outline' => '林夕用钥匙打开暗格。',
                        'conflict_point' => '灯光骤灭。',
                        'ending_hook' => '顾沉突然推门而入。',
                    ],
                    [
                        'explicit_episode_no' => 2,
                        'is_continuation' => false,
                        'title' => '暗室真相',
                        'source_range' => ['start_line' => 29, 'end_line' => 45],
                        'story_outline' => '两人进入暗室发现十年前真相。',
                        'conflict_point' => '顾沉隐瞒了自己的身份。',
                        'ending_hook' => '新线索指向港口仓库。',
                    ],
                ],
            ],
        ];

        $merged = ShortDramaLocalScriptParseService::fallbackMergeFromChunks($chunks, [
            'file_name' => '雨夜旧宅.docx',
            'total_lines' => 45,
        ]);

        self::assertSame('雨夜旧宅', $merged['title']);
        self::assertCount(2, $merged['subjects']);
        self::assertSame('character_001', $merged['subjects'][0]['source_id']);
        self::assertStringContainsString('调查记者', $merged['subjects'][0]['description']);
        self::assertCount(2, $merged['episodes']);
        self::assertSame(['start_line' => 1, 'end_line' => 28], $merged['episodes'][0]['source_range']);
        self::assertSame(['start_line' => 29, 'end_line' => 45], $merged['episodes'][1]['source_range']);
    }

    public function testPrepareCommitPayloadSatisfiesSourceBoundaryAndWorkflowForSingleAndMultiEpisode(): void
    {
        $fileQaParsePlan = new ReflectionMethod(AigcShortDramaService::class, 'fileQaParsePlan');
        $fileQaParsePlan->setAccessible(true);

        // Single episode with thin editorial fields -> auto-healed and lossless
        $singlePrepared = ShortDramaLocalScriptParseService::prepareCommitPayload([
            'title' => '旧信',
            'episodes' => [[
                'episode_number' => 1,
                'title' => '旧信惊魂',
                'story_outline' => '林夕在老宅翻开父亲留下的旧信，发现隐藏的地址。',
                'conflict_point' => '待补充',
                'ending_hook' => '...',
                'source_content' => "第1集 旧信惊魂\n林夕推开书房门，桌上放着一封泛黄的旧信。",
            ]],
        ], '旧信.txt');

        $singlePlan = $fileQaParsePlan->invoke(null, $singlePrepared, [], '旧信.txt');
        self::assertSame(1, $singlePlan['episode_count']);
        self::assertTrue($singlePlan['parse_metadata']['imported_script']);
        self::assertCount(1, ShortDramaSourceBoundary::episodes($singlePlan['episodes']));

        $singleStory = ShortDramaImportedScript::storyDraft($singlePlan);
        self::assertSame([], ShortDramaStoryWorkflow::issues($singleStory, 'story', 1));
        $singleOutline = ShortDramaImportedScript::confirmedOutline($singlePlan, $singleStory);
        self::assertSame([], ShortDramaStoryWorkflow::issues($singleOutline, 'episodes', 1));
        self::assertCount(1, ShortDramaEpisodeService::validateOutline($singleOutline, 1));

        // Multi episode with distinct original script text
        $multiPrepared = ShortDramaLocalScriptParseService::prepareCommitPayload([
            'title' => '雨夜双城',
            'type_judgement' => '都市悬疑',
            'core_theme' => '跨城追寻真相',
            'story_outline' => '两名侦探在雨夜展开跨城追踪。',
            'subjects' => [
                ['name' => '林夕', 'role' => '女记者'],
                ['name' => '顾沉', 'role' => '刑警'],
            ],
            'locations' => [
                ['name' => '老宅书房', 'description' => '旧木书桌与满墙书架'],
            ],
            'episodes' => [
                [
                    'episode_number' => 1,
                    'title' => '雨夜来电',
                    'story_outline' => '林夕接到匿名来电赶赴老宅。',
                    'conflict_point' => '线索与警方卷宗矛盾。',
                    'ending_hook' => '顾沉突然现身雨幕。',
                    'source_content' => "第1集 雨夜来电\n暴雨拍打窗户，电话骤响。\n林夕拿起听筒。",
                ],
                [
                    'episode_number' => 2,
                    'title' => '港口对峙',
                    'story_outline' => '林夕与顾沉在港口仓库找到失踪证人。',
                    'conflict_point' => '证人拒绝透露幕后主使。',
                    'ending_hook' => '集装箱灯骤然亮起。',
                    'source_content' => "第2集 港口对峙\n海风呼啸，仓库铁门缓缓升起。\n顾沉护住林夕。",
                ],
            ],
        ], '雨夜双城.docx');

        $multiPlan = $fileQaParsePlan->invoke(null, $multiPrepared, [], '雨夜双城.docx');
        self::assertSame(2, $multiPlan['episode_count']);
        self::assertSame(['start_line' => 1, 'end_line' => 3], $multiPlan['episodes'][0]['source_range']);
        self::assertSame(['start_line' => 4, 'end_line' => 6], $multiPlan['episodes'][1]['source_range']);
        $multiStory = ShortDramaImportedScript::storyDraft($multiPlan);
        $multiOutline = ShortDramaImportedScript::confirmedOutline($multiPlan, $multiStory);
        self::assertSame([], ShortDramaStoryWorkflow::issues($multiOutline, 'episodes', 2));
        self::assertCount(2, ShortDramaEpisodeService::validateOutline($multiOutline, 2));
    }

    public function testLocalParseTaskIsNotClaimedByPlanningWorkerAndEpisodePreviewNeverLeaksJson(): void
    {
        self::assertFalse(ShortDramaStoryWorkflow::workerOwned([
            'source' => 'local_script_parse',
            'workflow_variant' => 'story_outline_v2',
            'multi_episode' => true,
            'episode_count' => 3,
        ]));

        // Raw JSON tail without a readable description field must return empty string (never leak JSON)
        $jsonOnly = [
            '__stream_content' => '..."recommended_duration_seconds": 12 }, { "shot_id": "s4_3", "scene_ref_id": "location_002"',
        ];
        self::assertSame('', ShortDramaEpisodeService::extractReadableStreamPreview($jsonOnly));

        // Streaming JSON with visual_description extracts clean Chinese prose only
        $withProse = [
            '__stream_content' => '{"storyboard":[{"shot_id":"s4_3","scene_name":"医院走廊","visual_description":"近景拍摄林夕凝视怀表，眼神中流露出困惑与坚定。',
        ];
        self::assertSame('近景拍摄林夕凝视怀表，眼神中流露出困惑与坚定。', ShortDramaEpisodeService::extractReadableStreamPreview($withProse));

        // Completed checkpoint fallback returns clean scene + visual description
        $checkpointOnly = [
            '__stream_content' => '{"storyboard":[{"shot_id":"s4_4","recommended_duration_seconds":10}]}',
            '__script_checkpoint' => [
                'storyboard' => [[
                    'shot_id' => 's4_3',
                    'scene_name' => '医院走廊',
                    'visual_description' => '项母抱紧襁褓在走廊奔跑，雨水顺着衣角滴落。',
                ]],
            ],
        ];
        self::assertSame('医院走廊：项母抱紧襁褓在走廊奔跑，雨水顺着衣角滴落。', ShortDramaEpisodeService::extractReadableStreamPreview($checkpointOnly));
    }
}
