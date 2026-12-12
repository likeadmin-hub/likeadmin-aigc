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

final class PptSlideAssets
{
    public const JOB_KIND = 'slide_asset';
    private const ACTION = 'ppt_slide_image';
    private const WAIT_SECONDS = 900;

    private static function smart(array $options): bool
    {
        return ($options['page_format'] ?? '') === PptSmartHtml::FORMAT;
    }

    private static function runKey(array $options): string
    {
        return self::smart($options) ? 'smart_run' : 'standard_run';
    }

    private static function failureKey(array $options): string
    {
        return self::smart($options) ? 'smart_failed_assets' : 'standard_failed_assets';
    }

    /** Submit the first actual image slot per accepted Smart page, in page order. */
    public static function queueSmart(array $project, array &$options, array $slides, int $start): void
    {
        $settings = $options['auto_images'] ?? [];
        $model = (string)($settings['model'] ?? '');
        $assets = $options['smart_run']['assets'] ?? [];
        $remaining = (int)($settings['limit'] ?? 0) - count($assets);
        if ($model === '' || $remaining < 1) return;

        $pages = array_flip(array_column($assets, 'page'));
        $counts = self::smartFigureCounts($slides);
        $attempt = (int)$project['attempt'];
        foreach (array_slice($slides, $start, null, true) as $page => $slide) {
            if ($remaining < 1) break;
            if (isset($pages[$page]) || !isset($slide['html'])) continue;
            foreach ($slide['figures'] ?? [] as $figure) {
                $slot = $figure['id'];
                if (($counts[$slot] ?? 0) !== 1 || !empty($figure['asset']) || empty($figure['brief'])) continue;
                $key = 'p'.$page.'-'.$slot;
                $target = (string)($figure['ratio'] ?? '');
                $ratio = in_array($target, $settings['ratios'] ?? [], true) ? $target : '';
                $assets[$key] = [
                    'page' => $page, 'slot' => $slot, 'figure' => $slot, 'model' => $model, 'ratio' => $ratio,
                    'prompt' => PptStandardVisuals::marketPrompt($project, $options, $slide, $figure['brief'],
                        ['aspect_ratio'=>$target, 'role'=>($slide['slide_type'] ?? '') === 'title' ? 'cover' : 'illustration'], $figure),
                    'fingerprint' => self::smartSlotFingerprint($slide, $slot),
                    'status' => 'pending', 'image_id' => 0, 'reserved_at' => 0, 'attempt' => $attempt,
                ];
                self::enqueue((int)$project['id'], $attempt, $key, true);
                $remaining--;
                break;
            }
        }
        if ($assets) $options['smart_run']['assets'] = $assets;
    }

    /** Schedule only reviewed, usable visual briefs while committing the layout plan. */
    public static function queuePlanned(array $project, array &$options, array $outline, array $profiles): void
    {
        if (empty($options['auto_images']['model'])) return;
        foreach ($profiles as $page => $profile) {
            if (empty($profile['assets']) || !isset($outline[$page])) continue;
            $slide = PptStandardVisuals::plannedSlide($outline[$page], $profile);
            if ($slide) self::queueSlide($project, $options, $page, $slide, $profile['id']);
        }
    }

    /** Called while saving a finished page under its project row lock. */
    public static function queue(array $project, array &$options, int $page, array $slide): void
    {
        // A page already planned for images only uses its original slots, even
        // if its validated content falls back to a different layout.
        foreach ($options['standard_run']['assets'] ?? [] as $asset) {
            if ((int)$asset['page'] === $page && isset($asset['layout_id'])) return;
        }
        self::queueSlide($project, $options, $page, $slide);
    }

