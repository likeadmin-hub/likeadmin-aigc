<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_product_detail;

use app\common\service\power\{TextAdmissionRejected, TextSettlementPending};
use think\facade\Db;
use think\facade\Log;
use ZipArchive;

final class ProjectWorker
{
    private const LEASE_SECONDS = 300;
    private const PANEL_CONCURRENCY = 3;
    private const EXPORT_TTL = 1800;

    public static function tick(?int $id = null): bool
    {
        $query = Db::name(Projects::JOB)->whereIn('state', ['pending', 'running'])->where('lease_until', '<=', time());
        if ($id !== null) {
            $query->where('id', $id);
        }
        $job = $query->order('id')->find();
        if (!$job) {
            return false;
        }
        $token = bin2hex(random_bytes(16));
        $claimed = self::jobs($job)->whereIn('state', ['pending', 'running'])->where('lease_until', '<=', time())
            ->update(['state' => 'running', 'lease_token' => $token, 'lease_until' => time() + self::LEASE_SECONDS,
                'attempt' => (int)$job['attempt'] + 1, 'update_time' => time()]);
        if (!$claimed) {
            return false;
        }
        $job['lease_token'] = $token;
        $owner = new Projects((int)$job['tenant_id'], (int)$job['user_id']);
        $errorCode = '';
        $result = [];
        $progress = DetailPlan::decode($job['result_json']);
        $input = [];
        try {
            $project = $owner->owned((int)$job['project_id']);
            if (!in_array($job['phase'], ['export', 'remove'], true) && !self::isActiveRender($project, $job)) {
                throw new DetailError('PLAN_INVALID', '项目已停止处理');
            }
            $input = DetailPlan::decode($job['input_json']);
            if ($job['phase'] === 'plan' && $input['quote'] === null && isset($input['continuation'])) {
                $profile = $input['profile'];
                $sections = ($profile['composition_template'] ?? '') === DetailComposition::TEMPLATE
                    ? DetailComposition::plan($profile) : DetailPlan::standard($profile);
                $result = ['facts' => $profile['facts'], 'sections' => $sections];
            } elseif ($job['phase'] === 'plan') {
                if (!empty($progress['submitted'])) {
                    throw new DetailError('MARKET_REVIEW', '已提交的策划回执需要核对');
                }
                $record = static function (array $fields) use ($job, &$progress): void {
                    $progress = array_replace($progress, $fields);
                    self::record($job, $progress);
                };
                $record(['submitted' => true]);
                $result = DetailMarket::analyze($job, $input['profile'], $input['quote'], $record);
                if (isset($result['suggested_section_count'])) {
                    $errorCode = DetailPanelMarket::MATERIAL_INSUFFICIENT;
                }
            } elseif ($job['phase'] === 'export') {
                $result = self::export($job, $project);
            } elseif ($job['phase'] === 'remove') {
                Projects::requireCurrent($project, $input['render_hash']);
                $result = RenderRuntime::configured()->withoutSection(
                    self::directory($job), $input['render_hash'], $input['section']
                ) + ['sections_removed' => true] + DetailPlan::decode($project['render_json']);
            } elseif (($input['background_quote']['purpose'] ?? '') === 'panels') {
                $images = self::generatedPanels($job, $input, $progress);
                if ($images === null) {
                    if (time() - (int)$job['create_time'] > 1800) {
                        throw new DetailError('GENERATION_TIMEOUT', '分屏生图超时');
                    }
                    self::jobs($job)->where('lease_token', $job['lease_token'])
                        ->update(['lease_until' => time() + 8, 'lease_token' => '', 'update_time' => time()]);
                    return true;
                }
                if (!empty($progress['panel_errors'])) {
                    throw new DetailError(in_array('MARKET_REVIEW', $progress['panel_errors'], true)
                        ? 'MARKET_REVIEW' : 'PANEL_GENERATION_FAILED', '部分分屏未完成，已保留可用作品');
                }
                $result = self::render($job, $input, null, $images);
            } else {
                $background = $input['background_resource'] ?? null;
                if (!empty($input['background_quote'])) {
                    $task = (int)($progress['background_task_id'] ?? 0);
                    if (!$task) {
                        self::record($job, $progress);
                        $task = DetailMarket::submitBackground($job, ['creation' => $input['creation']], $input['background_quote']);
                        $progress['background_task_id'] = $task;
                        self::record($job, $progress);
                    }
                    $asset = DetailMarket::backgroundAsset($job, $task);
                    if (!$asset) {
                        if (time() - (int)$job['create_time'] > 1800) {
                            throw new DetailError('GENERATION_TIMEOUT', '背景生图超时');
                        }
                        self::jobs($job)->where('lease_token', $job['lease_token'])
                            ->update(['lease_until' => time() + 8, 'lease_token' => '', 'update_time' => time()]);
                        return true;
                    }
                    $background = self::storeBackground($job, $asset);
                    $progress['background_resource'] = $background;
                } elseif ($background) {
                    $progress['background_resource'] = $background;
                }
                $result = self::render($job, $input, $background);
            }
        } catch (DetailError $error) {
            $errorCode = $error->errorCode;
        } catch (TextAdmissionRejected $error) {
            $errorCode = 'INSUFFICIENT_POINTS';
        } catch (TextSettlementPending $error) {
            $errorCode = 'MARKET_REVIEW';
        } catch (\Throwable $error) {
            $errorCode = match ($job['phase']) {
                'export' => 'EXPORT_FAILED',
                'remove' => 'REMOVE_FAILED',
                'plan' => empty($progress['consumption_id']) ? 'PLANNING_FAILED' : 'MARKET_REVIEW',
                default => ($input['background_quote']['purpose'] ?? '') === 'panels' ? 'PANEL_GENERATION_FAILED'
                    : (!empty($input['background_quote']) && empty($background) ? 'BACKGROUND_FAILED' : 'RENDER_FAILED'),
            };
            Log::error('Product detail job ' . (int)$job['id'] . ': ' . get_class($error));
        }
        self::finish($job, $owner, $result + $progress, $errorCode);
        return true;
    }

