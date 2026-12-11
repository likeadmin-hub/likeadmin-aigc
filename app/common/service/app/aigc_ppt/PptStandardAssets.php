<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

use app\common\model\ai\AiConsumptionLog;
use app\common\service\ai\AiTaskJobService;
use app\common\service\app\AppAccessService;
use app\common\service\power\MarketImageModelRuntimeService;
use think\facade\Db;
use think\facade\Log;

final class PptStandardAssets
{
    public const JOB_KIND = 'slide_asset';
    private const ACTION = 'ppt_slide_image';
    private const WAIT_SECONDS = 900;

    /** Called while saving a finished page under its project row lock. */
    public static function queue(array $project, array &$options, int $page, array $slide): void
    {
        $model = (string)($options['auto_images']['model'] ?? '');
        $job = PptFigures::plan([$page => $slide], false)[0] ?? null;
        if ($model === '' || $job === null) return;

        // Use the first authored visual on each page within the existing deck allowance.
        $key = 'p'.$page;
        if (isset($options['standard_run']['assets'][$key])) return;
        $attempt = (int)$project['attempt'];
        $options['standard_run']['assets'][$key] = [
            'page' => $page,
            'figure' => $job['figure'],
            'prompt' => PptStandardVisuals::marketPrompt($project, $options, $slide, $job['prompt']),
            'model' => $model,
            'status' => 'pending',
            'image_id' => 0,
            'reserved_at' => 0,
            'attempt' => $attempt,
        ];
        self::enqueue((int)$project['id'], $attempt, $key);
    }

    /** Resume the same asset requests and billing receipts after an explicit retry. */
    public static function resume(array $project, array &$options, int $newAttempt): void
    {
        foreach ($options['standard_run']['assets'] ?? [] as $key => $asset) {
            if ($asset['status'] === 'pending') self::enqueue((int)$project['id'], $newAttempt, $key);
        }
    }

    public static function pending(array $options): bool
    {
        foreach ($options['standard_run']['assets'] ?? [] as $asset) {
            if ($asset['status'] === 'pending') return true;
        }
        return false;
    }

    public static function progress(array $options): ?array
    {
        $assets = $options['standard_run']['assets'] ?? [];
        if (!$assets) return null;
        return [
            'done' => count(array_filter($assets, static fn(array $asset): bool => $asset['status'] !== 'pending')),
            'total' => count($assets),
            'failed' => count(array_filter($assets, static fn(array $asset): bool => $asset['status'] === 'failed')),
        ];
    }

    public static function run(array $payload): bool
    {
        $id = (int)($payload['id'] ?? 0);
        $attempt = (int)($payload['attempt'] ?? 0);
        $key = (string)($payload['slot'] ?? '');
        $state = self::state($id, $attempt, $key);
        if ($state === null) return true;
        [$project, , $asset] = $state;

        $tenant = (int)$project['tenant_id'];
        $user = (int)$project['user_id'];
        $consumption = (int)$asset['image_id'];
        $runStatus = $consumption ? self::receiptStatus($consumption, $tenant, $user) : '';
        $maySubmit = $project['status'] !== 'failed';
        if ($maySubmit && (!$consumption || $runStatus === 'reserved')) {
            $maySubmit = !AppAccessService::assertTenantCanUse($tenant, PptStudio::CODE, $user);
        }

        if (!$maySubmit && !$consumption) {
            // A retry can resume the uncharged slot after a text generation failure.
            return $project['status'] === 'failed' || self::complete($id, $attempt, $key, []);
        }
        if ($consumption && $runStatus === '') return self::complete($id, $attempt, $key, []);
        if (!$maySubmit) return self::reconcileAccepted($id, $attempt, $key, $asset, $tenant, $user, $runStatus);

        $image = array_replace($project, [
            'cover' => '{}',
            'image_id' => $consumption,
            'image_model' => $asset['model'],
            'image_brief' => $asset['prompt'],
            'attempt' => $asset['attempt'],
            'image_slot' => 'standard-'.$key,
        ]);
        try {
            // Use the original market receipt on every poll. The callback
            // reserves and checkpoints in the same transaction as the slot lock.
            $receipt = PptCover::resolve(
                $image,
                static function (array $values) use ($id, $attempt, $key): void {
                    if (!empty($values['image_id'])) self::recordReservation($id, $attempt, $key, (int)$values['image_id']);
                },
                self::ACTION,
                static function (callable $reserve) use ($id, $attempt, $key): int {
                    return Db::transaction(static function () use ($id, $attempt, $key, $reserve): int {
                        $state = self::state($id, $attempt, $key, true);
                        if ($state === null || $state[0]['status'] === 'failed') return 0;
                        return (int)$state[2]['image_id'] ?: $reserve();
                    });
                }
            );
        } catch (\Exception $error) {
            Log::warning('PPT Standard image slot '.$id.':'.$key.' failed: '.$error::class);
            $current = self::state($id, $attempt, $key);
            $receiptId = (int)($current[2]['image_id'] ?? 0);
            if ($receiptId && !self::expired($current[2]) && in_array(self::receiptStatus($receiptId, $tenant, $user), [
                'reserved', 'submitting', 'running', 'retrying_submit', 'pending_confirmation',
            ], true)) return false;
            return self::complete($id, $attempt, $key, []);
        }
        if ($receipt !== null) return self::complete($id, $attempt, $key, $receipt);

        $current = self::state($id, $attempt, $key);
        if ($current === null || ($current[0]['status'] === 'failed' && empty($current[2]['image_id']))) return true;
        return self::expired($current[2]) ? self::complete($id, $attempt, $key, []) : false;
    }

