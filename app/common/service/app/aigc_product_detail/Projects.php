<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_product_detail;

use app\common\service\FileService;
use app\common\service\point\PointService;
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
        $profile = $this->buildProfile($params);
        $projectId = Db::transaction(fn(): int => $this->persistDraft($id, $revision, $profile));
        return $this->detail($projectId);
    }

    private function buildProfile(array $params): array
    {
        if (!array_key_exists('creation', $params)) {
            return DetailPlan::draft($params, ProjectAssets::snapshot($this->tenant, $this->user, $params['images'] ?? null));
        }
        if (!is_array($params['creation'])) {
            throw new DetailError('INPUT_INVALID', '创作配置无效');
        }
        $creation = DetailCreationForm::normalize($params['creation']);
        $mode = $creation['scene_mode'] ?? null;
        $limits = $mode === 'generated' || $mode === null ? DetailSettings::modelImageLimits($this->tenant) : [];
        $logoInput = $params['brand_logos'] ?? [];
        $imageLimit = $mode === 'generated' ? $limits['product_images'] : DetailSettings::MAX_IMAGES;
        if (!empty($limits['vision_images']) && is_array($logoInput)) {
            $imageLimit = min($imageLimit, max(0, $limits['vision_images'] - count($logoInput)));
        }
        $assets = ProjectAssets::snapshot($this->tenant, $this->user, $params['images'] ?? null, $imageLimit);
        $logos = ProjectAssets::snapshot(
            $this->tenant, $this->user, $logoInput, DetailCreationForm::schema()['limits']['brand_logos'], true
        );
        return [
            'product_name' => $creation['product_name'], 'language' => $creation['language'],
            'section_count' => $creation['section_count'], 'output_profile' => DetailPlan::OUTPUT,
            'assets' => $assets, 'logos' => $logos,
            'facts' => [], 'creation' => $creation,
        ];
    }

    private function persistDraft(int $id, int $revision, array $profile): int
    {
        $record = [
            'title' => mb_substr($profile['product_name'], 0, 100), 'profile_json' => DetailPlan::encode($profile),
            'profile_hash' => self::fingerprint($profile), 'status' => 'draft',
            'plan_hash' => '', 'confirmed_hash' => '', 'render_json' => '{}',
            'active_job_id' => 0, 'error_code' => '', 'update_time' => time(),
        ];
        if ($id === 0) {
            return (int)$this->query(self::PROJECT)->insertGetId($record + [
                'tenant_id' => $this->tenant, 'user_id' => $this->user, 'create_time' => time(),
            ]);
        }
        $this->requireBeforeGeneration($this->owned($id, true), $revision);
        $this->sections($id)->delete();
        $this->query(self::PROJECT)->where('id', $id)->update($record + ['revision' => $revision + 1]);
        return $id;
    }

    public function creationPricing(string $aspectRatio, mixed $sceneMode = null, int $count = 1): array
    {
        if ($aspectRatio === '') {
            $aspectRatio = DetailCreationForm::schema()['defaults']['aspect_ratio'];
        }
        DetailCreationForm::dimensions($aspectRatio);
        $profile = ['creation' => ['aspect_ratio' => $aspectRatio]];
        if ($count < 1 || $count > DetailSettings::MAX_SECTIONS) {
            throw new DetailError('INPUT_INVALID', '请选择 1 至 10 屏');
        }
        $plan = $sceneMode === null || $sceneMode === 'generated' ? DetailMarket::planning($this->tenant) : null;
        $background = $sceneMode === null ? DetailMarket::background($this->tenant, $profile)
            : $this->sceneQuote(DetailCreationForm::sceneMode($sceneMode), $profile, $count);
        return [
            'quote_key' => DetailMarket::creationPriceKey($plan, $background),
            'planning' => $plan ? array_intersect_key($plan, array_flip(['model_name', 'input_rate', 'output_rate', 'input_unit', 'output_unit'])) : null,
            'background' => $background ? array_intersect_key($background, array_flip(['model_name', 'user_points', 'count'])) : null,
        ];
    }

    private function sceneQuote(string $mode, array $profile, int $count): ?array
    {
        if ($mode === 'original') {
            return null;
        }
        if ($mode === 'generated') {
            return DetailPanelMarket::quote($this->tenant, $profile['creation']['aspect_ratio'], $count);
        }
        return DetailMarket::background($this->tenant, $profile, true)
            ?? throw new DetailError('MARKET_UNCONFIGURED', '请管理员先配置 A+ 场景生图模型');
    }

    public function start(int $id, int $revision, string $key, string $quoteKey, array $params): array
    {
        if ($id < 0 || preg_match('/\A[A-Za-z0-9_-]{12,80}\z/', $key) !== 1) {
            throw new DetailError('INPUT_INVALID', '请求标识无效');
        }
        $key = hash('sha256', 'product-detail-start:' . $key);
        $identity = self::fingerprint([$id, $revision, array_intersect_key($params, array_flip([
            'creation', 'images', 'brand_logos', 'product_name', 'language', 'section_count', 'facts', 'output_profile_code',
        ]))]);
        $lock = 'aplus:' . substr(hash('sha256', "$this->tenant:$this->user:$key"), 0, 56);
        if ((int)(Db::query('SELECT GET_LOCK(?, 3) AS acquired', [$lock])[0]['acquired'] ?? 0) !== 1) {
            throw new DetailError('SUBMISSION_PENDING', '正在提交本次创作，请稍后重试');
        }
        try {
            $job = $this->query(self::JOB)->where(['phase' => 'plan', 'idempotency_key' => $key])->find();
            if ($job) {
                if (!hash_equals($job['input_hash'], $identity)) {
                    throw new DetailError('IDEMPOTENCY_CONFLICT', '同一请求标识已用于不同内容');
                }
                return $this->detail((int)$job['project_id']);
            }
            if ($id > 0) {
                $this->requireBeforeGeneration($this->owned($id), $revision);
            }
            $profile = $this->buildProfile($params);
            $sceneMode = $profile['creation']['scene_mode'] ?? null;
            if ($sceneMode !== null) {
                if ($sceneMode !== 'generated') {
                    DetailComposition::requireSpecs($profile['creation']);
                }
                $profile['composition_template'] = $sceneMode === 'generated' ? DetailPanelMarket::TEMPLATE : DetailComposition::TEMPLATE;
            }
            $plan = isset($profile['creation']) && ($sceneMode === null || $sceneMode === 'generated') ? DetailMarket::planning($this->tenant) : null;
            $background = $sceneMode === null
                ? ($plan ? DetailMarket::background($this->tenant, $profile) : null)
                : $this->sceneQuote($sceneMode, $profile, $profile['section_count']);
            if ($plan || $background) {
                if (!hash_equals(DetailMarket::creationPriceKey($plan, $background), $quoteKey)) {
                    throw new DetailError('QUOTE_CHANGED', '创作费用已更新，请核对后提交');
                }
                try {
                    PointService::assertCanConsumeAmounts(
                        $this->tenant, $this->user,
                        ($plan && max($plan['tenant_rates']) > 0 ? 0.01 : 0) + ($background['tenant_points'] ?? 0),
                        ($plan && max($plan['input_rate'], $plan['output_rate']) > 0 ? 0.01 : 0) + ($background['user_points'] ?? 0)
                    );
                } catch (\RuntimeException $error) {
                    throw new DetailError('INSUFFICIENT_POINTS', $error->getMessage());
                }
            }
            $projectId = Db::transaction(function () use ($id, $revision, $profile, $plan, $background, $key, $identity): int {
                $projectId = $this->persistDraft($id, $revision, $profile);
                $job = $this->createJob($projectId, 'plan', $key, $identity, [
                    'profile' => $profile, 'quote' => $plan,
                    'continuation' => ['key' => $key, 'background_quote' => $background],
                ]);
                $this->update($projectId, [
                    'status' => 'planning', 'active_job_id' => $job['job_id'], 'revision' => $id > 0 ? $revision + 1 : 1,
                ]);
                return $projectId;
            });
            return $this->detail($projectId);
        } finally {
            Db::query('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    public function planningQuote(int $id): array
    {
        $row = $this->owned($id);
        if (!in_array($row['status'], ['draft', 'failed'], true) || !isset(DetailPlan::decode($row['profile_json'])['creation'])) {
            throw new DetailError('PLAN_INVALID', '请先保存需要模型策划的商品资料');
        }
        $quote = DetailMarket::planning($this->tenant);
        return array_intersect_key($quote, array_flip(['model_name', 'input_rate', 'output_rate', 'input_unit', 'output_unit']))
            + ['quote_key' => DetailMarket::identity($quote)];
    }

    public function analyze(int $id, int $revision, string $key, string $quoteKey): array
    {
        return Db::transaction(function () use ($id, $revision, $key, $quoteKey): array {
            $row = $this->owned($id, true);
            $identity = self::fingerprint([$revision, $quoteKey]);
            if ($existing = $this->existingJob($id, 'plan', $key, $identity)) {
                return self::jobDto($existing);
            }
            $this->requireBeforeGeneration($row, $revision);
            $profile = DetailPlan::decode($row['profile_json']);
            if (!in_array($row['status'], ['draft', 'failed'], true) || !isset($profile['creation'])) {
                throw new DetailError('PLAN_INVALID', '当前项目无法提交商品分析');
            }
            $quote = DetailMarket::planning($this->tenant);
            self::requireQuote($quote, $quoteKey);
            try {
                PointService::assertCanConsumeAmounts(
                    $this->tenant, $this->user, max($quote['tenant_rates']) > 0 ? 0.01 : 0,
                    max($quote['input_rate'], $quote['output_rate']) > 0 ? 0.01 : 0
                );
            } catch (\RuntimeException $error) {
                throw new DetailError('INSUFFICIENT_POINTS', $error->getMessage());
            }
            $job = $this->createJob($id, 'plan', $key, $identity, ['profile' => $profile, 'quote' => $quote]);
            $this->update($id, ['status' => 'planning', 'active_job_id' => $job['job_id'], 'revision' => $revision + 1, 'error_code' => '']);
            return $job;
        });
    }

    public function completeAnalysis(array $row, array $receipt, ?array $continuation = null): void
    {
        $profile = DetailPlan::decode($row['profile_json']);
        $profile['facts'] = $receipt['facts'];
        $row['profile_hash'] = self::fingerprint($profile);
        $row['profile_json'] = DetailPlan::encode($profile);
        $id = (int)$row['id'];
        $this->update($id, ['profile_json' => $row['profile_json'], 'profile_hash' => $row['profile_hash']]);
        $planHash = $this->storePlan($row, $receipt['sections']);
        if ($continuation !== null) {
            $key = $continuation['key'];
            $this->enqueueRender($row, 'generate', $key, self::fingerprint([$key, $planHash]), $continuation['background_quote']);
            $this->update($id, ['generation_key' => $key, 'confirmed_hash' => $planHash]);
        }
    }

    public function savePlan(int $id, int $revision, mixed $sections): array
    {
        Db::transaction(function () use ($id, $revision, $sections): void {
            $row = $this->owned($id, true);
            $this->requireBeforeGeneration($row, $revision);
            $profile = DetailPlan::decode($row['profile_json']);
            $this->storePlan($row, DetailPlan::plan($profile, $sections));
        });
        return $this->detail($id);
    }

    private function storePlan(array $row, array $plan): string
    {
        $id = (int)$row['id'];
        $this->sections($id)->delete();
        foreach ($plan as $position => $section) {
            $encoded = DetailPlan::encode($section);
            $this->query(self::SECTION)->insert([
                'tenant_id' => $this->tenant, 'user_id' => $this->user, 'project_id' => $id,
                'section_key' => $section['key'], 'position' => $position + 1,
                'plan_json' => $encoded, 'layout_json' => $encoded,
            ]);
        }
        $hash = self::fingerprint([$row['profile_hash'], DetailPlan::TEMPLATE, $plan]);
        $this->update($id, [
            'status' => 'awaiting_confirmation', 'revision' => (int)$row['revision'] + 1,
            'plan_hash' => $hash,
            'confirmed_hash' => '', 'error_code' => '',
        ]);
        return $hash;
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

    public function generate(int $id, int $revision, string $planHash, string $key, string $quoteKey = ''): array
    {
        return Db::transaction(function () use ($id, $revision, $planHash, $key, $quoteKey): array {
            $row = $this->owned($id, true);
            $identity = self::fingerprint($quoteKey === '' ? [$planHash, $revision] : [$planHash, $revision, $quoteKey]);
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
            $profile = DetailPlan::decode($row['profile_json']);
            $background = null;
            if (isset($profile['creation'])) {
                $background = DetailMarket::background($this->tenant, $profile);
                self::requireQuote($background, $quoteKey);
                if ($background) {
                    try {
                        PointService::assertCanConsumeAmounts($this->tenant, $this->user, $background['tenant_points'], $background['user_points']);
                    } catch (\RuntimeException $error) {
                        throw new DetailError('INSUFFICIENT_POINTS', $error->getMessage());
                    }
                }
            }
            $job = $this->enqueueRender($row, 'generate', $key, $identity, $background);
            $this->update($id, ['generation_key' => $key, 'revision' => $revision + 1]);
            return $job;
        });
    }

    public function generationQuote(int $id): array
    {
        $row = $this->owned($id);
        if ($row['status'] !== 'confirmed') {
            throw new DetailError('PLAN_INVALID', '请先确认当前方案');
        }
        $profile = DetailPlan::decode($row['profile_json']);
        $quote = isset($profile['creation']) ? DetailMarket::background($this->tenant, $profile) : null;
        return ['quote_key' => DetailMarket::identity($quote), 'model_name' => $quote['model_name'] ?? '',
            'user_points' => $quote['user_points'] ?? 0];
    }

    private static function requireQuote(?array $quote, string $key): void
    {
        if (!hash_equals(DetailMarket::identity($quote), $key)) {
            throw new DetailError('QUOTE_CHANGED', '算力配置或报价已变化，请重新查看后提交');
        }
    }

    public function edit(int $id, int $sectionId, int $revision, array $patch): array
    {
        return Db::transaction(function () use ($id, $sectionId, $revision, $patch): array {
            $row = $this->owned($id, true);
            if ($row['generation_key'] === '' || ($row['status'] !== 'ready'
                && !(self::publicStatus($row['status']) === 'failed' && $row['error_code'] === 'RENDER_FAILED'))) {
                throw new DetailError('PLAN_INVALID', '当前项目正在处理或暂不可编辑');
            }
            if (!empty(DetailPlan::decode($row['render_json'])['sections_removed'])) {
                throw new DetailError('PLAN_INVALID', '作品分屏已更新，请回填创作配置后重新生成');
            }
            if (!empty(DetailPlan::decode($row['profile_json'])['composition_template'])) {
                throw new DetailError('PLAN_INVALID', '请回填创作配置后重新生成模块分屏');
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

    public function preview(int $id, string $hash, bool $cover = false, string $section = ''): string
    {
        $row = $this->owned($id);
        self::requireCurrent($row, $hash);
        $directory = ProjectWorker::directory([
            'tenant_id' => $this->tenant, 'user_id' => $this->user, 'project_id' => $id,
        ]);
        if ($cover || $section !== '') {
            return RenderRuntime::currentSection($directory, $hash, DetailPlan::decode($row['render_json']), $section);
        }
        return RenderRuntime::currentLongImage($directory, $row['render_hash'], $hash);
    }

    public function previewPanel(int $id, string $section, string $hash): string
    {
        $row = $this->owned($id);
        $directory = ProjectWorker::directory([
            'tenant_id' => $this->tenant, 'user_id' => $this->user, 'project_id' => $id,
        ]);
        // In-flight thumbnail requests remain valid when the same panel becomes part of the final set.
        if ($row['status'] === 'ready') {
            $render = DetailPlan::decode($row['render_json']);
            foreach ($render['sections'] ?? [] as $panel) {
                if ($panel['key'] === $section && hash_equals($panel['sha256'], $hash)) {
                    return RenderRuntime::currentSection($directory, $row['render_hash'], $render, $section);
                }
            }
            throw new DetailError('EXPORT_STALE', '该分屏已更新，请刷新历史创作');
        }
        $job = $this->query(self::JOB)->where([
            'id' => $row['active_job_id'], 'project_id' => $id, 'phase' => 'generate',
        ])->field('result_json')->find();
        $receipt = $job ? DetailPlan::decode($job['result_json']) : [];
        $record = $receipt['panel_previews'][$section] ?? null;
        if (!$record || !hash_equals($record['sha256'], $hash)) {
            throw new DetailError('QUALITY_BLOCKED', '该分屏尚未完成或已更新');
        }
        $profile = DetailPlan::decode($row['profile_json']);
        return RenderRuntime::partialPanel(
            $directory, $record, $receipt['panel_resources'][$section]['sha256'], $profile['creation']['aspect_ratio']
        );
    }

    public function removeSection(int $id, int $revision, string $hash, string $section, string $key): array
    {
        return Db::transaction(function () use ($id, $revision, $hash, $section, $key): array {
            $row = $this->owned($id, true);
            $identity = self::fingerprint([$revision, $hash, $section]);
            if ($existing = $this->existingJob($id, 'remove', $key, $identity)) {
                return self::jobDto($existing);
            }
            $this->requireRevision($row, $revision);
            self::requireCurrent($row, $hash);
            $sections = DetailPlan::decode($row['render_json'])['sections'];
            if (!in_array($section, array_column($sections, 'key'), true)) {
                throw new DetailError('INPUT_INVALID', '该分屏不存在');
            }
            if (count($sections) === 1) {
                $this->update($id, ['delete_time' => time(), 'revision' => $revision + 1]);
                return ['job_id' => 0, 'state' => 'success'];
            }
            return $this->createJob($id, 'remove', $key, $identity, [
                'render_hash' => $hash, 'revision' => $revision, 'section' => $section,
            ]);
        });
    }

    public function removal(int $id, int $jobId): array
    {
        $this->owned($id);
        $job = $this->query(self::JOB)->where(['id' => $jobId, 'project_id' => $id, 'phase' => 'remove'])->find();
        if (!$job) {
            throw new DetailError('INPUT_INVALID', '删除记录不存在');
        }
        return self::jobDto($job);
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
            'png' => '.png', 'amazon' => '-amazon-a-plus.zip', 'screens' => '-screens.zip', default => '.zip',
        };
        return ['path' => $path, 'name' => 'product-detail-' . $id . $suffix];
    }

    public function delete(int $id, int $revision): void
    {
        Db::transaction(function () use ($id, $revision): void {
            $row = $this->owned($id, true);
            $this->requireRevision($row, $revision);
            if (in_array($row['status'], ['planning', 'generating'], true)) {
                throw new DetailError('INPUT_INVALID', '请先停止正在运行的项目');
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
            if (!in_array($row['status'], ['planning', 'generating'], true)) {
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
        foreach (['assets', 'logos'] as $kind) {
            if (isset($profile[$kind])) {
                $profile[$kind] = array_map(function (array $asset): array {
                    $public = array_intersect_key($asset, array_flip(['file_id', 'uri', 'width', 'height']));
                    try {
                        $public['url'] = FileService::getFileUrlByStorage(
                            $asset['uri'], $asset['storage_scope'] ?? '', $asset['storage_engine'] ?? '',
                            $asset['storage_domain'] ?? '', $this->tenant
                        );
                    } catch (\RuntimeException) {
                        // Keep an unavailable item removable if its storage is offline.
                    }
                    return $public;
                }, $profile[$kind]);
            }
        }
        $job = $row['active_job_id'] ? $this->query(self::JOB)->where('id', $row['active_job_id'])->find() : null;
        return self::summary($row, $job ?: null) + [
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
        $rows = $query->select()->toArray();
        $jobIds = array_values(array_filter(array_map(static fn(array $row): int =>
            self::hasPendingPanels($row) ? (int)$row['active_job_id'] : 0, $rows)));
        $jobs = $jobIds ? array_column($this->query(self::JOB)->whereIn('id', $jobIds)
            ->field('id,phase,state,result_json')->select()->toArray(), null, 'id') : [];
        return ['items' => array_map(static fn(array $row): array => self::summary($row, $jobs[$row['active_job_id']] ?? null), $rows)];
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

    private function enqueueRender(array $row, string $phase, string $key, string $hash, ?array $background = null): array
    {
        $id = (int)$row['id'];
        $profile = DetailPlan::decode($row['profile_json']);
        $template = $profile['composition_template'] ?? DetailPlan::TEMPLATE;
        $modular = $template !== DetailPlan::TEMPLATE;
        $sections = array_map(static function (array $section) use ($profile, $modular): array {
            $entry = DetailPlan::decode($section['layout_json']);
            return $modular ? $entry : DetailPlan::layout($profile, $entry);
        }, $this->sections($id)->select()->toArray());
        if (count($sections) !== $profile['section_count']) {
            throw new DetailError('PLAN_INVALID', '项目分屏不完整');
        }
        $job = $this->createJob($id, $phase, $key, $hash, [
            'assets' => $profile['assets'], 'logos' => $profile['logos'] ?? [],
            'creation' => $profile['creation'] ?? null, 'background_quote' => $background,
            'background_resource' => $phase === 'layout' ? (DetailPlan::decode($row['render_json'])['background_resource'] ?? null) : null,
            'layout' => [
                'schema_version' => match ($template) { DetailPanelMarket::TEMPLATE => 3, DetailComposition::TEMPLATE => 2, default => 1 },
                'template' => $template,
                'output_profile' => DetailPlan::OUTPUT, 'sections' => $sections,
                ...isset($profile['creation']) ? ['aspect_ratio' => $profile['creation']['aspect_ratio'], 'language' => $profile['creation']['language']] : [],
                ...!empty($profile['logos']) ? ['logos' => array_map(static fn(int $index): string => 'logo-' . ($index + 1) . '.img', array_keys($profile['logos']))] : [],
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
        if ($row['status'] === 'planning') {
            throw new DetailError('SUBMISSION_PENDING', '本次策划正在进行，请等待结果');
        }
        if ($row['error_code'] === 'MARKET_REVIEW') {
            throw new DetailError('MARKET_REVIEW', '本次创作未完成，请重新编辑后发起新任务');
        }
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

    private static function hasPendingPanels(array $row): bool
    {
        return (int)$row['active_job_id'] > 0 && in_array(self::publicStatus($row['status']), ['planning', 'generating', 'failed', 'canceled'], true);
    }

    public static function publicStatus(string $status, string $errorCode = ''): string
    {
        return $status === 'needs_attention' || ($status === 'draft' && $errorCode !== '') ? 'failed' : $status;
    }

    private static function summary(array $row, ?array $job = null): array
    {
        $projectStatus = self::publicStatus($row['status'], $row['error_code']);
        $summary = ['id' => (int)$row['id'], 'title' => $row['title'], 'status' => $projectStatus,
            'revision' => (int)$row['revision'], 'create_time' => (int)$row['create_time'],
            'update_time' => (int)$row['update_time'], 'error_code' => $row['error_code']];
        if ($row['error_code'] === DetailPanelMarket::MATERIAL_INSUFFICIENT && $job) {
            $receipt = DetailPlan::decode($job['result_json']);
            return $summary + ['suggested_section_count' => $receipt['suggested_section_count'] ?? null];
        }
        if ($row['status'] === 'ready') {
            $render = DetailPlan::decode($row['render_json']);
            $sections = $render['sections'] ?? [];
            $summary += [
                'cover_hash' => $row['render_hash'],
                'long_width' => (int)($render['long_image']['width'] ?? 0),
                'long_height' => (int)($render['long_image']['height'] ?? 0),
                'section_count' => count($sections),
                'outputs' => array_map(static fn(array $section): array =>
                    ['key' => $section['key'], 'status' => 'success', 'preview_hash' => $section['sha256']], $sections),
                'amazon_available' => ($render['template'] ?? '') === DetailPanelMarket::TEMPLATE
                    || count(array_filter($sections, static fn(array $section): bool => !empty($section['photo']['output_box_px']))) > 0,
            ];
        } elseif ($job && self::hasPendingPanels($row)) {
            $profile = DetailPlan::decode($row['profile_json']);
            $count = max(0, min(DetailSettings::MAX_SECTIONS, (int)($profile['section_count'] ?? 0)));
            [$width, $height] = DetailCreationForm::dimensions($profile['creation']['aspect_ratio'] ?? '4:5');
            $progress = DetailPlan::decode($job['result_json']);
            $outputs = [];
            for ($index = 1; $index <= $count; $index++) {
                $key = sprintf('s%02d', $index);
                $preview = $progress['panel_previews'][$key] ?? null;
                $error = $progress['panel_errors'][$key] ?? '';
                $status = match (true) {
                    $preview !== null => 'success',
                    $error !== '' => 'failed',
                    $row['status'] === 'canceled' => 'canceled',
                    $projectStatus === 'failed' => 'failed',
                    !empty($progress['panel_tasks'][$key]) => 'running',
                    default => 'pending',
                };
                $outputs[] = ['key' => $key, 'status' => $status, 'preview_hash' => $preview['sha256'] ?? '',
                    'error_code' => $error ?: ($status === 'failed' ? $row['error_code'] : '')];
            }
            $summary += ['outputs' => $outputs, 'section_count' => $count, 'panel_width' => $width, 'panel_height' => $height];
        }
        return $summary;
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