    public static function directory(array $job): string
    {
        // ThinkPHP gives HTTP applications their own runtime subdirectory.
        return root_path() . 'runtime/aigc-product-detail/' .
            (int)$job['tenant_id'] . '/' . (int)$job['user_id'] . '/' . (int)$job['project_id'];
    }

    public static function zipPath(array $job, string $hash): string
    {
        return self::directory($job) . '/' . $hash . '/export-' . (int)$job['id'] . '.zip';
    }

    private static function record(array $job, array $progress): void
    {
        $updated = self::jobs($job)->where(['state' => 'running', 'lease_token' => $job['lease_token']])
            ->update(['result_json' => DetailPlan::encode($progress), 'lease_until' => time() + self::LEASE_SECONDS, 'update_time' => time()]);
        if (!$updated && !self::jobs($job)->where(['state' => 'running', 'lease_token' => $job['lease_token']])->find()) {
            throw new DetailError('PLAN_INVALID', '项目已经停止');
        }
    }

    private static function generatedPanels(array $job, array $input, array &$progress): ?array
    {
        if (empty($progress['panel_tasks']) && empty($progress['panel_resources']) && empty($progress['panel_errors'])) {
            $quote = $input['background_quote'];
            try {
                \app\common\service\point\PointService::assertCanConsumeAmounts(
                    (int)$job['tenant_id'], (int)$job['user_id'], $quote['tenant_points'], $quote['user_points']
                );
            } catch (\RuntimeException $error) {
                throw new DetailError('INSUFFICIENT_POINTS', $error->getMessage());
            }
        }
        $sections = $input['layout']['sections'];
        $ratio = $input['layout']['aspect_ratio'];
        $queued = [];
        $running = 0;
        foreach ($sections as $screen) {
            $key = $screen['key'];
            if (isset($progress['panel_previews'][$key]) || isset($progress['panel_errors'][$key])) {
                continue;
            }
            $task = (int)($progress['panel_tasks'][$key] ?? 0);
            $resource = $progress['panel_resources'][$key] ?? null;
            if (!$task && !$resource) {
                $queued[] = $screen;
                continue;
            }
            try {
                if (!$resource) {
                    $asset = DetailMarket::backgroundAsset($job, $task, true);
                    if (!$asset) {
                        $running++;
                        continue;
                    }
                    $resource = self::storeBackground($job, $asset);
                    if (!empty($screen['server_copy'])) {
                        $resource = self::preparePanel($job, $input, $screen, $resource);
                    }
                    $progress['panel_resources'][$key] = $resource;
                }
                $progress['panel_previews'][$key] = RenderRuntime::configured()->publishPanel(
                    self::directory($job), $resource['sha256'], $ratio
                );
            } catch (DetailError $error) {
                $progress['panel_errors'][$key] = $error->errorCode;
            } catch (\Throwable $error) {
                $progress['panel_errors'][$key] = $resource ? 'RENDER_FAILED' : 'MARKET_REVIEW';
                Log::error('Product detail panel ' . (int)$job['id'] . '/' . $key . ': ' . get_class($error));
            }
            self::record($job, $progress);
        }
        foreach ($queued as $screen) {
            if ($running >= self::PANEL_CONCURRENCY || time() - (int)$job['create_time'] > 1800) {
                break;
            }
            $key = $screen['key'];
            self::record($job, $progress);
            try {
                $taskId = DetailPanelMarket::submit($job, $input, $screen, static function ($imageTask) use ($job, &$progress, $key): void {
                    $progress['panel_tasks'][$key] = (int)$imageTask['id'];
                    self::record($job, $progress);
                });
                if ($taskId < 1) {
                    throw new \RuntimeException('Missing image task ID');
                }
                $progress['panel_tasks'][$key] = $taskId;
                $running++;
            } catch (DetailError $error) {
                $progress['panel_errors'][$key] = $error->errorCode;
            } catch (\Throwable $error) {
                Log::error('Product detail panel submit ' . (int)$job['id'] . '/' . $key . ': ' . get_class($error));
                if (!empty($progress['panel_tasks'][$key])) {
                    // The image service has already created a task. Read its state instead of submitting again.
                    $running++;
                } else {
                    $progress['panel_errors'][$key] = 'PANEL_GENERATION_FAILED';
                }
            }
            self::record($job, $progress);
        }
        $completed = count($progress['panel_previews'] ?? []) + count($progress['panel_errors'] ?? []);
        if ($completed < count($sections)) {
            return null;
        }
        return $progress['panel_resources'] ?? [];
    }

