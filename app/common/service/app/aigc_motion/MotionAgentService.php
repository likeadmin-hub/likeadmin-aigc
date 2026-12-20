<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_motion;

use app\common\model\app\aigc_motion\AigcMotionAsset;
use app\common\model\app\aigc_motion\AigcMotionClip;
use app\common\service\app\aigc_llm\AigcLlmService;

/**
 * Bounded multi-step tool-calling Agent service for aigc_motion.
 *
 * Calls the platform's real AigcLlmService (reusing model routing, sensitive-word review,
 * and billing). When no LLM market model is configured in a local dev environment, falls
 * back to a transparent deterministic planner executing the exact same real tool pipeline.
 */
final class MotionAgentService
{
    private const MAX_TOOL_STEPS = 10;
    /** Soft wall-clock budget (seconds) so SSE finishes comfortably before PHP-FPM's 100s SIGTERM. */
    private const MAX_RUNTIME_SEC = 55;

    /**
     * @param array<int, array{role: string, text: string}> $history
     * @param array<int, array<string, mixed>> $attachments
     * @param callable|null $onEvent Optional live SSE emitter: fn(string $event, array $data): void
     * @return array<string, mixed>
     */
    public static function chat(
        int $tenantId,
        int $userId,
        int $clipId,
        string $message,
        array $history = [],
        string $modelCode = '',
        array $attachments = [],
        ?callable $onEvent = null,
        int $maxRuntimeSec = self::MAX_RUNTIME_SEC,
        int $maxToolSteps = self::MAX_TOOL_STEPS,
        array $mediaOptions = []
    ): array {
        $emit = static function (string $event, array $data) use ($onEvent): void {
            if ($onEvent !== null) {
                $onEvent($event, $data);
            }
        };
        $message = trim($message);
        if ($message === '') {
            throw new \InvalidArgumentException('请输入指令内容。');
        }

        $clip = AigcMotionClip::where([
            'id' => $clipId,
            'tenant_id' => $tenantId,
            'user_id' => $userId,
        ])->find();
        if (!$clip) {
            throw new \InvalidArgumentException('剪辑工程不存在或无权访问。');
        }

        $started = microtime(true);
        $steps = [];
        $options = [];
        $latestClip = $clip->toArray();

        // Always read live timeline first so the Agent never edits blindly
        $emit('step_start', ['tool' => 'read_timeline', 'label' => '读取工程内容']);
        $readStep = MotionAgentToolExecutor::execute('read_timeline', [], $tenantId, $userId, $clipId);
        $formattedRead = self::formatStep('read_timeline', $readStep);
        $steps[] = $formattedRead;
        $emit('step_done', $formattedRead);

        $emit('step_start', ['tool' => 'list_skills', 'label' => '读取平台 Skill 清单']);
        $skillsStep = MotionAgentToolExecutor::execute('list_skills', [], $tenantId, $userId, $clipId);
        $formattedSkills = self::formatStep('list_skills', $skillsStep);
        $steps[] = $formattedSkills;
        $emit('step_done', $formattedSkills);

        // Auto-ingest attached reference media into project assets so right panel & timeline can use them
        $ingestedAssets = self::ingestAttachments($tenantId, $userId, $clipId, $attachments);
        if (!empty($ingestedAssets)) {
            $emit('note', ['text' => '已导入 ' . count($ingestedAssets) . ' 个参考素材到当前项目资产库。']);
            $emit('clip_updated', [
                'clip' => $latestClip,
                'assets_added' => $ingestedAssets,
            ]);
        }

        $mode = 'llm';
        $reply = '';
        $fallbackReason = '';
        $lastBrief = [];

        try {
            $systemPrompt = self::buildSystemPrompt($readStep['data'], $skillsStep['data'], $ingestedAssets);
            $transcript = self::formatHistory($history, $message, $attachments);
            $refImages = [];
            foreach ($attachments as $att) {
                $kind = (string)($att['kind'] ?? '');
                $url = trim((string)($att['url'] ?? ''));
                if ($kind === 'image' && $url !== '') {
                    $refImages[] = $url;
                }
            }
            $observations = [];

            for ($i = 0; $i < $maxToolSteps; $i++) {
                // Gracefully wrap up before caller's time budget (55s for FPM, 240s for background worker)
                if ($i > 0 && (microtime(true) - $started) >= $maxRuntimeSec) {
                    $emit('note', ['text' => '本轮已执行较多步骤，接近单轮响应时长上限，正在为你收尾并保存已完成内容。']);
                    $reply = '已完成当前阶段的工具执行与内容保存。你可以点击下方「继续补全剩余分镜与动效」，我会在现有时间轴上接着推进。';
                    $options = ['继续补全剩余分镜与动效', '质检当前时间轴'];
                    break;
                }
                $prompt = $transcript;
                if (!empty($observations)) {
                    $prompt .= "\n\n【已执行工具观察结果】\n" . json_encode($observations, JSON_UNESCAPED_UNICODE);
                    $prompt .= "\n请继续调用下一个工具，或输出最终 JSON 回复（{\"reply\":\"...\",\"options\":[...]}）。";
                }

                $llmParams = [
                    'content' => $prompt,
                    'system_prompt' => $systemPrompt,
                    'model_code' => $modelCode,
                    'source_app_code' => 'aigc_motion',
                ];
                if (!empty($refImages)) {
                    $llmParams['reference_images'] = $refImages;
                }
                $llmRes = AigcLlmService::generateText($tenantId, $userId, $llmParams);
                $rawText = trim((string)($llmRes['content'] ?? $llmRes['text'] ?? ''));
                $parsed = self::extractActionJson($rawText);

                if (!$parsed) {
                    // Never dump raw JSON/HTML tool calls into the user-visible chat bubble
                    if (self::looksLikeRawToolPayload($rawText)) {
                        if ($i < self::MAX_TOOL_STEPS - 1) {
                            $observations[] = [
                                'tool' => 'system_format_check',
                                'ok' => false,
                                'summary' => '上一步输出的 JSON 无法解析（请确保 HTML/CSS 中的换行使用 \\n 转义，不要输出未转义的换行或多余文字，也不要重复输出整段 HTML；请只返回一个合法的 JSON 对象）',
                                'data' => null,
                            ];
                            continue;
                        }
                        $reply = '动效方案生成时格式校验未通过，请重试一次或精简指令。';
                        break;
                    }
                    $reply = $rawText !== '' ? $rawText : '已完成分析。';
                    break;
                }

                if (!empty($parsed['tool']) && is_string($parsed['tool'])) {
                    $toolName = trim($parsed['tool']);
                    $toolArgs = is_array($parsed['args'] ?? null) ? $parsed['args'] : [];
                    if ($toolName === 'build_storyboard') {
                        if (!empty($mediaOptions['image_model_id'])) {
                            $toolArgs['image_model_id'] = (string)$mediaOptions['image_model_id'];
                        }
                        if (!empty($mediaOptions['voice_id'])) {
                            $toolArgs['voice_id'] = (string)$mediaOptions['voice_id'];
                        }
                    }
                    $note = trim((string)($parsed['note'] ?? ''));
                    if ($note !== '') {
                        $emit('note', ['text' => $note]);
                    }
                    $emit('step_start', ['tool' => $toolName, 'label' => "执行工具：{$toolName}"]);
                    $res = MotionAgentToolExecutor::execute($toolName, $toolArgs, $tenantId, $userId, $clipId, $emit);
                    $formatted = self::formatStep($toolName, $res);
                    $steps[] = $formatted;
                    $emit('step_done', $formatted);
                    if (!empty($res['brief']) && is_array($res['brief'])) {
                        $lastBrief = $res['brief'];
                        $emit('brief', ['brief' => $res['brief']]);
                    }
                    if (!empty($res['clip']) && is_array($res['clip'])) {
                        $latestClip = $res['clip'];
                        $emit('clip_updated', ['clip' => $latestClip]);
                    }
                    if (!empty($res['options']) && is_array($res['options'])) {
                        $options = $res['options'];
                    }
                    $observations[] = [
                        'tool' => $toolName,
                        'ok' => $res['ok'],
                        'summary' => $res['summary'],
                        'data' => $res['data'],
                    ];
                    if ($toolName === 'ask_options' && !empty($options)) {
                        $reply = (string)($parsed['reply'] ?? $res['summary']);
                        break;
                    }
                    continue;
                }

                $reply = trim((string)($parsed['reply'] ?? '已完成操作。'));
                if (!empty($parsed['options']) && is_array($parsed['options'])) {
                    $options = array_values(array_map('strval', $parsed['options']));
                }
                break;
            }
        } catch (\Throwable $e) {
            // Cleanly fall back to deterministic real-tool planner if LLM channel is unavailable locally
            $mode = 'fallback';
            $fallbackReason = $e->getMessage();
            $fb = self::runDeterministicFallback($message, $latestClip, $tenantId, $userId, $clipId);
            foreach ($fb['steps'] as $fbStep) {
                $emit('step_done', $fbStep);
            }
            $steps = array_merge($steps, $fb['steps']);
            $options = $fb['options'];
            $reply = $fb['reply'];
            $latestClip = $fb['clip'];
            $emit('clip_updated', ['clip' => $latestClip]);
        }

        // Safety net: guarantee attached video/image reference media is bound on the video track
        if (!empty($ingestedAssets)) {
            $boundClip = self::ensureAttachedMediaBound($tenantId, $userId, $clipId, $ingestedAssets);
            if ($boundClip !== null) {
                $latestClip = $boundClip;
                $emit('note', ['text' => '已自动将参考素材绑定到主视频轨，中央舞台可实时预览。']);
                $emit('clip_updated', ['clip' => $latestClip]);
            }
        }

        // Safety net: ensure clip always has visual SVG/HTML scenes & sequential subtitles (never a blank stage!)
        $autoPopulated = self::autoPopulateScenesIfMissing($tenantId, $userId, $clipId, $message, $lastBrief, $ingestedAssets);
        if ($autoPopulated !== null) {
            $latestClip = $autoPopulated['clip'];
            $emit('note', ['text' => $autoPopulated['note']]);
            $emit('clip_updated', [
                'clip' => $latestClip,
                'assets_added' => $autoPopulated['assets_added'],
            ]);
        }

        if ($reply === '') {
            $tl = is_array($latestClip['timeline_json'] ?? null) ? $latestClip['timeline_json'] : [];
            $counts = ['motion' => 0, 'subtitle' => 0, 'video' => 0, 'audio' => 0];
            foreach (($tl['tracks'] ?? []) as $t) {
                $tp = (string)($t['type'] ?? '');
                if (isset($counts[$tp])) {
                    $counts[$tp] += count($t['items'] ?? []);
                }
            }
            $durSec = round(((int)($tl['duration_ms'] ?? 0)) / 1000, 1);
            $finalReply = "已为你生成并保存当前时间轴（约 {$durSec} 秒）：动效 {$counts['motion']} 项、字幕 {$counts['subtitle']} 句、视频/视觉 {$counts['video']} 项、音频 {$counts['audio']} 项。可点击播放预览，或继续告诉我需要调整的文案与风格。";
        } else {
            $finalReply = $reply;
        }
        // Stream final reply progressively so the user sees immediate live output
        $chars = preg_split('//u', $finalReply, -1, PREG_SPLIT_NO_EMPTY) ?: [$finalReply];
        $chunkSize = 6;
        for ($idx = 0; $idx < count($chars); $idx += $chunkSize) {
            $emit('delta', ['text' => implode('', array_slice($chars, $idx, $chunkSize))]);
        }

        $result = [
            'mode' => $mode,
            'fallback_reason' => $fallbackReason,
            'reply' => $finalReply,
            'steps' => $steps,
            'options' => $options,
            'clip' => $latestClip,
            'total_elapsed_ms' => (int)round((microtime(true) - $started) * 1000),
        ];
        $emit('done', $result);
        return $result;
    }

