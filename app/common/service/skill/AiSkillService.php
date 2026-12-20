<?php
declare(strict_types=1);

namespace app\common\service\skill;

use app\common\model\ai\AiSkill;

/**
 * Platform-level unified AI Skill service.
 *
 * Resolution priority for every AI app (aigc_motion, aigc_ppt, smart_clip, etc.):
 *   1. Tenant custom/override record in DB (tenant_id > 0)
 *   2. Platform record in DB (tenant_id = 0, is_public = 1 for tenants)
 *   3. App-bundled built-in file (server/app/apps/<app_code>/skills/<code>/SKILL.md)
 *   4. Global shared built-in file (server/skills/<code>/SKILL.md)
 */
final class AiSkillService
{
    /**
     * Lightweight skill index for Agent progressive disclosure (`list_skills`).
     * Returns metadata only (no full content_md) to conserve model tokens.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function listForAgent(int $tenantId, string $appCode = '*', string $category = ''): array
    {
        $appCode = SkillMarkdownParser::isValidAppCode($appCode) ? $appCode : '*';
        $scopes = $appCode === '*' ? ['*'] : [$appCode, '*'];
        $category = trim($category);

        /** @var array<string, array<string, mixed>> $indexed keyed by app_code:code (tenant overrides platform/builtin) */
        $indexed = [];

        // Layer 4 & 3: built-in directory files
        $registry = new SkillDirectoryRegistry();
        foreach ($registry->scanAll($appCode) as $item) {
            if (!in_array((string)$item['app_code'], $scopes, true)) {
                continue;
            }
            $key = $item['app_code'] . ':' . $item['code'];
            $indexed[$key] = self::toAgentSummary($item);
        }

        // Layer 2: platform DB records
        $platformRows = AiSkill::where('tenant_id', 0)
            ->whereIn('app_code', $scopes)
            ->where('status', 1)
            ->order('sort desc, id desc')
            ->select()
            ->toArray();
        foreach ($platformRows as $row) {
            if ($tenantId > 0 && (int)($row['is_public'] ?? 0) !== 1) {
                continue;
            }
            $key = $row['app_code'] . ':' . $row['code'];
            $indexed[$key] = self::toAgentSummary($row);
        }

        // Layer 1: tenant custom/override DB records
        if ($tenantId > 0) {
            $tenantRows = AiSkill::where('tenant_id', $tenantId)
                ->whereIn('app_code', $scopes)
                ->where('status', 1)
                ->order('sort desc, id desc')
                ->select()
                ->toArray();
            foreach ($tenantRows as $row) {
                $key = $row['app_code'] . ':' . $row['code'];
                $indexed[$key] = self::toAgentSummary($row);
            }
        }

        $items = array_values($indexed);
        if ($category !== '') {
            $items = array_values(array_filter(
                $items,
                static fn(array $it): bool => (string)($it['category'] ?? '') === $category
            ));
        }

        usort($items, static function (array $a, array $b): int {
            $sortCmp = ((int)($b['sort'] ?? 0)) <=> ((int)($a['sort'] ?? 0));
            return $sortCmp !== 0 ? $sortCmp : strcmp((string)$a['code'], (string)$b['code']);
        });

