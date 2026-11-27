<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_product_detail;

use think\facade\Db;
use think\facade\Log;
use ZipArchive;

final class ProjectWorker
{
    private const LEASE_SECONDS = 300;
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
        try {
            $project = $owner->owned((int)$job['project_id']);
            if ($job['phase'] !== 'export' && !self::isActiveRender($project, $job)) {
                throw new DetailError('PLAN_INVALID', '项目已停止处理');
            }
            $result = $job['phase'] === 'export' ? self::export($job, $project) : self::render($job);
        } catch (DetailError $error) {
            $errorCode = $error->errorCode;
        } catch (\Throwable $error) {
            $errorCode = $job['phase'] === 'export' ? 'EXPORT_FAILED' : 'RENDER_FAILED';
            Log::error('Product detail job ' . (int)$job['id'] . ': ' . $error->getMessage());
        }
        self::finish($job, $owner, $result, $errorCode);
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

    private static function render(array $job): array
    {
        $directory = self::directory($job);
        $stage = $directory . '/stage-' . $job['lease_token'];
        if (!mkdir($stage, 0700, true)) {
            throw new DetailError('ASSET_TRANSFER_FAILED', '无法准备任务目录');
        }
        try {
            $input = DetailPlan::decode($job['input_json']);
            ProjectAssets::stage($input['assets'], $stage);
            $receipt = RenderRuntime::configured()->render($input['layout'], $stage, $directory);
            unset($receipt['directory']);
            return $receipt + [
                'quality_status' => 'pass', 'storage_scope' => 'tenant',
                'storage_engine' => 'local', 'storage_domain' => '',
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
                self::addDetailFiles($zip, $directory, DetailPlan::decode($project['render_json'])['sections']);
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

    private static function addDetailFiles(ZipArchive $zip, string $directory, array $sections): void
    {
        foreach ($sections as $section) {
            $name = $section['file'];
            if (preg_match('/\A\d{2}-s\d{2}\.png\z/', $name) !== 1
                || !$zip->addFile($directory . '/' . $name, 'sections/' . $name)) {
                throw new DetailError('EXPORT_FAILED', '无法添加分屏文件');
            }
        }
        foreach (['long-image.png', 'copy.json', 'manifest.json'] as $name) {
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
            $ownsVersion = $project && ($job['phase'] === 'export'
                ? $project['status'] === 'ready'
                    && $project['render_hash'] === DetailPlan::decode($job['input_json'])['render_hash']
                : self::isActiveRender($project, $job));
            $state = !$ownsVersion ? 'canceled' : ($errorCode === '' ? 'success' : 'failed');
            $updated = self::jobs($job)->where(['state' => 'running', 'lease_token' => $job['lease_token']])
                ->update(['state' => $state, 'error_code' => $errorCode,
                    'result_json' => DetailPlan::encode($ownsVersion ? $receipt : []),
                    'lease_token' => '', 'lease_until' => 0, 'update_time' => time()]);
            if (!$updated || !$ownsVersion || $job['phase'] === 'export') {
                return;
            }
            Db::name(Projects::PROJECT)->where([
                'id' => $id, 'tenant_id' => $job['tenant_id'], 'user_id' => $job['user_id'],
            ])->update([
                'status' => $state === 'success' ? 'ready' : 'needs_attention',
                'render_hash' => $receipt['render_hash'] ?? '', 'render_json' => DetailPlan::encode($receipt),
                'error_code' => $errorCode, 'update_time' => time(),
            ]);
        });
    }

    private static function isActiveRender(array $project, array $job): bool
    {
        return $project['status'] === 'generating' && (int)$project['active_job_id'] === (int)$job['id'];
    }

    private static function jobs(array $job)
    {
        return Db::name(Projects::JOB)->where([
            'id' => $job['id'], 'tenant_id' => $job['tenant_id'], 'user_id' => $job['user_id'],
            'project_id' => $job['project_id'],
        ]);
    }
}