    /**
     * Deterministic planner that still executes real tools (read_skill, update_timeline,
     * upsert_motion_asset, plan_render_segments, ask_options) when no LLM model is active.
     *
     * @param array<string, mixed> $clip
     * @return array{reply: string, steps: array<int, array<string, mixed>>, options: string[], clip: array<string, mixed>}
     */
    private static function runDeterministicFallback(
        string $message,
        array $clip,
        int $tenantId,
        int $userId,
        int $clipId
    ): array {
        $steps = [];
        $options = [];
        $timeline = is_array($clip['timeline_json'] ?? null)
            ? $clip['timeline_json']
            : MotionTimelineValidator::emptyTimeline('16:9', '1080p', 30);

        if (preg_match('/(示例|15秒|口播|宣传片)/u', $message)) {
            $skillRes = MotionAgentToolExecutor::execute('read_skill', ['code' => 'talking_head_card'], $tenantId, $userId, $clipId);
            $steps[] = self::formatStep('read_skill', $skillRes);

            $timeline['canvas']['aspect_ratio'] = '9:16';
            $timeline['tracks'] = [
                [
                    'id' => 'track_motion_1',
                    'type' => 'motion',
                    'name' => '动效字卡轨',
                    'z_index' => 30,
                    'muted' => false,
                    'items' => [[
                        'id' => 'motion_demo_1',
                        'label' => '片头字卡',
                        'start_ms' => 0,
                        'duration_ms' => 15000,
                        'src_in_ms' => 0,
                        'src_out_ms' => null,
                        'asset_id' => 0,
                        'volume' => 100,
                        'filter' => '',
                        'transform' => ['width_pct' => 100, 'x_pct' => 50, 'y_pct' => 50, 'rotation_deg' => 0],
                        'props' => ['kicker' => 'AI MOTION', 'title' => '精准可控的动效视频'],
                    ]],
                ],
                [
                    'id' => 'track_subtitle_1',
                    'type' => 'subtitle',
                    'name' => '字幕轨',
                    'z_index' => 20,
                    'muted' => false,
                    'items' => [
                        ['id' => 'sub_1', 'label' => '字幕1', 'start_ms' => 0, 'duration_ms' => 5000, 'text' => '为什么越来越多公司开始用动效视频？', 'font_size' => 48],
                        ['id' => 'sub_2', 'label' => '字幕2', 'start_ms' => 5000, 'duration_ms' => 6000, 'text' => '改字、改数据、换品牌色 100% 精准可控', 'font_size' => 48],
                        ['id' => 'sub_3', 'label' => '字幕3', 'start_ms' => 11000, 'duration_ms' => 4000, 'text' => '支持 1080P / 2K / 4K，最长 5 分钟', 'font_size' => 48],
                    ],
                ],
                [
                    'id' => 'track_video_1',
                    'type' => 'video',
                    'name' => '视频轨',
                    'z_index' => 10,
                    'muted' => false,
                    'items' => [
                        ['id' => 'vid_1', 'label' => '钩子_开场提问', 'start_ms' => 0, 'duration_ms' => 5000],
                        ['id' => 'vid_2', 'label' => '核心拆解', 'start_ms' => 5000, 'duration_ms' => 6000],
                        ['id' => 'vid_3', 'label' => '结论收尾', 'start_ms' => 11000, 'duration_ms' => 4000],
                    ],
                ],
                [
                    'id' => 'track_audio_1',
                    'type' => 'audio',
                    'name' => '音频轨',
                    'z_index' => 5,
                    'muted' => false,
                    'items' => [],
                ],
            ];
            $updateRes = MotionAgentToolExecutor::execute('update_timeline', ['timeline' => $timeline], $tenantId, $userId, $clipId);
            $steps[] = self::formatStep('update_timeline', $updateRes);
            if (!empty($updateRes['clip'])) {
                $clip = $updateRes['clip'];
            }
            $assetRes = MotionAgentToolExecutor::execute('upsert_motion_asset', [
                'name' => '竖屏口播片头字卡',
                'duration_ms' => 15000,
                'html_content' => '<section class="motion-card"><span>AI MOTION</span><h1>精准可控的动效视频</h1></section>',
                'editable_props' => ['kicker' => 'AI MOTION', 'title' => '精准可控的动效视频'],
            ], $tenantId, $userId, $clipId);
            $steps[] = self::formatStep('upsert_motion_asset', $assetRes);

            return [
                'reply' => '已通过真实工具链读取「口播字卡包装」Skill，并将时间轴更新为 15 秒竖屏 9:16 示例（3 段视频 + 3 段字幕 + 置顶动效字卡）。',
                'steps' => $steps,
                'options' => ['查看 4K 渲染分段', '切换回横屏 16:9', '再加一张片头字卡'],
                'clip' => $clip,
            ];
        }

        if (preg_match('/(竖屏|9:16)/u', $message)) {
            $timeline['canvas']['aspect_ratio'] = '9:16';
            $res = MotionAgentToolExecutor::execute('update_timeline', ['timeline' => $timeline], $tenantId, $userId, $clipId);
            $steps[] = self::formatStep('update_timeline', $res);
            if (!empty($res['clip'])) $clip = $res['clip'];
            return ['reply' => '已将画幅切换为 9:16 竖屏并保存时间轴。', 'steps' => $steps, 'options' => [], 'clip' => $clip];
        }

        if (preg_match('/(横屏|16:9)/u', $message)) {
            $timeline['canvas']['aspect_ratio'] = '16:9';
            $res = MotionAgentToolExecutor::execute('update_timeline', ['timeline' => $timeline], $tenantId, $userId, $clipId);
            $steps[] = self::formatStep('update_timeline', $res);
            if (!empty($res['clip'])) $clip = $res['clip'];
            return ['reply' => '已将画幅切换为 16:9 横屏并保存时间轴。', 'steps' => $steps, 'options' => [], 'clip' => $clip];
        }

        if (preg_match('/(字卡|标题)/u', $message)) {
            $skillRes = MotionAgentToolExecutor::execute('read_skill', ['code' => 'motion_core'], $tenantId, $userId, $clipId);
            $steps[] = self::formatStep('read_skill', $skillRes);
            $mt = &$timeline['tracks'][0];
            $start = (int)($timeline['duration_ms'] ?? 0);
            $newStart = min(MotionSpec::MAX_DURATION_MS - 4000, $start);
            $mt['items'][] = [
                'id' => 'motion_' . bin2hex(random_bytes(3)),
                'label' => '动效字卡',
                'start_ms' => max(0, $newStart),
                'duration_ms' => 4000,
                'src_in_ms' => 0,
                'src_out_ms' => null,
                'asset_id' => 0,
                'volume' => 100,
                'filter' => '',
                'transform' => ['width_pct' => 100, 'x_pct' => 50, 'y_pct' => 50, 'rotation_deg' => 0],
                'props' => ['kicker' => 'MOTION CARD', 'title' => '重点结论卡片'],
            ];
            unset($mt);
            $res = MotionAgentToolExecutor::execute('update_timeline', ['timeline' => $timeline], $tenantId, $userId, $clipId);
            $steps[] = self::formatStep('update_timeline', $res);
            if (!empty($res['clip'])) $clip = $res['clip'];
            return ['reply' => '已在时间轴追加一张 4 秒动效字卡，你可以点击片段在右侧「详情」直接修改文案。', 'steps' => $steps, 'options' => [], 'clip' => $clip];
        }

        if (preg_match('/(分段|4k|2k|1080|渲染)/iu', $message)) {
            $tier = preg_match('/4k/i', $message) ? '4k' : (preg_match('/2k/i', $message) ? '2k' : '1080p');
            $res = MotionAgentToolExecutor::execute('plan_render_segments', ['resolution' => $tier], $tenantId, $userId, $clipId);
            $steps[] = self::formatStep('plan_render_segments', $res);
            return [
                'reply' => '已完成分段渲染规划：' . $res['summary'] . '。',
                'steps' => $steps,
                'options' => [],
                'clip' => $clip,
            ];
        }

        $ask = MotionAgentToolExecutor::execute('ask_options', [
            'question' => '请选择你希望我执行的下一步操作：',
            'options' => ['生成 15 秒竖屏示例', '添加片头字卡', '切换横屏 16:9', '查看 4K 渲染分段'],
        ], $tenantId, $userId, $clipId);
        $steps[] = self::formatStep('ask_options', $ask);
        $options = $ask['options'] ?? [];

        return [
            'reply' => '当前时间轴已读取完毕。你可以直接告诉我画幅、时长和风格，或点击下方选项快速开始。',
            'steps' => $steps,
            'options' => $options,
            'clip' => $clip,
        ];
    }