    private static function enqueue(int $id, int $attempt, string $slot): void
    {
        AiTaskJobService::enqueue(PptStudio::JOB, 0, 0, [
            'kind' => self::JOB_KIND,
            'id' => $id,
            'attempt' => $attempt,
            'slot' => $slot,
        ], 1, false, PptStudio::JOB.":asset:$id:$attempt:$slot");
    }

    /** All slot writes use the same project row lock as page completion. */
    private static function state(int $id, int $attempt, string $key, bool $lock = false): ?array
    {
        $query = Db::name(PptStudio::TABLE)->where([
            'id' => $id,
            'attempt' => $attempt,
            'stage' => 'render',
            'delete_time' => 0,
        ])->whereIn('status', ['pending', 'running', 'failed']);
        if ($lock) $query->lock(true);
        $project = $query->find();
        if (!$project) return null;
        $options = PptWorkflow::get($id);
        $asset = $options['standard_run']['assets'][$key] ?? null;
        return ($asset['status'] ?? '') === 'pending' ? [$project, $options, $asset] : null;
    }

    private static function recordReservation(int $id, int $attempt, string $key, int $consumption): void
    {
        $state = self::state($id, $attempt, $key, true);
        if ($state === null) throw new \RuntimeException('PPT image slot changed before reservation could be saved');
        $options = $state[1];
        $options['standard_run']['assets'][$key]['image_id'] = $consumption;
        $options['standard_run']['assets'][$key]['reserved_at'] = time();
        PptWorkflow::put($id, $options);
    }

    private static function receiptStatus(int $consumption, int $tenant, int $user): string
    {
        return (string)AiConsumptionLog::where([
            'id' => $consumption,
            'tenant_id' => $tenant,
            'user_id' => $user,
            'app_code' => PptStudio::CODE,
            'action_code' => self::ACTION,
        ])->value('run_status');
    }

    private static function reconcileAccepted(
        int $id, int $attempt, string $key, array $asset, int $tenant, int $user, string $runStatus
    ): bool
    {
        $consumption = (int)$asset['image_id'];
        if ($runStatus === 'reserved') {
            try {
                MarketImageModelRuntimeService::cancel($consumption);
            } catch (\Exception) {
                // A submission already claimed by the market remains billable.
            }
            $runStatus = self::receiptStatus($consumption, $tenant, $user);
            if ($runStatus === 'reserved') return false;
        }
        $result = MarketImageModelRuntimeService::refresh($consumption);
        $image = $result['images'][0] ?? [];
        if (($result['status'] ?? '') === 'success' && !empty($image['image_uri'])) {
            $receipt = [
                'uri' => (string)$image['image_uri'],
                'storage_scope' => (string)($image['storage_scope'] ?? ''),
                'storage_engine' => (string)($image['storage_engine'] ?? ''),
                'storage_domain' => (string)($image['storage_domain'] ?? ''),
            ];
            return self::complete($id, $attempt, $key, $receipt);
        }
        $finished = in_array($result['status'] ?? '', ['success', 'failed', 'canceled', 'cancelled'], true);
        return $finished || self::expired($asset) ? self::complete($id, $attempt, $key, []) : false;
    }

    private static function expired(array $asset): bool
    {
        return !empty($asset['reserved_at']) && time() - (int)$asset['reserved_at'] >= self::WAIT_SECONDS;
    }

    private static function complete(int $id, int $attempt, string $key, array $receipt): bool
    {
        return Db::transaction(static function () use ($id, $attempt, $key, $receipt): bool {
            $state = self::state($id, $attempt, $key, true);
            if ($state === null) return true;
            [$project, $options, $asset] = $state;
            $slides = json_decode((string)$project['slides'], true) ?: [];
            $page = (int)$asset['page'];
            $attached = false;
            if ($receipt && isset($slides[$page])) {
                $target = &$slides[$page];
                if ($asset['figure'] !== '') {
                    $index = array_search($asset['figure'], array_column($target['figures'] ?? [], 'id'), true);
                    if ($index === false) {
                        unset($target);
                    } else {
                        $target = &$slides[$page]['figures'][$index];
                    }
                }
                if (isset($target)) {
                    $target['asset'] = $receipt;
                    $target['asset_key'] = bin2hex(random_bytes(12));
                    $attached = true;
                }
                unset($target);
            }
            $options['standard_run']['assets'][$key]['status'] = $attached ? 'success' : 'failed';
            PptWorkflow::put($id, $options);
            if ($attached) {
                Db::name(PptStudio::TABLE)->where(['id' => $id, 'attempt' => $attempt])->update([
                    'slides' => json_encode($slides, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'update_time' => time(),
                ]);
            }
            return true;
        });
    }
}
