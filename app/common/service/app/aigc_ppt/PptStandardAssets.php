<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

use app\common\model\ai\AiConsumptionLog;
use app\common\service\ai\AiTaskJobService;
use app\common\service\app\AppAccessService;
use app\common\service\power\MarketImageModelRuntimeService;
use InvalidArgumentException;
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
        $settings = $options['auto_images'] ?? [];
        $model = (string)($settings['model'] ?? '');
        $assets = $options['standard_run']['assets'] ?? [];
        $remaining = (int)($settings['limit'] ?? 0) - count($assets);
        if ($model === '' || $remaining < 1) return;

        $profile = PptStandardLayouts::find((string)($slide['layout_id'] ?? ''));
        $slots = $profile['assets'] ?? [];
        $named = array_column($slots, null, 'id');
        $figures = array_column($slide['figures'] ?? [], null, 'id');
        $primary = 'p'.$page;
        $attempt = (int)$project['attempt'];
        foreach (PptFigures::plan([$page => $slide], false) as $job) {
            if ($remaining < 1) break;
            $figure = $job['figure'];
            $key = $figure === '' ? $primary : $primary.'-'.$figure;
            // Older projects may already have reserved their first named figure under the primary key.
            if (isset($assets[$key]) || ($assets[$primary]['figure'] ?? null) === $figure) continue;
            $slot = $figure === '' ? ($slots[0] ?? []) : ($named[$figure] ?? []);
            $target = (string)($slot['aspect_ratio'] ?? '');
            $ratio = in_array($target, $settings['ratios'] ?? [], true) ? $target : '';
            $assets[$key] = [
                'page' => $page,
                'figure' => $figure,
                'slot' => $slot['id'] ?? ($figure ?: 'main-image'),
                'prompt' => PptStandardVisuals::marketPrompt($project, $options, $slide, $job['prompt'], $slot, $figures[$figure] ?? []),
                'model' => $model,
                'ratio' => $ratio,
                'status' => 'pending',
                'image_id' => 0,
                'reserved_at' => 0,
                'attempt' => $attempt,
            ];
            self::enqueue((int)$project['id'], $attempt, $key);
            $remaining--;
        }
        $options['standard_run']['assets'] = $assets;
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

    /** Report only safe slot identifiers and terminal states to the studio. */
    public static function pageStatuses(array $options): array
    {
        $pages = [];
        foreach ($options['standard_run']['assets'] ?? [] as $asset) {
            $pages[(int)$asset['page']][] = [
                'id' => $asset['slot'] ?? (($asset['figure'] ?? '') ?: 'main-image'),
                'status' => $asset['status'],
            ];
        }
        return $pages;
    }

    /** Save completed slot state, retaining the original market request only for failed slots. */
    public static function finish(array &$options, array &$slides): void
    {
        foreach ($options['standard_run']['assets'] ?? [] as $asset) {
            $page = (int)$asset['page'];
            if (!isset($slides[$page])) continue;
            $slot = $asset['slot'] ?? ($asset['figure'] ?: 'main-image');
            $slide = &$slides[$page];
            $statuses = array_column($slide['asset_slots'] ?? [], null, 'id');
            $statuses[$slot] = ['id'=>$slot, 'status'=>$asset['status']];
            $slide['asset_slots'] = array_values($statuses);
            $fingerprint = $asset['status'] === 'failed' ? self::slotFingerprint($slide, $slot) : '';
            if ($fingerprint !== '') {
                $options['standard_failed_assets'][$page][$slot] = [
                    'fingerprint'=>$fingerprint,
                    'prompt'=>$asset['prompt'],
                    'model'=>$asset['model'],
                    'ratio'=>$asset['ratio'] ?? '',
                    // Never lose the original receipt if a billing hold prevented a new reservation.
                    'image_id'=>(int)($asset['image_id'] ?: ($asset['retry_of'] ?? 0)),
                ];
            } else {
                unset($options['standard_failed_assets'][$page][$slot]);
            }
            unset($slide);
        }
    }

    /** Display eligibility without exposing receipt identifiers or request metadata. */
    public static function markRetryable(array $project, array $options, array &$slides): void
    {
        foreach ($options['standard_failed_assets'] ?? [] as $page => $failures) {
            if (!isset($slides[$page]['asset_slots'])) continue;
            foreach ($slides[$page]['asset_slots'] as &$slot) {
                $failure = $failures[$slot['id']] ?? [];
                if ($slot['status'] === 'failed' && self::matchesFailure($slides[$page], $slot['id'], $failure)
                    && self::retryMode($project, (int)$failure['image_id']) !== '') {
                    $slot['retryable'] = true;
                }
            }
            unset($slot);
        }
    }

    /** Queue one user-requested retry under the same project lock as all other slot writes. */
    public static function retrySlot(array $project, array &$options, array $slides, int $page, string $slot): void
    {
        $slide = $slides[$page] ?? [];
        $status = array_column($slide['asset_slots'] ?? [], 'status', 'id');
        $failure = $options['standard_failed_assets'][$page][$slot] ?? [];
        if (($status[$slot] ?? '') !== 'failed' || !self::matchesFailure($slide, $slot, $failure)) {
            throw new InvalidArgumentException('当前配图槽位无法重试');
        }
        $prior = (int)$failure['image_id'];
        $mode = self::retryMode($project, $prior);
        if ($mode === '') throw new InvalidArgumentException('原配图账单尚未确认，暂不能重试');
        $ratio = $failure['ratio'];
        if ($mode === 'submit') {
            $models = array_column(PptCover::models((int)$project['tenant_id']), null, 'id');
            $model = $models[$failure['model']] ?? [];
            if (!$model) throw new InvalidArgumentException('原配图商品当前不可用');
            if (!in_array($ratio, $model['ratio_options'] ?? [], true)) $ratio = '';
        }
        $attempt = (int)$project['attempt'] + 1;
        $figure = $slot === 'main-image' ? '' : $slot;
        $key = 'p'.$page.($figure === '' ? '' : '-'.$figure);
        $options['standard_run'] = [
            'retry_asset'=>true,
            'previous_phase'=>$project['phase'],
            'assets'=>[$key=>[
                'page'=>$page, 'slot'=>$slot, 'figure'=>$figure, 'model'=>$failure['model'], 'ratio'=>$ratio,
                'prompt'=>$failure['prompt'], 'attempt'=>$attempt, 'status'=>'pending',
                'image_id'=>$mode === 'recover' ? $prior : 0, 'reserved_at'=>time(), 'retry_of'=>$prior,
            ]],
        ];
        self::enqueue((int)$project['id'], $attempt, $key);
    }

    private static function matchesFailure(array $slide, string $slot, array $failure): bool
    {
        return !empty($failure['fingerprint']) && isset($failure['image_id'], $failure['model'], $failure['ratio'], $failure['prompt'])
            && self::slotFingerprint($slide, $slot) === $failure['fingerprint'];
    }

    private static function slotFingerprint(array $slide, string $slot): string
    {
        foreach (PptFigures::plan([$slide], false) as $job) {
            if (($job['figure'] ?: 'main-image') !== $slot) continue;
            $figure = array_column($slide['figures'] ?? [], null, 'id')[$slot] ?? [];
            return hash('sha256', json_encode([
                $slide['layout_id'] ?? '', $slide['title'] ?? '', $slide['subtitle'] ?? '', $job['prompt'],
                $figure['heading'] ?? '', $figure['text'] ?? '',
            ], JSON_THROW_ON_ERROR));
        }
        return '';
    }

    private static function retryMode(array $project, int $consumption, bool $lock = false): string
    {
        // A slot never submits until its reservation has been stored under the project lock.
        if (!$consumption) return 'submit';
        $query = self::receiptQuery($consumption, (int)$project['tenant_id'], (int)$project['user_id']);
        if ($lock) $query->lock(true);
        $receipt = $query->field('run_status,billing_status,error_code,upstream_task_id,upstream_request_id,response_summary')->find();
        if (!$receipt) return '';
        if ($receipt['run_status'] === 'success' && $receipt['billing_status'] === 'settled') {
            return !empty($receipt['response_summary']['images'][0]['image_uri']) ? 'recover' : '';
        }
        if ($receipt['billing_status'] !== 'refunded' || !in_array($receipt['run_status'], ['failed', 'canceled', 'cancelled'], true)) return '';
        // The market can reopen these apparent failures if the provider accepted the request.
        if ((!empty($receipt['upstream_task_id']) || !empty($receipt['upstream_request_id']))
            && in_array($receipt['error_code'], ['submit_failed', 'short_drama_image_failed'], true)) return '';
        return 'submit';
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
            'image_ratio' => $asset['ratio'] ?? '',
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
                        [$project, , $asset] = $state;
                        if ($asset['image_id']) return (int)$asset['image_id'];
                        if (isset($asset['retry_of']) && self::retryMode($project, $asset['retry_of'], true) !== 'submit') {
                            throw new InvalidArgumentException('原配图账单状态已变化');
                        }
                        return $reserve();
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
        return (string)self::receiptQuery($consumption, $tenant, $user)->value('run_status');
    }

    private static function receiptQuery(int $consumption, int $tenant, int $user)
    {
        return AiConsumptionLog::where([
            'id' => $consumption,
            'tenant_id' => $tenant,
            'user_id' => $user,
            'app_code' => PptStudio::CODE,
            'action_code' => self::ACTION,
        ]);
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
            $updated = false;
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
                    if (empty($target['asset'])) {
                        $target['asset'] = $receipt;
                        $target['asset_key'] = bin2hex(random_bytes(12));
                        $updated = true;
                    }
                    $attached = true;
                }
                unset($target);
            }
            $options['standard_run']['assets'][$key]['status'] = $attached ? 'success' : 'failed';
            PptWorkflow::put($id, $options);
            if ($updated) {
                Db::name(PptStudio::TABLE)->where(['id' => $id, 'attempt' => $attempt])->update([
                    'slides' => json_encode($slides, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'update_time' => time(),
                ]);
            }
            return true;
        });
    }
}
