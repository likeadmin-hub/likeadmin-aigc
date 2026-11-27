<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_product_detail;

use think\facade\Db;

final class Projects
{
    public const APP = 'aigc_product_detail';
    public const PROJECT = 'aigc_product_detail_project';
    public const SECTION = 'aigc_product_detail_section';
    public const JOB = 'aigc_product_detail_job';

    public function __construct(private readonly int $tenant, private readonly int $user)
    {
        if ($tenant < 1 || $user < 1) {
            throw new DetailError('TENANT_CONTEXT_INVALID', '请登录有效的租户账号');
        }
    }

    public function saveDraft(int $id, int $revision, array $params): array
    {
        if ($id > 0) {
            $this->requireBeforeGeneration($this->owned($id), $revision);
        }
        $assets = ProjectAssets::snapshot($this->tenant, $this->user, $params['images'] ?? null);
        $profile = DetailPlan::draft($params, $assets);
        $record = [
            'title' => $profile['product_name'], 'profile_json' => DetailPlan::encode($profile),
            'profile_hash' => self::fingerprint($profile), 'status' => 'draft',
            'plan_hash' => '', 'confirmed_hash' => '', 'render_json' => '{}', 'update_time' => time(),
        ];
        $projectId = Db::transaction(function () use ($id, $revision, $record): int {
            if ($id === 0) {
                return (int)$this->query(self::PROJECT)->insertGetId($record + [
                    'tenant_id' => $this->tenant, 'user_id' => $this->user, 'create_time' => time(),
                ]);
            }
            $this->requireBeforeGeneration($this->owned($id, true), $revision);
            $this->sections($id)->delete();
            $this->query(self::PROJECT)->where('id', $id)->update($record + ['revision' => $revision + 1]);
            return $id;
        });
        return $this->detail($projectId);
    }

    public function savePlan(int $id, int $revision, mixed $sections): array
    {
        Db::transaction(function () use ($id, $revision, $sections): void {
            $row = $this->owned($id, true);
            $this->requireBeforeGeneration($row, $revision);
            $profile = DetailPlan::decode($row['profile_json']);
            $plan = DetailPlan::plan($profile, $sections);
            $this->sections($id)->delete();
            foreach ($plan as $position => $section) {
                $encoded = DetailPlan::encode($section);
                Db::name(self::SECTION)->insert([
                    'tenant_id' => $this->tenant, 'user_id' => $this->user, 'project_id' => $id,
                    'section_key' => $section['key'], 'position' => $position + 1,
                    'plan_json' => $encoded, 'layout_json' => $encoded,
                ]);
            }
            $this->update($id, [
                'status' => 'awaiting_confirmation', 'revision' => $revision + 1,
                'plan_hash' => self::fingerprint([$row['profile_hash'], DetailPlan::TEMPLATE, $plan]),
                'confirmed_hash' => '',
            ]);
        });
        return $this->detail($id);
    }

    public function confirm(int $id, int $revision, string $profileHash, string $planHash): array
    {
        Db::transaction(function () use ($id, $revision, $profileHash, $planHash): void {
            $row = $this->owned($id, true);
            $this->requireBeforeGeneration($row, $revision);
            if ($row['status'] !== 'awaiting_confirmation' || !hash_equals($row['profile_hash'], $profileHash)
                || !hash_equals($row['plan_hash'], $planHash)) {
                throw new DetailError('PLAN_INVALID', '方案已变化，请重新查看并确认');
            }
            $this->update($id, ['status' => 'confirmed', 'confirmed_hash' => $planHash, 'revision' => $revision + 1]);
        });
        return $this->detail($id);
    }

    public function generate(int $id, int $revision, string $planHash, string $key): array
    {
        return Db::transaction(function () use ($id, $revision, $planHash, $key): array {
            $row = $this->owned($id, true);
            $identity = self::fingerprint([$planHash, $revision]);
            if ($existing = $this->existingJob($id, 'generate', $key, $identity)) {
                return self::jobDto($existing);
            }
            if ($row['generation_key'] !== '') {
                throw new DetailError('GENERATION_ALREADY_ACCEPTED', '当前项目已经接受过整套生成');
            }
            $this->requireRevision($row, $revision);
            if ($row['status'] !== 'confirmed' || $planHash === '' || !hash_equals($row['confirmed_hash'], $planHash)) {
                throw new DetailError('PLAN_INVALID', '请先确认当前方案');
            }
            $job = $this->enqueueRender($row, 'generate', $key, $identity);
            $this->update($id, ['generation_key' => $key, 'revision' => $revision + 1]);
            return $job;
        });
    }