    private static function render(array $job, array $input, ?array $background, array $generated = []): array
    {
        $directory = self::directory($job);
        $stage = $directory . '/stage-' . $job['lease_token'];
        if (!mkdir($stage, 0700, true)) {
            throw new DetailError('ASSET_TRANSFER_FAILED', '无法准备任务目录');
        }
        try {
            if ($generated) {
                foreach ($input['layout']['sections'] as &$section) {
                    unset($section['image_observation'], $section['seller_fact'], $section['server_copy'], $section['omit_copy']);
                }
                unset($section);
                foreach ($generated as $key => $record) {
                    if (preg_match('/\As\d{2}\z/', $key) !== 1) {
                        throw new DetailError('PANEL_GENERATION_FAILED', '分屏生图素材标识无效');
                    }
                    $name = 'generated-' . $key . '.img';
                    self::stageStoredImage($job, $record, $stage . '/' . $name);
                    $input['layout']['generated'][$key] = $name;
                    if (!empty($record['used_reference'])) {
                        $input['layout']['reference_panels'][] = $key;
                    }
                }
            } else {
                ProjectAssets::stage($input['assets'], $stage);
                ProjectAssets::stage($input['logos'] ?? [], $stage, 'logo');
            }
            if ($background) {
                self::stageStoredImage($job, $background, $stage . '/background.img');
                $input['layout']['background'] = 'background.img';
                if ($input['layout']['template'] === DetailComposition::TEMPLATE) {
                    foreach ($input['layout']['sections'] as $screen) {
                        if (in_array('scene', array_column($screen['blocks'], 'module'), true)) {
                            $input['layout']['background_section'] = $screen['key'];
                            break;
                        }
                    }
                }
            }
            $receipt = RenderRuntime::configured()->render($input['layout'], $stage, $directory);
            unset($receipt['directory']);
            return $receipt + [
                'quality_status' => 'pass', 'storage_scope' => 'tenant',
                'storage_engine' => 'local', 'storage_domain' => '', 'background_resource' => $background,
            ];
        } finally {
            foreach (new \FilesystemIterator($stage) as $file) {
                if ($file->isFile() || $file->isLink()) {
                    unlink($file->getPathname());
                }
            }
            rmdir($stage);
        }
    }

