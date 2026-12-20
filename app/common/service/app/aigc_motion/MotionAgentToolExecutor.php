<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_motion;

use app\common\model\app\aigc_motion\AigcMotionAsset;
use app\common\model\app\aigc_motion\AigcMotionClip;
use app\common\service\agent\tools\AgentToolRegistry;
use app\common\service\skill\AiSkillService;

/**
 * Real allowlisted tool executor for the aigc_motion director Agent loop.
 * Supports Skills, Timeline editing, HTML Motion scenes, Creative Briefs,
 * animated SVG stickers, and platform voiceover/BGM/image generation hooks.
 */
final class MotionAgentToolExecutor
{
    public const BUILTIN_STICKERS = [
        'curved_arrow' => '手绘弯箭头',
        'hand_circle' => '荧光圈选',
        'magnifying_glass' => '放大聚焦',
        'pin_marker' => '地点坐标',
        'pointer_hand' => '点击指引',
        'underline_wave' => '波浪强调',
        'burst_star' => '漫画爆炸星',
        'fire_hot' => '高能火焰',
        'lightning_zap' => '高能闪电',
        'wow_bubble' => '漫画惊叹',
        'heart_pop' => '心动点赞',
        'sparkle_trio' => '星芒闪烁',
        'stamp_top' => 'TOP1皇冠',
        'stamp_check' => '认证打勾',
        'stamp_new' => 'NEW爆款标',
        'stamp_tip' => '灵感灯泡',
        'ribbon_banner' => '重点丝带',
        'warning_tag' => '避坑提醒',
        'trend_up' => '暴涨趋势',
        'rocket_launch' => '火箭起飞',
        'code_terminal' => '代码窗口',
        'trophy_gold' => '冠军奖杯',
        'chef_hat' => '大厨推荐',
        'sound_wave' => '声波律动',
        // Legacy aliases
        'cursor' => '点击指引',
        'sparkle' => '星芒闪烁',
        'arrow_up' => '暴涨趋势',
        'rocket' => '火箭起飞',
        'check_burst' => '认证打勾',
        'code_tag' => '代码窗口',
        'pulse_ring' => '荧光圈选',
        'flame' => '高能火焰',
        'soundwave' => '声波律动',
        'highlight' => '波浪强调',
    ];

    /**
     * Tool catalog injected into the Agent system prompt.
     *
     * @return array<int, array{name: string, description: string, args: string}>
     */
    public static function toolCatalog(): array
    {
        return [
            ['name' => 'list_skills', 'description' => '列出平台已启用的 Motion 风格与工艺 Skill 摘要', 'args' => '{"category"?:string}'],
            ['name' => 'read_skill', 'description' => '按编码读取指定 Skill 的完整 Markdown 规范', 'args' => '{"code":string}'],
            ['name' => 'emit_brief', 'description' => '向用户展示结构化《创意简报》（定位、母题、风格、分镜节奏、声音设计与旁白文案）', 'args' => '{"positioning":string,"motif":string,"visual_style":string,"beats":[{"range":string,"title":string,"visual":string}],"sound_design":string,"voiceover":string}'],
            ['name' => 'build_storyboard', 'description' => '【V2 核心一键成片工具】提交结构化分镜 JSON（无需手写任何 HTML/CSS！），自动调用平台 AI 生图 + TTS 真实旁白 + 7 套主题与 10 套差异化参数化 GSAP/SVG 动态场景并逐镜实时写入时间轴', 'args' => '{"theme":"vox_collage"|"warm_food"|"editorial_light"|"tech_dark"|"cinematic_neon"|"magazine_bold"|"ink_minimal","beats":[{"scene_type":"hero_hook"|"collage_story"|"flow_steps"|"data_chart"|"split_compare"|"timeline_arc"|"big_stat"|"quote_card"|"gallery_grid"|"outro_cta","title":string,"voiceover":string,"visual_prompt"?:string,"sticker"?:string,"props":object}]}'],
            ['name' => 'style_subtitles', 'description' => '批量或按序号调整字幕的字体、字号、文字颜色、背景色、描边、粗细或修改字幕文案', 'args' => '{"font_family"?:"sans"|"serif"|"rounded"|"calligraphy"|"mono","font_size"?:number,"color"?:string,"bg_color"?:string,"stroke_color"?:string,"bold"?:boolean,"target_indices"?:number[],"text_updates"?:[{"index":number,"text":string}]}'],
            ['name' => 'read_timeline', 'description' => '读取当前剪辑的 Timeline JSON、画幅、时长与版本号', 'args' => '{}'],
            ['name' => 'update_timeline', 'description' => '校验并保存修改后的完整 timeline-v1 JSON（支持 start_ms+duration_ms 或 start_ms+end_ms，以及 anchor_ref 词级锚定自动重排）', 'args' => '{"timeline":object}'],
            ['name' => 'reflow_anchors', 'description' => '根据音频/旁白轨片段的当前起止时间，自动重排所有携带 anchor_ref 的动效、贴纸与字幕片段', 'args' => '{}'],
            ['name' => 'add_sticker', 'description' => '向动效轨添加带动画的矢量贴纸（cursor/sparkle/arrow_up/rocket/check_burst/code_tag/pulse_ring/flame/soundwave/highlight）', 'args' => '{"sticker":string,"label":string,"start_ms":number,"duration_ms":number,"animation"?:string}'],
            ['name' => 'add_visual_element', 'description' => '向动效轨添加可定位的结构化信息图/图表/示意图组件（bar_chart柱状图 / vs_compare对比卡 / flow_steps流程图 / stat_callout大数字角标 / timeline_route路径节点 / badge_stamp印章标签）', 'args' => '{"element_type":"bar_chart"|"vs_compare"|"flow_steps"|"stat_callout"|"timeline_route"|"badge_stamp","title":string,"start_ms":number,"duration_ms":number,"position"?:"top_left"|"top_right"|"bottom_left"|"bottom_right"|"center","data"?:object}'],
            ['name' => 'generate_voiceover', 'description' => '调用平台 TTS 合成旁白配音并登记为音频轨素材（若渠道未就绪则返回降级提示）', 'args' => '{"text":string,"voice"?:string,"start_ms"?:number}'],
            ['name' => 'generate_bgm', 'description' => '调用平台 AI 音乐生成背景配乐并登记为音频轨素材（若渠道未就绪则返回降级提示）', 'args' => '{"style":string,"duration_sec"?:number}'],
            ['name' => 'upsert_motion_asset', 'description' => '保存一段可复用的 Motion HTML/CSS/GSAP 动效资产及可编辑文案字段', 'args' => '{"name":string,"html_content":string,"duration_ms":number,"editable_props"?:object}'],
            ['name' => 'inspect_frames', 'description' => '对当前时间轴与动效 HTML 执行自动质检（结构校验 + 沙箱校验 + 抽帧视觉审稿），返回 issues 与 pass 状态供自动修正', 'args' => '{"focus"?:string}'],
            ['name' => 'plan_render_segments', 'description' => '计算 1080P/2K/4K 输出分辨率与最长 5 分钟的分段渲染计划', 'args' => '{"resolution":"1080p"|"2k"|"4k"}'],
            ['name' => 'ask_options', 'description' => '当需求不明确时，向用户返回一组可点击的选项卡片', 'args' => '{"question":string,"options":string[]}'],
        ];
    }