    private static function queueSlide(array $project, array &$options, int $page, array $slide, string $plannedLayout = ''): void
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
            $target = (string)($slot['aspect_ratio'] ?? $figures[$figure]['ratio'] ?? '');
            if ($target !== '') $slot['aspect_ratio'] = $target;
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
            if ($plannedLayout !== '') $assets[$key]['layout_id'] = $plannedLayout;
            self::enqueue((int)$project['id'], $attempt, $key);
            $remaining--;
        }
        $options['standard_run']['assets'] = $assets;
    }

    /** Join a validated page with any earlier image results under the project lock. */
    public static function bindPage(array &$options, int $page, array &$slide): void
    {
        if (empty($options['standard_run']['assets'])) return;
        foreach ($options['standard_run']['assets'] as &$asset) {
            if ((int)$asset['page'] !== $page || !isset($asset['layout_id']) || $asset['status'] === 'skipped') continue;
            if (!self::matchesPage($slide, $asset)) {
                if ($asset['status'] === 'pending' && !empty($asset['image_id'])) {
                    $asset['skip_on_completion'] = true;
                } else {
                    self::skip($asset);
                }
                continue;
            }
            if ($asset['status'] !== 'ready') continue;
            self::attach($slide, $asset, $asset['receipt']);
            $asset['status'] = 'success';
            unset($asset['receipt']);
        }
        unset($asset);
    }

    /** Resume the same asset requests and billing receipts after an explicit retry. */
    public static function resume(array $project, array &$options, int $newAttempt): void
    {
        foreach ($options[self::runKey($options)]['assets'] ?? [] as $key => $asset) {
            if ($asset['status'] === 'pending') self::enqueue((int)$project['id'], $newAttempt, $key, self::smart($options));
        }
    }

    public static function pending(array $options): bool
    {
        foreach ($options[self::runKey($options)]['assets'] ?? [] as $asset) {
            if (in_array($asset['status'], ['pending', 'ready'], true)) return true;
        }
        return false;
    }

    public static function progress(array $options): ?array
    {
        $assets = array_filter($options[self::runKey($options)]['assets'] ?? [], self::visibleAsset(...));
        if (!$assets) return null;
        return [
            'done' => count(array_filter($assets, static fn(array $asset): bool => in_array($asset['status'], ['success', 'failed'], true))),
            'total' => count($assets),
            'failed' => count(array_filter($assets, static fn(array $asset): bool => $asset['status'] === 'failed')),
        ];
    }

    /** Report only safe slot identifiers and terminal states to the studio. */
    public static function pageStatuses(array $options): array
    {
        $pages = [];
        foreach ($options[self::runKey($options)]['assets'] ?? [] as $asset) {
            if (!self::visibleAsset($asset)) continue;
            $pages[(int)$asset['page']][] = [
                'id' => $asset['slot'] ?? (($asset['figure'] ?? '') ?: 'main-image'),
                'status' => $asset['status'] === 'ready' ? 'pending' : $asset['status'],
            ];
        }
        return $pages;
    }

    /** Save completed slot state, retaining the original market request only for failed slots. */
    public static function finish(array &$options, array &$slides): void
    {
        $smart = self::smart($options);
        $failureKey = self::failureKey($options);
        foreach ($options[self::runKey($options)]['assets'] ?? [] as $asset) {
            $page = (int)$asset['page'];
            if (!isset($slides[$page]) || !self::visibleAsset($asset)) continue;
            $slot = $asset['slot'] ?? ($asset['figure'] ?: 'main-image');
            $slide = &$slides[$page];
            if ($smart && !self::matchesPage($slide, $asset)) {
                unset($options[$failureKey][$page][$slot], $slide);
                continue;
            }
            $statuses = array_column($slide['asset_slots'] ?? [], null, 'id');
            $statuses[$slot] = ['id'=>$slot, 'status'=>$asset['status']];
            $slide['asset_slots'] = array_values($statuses);
            $fingerprint = $asset['status'] !== 'failed' ? '' : ($smart
                ? self::smartSlotFingerprint($slide, $slot) : self::slotFingerprint($slide, $slot));
            if ($fingerprint !== '') {
                $options[$failureKey][$page][$slot] = [
                    'fingerprint'=>$fingerprint,
                    'prompt'=>$asset['prompt'],
                    'model'=>$asset['model'],
                    'ratio'=>$asset['ratio'] ?? '',
                    // Never lose the original receipt if a billing hold prevented a new reservation.
                    'image_id'=>(int)($asset['image_id'] ?: ($asset['retry_of'] ?? 0)),
                ];
            } else {
                unset($options[$failureKey][$page][$slot]);
            }
            unset($slide);
        }
    }

    private static function visibleAsset(array $asset): bool
    {
        return $asset['status'] !== 'skipped' && empty($asset['skip_on_completion']);
    }

    /** Display eligibility without exposing receipt identifiers or request metadata. */
    public static function markRetryable(array $project, array $options, array &$slides): void
    {
        $smart = self::smart($options);
        $counts = $smart ? self::smartFigureCounts($slides) : [];
        foreach ($options[self::failureKey($options)] ?? [] as $page => $failures) {
            if (!isset($slides[$page])) continue;
            $slide = &$slides[$page];
            $slots = array_column($slide['asset_slots'] ?? [], null, 'id');
            foreach ($failures as $id => $failure) {
                if ($smart) {
                    if (!self::matchesSmartFailure($slide, $id, $failure, $counts)) {
                        if (($slots[$id]['status'] ?? '') === 'failed') unset($slots[$id]);
                        continue;
                    }
                    $slots[$id] = ['id'=>$id, 'status'=>'failed'];
                }
                if (($slots[$id]['status'] ?? '') !== 'failed' || (!$smart && !self::matchesFailure($slide, $id, $failure))) continue;
                if (self::retryMode($project, (int)$failure['image_id']) !== '') $slots[$id]['retryable'] = true;
            }
            if ($slots) $slide['asset_slots'] = array_values($slots);
            elseif ($smart) unset($slide['asset_slots']);
            unset($slide);
        }
    }

    /** Queue one user-requested retry under the same project lock as all other slot writes. */
    public static function retrySlot(array $project, array &$options, array $slides, int $page, string $slot): void
    {
        $smart = self::smart($options);
        $slide = $slides[$page] ?? [];
        $status = array_column($slide['asset_slots'] ?? [], 'status', 'id');
        $failure = $options[self::failureKey($options)][$page][$slot] ?? [];
        $eligible = $smart ? self::matchesSmartFailure($slide, $slot, $failure, self::smartFigureCounts($slides))
            : (($status[$slot] ?? '') === 'failed' && self::matchesFailure($slide, $slot, $failure));
        if (!$eligible) throw new InvalidArgumentException('当前配图槽位无法重试');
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
        $figure = !$smart && $slot === 'main-image' ? '' : $slot;
        $key = 'p'.$page.($figure === '' ? '' : '-'.$figure);
        $request = [
            'page'=>$page, 'slot'=>$slot, 'figure'=>$figure, 'model'=>$failure['model'], 'ratio'=>$ratio,
            'prompt'=>$failure['prompt'], 'attempt'=>$attempt, 'status'=>'pending',
            'image_id'=>$mode === 'recover' ? $prior : 0, 'reserved_at'=>time(), 'retry_of'=>$prior,
        ];
        if ($smart) $request['fingerprint'] = $failure['fingerprint'];
        $options[self::runKey($options)] = [
            'retry_asset'=>true,
            'previous_phase'=>$project['phase'],
            'assets'=>[$key=>$request],
        ];
        self::enqueue((int)$project['id'], $attempt, $key, $smart);
    }

    private static function matchesFailure(array $slide, string $slot, array $failure): bool
    {
        return !empty($failure['fingerprint']) && isset($failure['image_id'], $failure['model'], $failure['ratio'], $failure['prompt'])
            && self::slotFingerprint($slide, $slot) === $failure['fingerprint'];
    }

    private static function smartFigureCounts(array $slides): array
    {
        $counts = [];
        foreach ($slides as $slide) {
            foreach ($slide['figures'] ?? [] as $figure) {
                $id = $figure['id'];
                $counts[$id] = ($counts[$id] ?? 0) + 1;
            }
        }
        return $counts;
    }

    private static function matchesSmartFailure(array $slide, string $slot, array $failure, array $counts): bool
    {
        $fingerprint = self::smartSlotFingerprint($slide, $slot);
        if (($counts[$slot] ?? 0) !== 1 || !isset($failure['image_id'], $failure['model'], $failure['ratio'], $failure['prompt'])
            || $fingerprint === '' || $fingerprint !== ($failure['fingerprint'] ?? '')) return false;
        return empty($slide['figures'][self::figureIndex($slide, $slot)]['asset']);
    }

    private static function smartSlotFingerprint(array $slide, string $slot): string
    {
        $index = self::figureIndex($slide, $slot);
        if ($index === false || !isset($slide['html'])) return '';
        $figure = $slide['figures'][$index];
        if (empty($figure['brief'])) return '';
        return hash('sha256', json_encode([$slot, $figure['brief'], $figure['ratio'] ?? ''], JSON_THROW_ON_ERROR));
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
        [$project, $options, $asset] = $state;
        $smart = self::smart($options);

        $tenant = (int)$project['tenant_id'];
        $user = (int)$project['user_id'];
        $consumption = (int)$asset['image_id'];
        $runStatus = $consumption ? self::receiptStatus($consumption, $tenant, $user) : '';
        $maySubmit = $project['status'] !== 'failed' && empty($asset['skip_on_completion']);
        if ($smart && !self::hasSmartTarget($project, $asset)) $maySubmit = false;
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
            'image_slot' => ($smart ? 'smart-' : 'standard-').$key,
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
                        [$project, $options, $asset] = $state;
                        if ($asset['image_id']) return (int)$asset['image_id'];
                        if (!empty($asset['skip_on_completion'])) return 0;
                        if (self::smart($options) && !self::hasSmartTarget($project, $asset)) return 0;
                        if (isset($asset['retry_of']) && self::retryMode($project, $asset['retry_of'], true) !== 'submit') {
                            throw new InvalidArgumentException('原配图账单状态已变化');
                        }
                        return $reserve();
                    });
                }
            );
        } catch (\Exception $error) {
            Log::warning('PPT image slot '.$id.':'.$key.' failed: '.$error::class);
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

    private static function enqueue(int $id, int $attempt, string $slot, bool $smart = false): void
    {
        AiTaskJobService::enqueue(PptStudio::JOB, 0, 0, [
            'kind' => self::JOB_KIND,
            'id' => $id,
            'attempt' => $attempt,
            'slot' => $slot,
        ], 1, false, PptStudio::JOB.":asset:$id:$attempt:".($smart ? 'smart-' : '').$slot);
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
        $asset = $options[self::runKey($options)]['assets'][$key] ?? null;
        return ($asset['status'] ?? '') === 'pending' ? [$project, $options, $asset] : null;
    }

    private static function recordReservation(int $id, int $attempt, string $key, int $consumption): void
    {
        $state = self::state($id, $attempt, $key, true);
        if ($state === null) throw new \RuntimeException('PPT image slot changed before reservation could be saved');
        $options = $state[1];
        $runKey = self::runKey($options);
        $options[$runKey]['assets'][$key]['image_id'] = $consumption;
        $options[$runKey]['assets'][$key]['reserved_at'] = time();
        self::storeOptions($id, $options);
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
            [$project, $options] = $state;
            $slides = json_decode((string)$project['slides'], true) ?: [];
            $updated = self::receive($options[self::runKey($options)]['assets'][$key], $slides, $receipt);
            self::storeOptions($id, $options);
            if ($updated) {
                Db::name(PptStudio::TABLE)->where(['id' => $id, 'attempt' => $attempt])->update([
                    'slides' => json_encode($slides, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'update_time' => time(),
                ]);
            }
            return true;
        });
    }

    private static function receive(array &$asset, array &$slides, array $receipt): bool
    {
        $page = (int)$asset['page'];
        $planned = isset($asset['layout_id']);
        $invalidSmartTarget = isset($asset['fingerprint']) && !self::matchesPage($slides[$page] ?? [], $asset);
        if (!empty($asset['skip_on_completion']) || $invalidSmartTarget
            || ($planned && isset($slides[$page]) && !self::matchesPage($slides[$page], $asset))) {
            self::skip($asset);
            return false;
        }
        if ($receipt && $planned && !isset($slides[$page])) {
            $asset['status'] = 'ready';
            $asset['receipt'] = $receipt;
            return false;
        }
        if (!$receipt || !isset($slides[$page]) || !self::matchesPage($slides[$page], $asset)) {
            $asset['status'] = 'failed';
            return false;
        }
        $asset['status'] = 'success';
        return self::attach($slides[$page], $asset, $receipt);
    }

    private static function skip(array &$asset): void
    {
        $asset['status'] = 'skipped';
        unset($asset['receipt'], $asset['skip_on_completion']);
    }

    private static function matchesPage(array $slide, array $asset): bool
    {
        if (isset($asset['fingerprint'])) {
            return $asset['fingerprint'] !== '' && self::smartSlotFingerprint($slide, $asset['figure']) === $asset['fingerprint'];
        }
        if (isset($asset['layout_id']) && ($slide['layout_id'] ?? '') !== $asset['layout_id']) return false;
        if ($asset['figure'] !== '') return self::figureIndex($slide, $asset['figure']) !== false;
        if (!isset($asset['layout_id'])) return true;
        return ($slide['layout'] ?? '') === 'cover'
            || in_array('image', array_column($slide['scene']['visuals'] ?? [], 'type'), true);
    }

    private static function hasSmartTarget(array $project, array $asset): bool
    {
        $slides = json_decode((string)$project['slides'], true) ?: [];
        return self::matchesPage($slides[(int)$asset['page']] ?? [], $asset);
    }

    private static function storeOptions(int $id, array $options): void
    {
        if (self::smart($options)) PptWorkflow::updateOptions($id, $options);
        else PptWorkflow::put($id, $options);
    }

    private static function figureIndex(array $slide, string $figure): int|false
    {
        return array_search($figure, array_column($slide['figures'] ?? [], 'id'), true);
    }

    /** The project lock and matchesPage guard the target before either path calls this. */
    private static function attach(array &$slide, array $asset, array $receipt): bool
    {
        $target = &$slide;
        if ($asset['figure'] !== '') $target = &$slide['figures'][self::figureIndex($slide, $asset['figure'])];
        if (!empty($target['asset'])) return false;
        $target['asset'] = $receipt;
        $target['asset_key'] = bin2hex(random_bytes(12));
        return true;
    }
}