    public function edit(int $id, int $sectionId, int $revision, array $patch): array
    {
        return Db::transaction(function () use ($id, $sectionId, $revision, $patch): array {
            $row = $this->owned($id, true);
            if ($row['generation_key'] === '' || !in_array($row['status'], ['ready', 'needs_attention'], true)) {
                throw new DetailError('PLAN_INVALID', '当前项目正在处理或暂不可编辑');
            }
            $section = $this->sections($id)->where('id', $sectionId)->find();
            if (!$section) {
                throw new DetailError('INPUT_INVALID', '分屏不存在');
            }
            $this->requireRevision($section, $revision);
            $approved = DetailPlan::decode($section['plan_json']);
            $current = DetailPlan::decode($section['layout_json']);
            $updated = DetailPlan::edit(DetailPlan::decode($row['profile_json']), $approved, $current, $patch);
            if ($updated === $current) {
                return ['job_id' => (int)$row['active_job_id'], 'state' => $row['status'], 'unchanged' => true];
            }
            $this->sections($id)->where('id', $sectionId)->update([
                'revision' => $revision + 1, 'layout_json' => DetailPlan::encode($updated),
            ]);
            $this->update($id, ['revision' => (int)$row['revision'] + 1]);
            $hash = self::fingerprint([$sectionId, $revision, $updated]);
            return $this->enqueueRender($row, 'layout', $hash, $hash);
        });
    }

    public function requestExport(int $id, int $revision, string $renderHash, string $format, string $key, mixed $altText = null): array
    {
        return Db::transaction(function () use ($id, $revision, $renderHash, $format, $key, $altText): array {
            $row = $this->owned($id, true);
            $this->requireRevision($row, $revision);
            self::requireCurrent($row, $renderHash);
            if (!in_array($format, DetailSettings::EXPORT_FORMATS, true)) {
                throw new DetailError('INPUT_INVALID', '请选择 PNG 长图、分屏 ZIP 或 Amazon A+ 素材包');
            }
            $input = ['render_hash' => $renderHash, 'format' => $format];
            if ($format === 'amazon') {
                $input['alt_text'] = AmazonPackage::altText($altText);
            }
            $keyParts = [$renderHash, $format, $revision];
            if (isset($input['alt_text'])) {
                $keyParts[] = $input['alt_text'];
            }
            $identity = self::fingerprint($keyParts);
            if ($existing = $this->existingJob($id, 'export', $key, $identity)) {
                return self::jobDto($existing);
            }
            return $this->createJob($id, 'export', $key, $identity, $input);
        });
    }

    public function exportDetail(int $id, int $jobId): array
    {
        $row = $this->owned($id);
        $job = $this->exportJob($id, $jobId);
        self::requireCurrent($row, DetailPlan::decode($job['input_json'])['render_hash']);
        return self::jobDto($job);
    }

    public function preview(int $id, string $hash): string
    {
        $row = $this->owned($id);
        self::requireCurrent($row, $hash);
        return RenderRuntime::currentLongImage(ProjectWorker::directory([
            'tenant_id' => $this->tenant, 'user_id' => $this->user, 'project_id' => $id,
        ]), $row['render_hash'], $hash);
    }