    /**
     * @param mixed $timelineData
     * @param mixed $skillsData
     * @param array<int, array<string, mixed>> $ingestedAssets
     */
    private static function buildSystemPrompt($timelineData, $skillsData, array $ingestedAssets = []): string
    {
        $toolsJson = json_encode(MotionAgentToolExecutor::toolCatalog(), JSON_UNESCAPED_UNICODE);
        $skillsJson = json_encode($skillsData, JSON_UNESCAPED_UNICODE);
        $timelineJson = json_encode($timelineData, JSON_UNESCAPED_UNICODE);
        $mediaSection = '';
        if (!empty($ingestedAssets)) {
            $mediaJson = json_encode($ingestedAssets, JSON_UNESCAPED_UNICODE);
            $mediaSection = <<<MEDIA

【本次已导入的参考素材（必须使用！）】
{$mediaJson}
参考素材硬性规则：
- 若用户附带了 video 或 image 参考素材，**必须**将其 `src_url`（即上面的 `file_url`）与 `asset_id` 写入 `video` 轨作为主底片进行包装！
- 若用户附带了 audio 参考素材，**必须**将其写入 `audio` 轨。
- **严禁忽略参考素材，严禁擅自编造无关主题（例如无关科普/宇宙尺度），严禁一上来用 `ask_options` 反问引导用户！**
- 即使指令很简短（例如“生成视频”），也要直接围绕该参考素材完成一版完整包装（动效字卡 + 1~3 个动态贴纸 + 字幕 + 转场节奏），结束后再给微调 options。
MEDIA;
        }

        return <<<PROMPT
你是 LikeAdmin AIGC SaaS 的「艺术总监 & Motion 动效导演 Agent」。
你的目标：用户只需给一句创意，你就要产出**声情并茂、有节奏、有贴纸与动画动效**的视频方案（绝不要干巴巴的静态 PPT 字卡）。
支持 1080P / 2K / 4K 导出，画幅 16:9 / 9:16 / 1:1，最长 5 分钟（300,000 ms）。
{$mediaSection}
可用工具（每次仅输出一个合法的纯 JSON 对象，字符串内的换行必须转义为 \\n）：
{$toolsJson}

调用工具格式：{"tool":"工具名","note":"一句话自然中文说明你正在思考/做什么（像艺术总监一样推进）","args":{...}}
最终回复格式：{"reply":"简明中文总结：画幅、时长、分镜节奏、已挂载的贴纸/配乐/旁白","options":["可选快捷按钮1","可选快捷按钮2"]}

推荐导演流程（V2 参数化工业流水线 — 严禁手写任何 HTML/CSS/JS 代码！）：
1. 调用 `emit_brief` 向用户输出简明《创意简报》（定位、视觉风格、分镜节奏、完整旁白文案）。
2. **直接调用 `build_storyboard`** 一次性构建完整的多模态分镜成片！
   - **严禁千篇一律套用同一个 4 镜模板！**必须先判断用户题材，按以下 6 类叙事结构差异化编排（分镜数 3~7 镜灵活调整）：
     1) **历史/演变/科普历程**（如程序员历史、品牌发展）：选 `ink_minimal` 或 `vox_collage`；结构示例：`hero_hook(layout=centered_poster)` → `timeline_arc`（4 个年代节点）→ `split_compare`（过去 vs 现在）→ `quote_card`（时代金句）→ `outro_cta`。
     2) **科技产品/新品发布/AI 工具**：选 `tech_dark` 或 `cinematic_neon`；结构示例：`hero_hook(layout=kinetic_typo)` → `big_stat`（核心性能/提效数字）→ `gallery_grid`（3 大卖点卡）→ `data_chart`（跑分/对比柱折图）→ `outro_cta`。
     3) **美食种草/探店教程**：选 `warm_food`；结构示例：`hero_hook(layout=media_left)` → `flow_steps`（3 步做法）→ `collage_story(layout=polaroid_right)` → `outro_cta`。
     4) **商业财经/深度盘点/行业趋势**：选 `editorial_light` 或 `magazine_bold`；结构示例：`hero_hook(layout=kinetic_typo)` → `data_chart` → `big_stat` → `gallery_grid` → `quote_card`。
     5) **观点表达/情感故事/干货金句**：选 `ink_minimal` 或 `cinematic_neon`；结构示例：`quote_card` 开场 → `collage_story(layout=media_left)` → `split_compare` → `hero_hook(layout=centered_poster)` 收尾。
     6) **攻略清单/避坑指南**：选 `magazine_bold` 或 `vox_collage`；结构示例：`hero_hook(layout=centered_poster)` → `gallery_grid` → `flow_steps` → `split_compare` → `outro_cta`。
   - **7 套主题**：`warm_food` / `vox_collage` / `editorial_light` / `tech_dark` / `cinematic_neon`（暗夜霓虹影院）/ `magazine_bold`（潮牌杂志撞色）/ `ink_minimal`（东方极简人文）。
   - **10 套内置 GSAP/SVG 动态场景组件**：
     * `hero_hook` / `collage_story`：支持 4 种版式 `props.layout`：`centered_poster`（居中海报大字）/ `kinetic_typo`（杂志大字报+背景水印字）/ `media_left`（左全幅实景圆角图+右大标题）/ `polaroid_right`（左文+右拍立得手绘箭头）。禁止连续两镜使用相同 layout！
     * `timeline_arc`：`props: {"kicker":"演进历程","title":"...","milestones":[{"year":"1950s","title":"...","desc":"..."}, ...]}`（3~4 节点水平时间线+渐进虚线脊柱）
     * `big_stat`：`props: {"kicker":"关键数据","stat":"10x","unit":"效率提升","title":"...","bullets":["...","...","..."]}`（超大数字圆环+要点胶囊）
     * `quote_card`：`props: {"kicker":"核心观点","quote":"...","author":"..."}`（大引号+左侧强调色竖条金句页）
     * `gallery_grid`：`props: {"kicker":"精选盘点","title":"...","cards":[{"tag":"亮点 01","title":"...","desc":"..."}, ...]}`（3 列交错入场亮点卡）
     * `flow_steps`：`props: {"kicker":"步骤拆解","title":"...","steps":[{"title":"...","desc":"..."}, ...]}`（01→02→03 弯曲渐进连线）
     * `data_chart`：`props: {"kicker":"数据对比","title":"...","unit":"%","bars":[{"label":"A","value":68}, ...]}`（柱状生长+趋势折线）
     * `split_compare`：`props: {"kicker":"对比拆解","title":"...","left_title":"...","right_title":"...","left_points":["..."],"right_points":["..."]}`
     * `outro_cta`：`props: {"kicker":"下期见","title":"...","subtitle":"..."}` + 可选 `visual_prompt`
   - 每个 beat 必须写自然口语化的 `voiceover`（系统会自动合成真实配音并按真实时长切分字幕）；贴纸可按需在 `beat.sticker` 指定（或省略/写 `"none"`，不要每镜都堆贴纸）。
   - 每个 beat 可按画面需要设置 `props.bg_mode`：`auto` / `clean` / `photo_blur` / `photo_full`。