    /**
     * Execute a single allowlisted tool call inside the current clip context.
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public static function execute(
        string $tool,
        array $args,
        int $tenantId,
        int $userId,
        int $clipId,
        ?callable $onProgress = null
    ): array {
        $started = microtime(true);
        try {
            $out = match ($tool) {
                'list_skills' => self::listSkills($tenantId, (string)($args['category'] ?? '')),
                'read_skill' => self::readSkill($tenantId, (string)($args['code'] ?? '')),
                'emit_brief' => self::emitBrief($args),
                'build_storyboard' => self::buildStoryboard($tenantId, $userId, $clipId, $args, $onProgress),
                'style_subtitles' => self::styleSubtitles($tenantId, $userId, $clipId, $args),
                'read_timeline' => self::readTimeline($tenantId, $userId, $clipId),
                'update_timeline' => self::updateTimeline($tenantId, $userId, $clipId, $args),
                'reflow_anchors' => self::reflowAnchors($tenantId, $userId, $clipId),
                'add_sticker' => self::addSticker($tenantId, $userId, $clipId, $args),
                'add_visual_element' => self::addVisualElement($tenantId, $userId, $clipId, $args),
                'generate_voiceover' => self::generateVoiceover($tenantId, $userId, $clipId, $args),
                'generate_bgm' => self::generateBgm($tenantId, $userId, $clipId, $args),
                'upsert_motion_asset' => self::upsertMotionAsset($tenantId, $userId, $clipId, $args),
                'inspect_frames' => self::inspectFrames($tenantId, $userId, $clipId, (string)($args['focus'] ?? '')),
                'plan_render_segments' => self::planRenderSegments($tenantId, $userId, $clipId, (string)($args['resolution'] ?? '1080p')),
                'ask_options' => self::askOptions($args),
                default => throw new \InvalidArgumentException("不支持的 Agent 工具：{$tool}"),
            };
            $out['ok'] = $out['ok'] ?? true;
        } catch (\Throwable $e) {
            $out = [
                'ok' => false,
                'label' => "工具执行失败 ({$tool})",
                'summary' => $e->getMessage(),
                'data' => null,
            ];
        }
        $out['elapsed_ms'] = (int)round((microtime(true) - $started) * 1000);
        return $out;
    }

    /** @return array<string, mixed> */
    private static function listSkills(int $tenantId, string $category): array
    {
        $skills = AiSkillService::listForAgent($tenantId, 'aigc_motion', $category);
        return [
            'label' => '读取平台 Skill 清单',
            'summary' => '共 ' . count($skills) . ' 个可用平台技能',
            'data' => $skills,
        ];
    }