    public function exportFile(int $id, int $jobId): array
    {
        $row = $this->owned($id);
        $job = $this->exportJob($id, $jobId);
        $source = DetailPlan::decode($job['input_json']);
        self::requireCurrent($row, $source['render_hash']);
        if ($job['state'] !== 'success') {
            throw new DetailError('QUALITY_BLOCKED', '文件尚未准备完成');
        }
        $receipt = DetailPlan::decode($job['result_json']);
        if (($receipt['expires_at'] ?? 0) <= time()) {
            throw new DetailError('EXPORT_EXPIRED', '下载已过期，请重新生成导出文件');
        }
        $directory = ProjectWorker::directory($job);
        $path = $source['format'] === 'png'
            ? RenderRuntime::currentLongImage($directory, $row['render_hash'], $source['render_hash'])
            : ProjectWorker::zipPath($job, $source['render_hash']);
        if (!is_file($path) || !hash_equals($receipt['sha256'], (string)hash_file('sha256', $path))) {
            throw new DetailError('EXPORT_EXPIRED', '下载文件不可用，请重新导出');
        }
        $suffix = match ($source['format']) {
            'png' => '.png', 'amazon' => '-amazon-a-plus.zip', default => '.zip',
        };
        return ['path' => $path, 'name' => 'product-detail-' . $id . $suffix];
    }

    public function delete(int $id, int $revision): void
    {
        Db::transaction(function () use ($id, $revision): void {
            $row = $this->owned($id, true);
            $this->requireRevision($row, $revision);
            if ($row['status'] === 'generating') {
                throw new DetailError('INPUT_INVALID', '请先取消正在运行的项目');
            }
            $this->update($id, ['delete_time' => time(), 'revision' => $revision + 1]);
        });
    }

    public function cancel(int $id, int $revision): array
    {
        Db::transaction(function () use ($id, $revision): void {
            $row = $this->owned($id, true);
            if ($row['status'] === 'canceled') {
                return;
            }
            $this->requireRevision($row, $revision);
            if ($row['status'] !== 'generating') {
                throw new DetailError('INPUT_INVALID', '项目当前没有可取消的生成任务');
            }
            $this->query(self::JOB)->where('id', $row['active_job_id'])->whereIn('state', ['pending', 'running'])
                ->update(['state' => 'canceled', 'lease_token' => '', 'lease_until' => 0, 'update_time' => time()]);
            $this->update($id, ['status' => 'canceled', 'revision' => $revision + 1]);
        });
        return $this->detail($id);
    }

    public function detail(int $id): array
    {
        $row = $this->owned($id);
        $profile = DetailPlan::decode($row['profile_json']);
        $profile['assets'] = array_map(static fn(array $asset): array => array_intersect_key($asset, array_flip([
            'file_id', 'uri', 'width', 'height',
        ])), $profile['assets']);
        $job = $row['active_job_id'] ? $this->query(self::JOB)->where('id', $row['active_job_id'])->find() : null;
        return self::summary($row) + [
            'profile' => $profile, 'profile_hash' => $row['profile_hash'], 'plan_hash' => $row['plan_hash'],
            'confirmed_plan_hash' => $row['confirmed_hash'], 'render_hash' => $row['render_hash'],
            'sections' => array_map(static fn(array $section): array => [
                'id' => (int)$section['id'], 'revision' => (int)$section['revision'],
            ] + DetailPlan::decode($section['layout_json']), $this->sections($id)->select()->toArray()),
            'job' => $job ? self::jobDto($job) : null,
            'result' => $row['status'] === 'ready' ? DetailPlan::decode($row['render_json']) : null,
            'error_code' => $row['error_code'],
        ];
    }

    public function lists(int $before): array
    {
        $query = $this->query(self::PROJECT)->where('delete_time', 0)->order('id', 'desc')->limit(20);
        if ($before > 0) {
            $query->where('id', '<', $before);
        }
        return ['items' => array_map(self::summary(...), $query->select()->toArray())];
    }

    public function owned(int $id, bool $lock = false): array
    {
        $query = $this->query(self::PROJECT)->where(['id' => $id, 'delete_time' => 0]);
        $row = ($lock ? $query->lock(true) : $query)->find();
        if (!$row) {
            throw new DetailError('INPUT_INVALID', '项目不存在');
        }
        return $row;
    }

    public static function requireCurrent(array $row, string $hash): void
    {
        if ($row['status'] !== 'ready') {
            throw new DetailError('QUALITY_BLOCKED', '当前版本尚未通过检查');
        }
        if ($hash === '' || !hash_equals($row['render_hash'], $hash)) {
            throw new DetailError('EXPORT_STALE', '导出版本已过期');
        }
    }