    private static function stageStoredImage(array $job, array $asset, string $destination): void
    {
        $file = self::backgroundPath($job, $asset['sha256']);
        if (!is_file($file) || is_link($file)
            || !hash_equals($asset['sha256'], (string)hash_file('sha256', $file)) || !copy($file, $destination)) {
            throw new DetailError('ASSET_TRANSFER_FAILED', '无法暂存已生成图片');
        }
    }

    private static function storeBackground(array $job, array $asset): array
    {
        return self::storeImage($job, DetailMarket::backgroundBytes($asset, (int)$job['tenant_id']));
    }

    private static function preparePanel(array $job, array $input, array $screen, array $resource): array
    {
        $worker = RenderRuntime::configured();
        $root = self::directory($job);
        $ratio = $input['layout']['aspect_ratio'];
        $copy = ['title' => $screen['title'], 'language' => $input['layout']['language'],
            'copy' => implode("\n", $screen['blocks'][0]['copy'])];
        $prepared = $worker->preparePanel($root, $resource['sha256'], $ratio, $copy);
        $usedReference = $prepared === 'reference';
        if ($usedReference) {
            $slot = (int)substr($screen['photo']['file'], 8) - 1;
            $reference = $input['assets'][$slot] ?? null;
            if (!$reference) {
                throw new DetailError('ASSET_FORBIDDEN', '分屏缺少原商品图');
            }
            $photo = self::storeImage($job, ProjectAssets::verifiedBytes($reference));
            $prepared = $worker->preparePanel($root, $photo['sha256'], $ratio, $copy, true);
        }
        return ['sha256' => $prepared, 'source_sha256' => $resource['sha256'], 'used_reference' => $usedReference];
    }

    private static function storeImage(array $job, string $bytes): array
    {
        $directory = self::directory($job);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new DetailError('BACKGROUND_FAILED', '无法准备背景素材目录');
        }
        $hash = hash('sha256', $bytes);
        $path = self::backgroundPath($job, $hash);
        $temporary = tempnam($directory, '.background-');
        if ($temporary === false) {
            throw new DetailError('BACKGROUND_FAILED', '无法保存背景素材');
        }
        try {
            if (file_put_contents($temporary, $bytes) !== strlen($bytes) || !rename($temporary, $path)) {
                throw new DetailError('BACKGROUND_FAILED', '无法保存背景素材');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
        return ['sha256' => $hash];
    }

    private static function backgroundPath(array $job, string $hash): string
    {
        if (preg_match('/\A[a-f0-9]{64}\z/', $hash) !== 1) {
            throw new DetailError('BACKGROUND_FAILED', '背景素材标识无效');
        }
        return self::directory($job) . '/background-' . $hash . '.img';
    }

    private static function export(array $job, array $project): array
    {
        $input = DetailPlan::decode($job['input_json']);
        $hash = $input['render_hash'];
        Projects::requireCurrent($project, $hash);
        $long = RenderRuntime::currentLongImage(self::directory($job), $project['render_hash'], $hash);
        $path = $long;
        if ($input['format'] !== 'png') {
            $path = self::zipPath($job, $hash);
            $directory = dirname($long);
            self::makeZip($path, $directory, static function (ZipArchive $zip) use ($input, $directory, $project): void {
                if ($input['format'] === 'amazon') {
                    AmazonPackage::addTo($zip, $project, $directory, $input['alt_text']);
                    return;
                }
                self::addDetailFiles($zip, $directory, DetailPlan::decode($project['render_json'])['sections'], $input['format'] === 'screens');
            });
        }
        return [
            'sha256' => (string)hash_file('sha256', $path), 'bytes' => filesize($path),
            'expires_at' => time() + self::EXPORT_TTL,
            'storage_scope' => 'tenant', 'storage_engine' => 'local', 'storage_domain' => '',
        ];
    }

    private static function makeZip(string $path, string $directory, callable $addFiles): void
    {
        $tmp = tempnam($directory, '.package-');
        if ($tmp === false) {
            throw new DetailError('EXPORT_FAILED', '无法准备导出文件');
        }
        try {
            $zip = new ZipArchive();
            if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new DetailError('EXPORT_FAILED', '无法创建 ZIP');
            }
            try {
                $addFiles($zip);
            } finally {
                $closed = $zip->close();
            }
            if (!$closed || !rename($tmp, $path)) {
                throw new DetailError('EXPORT_FAILED', 'ZIP 写入失败');
            }
        } finally {
            if (is_file($tmp)) {
                unlink($tmp);
            }
        }
    }