3. 若用户要求修改字幕的字体（黑体 `sans`/宋体 `serif`/圆体 `rounded`/楷体 `calligraphy`/等宽 `mono`）、字号、颜色、背景、描边或某句文案，直接调用 **`style_subtitles`** 实时生效。
4. 用简洁中文输出最终汇总与下一步微调建议（options）。

严禁再调用 `upsert_motion_asset` 手写 HTML/CSS！一切画面与动画全部通过 `build_storyboard` 参数化驱动。

当前平台可用 Skill 摘要：
{$skillsJson}

当前剪辑时间轴快照：
{$timelineJson}

规则：
1. 严禁输出任何原始 JSON/HTML 到最终 reply 中。
2. 禁止超过 300000ms，禁止省略或答非所问。
3. 严禁输出任何密钥或执行宿主机 shell 命令。
PROMPT;
    }

    /**
     * Persist user-attached reference media into la_aigc_motion_asset so the right
     * panel, stage preview, and render worker can all address them by asset_id + file_url.
     *
     * @param array<int, array<string, mixed>> $attachments
     * @return array<int, array<string, mixed>>
     */
    private static function ingestAttachments(int $tenantId, int $userId, int $clipId, array $attachments): array
    {
        $saved = [];
        foreach ($attachments as $att) {
            if (!is_array($att)) {
                continue;
            }
            $url = trim((string)($att['url'] ?? ''));
            if ($url === '') {
                continue;
            }
            $kind = strtolower(trim((string)($att['kind'] ?? 'file')));
            if (!in_array($kind, ['video', 'image', 'audio', 'file'], true)) {
                $kind = 'file';
            }
            $name = mb_substr(trim((string)($att['name'] ?? '参考素材')), 0, 128, 'UTF-8');
            $durationMs = max(0, (int)($att['duration_ms'] ?? 0));

            $existing = AigcMotionAsset::where([
                'clip_id' => $clipId,
                'tenant_id' => $tenantId,
                'file_url' => $url,
            ])->find();
            if ($existing) {
                $saved[] = [
                    'asset_id' => (int)$existing->id,
                    'kind' => (string)$existing->kind,
                    'name' => (string)$existing->name,
                    'file_url' => (string)$existing->file_url,
                ];
                continue;
            }

            $asset = AigcMotionAsset::create([
                'clip_id' => $clipId,
                'tenant_id' => $tenantId,
                'user_id' => $userId,
                'kind' => $kind,
                'name' => $name !== '' ? $name : '参考素材',
                'file_url' => mb_substr($url, 0, 500, 'UTF-8'),
                'duration_ms' => $durationMs,
                'meta_json' => ['source' => 'chat_attachment'],
                'status' => 1,
            ]);
            $saved[] = [
                'asset_id' => (int)$asset->id,
                'kind' => $kind,
                'name' => $name !== '' ? $name : '参考素材',
                'file_url' => $url,
            ];
        }
        return $saved;
    }

    /**
     * Guarantee attached video/image reference assets are actually present on the video track
     * with a valid src_url so the stage preview plays them instead of a blank placeholder pill.
     *
     * @param array<int, array<string, mixed>> $ingestedAssets
     * @return array<string, mixed>|null Updated clip array if modified, null otherwise.
     */
    private static function ensureAttachedMediaBound(int $tenantId, int $userId, int $clipId, array $ingestedAssets): ?array
    {
        $visual = null;
        foreach ($ingestedAssets as $a) {
            if (in_array((string)($a['kind'] ?? ''), ['video', 'image'], true) && !empty($a['file_url'])) {
                $visual = $a;
                break;
            }
        }
        if ($visual === null) {
            return null;
        }

        $clip = AigcMotionClip::where([
            'id' => $clipId,
            'tenant_id' => $tenantId,
            'user_id' => $userId,
        ])->find();
        if (!$clip) {
            return null;
        }
        $timeline = is_array($clip->timeline_json) ? $clip->timeline_json : [];
        if (empty($timeline['tracks']) || !is_array($timeline['tracks'])) {
            return null;
        }

        $videoTrackIdx = null;
        $hasBoundUrl = false;
        foreach ($timeline['tracks'] as $idx => $track) {
            if (($track['type'] ?? '') === 'video') {
                $videoTrackIdx = $idx;
                foreach (($track['items'] ?? []) as $it) {
                    if (!empty($it['src_url'])) {
                        $hasBoundUrl = true;
                        break 2;
                    }
                }
            }
        }
        if ($hasBoundUrl) {
            return null;
        }

        $totalDur = max(15000, (int)($timeline['duration_ms'] ?? 15000));
        if ($videoTrackIdx !== null) {
            if (!empty($timeline['tracks'][$videoTrackIdx]['items'])) {
                $timeline['tracks'][$videoTrackIdx]['items'][0]['src_url'] = (string)$visual['file_url'];
                $timeline['tracks'][$videoTrackIdx]['items'][0]['asset_id'] = (int)$visual['asset_id'];
                if (empty($timeline['tracks'][$videoTrackIdx]['items'][0]['label'])) {
                    $timeline['tracks'][$videoTrackIdx]['items'][0]['label'] = (string)$visual['name'];
                }
            } else {
                $timeline['tracks'][$videoTrackIdx]['items'][] = [
                    'id' => 'ref_media_' . (int)$visual['asset_id'],
                    'label' => (string)$visual['name'],
                    'start_ms' => 0,
                    'duration_ms' => min($totalDur, MotionSpec::MAX_DURATION_MS),
                    'asset_id' => (int)$visual['asset_id'],
                    'src_url' => (string)$visual['file_url'],
                ];
            }
        } else {
            $timeline['tracks'][] = [
                'id' => 'track_video_ref',
                'type' => 'video',
                'name' => '视频轨',
                'muted' => false,
                'items' => [[
                    'id' => 'ref_media_' . (int)$visual['asset_id'],
                    'label' => (string)$visual['name'],
                    'start_ms' => 0,
                    'duration_ms' => min($totalDur, MotionSpec::MAX_DURATION_MS),
                    'asset_id' => (int)$visual['asset_id'],
                    'src_url' => (string)$visual['file_url'],
                ]],
            ];
        }

        $validated = MotionTimelineValidator::validateAndNormalize($timeline);
        $clip->timeline_json = $validated;
        $clip->duration_ms = (int)$validated['duration_ms'];
        $clip->revision = (int)$clip->revision + 1;
        $clip->save();
        return $clip->toArray();
    }

    /**
     * Guarantee every completed Agent turn leaves a visually rich stage (full-resolution
     * SVG/HTML scenes + sequential subtitles) even if the LLM stopped early or skipped tools.
     *
     * @param array<string, mixed> $brief
     * @param array<int, array<string, mixed>> $ingestedAssets
     * @return array{clip: array<string, mixed>, assets_added: array<int, array<string, mixed>>, note: string}|null
     */
    private static function autoPopulateScenesIfMissing(
        int $tenantId,
        int $userId,
        int $clipId,
        string $prompt,
        array $brief,
        array $ingestedAssets
    ): ?array {
        $clip = AigcMotionClip::where([
            'id' => $clipId,
            'tenant_id' => $tenantId,
            'user_id' => $userId,
        ])->find();
        if (!$clip) {
            return null;
        }
        $timeline = is_array($clip->timeline_json) ? $clip->timeline_json : [];
        if (empty($timeline['tracks']) || !is_array($timeline['tracks'])) {
            return null;
        }

        $w = max(320, (int)($timeline['canvas']['width'] ?? 1920));
        $h = max(180, (int)($timeline['canvas']['height'] ?? 1080));
        $existingHtmlAssets = AigcMotionAsset::where([
            'clip_id' => $clipId,
            'tenant_id' => $tenantId,
            'kind' => 'motion_html',
        ])->order('id', 'asc')->select()->toArray();
        $hasMotionHtmlAsset = !empty($existingHtmlAssets);
        $boundAssetIds = [];
        $hasV2Scene = false;
        foreach ($timeline['tracks'] as $tr) {
            if (!in_array((string)($tr['type'] ?? ''), ['motion', 'video'], true)) {
                continue;
            }
            foreach (($tr['items'] ?? []) as $it) {
                if (!empty($it['props']['v2_scene']) || !empty($it['props']['template_slug'])) {
                    $hasV2Scene = true;
                }
                $aid = (int)($it['asset_id'] ?? 0);
                if ($aid > 0) {
                    $boundAssetIds[$aid] = true;
                }
            }
        }
        if ($hasV2Scene) {
            return null;
        }
        $orphanHtmlAssets = array_values(array_filter(
            $existingHtmlAssets,
            static fn($a) => !isset($boundAssetIds[(int)$a['id']])
        ));
        $hasRefVisual = false;
        foreach ($ingestedAssets as $a) {
            if (in_array((string)($a['kind'] ?? ''), ['video', 'image'], true) && !empty($a['file_url'])) {
                $hasRefVisual = true;
                break;
            }
        }

        $subTrackIdx = null;
        $motionTrackIdx = null;
        $videoTrackIdx = null;
        $audioDur = 0;
        $audioText = '';
        foreach ($timeline['tracks'] as $idx => $t) {
            $type = (string)($t['type'] ?? '');
            if ($type === 'subtitle') {
                $subTrackIdx = $idx;
            } elseif ($type === 'motion') {
                $motionTrackIdx = $idx;
            } elseif ($type === 'video') {
                $videoTrackIdx = $idx;
            } elseif ($type === 'audio') {
                foreach (($t['items'] ?? []) as $ait) {
                    $end = (int)($ait['start_ms'] ?? 0) + (int)($ait['duration_ms'] ?? 0);
                    $audioDur = max($audioDur, $end);
                    $lbl = (string)($ait['label'] ?? '');
                    if ($audioText === '' && mb_strpos($lbl, '旁白') !== false) {
                        $audioText = trim(preg_replace('/^旁白[：:]\s*/u', '', $lbl) ?? '');
                    }
                }
            }
        }

        $needSubs = ($subTrackIdx === null || empty($timeline['tracks'][$subTrackIdx]['items']));
        $needBindOrphans = (!empty($orphanHtmlAssets) && empty($boundAssetIds));
        $needScenes = (!$hasMotionHtmlAsset && !$hasRefVisual);
        if (!$needSubs && !$needBindOrphans && !$needScenes) {
            return null;
        }

        $modified = false;
        $assetsAdded = [];
        $notes = [];
        $totalDur = max(15000, min(MotionSpec::MAX_DURATION_MS, max((int)($timeline['duration_ms'] ?? 0), $audioDur)));

        // 0. Bind any orphan motion_html assets created by the LLM onto the video track so they render!
        if ($needBindOrphans) {
            $segDur = max(3000, (int)floor($totalDur / count($orphanHtmlAssets)));
            $boundItems = [];
            foreach ($orphanHtmlAssets as $idx => $oa) {
                $sStart = $idx * $segDur;
                $sDur = ($idx === count($orphanHtmlAssets) - 1) ? max(3000, $totalDur - $sStart) : $segDur;
                $boundItems[] = [
                    'id' => 'bound_scene_' . (int)$oa['id'],
                    'label' => (string)($oa['name'] ?? '动态场景'),
                    'start_ms' => $sStart,
                    'duration_ms' => min($sDur, MotionSpec::MAX_DURATION_MS - $sStart),
                    'asset_id' => (int)$oa['id'],
                ];
            }
            if ($videoTrackIdx !== null) {
                $timeline['tracks'][$videoTrackIdx]['items'] = array_merge(
                    $boundItems,
                    $timeline['tracks'][$videoTrackIdx]['items']
                );
            } else {
                $timeline['tracks'][] = [
                    'id' => 'track_video_auto',
                    'type' => 'video',
                    'name' => '视频轨',
                    'muted' => false,
                    'items' => $boundItems,
                ];
            }
            $modified = true;
            $notes[] = '已自动将 ' . count($boundItems) . ' 套已生成的 SVG/HTML 动态场景绑定到主视频轨';
        }

        // 1. Auto-slice sequential subtitles if subtitle track is empty
        $voScript = trim((string)($brief['voiceover'] ?? ''));
        if ($voScript === '') {
            $voScript = $audioText !== '' ? $audioText : $prompt;
        }
        $voClean = trim(preg_replace('/（[^）]{0,20}）|\([^)]{0,20}\)|【[^】]{0,20}】/u', '', $voScript) ?? $voScript);
        $sentences = preg_split('/[。！？!?…\n]+/u', $voClean, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $sentences = array_values(array_filter(array_map('trim', $sentences), static fn($s) => mb_strlen($s, 'UTF-8') >= 2));
        if (empty($sentences)) {
            $sentences = [mb_substr($prompt, 0, 28, 'UTF-8')];
        }
        $sentences = array_slice($sentences, 0, 8);

        if ($needSubs && !empty($sentences)) {
            $sliceDur = max(2000, (int)floor($totalDur / count($sentences)));
            $subItems = [];
            foreach ($sentences as $i => $line) {
                $sStart = $i * $sliceDur;
                $sDur = ($i === count($sentences) - 1) ? max(2000, $totalDur - $sStart) : $sliceDur;
                if ($sStart >= MotionSpec::MAX_DURATION_MS) {
                    break;
                }
                $sDur = min($sDur, MotionSpec::MAX_DURATION_MS - $sStart);
                $txt = mb_substr($line, 0, 60, 'UTF-8');
                $subItems[] = [
                    'id' => "auto_sub_{$i}",
                    'label' => $txt,
                    'text' => $txt,
                    'start_ms' => $sStart,
                    'duration_ms' => $sDur,
                    'font_size' => 48,
                ];
            }
            if ($subTrackIdx !== null) {
                $timeline['tracks'][$subTrackIdx]['items'] = $subItems;
            } else {
                $timeline['tracks'][] = [
                    'id' => 'track_subtitle_auto',
                    'type' => 'subtitle',
                    'name' => '字幕轨',
                    'muted' => false,
                    'items' => $subItems,
                ];
            }
            $modified = true;
            $notes[] = '已自动补齐 ' . count($subItems) . ' 句顺序字幕';
        }

        // 2. Auto-generate full-resolution animated SVG/HTML backdrop scenes if none exist
        if ($needScenes) {
            $topic = mb_substr(trim((string)($brief['title'] ?? $prompt)), 0, 20, 'UTF-8');
            $scenePalettes = [
                ['bg1' => '#1e1b4b', 'bg2' => '#090b14', 'accent' => '#38bdf8', 'accent2' => '#a78bfa'],
                ['bg1' => '#3b0764', 'bg2' => '#0c0a16', 'accent' => '#f472b6', 'accent2' => '#fbbf24'],
                ['bg1' => '#064e3b', 'bg2' => '#071110', 'accent' => '#34d399', 'accent2' => '#38bdf8'],
            ];
            $sceneCount = 3;
            $existingMotion = ($motionTrackIdx !== null) ? ($timeline['tracks'][$motionTrackIdx]['items'] ?? []) : [];
            $existingTitles = [];
            foreach ($existingMotion as $em) {
                $lbl = trim((string)($em['label'] ?? ''));
                if ($lbl !== '') {
                    $existingTitles[] = $lbl;
                }
            }
            $sceneTitles = !empty($existingTitles)
                ? array_slice($existingTitles, 0, $sceneCount)
                : [$topic . ' · 开场', $topic . ' · 核心亮点', $topic . ' · 结尾落版'];
            if (count($sceneTitles) < $sceneCount) {
                for ($k = count($sceneTitles); $k < $sceneCount; $k++) {
                    $sceneTitles[] = $topic . ' · 场景 ' . ($k + 1);
                }
            }
            $segDur = max(3000, (int)floor($totalDur / count($sceneTitles)));
            $newBgMotionItems = [];
            foreach ($sceneTitles as $idx => $title) {
                $pal = $scenePalettes[$idx % count($scenePalettes)];
                $safeTitle = htmlspecialchars(mb_substr($title, 0, 24, 'UTF-8'), ENT_QUOTES, 'UTF-8');
                $safeKicker = htmlspecialchars('SCENE 0' . ($idx + 1), ENT_QUOTES, 'UTF-8');
                $safeSub = htmlspecialchars(mb_substr($sentences[$idx] ?? $prompt, 0, 32, 'UTF-8'), ENT_QUOTES, 'UTF-8');
                $cx = (int)round($w * 0.62);
                $cy = (int)round($h * 0.48);
                $rx1 = (int)round(min($w, $h) * 0.34);
                $ry1 = (int)round(min($w, $h) * 0.16);
                $r2 = (int)round(min($w, $h) * 0.22);
                $leftPad = (int)round($w * 0.06);
                $topPad = (int)round($h * 0.14);
                $tSize = max(44, (int)round($w * 0.042));
                $kSize = max(18, (int)round($w * 0.013));
                $sSize = max(22, (int)round($w * 0.017));

                $html = "<!doctype html><html><head><meta charset=\"utf-8\"><style>"
                    . "html,body{margin:0;padding:0;width:{$w}px;height:{$h}px;overflow:hidden;background:radial-gradient(circle at 60% 48%,{$pal['bg1']} 0%,{$pal['bg2']} 70%,#05060b 100%);font-family:system-ui,-apple-system,sans-serif;color:#fff;}"
                    . ".orb{transform-origin:{$cx}px {$cy}px;animation:spin 22s linear infinite;}"
                    . ".orb2{transform-origin:{$cx}px {$cy}px;animation:pulse 3.2s ease-in-out infinite alternate;}"
                    . "@keyframes spin{to{transform:rotate(360deg);}}"
                    . "@keyframes pulse{from{transform:scale(.9);opacity:.55}to{transform:scale(1.08);opacity:1}}"
                    . ".hud{position:absolute;left:{$leftPad}px;top:{$topPad}px;max-width:52%;}"
                    . ".k{font-size:{$kSize}px;letter-spacing:.26em;color:{$pal['accent']};font-weight:700;margin-bottom:14px;}"
                    . ".t{font-size:{$tSize}px;font-weight:800;line-height:1.15;letter-spacing:-.02em;}"
                    . ".s{font-size:{$sSize}px;color:rgba(255,255,255,.72);margin-top:18px;line-height:1.4;}"
                    . "</style></head><body>"
                    . "<svg width=\"{$w}\" height=\"{$h}\" viewBox=\"0 0 {$w} {$h}\">"
                    . "<defs><radialGradient id=\"g{$idx}\"><stop offset=\"0%\" stop-color=\"{$pal['accent']}\" stop-opacity=\".7\"/><stop offset=\"65%\" stop-color=\"{$pal['accent2']}\" stop-opacity=\".18\"/><stop offset=\"100%\" stop-color=\"#000\" stop-opacity=\"0\"/></radialGradient></defs>"
                    . "<circle cx=\"{$cx}\" cy=\"{$cy}\" r=\"" . ($r2 * 2) . "\" fill=\"url(#g{$idx})\" class=\"orb2\"/>"
                    . "<g class=\"orb\" fill=\"none\" stroke-linecap=\"round\">"
                    . "<ellipse cx=\"{$cx}\" cy=\"{$cy}\" rx=\"{$rx1}\" ry=\"{$ry1}\" stroke=\"{$pal['accent']}\" stroke-width=\"4\" stroke-dasharray=\"18 16\" opacity=\".75\"/>"
                    . "<ellipse cx=\"{$cx}\" cy=\"{$cy}\" rx=\"{$r2}\" ry=\"{$r2}\" stroke=\"{$pal['accent2']}\" stroke-width=\"3\" stroke-dasharray=\"10 18\" opacity=\".55\"/>"
                    . "</g>"
                    . "<circle cx=\"{$cx}\" cy=\"{$cy}\" r=\"22\" fill=\"{$pal['accent']}\" class=\"orb2\"/>"
                    . "</svg>"
                    . "<div class=\"hud\"><div class=\"k\">{$safeKicker}</div><div class=\"t\">{$safeTitle}</div><div class=\"s\">{$safeSub}</div></div>"
                    . "</body></html>";

                $sStart = $idx * $segDur;
                $sDur = ($idx === count($sceneTitles) - 1) ? max(3000, $totalDur - $sStart) : $segDur;
                $asset = AigcMotionAsset::create([
                    'clip_id' => $clipId,
                    'tenant_id' => $tenantId,
                    'user_id' => $userId,
                    'kind' => 'motion_html',
                    'name' => $title,
                    'html_content' => $html,
                    'duration_ms' => $sDur,
                    'meta_json' => ['source' => 'auto_scene'],
                    'status' => 1,
                ]);
                $assetsAdded[] = [
                    'asset_id' => (int)$asset->id,
                    'kind' => 'motion_html',
                    'name' => $title,
                ];
                $newBgMotionItems[] = [
                    'id' => 'auto_scene_' . (int)$asset->id,
                    'label' => $title,
                    'start_ms' => $sStart,
                    'duration_ms' => $sDur,
                    'asset_id' => (int)$asset->id,
                    'animation' => 'fade_in_scale',
                ];
            }

            if ($motionTrackIdx !== null) {
                // Keep existing sticker overlays on top; prepend the full-resolution scene backdrops
                $timeline['tracks'][$motionTrackIdx]['items'] = array_merge(
                    $newBgMotionItems,
                    $timeline['tracks'][$motionTrackIdx]['items']
                );
            } else {
                $timeline['tracks'][] = [
                    'id' => 'track_motion_auto',
                    'type' => 'motion',
                    'name' => '动效字卡轨',
                    'muted' => false,
                    'items' => $newBgMotionItems,
                ];
            }
            $modified = true;
            $notes[] = '已自动生成 ' . count($assetsAdded) . ' 套全画幅 SVG/HTML 动态场景';
        }

        if (!$modified) {
            return null;
        }

        $validated = MotionTimelineValidator::validateAndNormalize($timeline);
        $clip->timeline_json = $validated;
        $clip->duration_ms = (int)$validated['duration_ms'];
        $clip->revision = (int)$clip->revision + 1;
        $clip->save();

        return [
            'clip' => $clip->toArray(),
            'assets_added' => $assetsAdded,
            'note' => implode('，', $notes) . '。',
        ];
    }

    /**
     * @param array<int, array{role: string, text: string}> $history
     * @param array<int, array<string, mixed>> $attachments
     */
    private static function formatHistory(array $history, string $message, array $attachments = []): string
    {
        $lines = [];
        foreach (array_slice($history, -8) as $turn) {
            $role = ($turn['role'] ?? 'user') === 'assistant' ? '助手' : '用户';
            $text = trim((string)($turn['text'] ?? ''));
            if ($text !== '') {
                $lines[] = "{$role}：{$text}";
            }
        }
        $lines[] = "用户：{$message}";
        if (!empty($attachments)) {
            $attLines = [];
            foreach ($attachments as $att) {
                $name = (string)($att['name'] ?? '素材');
                $kind = (string)($att['kind'] ?? 'file');
                $url = (string)($att['url'] ?? '');
                $attLines[] = "- [{$kind}] {$name}" . ($url !== '' ? " ({$url})" : '');
            }
            $lines[] = "参考素材：\n" . implode("\n", $attLines);
        }
        return implode("\n", $lines);
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function extractActionJson(string $text): ?array
    {
        $trimmed = trim($text);
        if (preg_match('/```(?:json)?\s*(\{.*\})\s*```/is', $trimmed, $m)) {
            $trimmed = trim($m[1]);
        }

        // First try direct parse
        $decoded = self::tryDecodeAction($trimmed);
        if ($decoded !== null) {
            return $decoded;
        }

        // Extract outermost JSON object if prose surrounds it
        $start = strpos($trimmed, '{');
        $end = strrpos($trimmed, '}');
        if ($start !== false && $end !== false && $end > $start) {
            $slice = substr($trimmed, $start, $end - $start + 1);
            $decoded = self::tryDecodeAction($slice);
            if ($decoded !== null) {
                return $decoded;
            }
            // Repair literal control chars (common when LLMs embed multiline HTML inside JSON strings)
            $repaired = self::escapeControlCharsInJsonStrings($slice);
            $decoded = self::tryDecodeAction($repaired);
            if ($decoded !== null) {
                return $decoded;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function tryDecodeAction(string $json): ?array
    {
        $decoded = json_decode($json, true, 512, JSON_INVALID_UTF8_IGNORE);
        if (is_array($decoded) && (isset($decoded['tool']) || isset($decoded['reply']))) {
            return $decoded;
        }
        return null;
    }

    /**
     * Escape raw newline/tab characters inside double-quoted JSON string literals.
     */
    private static function escapeControlCharsInJsonStrings(string $json): string
    {
        $out = '';
        $inString = false;
        $escaped = false;
        $len = strlen($json);
        for ($i = 0; $i < $len; $i++) {
            $ch = $json[$i];
            if ($escaped) {
                $out .= $ch;
                $escaped = false;
                continue;
            }
            if ($ch === '\\') {
                $out .= $ch;
                $escaped = true;
                continue;
            }
            if ($ch === '"') {
                $inString = !$inString;
                $out .= $ch;
                continue;
            }
            if ($inString) {
                if ($ch === "\n") {
                    $out .= '\\n';
                    continue;
                }
                if ($ch === "\r") {
                    continue;
                }
                if ($ch === "\t") {
                    $out .= '\\t';
                    continue;
                }
            }
            $out .= $ch;
        }
        return $out;
    }

    private static function looksLikeRawToolPayload(string $text): bool
    {
        return (bool)preg_match('/"tool"\s*:\s*"|<!DOCTYPE\s+html|<html\b|<style\b|<script\b/i', $text);
    }

    /**
     * @param array<string, mixed> $res
     * @return array<string, mixed>
     */
    private static function formatStep(string $tool, array $res): array
    {
        return [
            'tool' => $tool,
            'label' => (string)($res['label'] ?? $tool),
            'summary' => (string)($res['summary'] ?? ''),
            'ok' => (bool)($res['ok'] ?? false),
            'elapsed_ms' => (int)($res['elapsed_ms'] ?? 0),
        ];
    }
}