        return $items;
    }

    /**
     * Resolve and read a single Skill's full Markdown content for Agent use (`read_skill`).
     *
     * @return array<string, mixed>|null
     */
    public static function readForAgent(int $tenantId, string $code, string $appCode = '*'): ?array
    {
        if (!SkillMarkdownParser::isValidCode($code)) {
            throw new \InvalidArgumentException('Skill 编码格式非法。');
        }
        $appCode = SkillMarkdownParser::isValidAppCode($appCode) ? $appCode : '*';
        $scopes = $appCode === '*' ? ['*'] : [$appCode, '*'];

        // 1. Tenant DB override/custom
        if ($tenantId > 0) {
            foreach ($scopes as $scope) {
                $row = AiSkill::where([
                    'tenant_id' => $tenantId,
                    'app_code' => $scope,
                    'code' => $code,
                    'status' => 1,
                ])->find();
                if ($row) {
                    return self::toAgentDetail($row->toArray());
                }
            }
        }

        // 2. Platform DB record
        foreach ($scopes as $scope) {
            $query = AiSkill::where([
                'tenant_id' => 0,
                'app_code' => $scope,
                'code' => $code,
                'status' => 1,
            ]);
            if ($tenantId > 0) {
                $query->where('is_public', 1);
            }
            $row = $query->find();
            if ($row) {
                return self::toAgentDetail($row->toArray());
            }
        }

        // 3 & 4. Built-in directories (app-bundled first, then global shared)
        $builtin = (new SkillDirectoryRegistry())->find($code, $appCode);
        return $builtin !== null ? self::toAgentDetail($builtin) : null;
    }

    /**
     * Paginated list for platform admin (tenantId = 0) or tenant admin (tenantId > 0).
     * Tenants see both their own skills and public platform skills.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public static function lists(array $params, int $tenantId = 0): array
    {
        $page = max(1, (int)($params['page_no'] ?? $params['page'] ?? 1));
        $limit = max(1, min(100, (int)($params['page_size'] ?? $params['limit'] ?? 20)));
        $appCode = trim((string)($params['app_code'] ?? ''));
        $category = trim((string)($params['category'] ?? ''));
        $keyword = trim((string)($params['keyword'] ?? ''));
        $status = $params['status'] ?? '';
        $scope = trim((string)($params['scope'] ?? 'all')); // all | platform | tenant

        $query = AiSkill::field('id,tenant_id,app_code,code,name,category,summary,source,source_path,parent_id,version,is_public,status,risk_status,sort,meta_json,create_time,update_time');

        if ($tenantId > 0) {
            if ($scope === 'tenant') {
                $query->where('tenant_id', $tenantId);
            } elseif ($scope === 'platform') {
                $query->where('tenant_id', 0)->where('is_public', 1);
            } else {
                $query->where(function ($sub) use ($tenantId) {
                    $sub->where('tenant_id', $tenantId)
                        ->whereOr(function ($plat) {
                            $plat->where('tenant_id', 0)->where('is_public', 1);
                        });
                });
            }
        } else {
            if (isset($params['tenant_id']) && $params['tenant_id'] !== '') {
                $query->where('tenant_id', (int)$params['tenant_id']);
            }
        }

        if ($appCode !== '') {
            $query->where('app_code', $appCode);
        }
        if ($category !== '') {
            $query->where('category', $category);
        }
        if ($status !== '' && $status !== null) {
            $query->where('status', (int)$status);
        }
        if ($keyword !== '') {
            $query->where(function ($sub) use ($keyword) {
                $sub->whereLike('code', '%' . $keyword . '%')
                    ->whereOr('name', 'like', '%' . $keyword . '%')
                    ->whereOr('summary', 'like', '%' . $keyword . '%');
            });
        }

        $total = (clone $query)->count();
        $lists = $query->order('tenant_id desc, sort desc, id desc')
            ->page($page, $limit)
            ->select()
            ->toArray();

        return [
            'lists' => $lists,
            'count' => $total,
            'page_no' => $page,
            'page_size' => $limit,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function detail(int $id, int $tenantId = 0): ?array
    {
        $row = AiSkill::find($id);
        if (!$row) {
            return null;
        }
        if ($tenantId > 0) {
            $isOwn = (int)$row['tenant_id'] === $tenantId;
            $isOpenPlatform = (int)$row['tenant_id'] === 0 && (int)$row['is_public'] === 1;
            if (!$isOwn && !$isOpenPlatform) {
                return null;
            }
        }
        return $row->toArray();
    }

    /**
     * Create or update a platform or tenant skill.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public static function save(array $params, int $tenantId = 0): array
    {
        $id = (int)($params['id'] ?? 0);
        $code = trim((string)($params['code'] ?? ''));
        $appCode = trim((string)($params['app_code'] ?? '*'));
        $name = trim((string)($params['name'] ?? ''));
        $contentMd = (string)($params['content_md'] ?? '');

        if (!SkillMarkdownParser::isValidAppCode($appCode)) {
            throw new \InvalidArgumentException('app_code 格式非法（仅允许 * 或小写字母、数字、下划线）。');
        }
        if (!SkillMarkdownParser::isValidCode($code)) {
            throw new \InvalidArgumentException('code 格式非法（仅允许小写字母、数字、下划线、连字符，长度 2-64）。');
        }
        if ($name === '') {
            throw new \InvalidArgumentException('Skill 名称不能为空。');
        }
        if (trim($contentMd) === '') {
            throw new \InvalidArgumentException('Skill Markdown 内容不能为空。');
        }
        if (strlen($contentMd) > SkillMarkdownParser::MAX_CONTENT_BYTES) {
            throw new \InvalidArgumentException('Skill 内容不能超过 256 KB。');
        }

        $risk = SkillMarkdownParser::scanContentRisks($contentMd);
        $now = time();

        if ($id > 0) {
            $model = AiSkill::find($id);
            if (!$model) {
                throw new \InvalidArgumentException('Skill 不存在。');
            }
            if ($tenantId > 0 && (int)$model['tenant_id'] !== $tenantId) {
                throw new \InvalidArgumentException('无权修改平台或其他租户的 Skill。');
            }
        } else {
            $exists = AiSkill::where([
                'tenant_id' => $tenantId,
                'app_code' => $appCode,
                'code' => $code,
            ])->find();
            if ($exists) {
                throw new \InvalidArgumentException('当前作用域下已存在相同 code 的 Skill。');
            }
            $model = new AiSkill();
            $model->tenant_id = $tenantId;
            $model->source = (string)($params['source'] ?? ($tenantId > 0 ? 'tenant' : 'platform'));
            $model->parent_id = (int)($params['parent_id'] ?? 0);
            $model->create_time = $now;
        }

        $model->app_code = $appCode;
        $model->code = $code;
        $model->name = mb_substr($name, 0, 128, 'UTF-8');
        $model->category = mb_substr(trim((string)($params['category'] ?? '通用')), 0, 64, 'UTF-8');
        $model->summary = mb_substr(trim((string)($params['summary'] ?? '')), 0, 500, 'UTF-8');
        $model->content_md = $contentMd;
        $model->version = mb_substr(trim((string)($params['version'] ?? '1.0.0')), 0, 32, 'UTF-8');
        $model->is_public = $tenantId === 0 ? (int)($params['is_public'] ?? 1) : 0;
        $model->status = (int)($params['status'] ?? 1);
        $model->risk_status = $risk['risk_status'];
        $model->sort = (int)($params['sort'] ?? 0);
        if (!empty($params['source_path'])) {
            $model->source_path = mb_substr((string)$params['source_path'], 0, 255, 'UTF-8');
        }
        $meta = is_array($params['meta_json'] ?? null) ? $params['meta_json'] : (is_array($model->meta_json) ? $model->meta_json : []);
        $meta['warnings'] = $risk['warnings'];
        $model->meta_json = $meta;
        $model->update_time = $now;
        $model->save();

        return $model->toArray();
    }

    public static function toggleStatus(int $id, int $status, int $tenantId = 0): array
    {
        $model = AiSkill::find($id);
        if (!$model) {
            throw new \InvalidArgumentException('Skill 不存在。');
        }
        if ($tenantId > 0 && (int)$model['tenant_id'] !== $tenantId) {
            throw new \InvalidArgumentException('无权操作该 Skill。');
        }
        $model->status = $status ? 1 : 0;
        $model->update_time = time();
        $model->save();
        return $model->toArray();
    }

    public static function delete(int $id, int $tenantId = 0): void
    {
        $model = AiSkill::find($id);
        if (!$model) {
            throw new \InvalidArgumentException('Skill 不存在。');
        }
        if ($tenantId > 0 && (int)$model['tenant_id'] !== $tenantId) {
            throw new \InvalidArgumentException('无权删除该 Skill。');
        }
        $model->delete();
    }

    /**
     * Clone a public platform Skill into a tenant's own editable override record.
     *
     * @return array<string, mixed>
     */
    public static function forkToTenant(int $platformSkillId, int $tenantId): array
    {
        if ($tenantId <= 0) {
            throw new \InvalidArgumentException('租户身份无效。');
        }
        $source = AiSkill::where(['id' => $platformSkillId, 'tenant_id' => 0, 'is_public' => 1])->find();
        if (!$source) {
            throw new \InvalidArgumentException('平台 Skill 不存在或未对租户开放。');
        }

        $existing = AiSkill::where([
            'tenant_id' => $tenantId,
            'app_code' => $source['app_code'],
            'code' => $source['code'],
        ])->find();
        if ($existing) {
            return $existing->toArray();
        }

        return self::save([
            'app_code' => $source['app_code'],
            'code' => $source['code'],
            'name' => $source['name'],
            'category' => $source['category'],
            'summary' => $source['summary'],
            'content_md' => $source['content_md'],
            'source' => 'tenant',
            'source_path' => 'fork:' . $source['id'],
            'parent_id' => (int)$source['id'],
            'version' => $source['version'],
            'status' => 1,
            'sort' => (int)$source['sort'],
            'meta_json' => is_array($source['meta_json']) ? $source['meta_json'] : [],
        ], $tenantId);
    }

    /**
     * Scan standardized directories and upsert built-in skills into the platform DB table (tenant_id = 0).
     * Never overwrites tenant custom skills or manually edited platform skills (`source != 'builtin'`).
     *
     * @return array{scanned: int, created: int, updated: int, skipped: int}
     */
    public static function syncBuiltinToDb(?string $appCode = null): array
    {
        $registry = new SkillDirectoryRegistry();
        $items = $registry->scanAll($appCode);
        $created = 0;
        $updated = 0;
        $skipped = 0;
        $now = time();

        foreach ($items as $item) {
            $existing = AiSkill::where([
                'tenant_id' => 0,
                'app_code' => $item['app_code'],
                'code' => $item['code'],
            ])->find();

            if (!$existing) {
                $model = new AiSkill();
                $model->tenant_id = 0;
                $model->app_code = $item['app_code'];
                $model->code = $item['code'];
                $model->name = $item['name'];
                $model->category = $item['category'];
                $model->summary = $item['summary'];
                $model->content_md = $item['content_md'];
                $model->source = 'builtin';
                $model->source_path = $item['source_path'];
                $model->parent_id = 0;
                $model->version = $item['version'];
                $model->is_public = 1;
                $model->status = 1;
                $model->risk_status = $item['risk_status'];
                $model->sort = $item['sort'];
                $model->meta_json = $item['meta_json'];
                $model->create_time = $now;
                $model->update_time = $now;
                $model->save();
                $created++;
                continue;
            }

            if ((string)$existing['source'] !== 'builtin') {
                $skipped++;
                continue;
            }

            $existing->name = $item['name'];
            $existing->category = $item['category'];
            $existing->summary = $item['summary'];
            $existing->content_md = $item['content_md'];
            $existing->source_path = $item['source_path'];
            $existing->version = $item['version'];
            $existing->risk_status = $item['risk_status'];
            $existing->meta_json = $item['meta_json'];
            $existing->update_time = $now;
            $existing->save();
            $updated++;
        }

        return [
            'scanned' => count($items),
            'created' => $created,
            'updated' => $updated,
            'skipped' => $skipped,
        ];
    }

    /**
     * Import a third-party Markdown string into DB as draft/pending review (or active when clean & requested).
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    public static function importMarkdown(string $rawMarkdown, array $overrides = [], int $tenantId = 0): array
    {
        $payload = SkillPackageImporter::fromMarkdown($rawMarkdown, $overrides);
        return self::save($payload, $tenantId);
    }

    /**
     * Import a third-party .zip Skill pack into DB safely.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    public static function importZip(string $zipPath, array $overrides = [], int $tenantId = 0): array
    {
        $payload = SkillPackageImporter::fromZip($zipPath, $overrides);
        return self::save($payload, $tenantId);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function toAgentSummary(array $row): array
    {
        return [
            'code' => (string)$row['code'],
            'app_code' => (string)$row['app_code'],
            'name' => (string)$row['name'],
            'category' => (string)($row['category'] ?? ''),
            'summary' => (string)($row['summary'] ?? ''),
            'version' => (string)($row['version'] ?? '1.0.0'),
            'source' => (string)($row['source'] ?? 'platform'),
            'scope' => (int)($row['tenant_id'] ?? 0) > 0 ? 'tenant' : 'platform',
            'sort' => (int)($row['sort'] ?? 0),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function toAgentDetail(array $row): array
    {
        $summary = self::toAgentSummary($row);
        $summary['content_md'] = (string)($row['content_md'] ?? '');
        return $summary;
    }
}