    private static function addDetailFiles(ZipArchive $zip, string $directory, array $sections, bool $screensOnly): void
    {
        foreach ($sections as $section) {
            $name = $section['file'];
            if (preg_match('/\A\d{2}-s\d{2}\.png\z/', $name) !== 1
                || !$zip->addFile($directory . '/' . $name, $screensOnly ? $name : 'sections/' . $name)) {
                throw new DetailError('EXPORT_FAILED', '无法添加分屏文件');
            }
        }
        foreach ($screensOnly ? [] : ['long-image.png', 'copy.json', 'manifest.json'] as $name) {
            if (!$zip->addFile($directory . '/' . $name, $name)) {
                throw new DetailError('EXPORT_FAILED', '无法添加长图或文案');
            }
        }
    }

    private static function finish(array $job, Projects $owner, array $receipt, string $errorCode): void
    {
        Db::transaction(static function () use ($job, $owner, $receipt, $errorCode): void {
            $id = (int)$job['project_id'];
            try {
                $project = $owner->owned($id, true);
            } catch (DetailError $error) {
                $project = null;
            }
            $input = DetailPlan::decode($job['input_json']);
            $ownsVersion = $project && match ($job['phase']) {
                'export' => $project['status'] === 'ready' && $project['render_hash'] === $input['render_hash'],
                'remove' => $project['status'] === 'ready' && $project['render_hash'] === $input['render_hash']
                    && (int)$project['revision'] === $input['revision'],
                default => self::isActiveRender($project, $job),
            };
            $state = !$ownsVersion ? 'canceled' : ($errorCode === '' ? 'success' : 'failed');
            $updated = self::jobs($job)->where(['state' => 'running', 'lease_token' => $job['lease_token']])
                ->update(['state' => $state, 'error_code' => $errorCode,
                    'result_json' => DetailPlan::encode($ownsVersion ? $receipt : []),
                    'lease_token' => '', 'lease_until' => 0, 'update_time' => time()]);
            if (!$updated || !$ownsVersion || $job['phase'] === 'export') {
                return;
            }
            if ($job['phase'] === 'remove') {
                if ($state === 'success') {
                    Db::name(Projects::PROJECT)->where([
                        'id' => $id, 'tenant_id' => $job['tenant_id'], 'user_id' => $job['user_id'],
                    ])->update([
                        'revision' => (int)$project['revision'] + 1, 'render_hash' => $receipt['render_hash'],
                        'render_json' => DetailPlan::encode($receipt), 'update_time' => time(),
                    ]);
                }
                return;
            }
            if ($job['phase'] === 'plan' && $state === 'success') {
                $owner->completeAnalysis($project, $receipt, $input['continuation'] ?? null);
                return;
            }
            Db::name(Projects::PROJECT)->where([
                'id' => $id, 'tenant_id' => $job['tenant_id'], 'user_id' => $job['user_id'],
            ])->update([
                'status' => $state === 'success' ? 'ready' : 'failed',
                'render_hash' => $receipt['render_hash'] ?? '', 'render_json' => DetailPlan::encode($receipt),
                'error_code' => $errorCode, 'update_time' => time(),
            ]);
        });
    }

    private static function isActiveRender(array $project, array $job): bool
    {
        return $project['status'] === ($job['phase'] === 'plan' ? 'planning' : 'generating') && (int)$project['active_job_id'] === (int)$job['id'];
    }

    private static function jobs(array $job)
    {
        return Db::name(Projects::JOB)->where([
            'id' => $job['id'], 'tenant_id' => $job['tenant_id'], 'user_id' => $job['user_id'],
            'project_id' => $job['project_id'],
        ]);
    }
}