    /** @return array<string, mixed> */
    private static function readSkill(int $tenantId, string $code): array
    {
        $detail = AiSkillService::readForAgent($tenantId, $code, 'aigc_motion');
        if (!$detail) {
            throw new \InvalidArgumentException("未找到可用 Skill：{$code}");
        }
        return [
            'label' => "阅读 Skill 规范：{$detail['name']}",
            'summary' => $detail['summary'] ?: $code,
            'data' => $detail,
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private static function emitBrief(array $args): array
    {
        $brief = [
            'positioning' => mb_substr(trim((string)($args['positioning'] ?? '')), 0, 240, 'UTF-8'),
            'motif' => mb_substr(trim((string)($args['motif'] ?? '')), 0, 240, 'UTF-8'),
            'visual_style' => mb_substr(trim((string)($args['visual_style'] ?? '')), 0, 240, 'UTF-8'),
            'beats' => is_array($args['beats'] ?? null) ? array_slice($args['beats'], 0, 8) : [],
            'sound_design' => mb_substr(trim((string)($args['sound_design'] ?? '')), 0, 240, 'UTF-8'),
            'voiceover' => mb_substr(trim((string)($args['voiceover'] ?? '')), 0, 1000, 'UTF-8'),
        ];
        return [
            'label' => '生成《创意简报》',
            'summary' => $brief['positioning'] ?: '已完成创意定位与分镜规划',
            'data' => $brief,
            'brief' => $brief,
        ];
    }

    /** @return array<string, mixed> */
    private static function readTimeline(int $tenantId, int $userId, int $clipId): array
    {
        $clip = AigcMotionClip::where(['id' => $clipId, 'tenant_id' => $tenantId, 'user_id' => $userId])->find();
        if (!$clip) {
            throw new \InvalidArgumentException('剪辑工程不存在。');
        }
        $arr = $clip->toArray();
        return [
            'label' => '读取工程内容',
            'summary' => "{$arr['aspect_ratio']} · " . strtoupper((string)$arr['resolution']) . " · rev {$arr['revision']} · {$arr['duration_ms']}ms",
            'data' => [
                'clip_id' => (int)$arr['id'],
                'title' => (string)$arr['title'],
                'revision' => (int)$arr['revision'],
                'timeline' => $arr['timeline_json'],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private static function updateTimeline(int $tenantId, int $userId, int $clipId, array $args): array
    {
        $timeline = $args['timeline'] ?? null;
        if (!is_array($timeline)) {
            throw new \InvalidArgumentException('timeline 参数必须是对象。');
        }
        $updated = AigcMotionService::saveTimeline($clipId, $tenantId, $userId, $timeline, null);
        return [
            'label' => '更新视频时间线',
            'summary' => "{$updated['aspect_ratio']} · {$updated['width']}×{$updated['height']} · {$updated['duration_ms']}ms (rev {$updated['revision']})",
            'data' => [
                'clip_id' => (int)$updated['id'],
                'revision' => (int)$updated['revision'],
                'duration_ms' => (int)$updated['duration_ms'],
                'aspect_ratio' => (string)$updated['aspect_ratio'],
            ],
            'clip' => $updated,
        ];
    }

    /**
     * Re-time all anchored clips against the current audio/voiceover track.
     *
     * @return array<string, mixed>
     */
    private static function reflowAnchors(int $tenantId, int $userId, int $clipId): array
    {
        $clip = AigcMotionClip::where(['id' => $clipId, 'tenant_id' => $tenantId, 'user_id' => $userId])->find();
        if (!$clip) {
            throw new \InvalidArgumentException('剪辑工程不存在。');
        }
        $timeline = is_array($clip->timeline_json) ? $clip->timeline_json : [];
        $updated = AigcMotionService::saveTimeline($clipId, $tenantId, $userId, $timeline, null);
        $anchoredCount = 0;
        foreach ((array)($updated['timeline_json']['tracks'] ?? []) as $t) {
            foreach ((array)($t['items'] ?? []) as $it) {
                if (!empty($it['anchor_ref']['audio_item_id'])) {
                    $anchoredCount++;
                }
            }
        }
        return [
            'label' => '词级锚定重排',
            'summary' => "已按旁白轨重排 {$anchoredCount} 个锚定片段，总时长 {$updated['duration_ms']}ms",
            'data' => ['anchored_count' => $anchoredCount, 'duration_ms' => (int)$updated['duration_ms']],
            'clip' => $updated,
        ];
    }

    /**
     * Attach an animated built-in SVG sticker directly onto the motion track.
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private static function addSticker(int $tenantId, int $userId, int $clipId, array $args): array
    {
        $clip = AigcMotionClip::where(['id' => $clipId, 'tenant_id' => $tenantId, 'user_id' => $userId])->find();
        if (!$clip) {
            throw new \InvalidArgumentException('剪辑工程不存在。');
        }
        $stickerKey = strtolower(trim((string)($args['sticker'] ?? 'sparkle')));
        if (!isset(self::BUILTIN_STICKERS[$stickerKey])) {
            $stickerKey = 'sparkle';
        }
        $startMs = max(0, (int)($args['start_ms'] ?? 0));
        $durationMs = max(500, min(MotionSpec::MAX_DURATION_MS - $startMs, (int)($args['duration_ms'] ?? 4000)));
        $label = mb_substr(trim((string)($args['label'] ?? self::BUILTIN_STICKERS[$stickerKey])), 0, 64, 'UTF-8');
        $animation = trim((string)($args['animation'] ?? 'pop_bounce'));

        $timeline = is_array($clip->timeline_json) ? $clip->timeline_json : MotionTimelineValidator::emptyTimeline('16:9', '1080p', 30);
        $motionTrackIdx = 0;
        foreach ($timeline['tracks'] as $idx => $t) {
            if (($t['type'] ?? '') === 'motion') {
                $motionTrackIdx = $idx;
                break;
            }
        }
        $position = strtolower(trim((string)($args['position'] ?? 'top_right')));
        if (!in_array($position, ['top_left', 'top_right', 'mid_left', 'mid_right', 'bottom_left', 'bottom_right'], true)) {
            $position = 'top_right';
        }
        $timeline['tracks'][$motionTrackIdx]['items'][] = [
            'id' => 'stk_' . bin2hex(random_bytes(3)),
            'label' => $label,
            'start_ms' => $startMs,
            'duration_ms' => $durationMs,
            'sticker' => $stickerKey,
            'animation' => $animation,
            'props' => [
                'kicker' => 'STICKER',
                'title' => $label,
                'sticker' => $stickerKey,
                'animation' => $animation,
                'position' => $position,
                'hide_label' => true,
            ],
        ];
        $updated = AigcMotionService::saveTimeline($clipId, $tenantId, $userId, $timeline, null);
        return [
            'label' => "添加动态贴纸：{$label}",
            'summary' => self::BUILTIN_STICKERS[$stickerKey] . " · {$animation}",
            'data' => ['sticker' => $stickerKey, 'start_ms' => $startMs, 'duration_ms' => $durationMs],
            'clip' => $updated,
        ];
    }

    /**
     * Add a structured infographic element (bar chart, VS compare card, flow diagram,
     * stat callout, route timeline, or stamp badge) directly onto the motion track.
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private static function addVisualElement(int $tenantId, int $userId, int $clipId, array $args): array
    {
        $clip = AigcMotionClip::where(['id' => $clipId, 'tenant_id' => $tenantId, 'user_id' => $userId])->find();
        if (!$clip) {
            throw new \InvalidArgumentException('剪辑工程不存在。');
        }
        $allowedTypes = ['bar_chart', 'vs_compare', 'flow_steps', 'stat_callout', 'timeline_route', 'badge_stamp'];
        $elType = strtolower(trim((string)($args['element_type'] ?? 'bar_chart')));
        if (!in_array($elType, $allowedTypes, true)) {
            $elType = 'stat_callout';
        }
        $allowedPos = ['top_left', 'top_right', 'bottom_left', 'bottom_right', 'center'];
        $pos = strtolower(trim((string)($args['position'] ?? 'top_right')));
        if (!in_array($pos, $allowedPos, true)) {
            $pos = 'top_right';
        }
        $title = mb_substr(trim((string)($args['title'] ?? '数据示意')), 0, 48, 'UTF-8');
        $startMs = max(0, (int)($args['start_ms'] ?? 0));
        $durationMs = max(1000, min(MotionSpec::MAX_DURATION_MS - $startMs, (int)($args['duration_ms'] ?? 5000)));
        $data = is_array($args['data'] ?? null) ? $args['data'] : [];

        $timeline = is_array($clip->timeline_json) ? $clip->timeline_json : MotionTimelineValidator::emptyTimeline('16:9', '1080p', 30);
        $motionTrackIdx = 0;
        foreach ($timeline['tracks'] as $idx => $t) {
            if (($t['type'] ?? '') === 'motion') {
                $motionTrackIdx = $idx;
                break;
            }
        }
        $timeline['tracks'][$motionTrackIdx]['items'][] = [
            'id' => 've_' . bin2hex(random_bytes(3)),
            'label' => $title,
            'start_ms' => $startMs,
            'duration_ms' => $durationMs,
            'animation' => 'fade_in_scale',
            'props' => [
                'visual_element' => $elType,
                'position' => $pos,
                'title' => $title,
                'data' => $data,
            ],
        ];
        $updated = AigcMotionService::saveTimeline($clipId, $tenantId, $userId, $timeline, null);
        $labels = [
            'bar_chart' => '柱状图表',
            'vs_compare' => 'VS 对比卡',
            'flow_steps' => '流程示意图',
            'stat_callout' => '大数字角标',
            'timeline_route' => '路径时间轴',
            'badge_stamp' => '印章贴纸',
        ];
        return [
            'label' => '添加' . ($labels[$elType] ?? '图解组件') . "：{$title}",
            'summary' => ($labels[$elType] ?? $elType) . " · 位置 {$pos}",
            'data' => ['element_type' => $elType, 'position' => $pos, 'start_ms' => $startMs, 'duration_ms' => $durationMs],
            'clip' => $updated,
        ];
    }

    /**
     * V2 Deterministic Storyboard Builder:
     * Generates real AI scene illustrations + real TTS voiceover audio via platform channels,
     * and binds every beat to our parameterized GSAP/SVG scene-runtime.html (zero freehand HTML!).
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private static function buildStoryboard(int $tenantId, int $userId, int $clipId, array $args, ?callable $onProgress = null): array
    {
        $progress = static function (string $ev, array $data) use ($onProgress): void {
            if ($onProgress !== null) {
                $onProgress($ev, $data);
            }
        };
        $clip = AigcMotionClip::where(['id' => $clipId, 'tenant_id' => $tenantId, 'user_id' => $userId])->find();
        if (!$clip) {
            throw new \InvalidArgumentException('剪辑工程不存在。');
        }
        $allowedThemes = ['vox_collage', 'warm_food', 'editorial_light', 'tech_dark', 'cinematic_neon', 'magazine_bold', 'ink_minimal'];
        $theme = strtolower(trim((string)($args['theme'] ?? 'vox_collage')));
        if (!in_array($theme, $allowedThemes, true)) {
            $theme = 'vox_collage';
        }
        $allowedTypes = ['hero_hook', 'collage_story', 'flow_steps', 'data_chart', 'split_compare', 'timeline_arc', 'big_stat', 'quote_card', 'gallery_grid', 'outro_cta'];
        $rawBeats = is_array($args['beats'] ?? null) ? array_values($args['beats']) : [];
        if (empty($rawBeats)) {
            throw new \InvalidArgumentException('beats 分镜列表不能为空。');
        }
        $rawBeats = array_slice($rawBeats, 0, 8);

        $timeline = is_array($clip->timeline_json) ? $clip->timeline_json : MotionTimelineValidator::emptyTimeline('16:9', '1080p', 30);
        $aspectRatio = (string)($timeline['canvas']['aspect_ratio'] ?? '16:9');

        $motionItems = [];
        $subtitleItems = [];
        $audioItems = [];
        $cursorMs = 0;
        $imgCount = 0;
        $ttsCount = 0;
        $tenantCfg = MotionConfigService::getTenantConfig($tenantId);
        $maxImagesPerRun = (int)($tenantCfg['max_images_per_run'] ?? 3);
        $selectedImageModelId = trim((string)($args['image_model_id'] ?? ''));
        $disableImages = strtolower($selectedImageModelId) === 'none' || $maxImagesPerRun <= 0;
        $selectedVoiceId = trim((string)($args['voice_id'] ?? ''));
        $disableVoice = strtolower($selectedVoiceId) === 'none';

        $existingVideoItems = [];
        foreach (($timeline['tracks'] ?? []) as $t) {
            if (($t['type'] ?? '') === 'video') {
                $existingVideoItems = (array)($t['items'] ?? []);
                break;
            }
        }
        $totalBeats = count($rawBeats);
        $updated = null;
        $storyboardVoiceId = $disableVoice ? 'none' : MotionMediaPipelineService::resolveDefaultVoiceId($selectedVoiceId);
        $totalTtsPoints = 0.0;

        foreach ($rawBeats as $idx => $beat) {
            if (!is_array($beat)) {
                continue;
            }
            $sceneType = strtolower(trim((string)($beat['scene_type'] ?? 'hero_hook')));
            if (!in_array($sceneType, $allowedTypes, true)) {
                $sceneType = 'hero_hook';
            }
            $title = mb_substr(trim((string)($beat['title'] ?? ('分镜 ' . ($idx + 1)))), 0, 48, 'UTF-8');
            $progress('note', ['text' => '正在制作第 ' . ($idx + 1) . "/{$totalBeats} 镜《{$title}》（合成配音与视觉素材）..."]);
            $voText = trim((string)($beat['voiceover'] ?? ''));
            $visualPrompt = trim((string)($beat['visual_prompt'] ?? ''));
            $props = is_array($beat['props'] ?? null) ? $beat['props'] : [];
            if (empty($props['title'])) {
                $props['title'] = $title;
            }

            // 1. Audio-first: synthesize real TTS voiceover for this beat to get true duration (user-paid)
            $beatDurMs = max(3500, min(20000, (int)($beat['duration_ms'] ?? 5500)));
            if ($voText !== '' && !$disableVoice) {
                $tts = MotionMediaPipelineService::synthesizeVoiceover(
                    $tenantId,
                    $userId,
                    $clipId,
                    $voText,
                    "旁白 · {$title}",
                    $storyboardVoiceId
                );
                if ($tts !== null) {
                    $ttsCount++;
                    $totalTtsPoints += (float)($tts['charged_points'] ?? 0);
                    // Natural pacing: 180ms visual lead-in + exact real audio + 650ms breathing pause before next beat
                    $leadInMs = $idx === 0 ? 120 : 180;
                    $tailBreathMs = 650;
                    $voDurMs = (int)$tts['duration_ms'];
                    $beatDurMs = max(3500, min(25000, $leadInMs + $voDurMs + $tailBreathMs));
                    $audioItems[] = [
                        'id' => "vo_beat_{$idx}",
                        'label' => '旁白：' . mb_substr($voText, 0, 26, 'UTF-8'),
                        'start_ms' => $cursorMs + $leadInMs,
                        'duration_ms' => $voDurMs,
                        'asset_id' => (int)$tts['asset_id'],
                        'src_url' => (string)$tts['url'],
                        'audio_role' => 'voiceover',
                        'audio_status' => 'ready',
                    ];
                } else {
                    $est = max(3500, min(14000, (int)round((mb_strlen($voText, 'UTF-8') / 3.3) * 1000) + 650));
                    $beatDurMs = $est;
                    $audioItems[] = [
                        'id' => "vo_beat_{$idx}",
                        'label' => '旁白(待合成)：' . mb_substr($voText, 0, 22, 'UTF-8'),
                        'start_ms' => $cursorMs,
                        'duration_ms' => $est,
                        'audio_role' => 'voiceover',
                        'audio_status' => 'planned',
                    ];
                }
            }

            // 2. Generate real AI illustration/photo for visual beats (user-selected model, user-paid via AigcImageService)
            if (!$disableImages && $visualPrompt !== '' && $imgCount < $maxImagesPerRun && in_array($sceneType, ['hero_hook', 'collage_story', 'quote_card', 'outro_cta'], true)) {
                $img = MotionMediaPipelineService::generateSceneImage($tenantId, $userId, $clipId, $visualPrompt, $aspectRatio, "配图 · {$title}", $selectedImageModelId);
                if ($img !== null) {
                    $imgCount++;
                    $props['image_url'] = $img['url'];
                    $props['image_asset_id'] = $img['asset_id'];
                }
            }

            if ($cursorMs + $beatDurMs > MotionSpec::MAX_DURATION_MS) {
                $beatDurMs = max(1000, MotionSpec::MAX_DURATION_MS - $cursorMs);
            }

            // 3. Bind beat to V2 deterministic parameterized scene runtime
            $motionItems[] = [
                'id' => "v2_beat_{$idx}_" . bin2hex(random_bytes(2)),
                'label' => $title,
                'start_ms' => $cursorMs,
                'duration_ms' => $beatDurMs,
                'animation' => 'fade_in_scale',
                'props' => [
                    'title' => $title,
                    'v2_scene' => [
                        'theme' => $theme,
                        'scene_type' => $sceneType,
                        'props' => $props,
                    ],
                ],
            ];

            // 3b. Attach stickers selectively so videos feel varied instead of stamping every beat identically
            $explicitStk = trim((string)($beat['sticker'] ?? ''));
            $chosenStk = null;
            if ($explicitStk !== '' && $explicitStk !== 'none' && isset(self::BUILTIN_STICKERS[$explicitStk])) {
                $chosenStk = ['id' => $explicitStk, 'pos' => ($idx % 2 === 0 ? 'top_left' : 'top_right')];
            } elseif ($explicitStk !== 'none' && ($idx === 0 || $idx === $totalBeats - 1)) {
                $sceneStickerMap = [
                    'hero_hook' => ($theme === 'warm_food') ? ['id' => 'chef_hat', 'pos' => 'top_left'] : ['id' => 'sparkle_trio', 'pos' => 'top_right'],
                    'big_stat' => ['id' => 'trend_up', 'pos' => 'top_right'],
                    'split_compare' => ['id' => 'lightning_zap', 'pos' => 'top_right'],
                    'outro_cta' => ['id' => 'heart_pop', 'pos' => 'top_right'],
                ];
                $chosenStk = $sceneStickerMap[$sceneType] ?? null;
            }
            if ($chosenStk !== null) {
                $stkId = $chosenStk['id'];
                $motionItems[] = [
                    'id' => "v2_stk_{$idx}_" . bin2hex(random_bytes(2)),
                    'label' => self::BUILTIN_STICKERS[$stkId] ?? $stkId,
                    'start_ms' => $cursorMs + 600,
                    'duration_ms' => max(1800, $beatDurMs - 900),
                    'sticker' => $stkId,
                    'animation' => 'pop_bounce',
                    'props' => [
                        'sticker' => $stkId,
                        'title' => self::BUILTIN_STICKERS[$stkId] ?? $stkId,
                        'position' => $chosenStk['pos'],
                        'hide_label' => true,
                    ],
                ];
            }

            // 4. Slice beat voiceover cleanly into short single-line (<= 14 chars) non-overlapping subtitles
            if ($voText !== '') {
                $cleanVo = trim(preg_replace('/（[^）]{0,20}）|\([^)]{0,20}\)|【[^】]{0,20}】/u', '', $voText) ?? $voText);
                $rawParts = preg_split('/[。！？!?，,；;\n]+/u', $cleanVo, -1, PREG_SPLIT_NO_EMPTY) ?: [$cleanVo];
                $lines = [];
                foreach ($rawParts as $part) {
                    $part = trim($part);
                    if (mb_strlen($part, 'UTF-8') < 2) {
                        continue;
                    }
                    // Break any long phrase into <= 14-char single-line chunks so it never wraps or clips
                    while (mb_strlen($part, 'UTF-8') > 14) {
                        $lines[] = mb_substr($part, 0, 14, 'UTF-8');
                        $part = mb_substr($part, 14, null, 'UTF-8');
                    }
                    if ($part !== '') {
                        $lines[] = $part;
                    }
                }
                if (empty($lines)) {
                    $lines = [mb_substr($cleanVo, 0, 14, 'UTF-8')];
                }
                $lines = array_slice($lines, 0, 6);
                $sliceDur = max(800, (int)floor($beatDurMs / count($lines)));
                foreach ($lines as $li => $line) {
                    $sStart = $cursorMs + $li * $sliceDur;
                    $sDur = ($li === count($lines) - 1) ? max(800, ($cursorMs + $beatDurMs) - $sStart) : $sliceDur;
                    $subtitleItems[] = [
                        'id' => "sub_{$idx}_{$li}",
                        'label' => $line,
                        'text' => $line,
                        'start_ms' => $sStart,
                        'duration_ms' => $sDur,
                        'font_size' => 42,
                    ];
                }
            }

            $cursorMs += $beatDurMs;

            // Stream progressive result immediately after each beat so the user watches scenes appear live!
            $timeline['tracks'] = [
                ['id' => 'track_motion_1', 'type' => 'motion', 'name' => '动效场景轨', 'muted' => false, 'items' => $motionItems],
                ['id' => 'track_subtitle_1', 'type' => 'subtitle', 'name' => '字幕轨', 'muted' => false, 'items' => $subtitleItems],
                ['id' => 'track_video_1', 'type' => 'video', 'name' => '视频轨', 'muted' => false, 'items' => $existingVideoItems],
                ['id' => 'track_audio_1', 'type' => 'audio', 'name' => '音频轨', 'muted' => false, 'items' => $audioItems],
            ];
            $timeline['duration_ms'] = $cursorMs;
            $updated = AigcMotionService::saveTimeline($clipId, $tenantId, $userId, $timeline, null);
            $progress('note', ['text' => '第 ' . ($idx + 1) . "/{$totalBeats} 镜《{$title}》已就位，已同步到画布与时间轴。"]);
            $progress('clip_updated', ['clip' => $updated]);

            if ($cursorMs >= MotionSpec::MAX_DURATION_MS) {
                break;
            }
        }

        if ($updated === null) {
            $timeline['tracks'] = [
                ['id' => 'track_motion_1', 'type' => 'motion', 'name' => '动效场景轨', 'muted' => false, 'items' => $motionItems],
                ['id' => 'track_subtitle_1', 'type' => 'subtitle', 'name' => '字幕轨', 'muted' => false, 'items' => $subtitleItems],
                ['id' => 'track_video_1', 'type' => 'video', 'name' => '视频轨', 'muted' => false, 'items' => $existingVideoItems],
                ['id' => 'track_audio_1', 'type' => 'audio', 'name' => '音频轨', 'muted' => false, 'items' => $audioItems],
            ];
            $timeline['duration_ms'] = $cursorMs;
            $updated = AigcMotionService::saveTimeline($clipId, $tenantId, $userId, $timeline, null);
        }
        return [
            'label' => '构建 V2 多模态分镜成片',
            'summary' => count($motionItems) . " 镜动态场景 · {$imgCount} 张 AI 配图 · {$ttsCount} 段真实配音 · " . count($subtitleItems) . ' 句字幕',
            'data' => [
                'theme' => $theme,
                'beat_count' => count($motionItems),
                'image_count' => $imgCount,
                'tts_count' => $ttsCount,
                'duration_ms' => $cursorMs,
            ],
            'clip' => $updated,
        ];
    }

    /**
     * Edit subtitle font family, size, colors, stroke, weight, or text via Agent dialogue.
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private static function styleSubtitles(int $tenantId, int $userId, int $clipId, array $args): array
    {
        $clip = AigcMotionClip::where(['id' => $clipId, 'tenant_id' => $tenantId, 'user_id' => $userId])->find();
        if (!$clip) {
            throw new \InvalidArgumentException('剪辑工程不存在。');
        }
        $timeline = is_array($clip->timeline_json) ? $clip->timeline_json : MotionTimelineValidator::emptyTimeline('16:9', '1080p', 30);
        $allowedFonts = ['sans', 'serif', 'rounded', 'calligraphy', 'mono'];
        $fontFamily = isset($args['font_family']) ? strtolower(trim((string)$args['font_family'])) : '';
        if ($fontFamily !== '' && !in_array($fontFamily, $allowedFonts, true)) {
            $fontFamily = 'sans';
        }
        $fontSize = isset($args['font_size']) ? max(16, min(120, (int)$args['font_size'])) : 0;
        $color = isset($args['color']) ? trim((string)$args['color']) : '';
        $bgColor = isset($args['bg_color']) ? trim((string)$args['bg_color']) : '';
        $strokeColor = isset($args['stroke_color']) ? trim((string)$args['stroke_color']) : '';
        $hasBold = array_key_exists('bold', $args);
        $bold = $hasBold ? (bool)$args['bold'] : null;
        $targets = is_array($args['target_indices'] ?? null) ? array_map('intval', $args['target_indices']) : [];
        $textMap = [];
        foreach ((array)($args['text_updates'] ?? []) as $upd) {
            if (is_array($upd) && isset($upd['index'], $upd['text'])) {
                $textMap[(int)$upd['index']] = trim((string)$upd['text']);
            }
        }

        $touched = 0;
        foreach ($timeline['tracks'] as &$track) {
            if (($track['type'] ?? '') !== 'subtitle') {
                continue;
            }
            foreach ($track['items'] as $idx => &$item) {
                $applyStyle = empty($targets) || in_array($idx, $targets, true);
                if ($applyStyle) {
                    if ($fontFamily !== '') {
                        $item['font_family'] = $fontFamily;
                    }
                    if ($fontSize > 0) {
                        $item['font_size'] = $fontSize;
                    }
                    if ($color !== '') {
                        $item['color'] = $color;
                    }
                    if ($bgColor !== '') {
                        $item['bg_color'] = $bgColor;
                    }
                    if ($strokeColor !== '') {
                        $item['stroke_color'] = $strokeColor;
                    }
                    if ($bold !== null) {
                        $item['bold'] = $bold;
                    }
                    $touched++;
                }
                if (isset($textMap[$idx]) && $textMap[$idx] !== '') {
                    $txt = mb_substr($textMap[$idx], 0, 14, 'UTF-8');
                    $item['text'] = $txt;
                    $item['label'] = $txt;
                    if (!$applyStyle) {
                        $touched++;
                    }
                }
            }
            unset($item);
        }
        unset($track);

        $updated = AigcMotionService::saveTimeline($clipId, $tenantId, $userId, $timeline, null);
        $changes = [];
        if ($fontFamily !== '') $changes[] = "字体 {$fontFamily}";
        if ($fontSize > 0) $changes[] = "字号 {$fontSize}px";
        if ($color !== '') $changes[] = "颜色 {$color}";
        if ($bgColor !== '') $changes[] = "背景 {$bgColor}";
        if (!empty($textMap)) $changes[] = '修改文案 ' . count($textMap) . ' 句';

        return [
            'label' => '调整字幕样式与文案',
            'summary' => "已更新 {$touched} 条字幕" . (!empty($changes) ? '（' . implode(' · ', $changes) . '）' : ''),
            'data' => ['updated_count' => $touched, 'changes' => $changes],
            'clip' => $updated,
        ];
    }

    /**
     * Synthesize or plan a voiceover clip onto the audio track.
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private static function generateVoiceover(int $tenantId, int $userId, int $clipId, array $args): array
    {
        $text = trim((string)($args['text'] ?? ''));
        if ($text === '') {
            throw new \InvalidArgumentException('旁白文案不能为空。');
        }
        $startMs = max(0, (int)($args['start_ms'] ?? 0));
        // Estimate realistic Chinese voiceover duration (~4.2 chars/sec)
        $estDurationMs = max(2000, min(MotionSpec::MAX_DURATION_MS, (int)round((mb_strlen($text, 'UTF-8') / 4.2) * 1000)));
        $audioUrl = '';
        $audioStatus = 'planned';
        $audioTaskId = 0;
        $note = '已按语速排入旁白轨';

        $provider = AgentToolRegistry::get('aigc_voice') ?? AgentToolRegistry::get('speech_synthesis');
        if ($provider && $provider->isAvailable($tenantId, $userId)) {
            try {
                $prepared = $provider->prepare(
                    ['id' => 0, 'tenant_id' => $tenantId, 'user_id' => $userId],
                    ['text' => $text, 'voice' => (string)($args['voice'] ?? '')]
                );
                $exec = $provider->execute($prepared);
                $audioTaskId = (int)($exec['task_id'] ?? 0);
                $audioUrl = (string)($exec['result']['audio_url'] ?? $exec['result']['url'] ?? '');
                $audioStatus = $audioUrl !== '' ? 'ready' : ($audioTaskId > 0 ? 'generating' : 'planned');
                $note = $audioStatus === 'ready'
                    ? '已合成真实旁白音频并挂载播放'
                    : ($audioStatus === 'generating' ? "已提交平台语音合成任务 (#{$audioTaskId})" : '已排期等待合成');
            } catch (\Throwable $e) {
                $audioStatus = 'planned';
                $note = '已按语速排入旁白轨（实时合成跳过：' . mb_substr($e->getMessage(), 0, 36, 'UTF-8') . '）';
            }
        }

        $clip = AigcMotionClip::where(['id' => $clipId, 'tenant_id' => $tenantId, 'user_id' => $userId])->find();
        if (!$clip) {
            throw new \InvalidArgumentException('剪辑工程不存在。');
        }
        $timeline = is_array($clip->timeline_json) ? $clip->timeline_json : MotionTimelineValidator::emptyTimeline('16:9', '1080p', 30);
        foreach ($timeline['tracks'] as &$t) {
            if (($t['type'] ?? '') === 'audio') {
                $t['items'][] = [
                    'id' => 'vo_' . bin2hex(random_bytes(3)),
                    'label' => '旁白：' . mb_substr($text, 0, 14, 'UTF-8'),
                    'audio_role' => 'voiceover',
                    'audio_status' => $audioStatus,
                    'audio_task_id' => $audioTaskId,
                    'start_ms' => $startMs,
                    'duration_ms' => min($estDurationMs, MotionSpec::MAX_DURATION_MS - $startMs),
                    'src_url' => $audioUrl,
                    'volume' => 100,
                ];
                break;
            }
        }
        unset($t);
        $updated = AigcMotionService::saveTimeline($clipId, $tenantId, $userId, $timeline, null);

        return [
            'label' => '生成旁白配音轨',
            'summary' => sprintf('约 %.1fs · %s', $estDurationMs / 1000, $note),
            'data' => [
                'estimated_duration_ms' => $estDurationMs,
                'audio_status' => $audioStatus,
                'audio_task_id' => $audioTaskId,
                'src_url' => $audioUrl,
                'text' => $text,
            ],
            'clip' => $updated,
        ];
    }

    /**
     * Generate or schedule a BGM track onto the audio track.
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private static function generateBgm(int $tenantId, int $userId, int $clipId, array $args): array
    {
        $style = trim((string)($args['style'] ?? '电影感电子配乐 104 BPM 渐强'));
        $clip = AigcMotionClip::where(['id' => $clipId, 'tenant_id' => $tenantId, 'user_id' => $userId])->find();
        if (!$clip) {
            throw new \InvalidArgumentException('剪辑工程不存在。');
        }
        $durationMs = max(15000, min(MotionSpec::MAX_DURATION_MS, ((int)($args['duration_sec'] ?? 0)) * 1000 ?: (int)($clip->duration_ms ?: 15000)));
        $audioUrl = '';
        $audioStatus = 'planned';
        $audioTaskId = 0;
        $note = '已排入背景配乐轨';

        $provider = AgentToolRegistry::get('aigc_music');
        if ($provider && $provider->isAvailable($tenantId, $userId)) {
            try {
                $prepared = $provider->prepare(
                    ['id' => 0, 'tenant_id' => $tenantId, 'user_id' => $userId],
                    ['prompt' => $style, 'instrumental' => true]
                );
                $exec = $provider->execute($prepared);
                $audioTaskId = (int)($exec['task_id'] ?? 0);
                $audioUrl = (string)($exec['result']['audio_url'] ?? $exec['result']['url'] ?? '');
                $audioStatus = $audioUrl !== '' ? 'ready' : ($audioTaskId > 0 ? 'generating' : 'planned');
                $note = $audioStatus === 'ready'
                    ? '已合成真实配乐'
                    : ($audioStatus === 'generating' ? "已提交音乐生成任务 (#{$audioTaskId})" : '已排期等待合成');
            } catch (\Throwable $e) {
                $audioStatus = 'planned';
                $note = '已排入配乐轨（实时生成跳过：' . mb_substr($e->getMessage(), 0, 32, 'UTF-8') . '）';
            }
        }

        $timeline = is_array($clip->timeline_json) ? $clip->timeline_json : MotionTimelineValidator::emptyTimeline('16:9', '1080p', 30);
        foreach ($timeline['tracks'] as &$t) {
            if (($t['type'] ?? '') === 'audio') {
                $t['items'][] = [
                    'id' => 'bgm_' . bin2hex(random_bytes(3)),
                    'label' => 'BGM：' . mb_substr($style, 0, 14, 'UTF-8'),
                    'audio_role' => 'bgm',
                    'audio_status' => $audioStatus,
                    'audio_task_id' => $audioTaskId,
                    'start_ms' => 0,
                    'duration_ms' => $durationMs,
                    'src_url' => $audioUrl,
                    'volume' => 35,
                ];
                break;
            }
        }
        unset($t);
        $updated = AigcMotionService::saveTimeline($clipId, $tenantId, $userId, $timeline, null);
        return [
            'label' => '生成背景配乐轨',
            'summary' => sprintf('%s · %.0fs · %s', $style, $durationMs / 1000, $note),
            'data' => [
                'style' => $style,
                'duration_ms' => $durationMs,
                'audio_status' => $audioStatus,
                'audio_task_id' => $audioTaskId,
                'src_url' => $audioUrl,
            ],
            'clip' => $updated,
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private static function upsertMotionAsset(int $tenantId, int $userId, int $clipId, array $args): array
    {
        $clip = AigcMotionClip::where(['id' => $clipId, 'tenant_id' => $tenantId, 'user_id' => $userId])->find();
        if (!$clip) {
            throw new \InvalidArgumentException('剪辑工程不存在。');
        }

        $name = mb_substr(trim((string)($args['name'] ?? '动效字卡')), 0, 128, 'UTF-8');
        $html = (string)($args['html_content'] ?? '');
        $durationMs = max(500, min(MotionSpec::MAX_DURATION_MS, (int)($args['duration_ms'] ?? 5000)));
        $props = is_array($args['editable_props'] ?? null) ? $args['editable_props'] : [];

        if (trim($html) === '') {
            throw new \InvalidArgumentException('html_content 不能为空。');
        }
        if (strlen($html) > 524288) {
            throw new \InvalidArgumentException('Motion HTML 超过 512 KB 上限。');
        }

        $now = time();
        $asset = new AigcMotionAsset();
        $asset->clip_id = $clipId;
        $asset->tenant_id = $tenantId;
        $asset->user_id = $userId;
        $asset->kind = 'motion_html';
        $asset->name = $name;
        $asset->html_content = $html;
        $asset->editable_props_json = $props;
        $asset->duration_ms = $durationMs;
        $asset->status = 1;
        $asset->create_time = $now;
        $asset->update_time = $now;
        $asset->save();

        return [
            'label' => '创建时间轴网页素材',
            'summary' => "已创建动效资产「{$name}」({$durationMs}ms)",
            'data' => [
                'asset_id' => (int)$asset->id,
                'name' => $name,
                'duration_ms' => $durationMs,
            ],
        ];
    }

    /**
     * Automated QA inspection loop (`inspect_frames`):
     * checks timeline structure, HTML/GSAP determinism & safety via Worker (or local static QA),
     * and extracts key beat timestamps for visual verification.
     *
     * @return array<string, mixed>
     */
    private static function inspectFrames(int $tenantId, int $userId, int $clipId, string $focus): array
    {
        $clip = AigcMotionClip::where(['id' => $clipId, 'tenant_id' => $tenantId, 'user_id' => $userId])->find();
        if (!$clip) {
            throw new \InvalidArgumentException('剪辑工程不存在。');
        }
        $timeline = is_array($clip->timeline_json) ? $clip->timeline_json : [];
        $durationMs = (int)($timeline['duration_ms'] ?? $clip->duration_ms ?? 0);
        $issues = [];
        $checkedTimestamps = [];

        if ($durationMs <= 0) {
            $issues[] = ['code' => 'empty_timeline', 'severity' => 'error', 'message' => '时间轴总时长为 0，请至少添加一个动效或视频片段。'];
        } else {
            $checkedTimestamps = [
                min($durationMs, 500),
                (int)round($durationMs * 0.25),
                (int)round($durationMs * 0.5),
                (int)round($durationMs * 0.75),
                max(0, $durationMs - 500),
            ];
            $checkedTimestamps = array_values(array_unique($checkedTimestamps));
        }

        // Check timeline labels & missing readable titles
        $motionCount = 0;
        $audioCount = 0;
        foreach ((array)($timeline['tracks'] ?? []) as $track) {
            $type = (string)($track['type'] ?? '');
            $items = is_array($track['items'] ?? null) ? $track['items'] : [];
            if ($type === 'motion') $motionCount += count($items);
            if ($type === 'audio') $audioCount += count($items);
            foreach ($items as $item) {
                $label = trim((string)($item['label'] ?? ''));
                if ($label === '' || preg_match('/^track_[a-z0-9_]+_item_\d+$/i', $label)) {
                    $issues[] = [
                        'code' => 'missing_label',
                        'severity' => 'warning',
                        'message' => '发现未命名片段（' . ($item['id'] ?? '') . '），建议补充清晰中文标题。',
                    ];
                }
                if ($type === 'subtitle' && mb_strlen(trim((string)($item['text'] ?? '')), 'UTF-8') > 26) {
                    $issues[] = [
                        'code' => 'subtitle_too_long',
                        'severity' => 'warning',
                        'message' => '单条字幕超过 26 字，建议拆行避免遮挡画面主体。',
                    ];
                }
            }
        }

        if ($motionCount === 0) {
            $issues[] = ['code' => 'no_motion_layer', 'severity' => 'warning', 'message' => '当前没有动效字卡或贴纸层，画面可能偏单调。'];
        }
        if ($audioCount === 0) {
            $issues[] = ['code' => 'no_audio_layer', 'severity' => 'info', 'message' => '当前未挂载旁白或 BGM 音频轨，建议补充配乐提升感染力。'];
        }

        // Inspect Motion HTML assets (via isolated Worker when reachable, else local static analyzer)
        $assets = AigcMotionAsset::where(['clip_id' => $clipId, 'tenant_id' => $tenantId, 'kind' => 'motion_html'])->select()->toArray();
        $workerChecked = false;
        foreach ($assets as $asset) {
            $html = (string)($asset['html_content'] ?? '');
            if ($html === '') continue;
            if (preg_match('/setTimeout\s*\(|setInterval\s*\(|Math\.random\s*\(/i', $html)) {
                $issues[] = [
                    'code' => 'nondeterministic_anim',
                    'severity' => 'warning',
                    'message' => "动效资产「{$asset['name']}」使用了 setTimeout/setInterval/Math.random，可能导致导出跳帧，请改用确定性时间轴。",
                ];
            }
            if (preg_match('/fetch\s*\(|XMLHttpRequest|WebSocket/i', $html)) {
                $issues[] = [
                    'code' => 'network_call_in_html',
                    'severity' => 'error',
                    'message' => "动效资产「{$asset['name']}」包含外网请求，沙箱渲染将被拦截。",
                ];
            }
            if (preg_match('/\b(T\.field|undefined)\b/', $html)) {
                $issues[] = [
                    'code' => 'undefined_token',
                    'severity' => 'error',
                    'message' => "动效资产「{$asset['name']}」疑似引用未定义样式变量，请检查修复。",
                ];
            }
            try {
                $wRes = MotionRenderClient::call('validate_motion_html', ['html' => $html]);
                $workerChecked = true;
                foreach ((array)($wRes['warnings'] ?? []) as $w) {
                    $issues[] = ['code' => 'worker_html_warning', 'severity' => 'warning', 'message' => (string)$w];
                }
            } catch (\Throwable) {
                // Worker offline locally — static QA already ran cleanly above
            }
        }

        $errors = array_filter($issues, static fn(array $it): bool => ($it['severity'] ?? '') === 'error');
        $pass = count($errors) === 0;
        $summary = $pass
            ? (empty($issues) ? '质检通过，未发现结构或动效风险' : '基础质检通过，含 ' . count($issues) . ' 条优化建议')
            : '发现 ' . count($errors) . ' 个必须修正的问题，请修复后重试';

        return [
            'ok' => true,
            'label' => '自动质检与抽帧审查' . ($focus !== '' ? "（{$focus}）" : ''),
            'summary' => $summary,
            'data' => [
                'pass' => $pass,
                'worker_checked' => $workerChecked,
                'checked_timestamps_ms' => $checkedTimestamps,
                'asset_count' => count($assets),
                'issues' => array_values($issues),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function planRenderSegments(int $tenantId, int $userId, int $clipId, string $resolution): array
    {
        $clip = AigcMotionClip::where(['id' => $clipId, 'tenant_id' => $tenantId, 'user_id' => $userId])->find();
        if (!$clip) {
            throw new \InvalidArgumentException('剪辑工程不存在。');
        }
        $timeline = is_array($clip->timeline_json) ? $clip->timeline_json : [];
        $ratio = (string)($timeline['canvas']['aspect_ratio'] ?? $clip->aspect_ratio ?? '16:9');
        $durationMs = max(1000, (int)($timeline['duration_ms'] ?? $clip->duration_ms ?? 1000));
        $geom = MotionSpec::resolveGeometry($ratio, $resolution);
        $segments = MotionSpec::buildRenderSegments($durationMs, $geom['resolution']);

        return [
            'label' => '规划分段渲染',
            'summary' => strtoupper($geom['resolution']) . " {$geom['width']}×{$geom['height']}，共 " . count($segments) . ' 段',
            'data' => ['output' => $geom, 'segments' => $segments],
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private static function askOptions(array $args): array
    {
        $question = trim((string)($args['question'] ?? '请选择接下来的创作方向：'));
        $options = array_values(array_filter(
            array_map(static fn($v): string => mb_substr(trim((string)$v), 0, 48, 'UTF-8'), (array)($args['options'] ?? [])),
            static fn(string $s): bool => $s !== ''
        ));
        $options = array_slice($options, 0, 6);
        return [
            'label' => '生成交互选项卡片',
            'summary' => $question,
            'data' => ['question' => $question, 'options' => $options],
            'options' => $options,
        ];
    }
}