    private function enqueueRender(array $row, string $phase, string $key, string $hash): array
    {
        $id = (int)$row['id'];
        $profile = DetailPlan::decode($row['profile_json']);
        $sections = array_map(static fn(array $section): array => DetailPlan::layout(
            $profile, DetailPlan::decode($section['layout_json'])
        ), $this->sections($id)->select()->toArray());
        if (count($sections) !== $profile['section_count']) {
            throw new DetailError('PLAN_INVALID', '项目分屏不完整');
        }
        $job = $this->createJob($id, $phase, $key, $hash, [
            'assets' => $profile['assets'],
            'layout' => [
                'schema_version' => 1, 'template' => DetailPlan::TEMPLATE,
                'output_profile' => DetailPlan::OUTPUT, 'sections' => $sections,
            ],
        ]);
        $this->update($id, [
            'status' => 'generating', 'active_job_id' => $job['job_id'],
            'render_hash' => '', 'render_json' => '{}', 'error_code' => '',
        ]);
        return $job;
    }

    private function createJob(int $id, string $phase, string $key, string $hash, array $input): array
    {
        $row = [
            'tenant_id' => $this->tenant, 'user_id' => $this->user, 'project_id' => $id,
            'phase' => $phase, 'state' => 'pending', 'input_hash' => $hash, 'idempotency_key' => $key,
            'input_json' => DetailPlan::encode($input), 'result_json' => '{}', 'error_code' => '',
            'create_time' => time(), 'update_time' => time(),
        ];
        $row['id'] = $this->query(self::JOB)->insertGetId($row);
        return self::jobDto($row);
    }

    private function existingJob(int $id, string $phase, string $key, string $hash): ?array
    {
        if (preg_match('/\A[A-Za-z0-9_-]{12,80}\z/', $key) !== 1) {
            throw new DetailError('INPUT_INVALID', '请求标识无效');
        }
        $job = $this->query(self::JOB)->where(['project_id' => $id, 'phase' => $phase, 'idempotency_key' => $key])->find();
        if ($job && !hash_equals($job['input_hash'], $hash)) {
            throw new DetailError('IDEMPOTENCY_CONFLICT', '同一请求标识已用于不同内容');
        }
        return $job ?: null;
    }

    private function exportJob(int $id, int $job): array
    {
        $row = $this->query(self::JOB)->where(['id' => $job, 'project_id' => $id, 'phase' => 'export'])->find();
        if (!$row) {
            throw new DetailError('INPUT_INVALID', '导出记录不存在');
        }
        return $row;
    }

    private function requireBeforeGeneration(array $row, int $revision): void
    {
        $this->requireRevision($row, $revision);
        if ($row['generation_key'] !== '') {
            throw new DetailError('GENERATION_ALREADY_ACCEPTED', '生成后不能修改商品资料和原始方案');
        }
    }

    private function requireRevision(array $row, int $revision): void
    {
        if ($revision !== (int)$row['revision']) {
            throw new DetailError('REVISION_CONFLICT', '内容已更新，请刷新后再操作');
        }
    }

    private function query(string $table)
    {
        return Db::name($table)->where(['tenant_id' => $this->tenant, 'user_id' => $this->user]);
    }

    private function sections(int $id)
    {
        return $this->query(self::SECTION)->where('project_id', $id)->order('position');
    }

    private function update(int $id, array $data): void
    {
        $this->query(self::PROJECT)->where('id', $id)->update($data + ['update_time' => time()]);
    }

    private static function fingerprint(array $data): string
    {
        return hash('sha256', DetailPlan::encode($data));
    }

    private static function summary(array $row): array
    {
        return ['id' => (int)$row['id'], 'title' => $row['title'], 'status' => $row['status'],
            'revision' => (int)$row['revision'], 'update_time' => (int)$row['update_time']];
    }

    private static function jobDto(array $job): array
    {
        $result = DetailPlan::decode($job['result_json']);
        return [
            'job_id' => (int)$job['id'], 'phase' => $job['phase'], 'state' => $job['state'],
            'error_code' => $job['error_code'], 'expires_at' => (int)($result['expires_at'] ?? 0),
        ];
    }
}
