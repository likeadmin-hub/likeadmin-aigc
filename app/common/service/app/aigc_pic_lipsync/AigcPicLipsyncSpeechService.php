<?php

namespace app\common\service\app\aigc_pic_lipsync;

use app\common\model\ai\AiAppTask;
use app\common\model\ai\AiConsumptionLog;
use app\common\model\app\aigc_pic_lipsync\AigcPicLipsyncTask;
use app\common\service\app\aigc_digital_human\AigcDigitalHumanService;
use app\common\service\app\aigc_digital_human\XhadminAigcDigitalHumanProvider;
use app\common\service\app\aigc_music\AigcMusicAssetService;
use app\common\service\AudioDurationService;
use app\common\service\power\MarketPicLipsyncAppRuntimeService;
use app\common\service\SubmitLockService;
use think\facade\Db;

/** Advances the speech stage before the picture lip-sync job can submit a video. */
final class AigcPicLipsyncSpeechService
{
    private const SUBMIT_TIMEOUT = 180;
    private const SPEECH_TIMEOUT = 1800;

    public static function advance(AiConsumptionLog $consumption, AiAppTask $appTask): void
    {
        $id = (int)$consumption['id'];
        $tenantId = (int)$consumption['tenant_id'];
        $userId = (int)$consumption['user_id'];
        if ($appTask['business_table'] !== 'aigc_pic_lipsync_task' || $appTask['app_code'] !== AigcPicLipsyncService::APP_CODE) {
            return;
        }
        $lock = SubmitLockService::tryAcquire('pic_lipsync_speech_' . $id, $tenantId, $userId);
        if (!$lock) {
            return;
        }
        try {
            $current = AiConsumptionLog::findOrEmpty($id);
            if (!self::active($current)) {
                return;
            }
            $task = AigcPicLipsyncTask::where([
                'id' => (int)$appTask['business_id'],
                'consumption_id' => $id,
                'tenant_id' => $tenantId,
                'user_id' => $userId,
                'delete_time' => 0,
            ])->findOrEmpty();
            if ($task->isEmpty()) {
                MarketPicLipsyncAppRuntimeService::fail($id, '图片数字人任务已不可用', 'speech_task_missing');
                return;
            }
            self::continueSpeech($current, $task, $tenantId, $userId);
        } finally {
            SubmitLockService::release($lock);
        }
    }

    private static function continueSpeech(AiConsumptionLog $consumption, AigcPicLipsyncTask $task, int $tenantId, int $userId): void
    {
        $id = (int)$consumption['id'];
        $speech = $consumption['response_summary']['speech'] ?? [];
        $stage = (string)($speech['stage'] ?? '');
        if (in_array($stage, ['speech_submitting', 'video_submitting'], true)) {
            // A worker may have stopped after sending a paid request. Never resubmit on an unknown receipt.
            if (time() - (int)($speech['submit_started_at'] ?? 0) >= self::SUBMIT_TIMEOUT) {
                MarketPicLipsyncAppRuntimeService::fail($id, '生成提交超时，请重试', 'submit_timeout');
            }
            return;
        }
        if (time() - (int)$task->getData('create_time') >= self::SPEECH_TIMEOUT) {
            MarketPicLipsyncAppRuntimeService::fail($id, '口播音频合成超时，请重试', 'speech_timeout');
            return;
        }

        $snapshot = $task['request_snapshot'];
        try {
            $request = AigcDigitalHumanService::clonedVoiceTtsRequest(
                $tenantId, $userId, (int)$snapshot['voice_id'], (string)$snapshot['content'], 'pic-lipsync-speech-' . $consumption['consume_no']
            );
        } catch (\Exception $e) {
            MarketPicLipsyncAppRuntimeService::fail($id, '所选克隆音色暂时无法合成，请检查音色状态后重试', 'speech_unavailable');
            return;
        }

        $provider = new XhadminAigcDigitalHumanProvider();
        if ($stage === '') {
            if (!self::transition($id, '', ['stage' => 'speech_submitting', 'submit_started_at' => time()])) {
                return;
            }
            try {
                $submitted = $provider->submitTts($request);
            } catch (\Throwable $e) {
                MarketPicLipsyncAppRuntimeService::fail($id, '口播音频提交失败，请重试', 'speech_submit_failed');
                return;
            }
            self::transition($id, 'speech_submitting', ['stage' => 'speech_running', 'task_id' => $submitted['task_id']]);
            return;
        }

        try {
            $result = $provider->fetchTtsResult((string)$speech['task_id'], $request);
        } catch (\Exception $e) {
            // Keep the already submitted synthesis task for the next poll.
            return;
        }
        if ($result['pending']) {
            return;
        }
        if (empty($result['success']) || empty($result['audio_url'])) {
            MarketPicLipsyncAppRuntimeService::fail($id, '口播音频合成失败，请重新创作', 'speech_failed');
            return;
        }
        try {
            $stored = AigcMusicAssetService::persistGeneratedAudio($result['audio_url'], $tenantId, $userId);
            $duration = (float)($stored['duration'] ?? 0);
            $audioUrl = (string)($stored['url'] ?? '');
            if ($duration <= 0 && $audioUrl !== '') {
                $duration = AudioDurationService::detect($audioUrl, $tenantId, $stored);
            }
            if (empty($stored['stored']) || $audioUrl === '' || !is_finite($duration) || $duration <= 0) {
                throw new \RuntimeException('口播音频存储或时长检测失败');
            }
        } catch (\Throwable $e) {
            MarketPicLipsyncAppRuntimeService::fail($id, '口播音频无法保存或读取，请重新创作', 'speech_asset_failed');
            return;
        }

        $snapshot['audio_url'] = $audioUrl;
        $snapshot['upstream_mode'] = 'audio';
        $snapshot['synthesized_audio_seconds'] = $duration;
        $speech = array_replace($speech, [
            'stage' => 'video_submitting',
            'submit_started_at' => time(),
            'audio' => array_intersect_key($stored, array_flip(['uri', 'storage_scope', 'storage_engine', 'storage_domain'])),
        ]);
        if (!self::transition($id, 'speech_running', $speech, $task, $snapshot)) {
            return;
        }
        MarketPicLipsyncAppRuntimeService::submit($id, array_replace($snapshot, ['mode' => 'audio']));
    }

    private static function transition(int $id, string $from, array $speech, ?AigcPicLipsyncTask $task = null, array $snapshot = []): bool
    {
        return Db::transaction(function () use ($id, $from, $speech, $task, $snapshot) {
            $current = AiConsumptionLog::where('id', $id)->lock(true)->findOrEmpty();
            if (!self::active($current)) {
                return false;
            }
            $response = $current['response_summary'] ?? [];
            if (($response['speech']['stage'] ?? '') !== $from) {
                return false;
            }
            $response['speech'] = $speech;
            $changes = ['response_summary' => $response, 'update_time' => time()];
            if ($task !== null) {
                $summary = $current['request_summary'];
                $summary['upstream_mode'] = $snapshot['upstream_mode'];
                $summary['synthesized_audio_seconds'] = $snapshot['synthesized_audio_seconds'];
                $changes['request_summary'] = $summary;
                $task->save(['request_snapshot' => $snapshot, 'update_time' => time()]);
            }
            $current->save($changes);
            return true;
        });
    }

    private static function active(AiConsumptionLog $consumption): bool
    {
        return !$consumption->isEmpty()
            && $consumption['run_status'] === 'reserved'
            && $consumption['billing_status'] === 'reserved'
            && empty($consumption['upstream_task_id'])
            && !empty($consumption['request_summary']['synthesize_voice']);
    }
}
