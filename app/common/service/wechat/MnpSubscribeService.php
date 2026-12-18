<?php

namespace app\common\service\wechat;

use app\common\enum\user\UserTerminalEnum;
use app\common\service\PointUnitService;
use think\facade\Cache;
use think\facade\Db;
use think\facade\Log;

/**
 * Full lifecycle manager for mini-program subscribe message templates,
 * user one-time subscription quotas, and asynchronous idempotent delivery.
 */
final class MnpSubscribeService
{
    public const CONFIG_TYPE = 'mnp_subscribe';
    public const CONFIG_NAME = 'settings';

    public const STATUS_PENDING = 0;
    public const STATUS_SENDING = 1;
    public const STATUS_SENT = 2;
    public const STATUS_FAILED = 3;
    public const STATUS_SKIPPED = 4;

    public static function defaultSettings(): array
    {
        return [
            'enabled' => 1,
            'reject_cooldown_hours' => 12,
            'miniprogram_state' => 'formal',
            'member_expire_advance_days' => 3,
        ];
    }

    public static function settings(int $tenantId): array
    {
        $saved = MnpSubscribeTokenService::tenantConfigValue($tenantId, self::CONFIG_TYPE, self::CONFIG_NAME, []);
        $defaults = self::defaultSettings();
        if (!is_array($saved)) {
            return $defaults;
        }
        $state = (string)($saved['miniprogram_state'] ?? $defaults['miniprogram_state']);
        return [
            'enabled' => (int)($saved['enabled'] ?? $defaults['enabled']) ? 1 : 0,
            'reject_cooldown_hours' => max(0, min(168, (int)($saved['reject_cooldown_hours'] ?? $defaults['reject_cooldown_hours']))),
            'miniprogram_state' => in_array($state, ['formal', 'trial', 'developer'], true)
                ? $state
                : 'formal',
            'member_expire_advance_days' => max(1, min(30, (int)($saved['member_expire_advance_days'] ?? $defaults['member_expire_advance_days']))),
        ];
    }

    public static function saveSettings(int $tenantId, array $input): array
    {
        $current = self::settings($tenantId);
        $next = [
            'enabled' => isset($input['enabled']) ? ((int)$input['enabled'] ? 1 : 0) : $current['enabled'],
            'reject_cooldown_hours' => isset($input['reject_cooldown_hours'])
                ? max(0, min(168, (int)$input['reject_cooldown_hours']))
                : $current['reject_cooldown_hours'],
            'miniprogram_state' => isset($input['miniprogram_state']) && in_array((string)$input['miniprogram_state'], ['formal', 'trial', 'developer'], true)
                ? (string)$input['miniprogram_state']
                : $current['miniprogram_state'],
            'member_expire_advance_days' => isset($input['member_expire_advance_days'])
                ? max(1, min(30, (int)$input['member_expire_advance_days']))
                : $current['member_expire_advance_days'],
        ];
        MnpSubscribeTokenService::setTenantConfigValue($tenantId, self::CONFIG_TYPE, self::CONFIG_NAME, $next);
        return $next;
    }

    /**
     * Tenant admin overview for the "消息模板通知" tab.
     */
    public static function overview(int $tenantId): array
    {
        MnpSchemaService::ensureTables();
        $ctx = MnpSubscribeTokenService::resolveContext($tenantId);
        $appid = (string)$ctx['appid'];
        $settings = self::settings($tenantId);

        $rows = [];
        if ($appid !== '') {
            $dbRows = Db::name('tenant_mnp_subscribe_template')
                ->where(['tenant_id' => $tenantId, 'appid' => $appid])
                ->select()
                ->toArray();
            foreach ($dbRows as $r) {
                $rows[(string)$r['scene_key']] = $r;
            }
        }

        // Detect whether templates exist under an older appid (account switched warning)
        $otherAppCount = $appid !== ''
            ? (int)Db::name('tenant_mnp_subscribe_template')
                ->where('tenant_id', $tenantId)
                ->where('appid', '<>', $appid)
                ->where('tmpl_id', '<>', '')
                ->count()
            : 0;

        $scenes = [];
        foreach (MnpSubscribeSceneCatalog::all() as $key => $meta) {
            $row = $rows[$key] ?? null;
            $mapping = [];
            if ($row && !empty($row['field_mapping_json'])) {
                $decoded = json_decode((string)$row['field_mapping_json'], true);
                if (is_array($decoded)) {
                    $mapping = $decoded;
                }
            }
            $scenes[] = [
                'scene_key' => $key,
                'group_key' => $meta['group_key'],
                'group_name' => $meta['group_name'],
                'name' => $meta['name'],
                'description' => $meta['description'],
                'subscribe_trigger_hint' => $meta['subscribe_trigger_hint'],
                'available_vars' => $meta['available_vars'],
                'default_page' => $meta['default_page'],
                'status' => $row ? (int)$row['status'] : 0,
                'source_mode' => $row ? (string)$row['source_mode'] : 'manual',
                'tmpl_id' => $row ? (string)$row['tmpl_id'] : '',
                'wechat_tid' => $row ? (string)$row['wechat_tid'] : '',
                'title' => $row && (string)$row['title'] !== '' ? (string)$row['title'] : $meta['name'],
                'template_content' => $row ? (string)($row['template_content'] ?? '') : '',
                'field_mapping' => $mapping,
                'page_path' => $row && (string)$row['page_path'] !== '' ? (string)$row['page_path'] : $meta['default_page'],
                'miniprogram_state' => $row && (string)$row['miniprogram_state'] !== '' ? (string)$row['miniprogram_state'] : $settings['miniprogram_state'],
                'configured' => $row !== null && trim((string)$row['tmpl_id']) !== '',
                'update_time' => $row ? (int)$row['update_time'] : 0,
            ];
        }

        return [
            'mode' => $ctx['mode'],
            'appid' => $appid,
            'authorizer_name' => $ctx['authorizer_name'],
            'can_call_wechat_api' => (bool)$ctx['can_call_wechat_api'],
            'switched_appid_notice' => $otherAppCount > 0 && count($rows) === 0,
            'settings' => $settings,
            'scenes' => $scenes,
        ];
    }

    public static function saveScene(int $tenantId, array $input): array
    {
        MnpSchemaService::ensureTables();
        $sceneKey = trim((string)($input['scene_key'] ?? ''));
        $meta = MnpSubscribeSceneCatalog::get($sceneKey);
        if (!$meta) {
            throw new \InvalidArgumentException('不支持的通知场景：' . $sceneKey);
        }
        $ctx = MnpSubscribeTokenService::resolveContext($tenantId);
        $appid = trim((string)($input['appid'] ?? $ctx['appid']));
        if ($appid === '') {
            throw new \RuntimeException('请先在基本配置中填写小程序 AppID 或完成开放平台授权');
        }

        $tmplId = trim((string)($input['tmpl_id'] ?? ''));
        $status = (int)($input['status'] ?? 0) ? 1 : 0;
        if ($status === 1 && $tmplId === '') {
            throw new \InvalidArgumentException('开启通知前请先填写或一键获取模板 ID');
        }

        $mappingInput = $input['field_mapping'] ?? [];
        if (is_string($mappingInput)) {
            $decoded = json_decode($mappingInput, true);
            $mappingInput = is_array($decoded) ? $decoded : [];
        }
        $cleanMapping = [];
        foreach ((array)$mappingInput as $row) {
            if (!is_array($row)) {
                continue;
            }
            $k = trim((string)($row['key'] ?? ''));
            if ($k === '') {
                continue;
            }
            $rule = trim((string)($row['rule'] ?? ''));
            if ($rule === '') {
                $rule = strtolower(preg_replace('/[0-9]+$/', '', $k) ?: 'thing');
            }
            $cleanMapping[] = [
                'key' => $k,
                'label' => trim((string)($row['label'] ?? $k)),
                'rule' => strtolower($rule),
                'value' => trim((string)($row['value'] ?? '')),
            ];
        }

        $state = (string)($input['miniprogram_state'] ?? 'formal');
        if (!in_array($state, ['formal', 'trial', 'developer'], true)) {
            $state = 'formal';
        }
        $sourceMode = (string)($input['source_mode'] ?? 'manual');
        if (!in_array($sourceMode, ['auto', 'sync', 'manual'], true)) {
            $sourceMode = 'manual';
        }

        $pagePath = trim((string)($input['page_path'] ?? $meta['default_page']));
        $title = trim((string)($input['title'] ?? $meta['name']));
        $templateContent = (string)($input['template_content'] ?? '');
        $wechatTid = trim((string)($input['wechat_tid'] ?? ''));

        $now = time();
        $existing = Db::name('tenant_mnp_subscribe_template')
            ->where(['tenant_id' => $tenantId, 'appid' => $appid, 'scene_key' => $sceneKey])
            ->find();

        $data = [
            'group_key' => $meta['group_key'],
            'status' => $status,
            'source_mode' => $sourceMode,
            'tmpl_id' => $tmplId,
            'wechat_tid' => $wechatTid,
            'title' => mb_substr($title, 0, 128, 'UTF-8'),
            'template_content' => $templateContent,
            'field_mapping_json' => json_encode($cleanMapping, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'page_path' => mb_substr($pagePath, 0, 255, 'UTF-8'),
            'miniprogram_state' => $state,
            'update_time' => $now,
        ];

        if ($existing) {
            Db::name('tenant_mnp_subscribe_template')
                ->where('id', (int)$existing['id'])
                ->update($data);
        } else {
            Db::name('tenant_mnp_subscribe_template')->insert($data + [
                'tenant_id' => $tenantId,
                'appid' => $appid,
                'scene_key' => $sceneKey,
                'create_time' => $now,
            ]);
        }

        return ['scene_key' => $sceneKey, 'tmpl_id' => $tmplId, 'status' => $status, 'field_mapping' => $cleanMapping];
    }

    /**
     * Intelligent 3-tier one-click auto setup for one or multiple scenes:
     * 1) Reuse matching template from WeChat "My Templates" (gettemplate)
     * 2) Search WeChat public template library under tenant's active categories (getcategory + getpubtemplatetitles)
     * 3) Auto-pick 2~5 keywords (getpubtemplatekeywords), call addtemplate, parse fields, and bind
     */
    public static function autoSetup(int $tenantId, array $sceneKeys = []): array
    {
        MnpSchemaService::ensureTables();
        $ctx = MnpSubscribeTokenService::resolveContext($tenantId);
        if (!$ctx['can_call_wechat_api']) {
            throw new \RuntimeException('请先完成小程序授权绑定或手动配置 AppID 与 AppSecret 后再使用一键获取');
        }
        $appid = (string)$ctx['appid'];
        $targets = $sceneKeys
            ? array_values(array_intersect($sceneKeys, MnpSubscribeSceneCatalog::sceneKeys()))
            : MnpSubscribeSceneCatalog::sceneKeys();

        if (!$targets) {
            throw new \InvalidArgumentException('请选择需要获取的通知场景');
        }

        $myTemplates = MnpSubscribeWechatClient::getMyTemplates($tenantId);
        $categories = null;
        $publicTitles = null;
        $results = [];

        foreach ($targets as $sceneKey) {
            $meta = MnpSubscribeSceneCatalog::get($sceneKey);
            if (!$meta) {
                continue;
            }
            try {
                // Tier 1: Match existing private template in "My Templates"
                $matchedMine = self::matchTemplateByKeywords($myTemplates, (array)$meta['title_keywords']);
                if ($matchedMine !== null) {
                    $content = (string)($matchedMine['content'] ?? '');
                    $mapping = MnpSubscribeFormatter::autoBuildMapping($sceneKey, $content);
                    self::saveScene($tenantId, [
                        'scene_key' => $sceneKey,
                        'appid' => $appid,
                        'tmpl_id' => (string)$matchedMine['priTmplId'],
                        'title' => (string)($matchedMine['title'] ?? $meta['name']),
                        'template_content' => $content,
                        'field_mapping' => $mapping,
                        'source_mode' => 'auto',
                        'status' => 1,
                        'page_path' => $meta['default_page'],
                    ]);
                    $results[] = [
                        'scene_key' => $sceneKey,
                        'name' => $meta['name'],
                        'outcome' => 'reused',
                        'tmpl_id' => (string)$matchedMine['priTmplId'],
                        'title' => (string)($matchedMine['title'] ?? ''),
                        'message' => '已自动复用微信「我的模板」并生成字段映射',
                    ];
                    continue;
                }

                // Tier 2: Load categories & public template titles once lazily
                if ($categories === null) {
                    $categories = self::loadCategories($tenantId, $appid);
                }
                $catIds = array_values(array_filter(array_map(static fn($c) => (string)($c['id'] ?? ''), $categories)));
                if (!$catIds) {
                    $results[] = [
                        'scene_key' => $sceneKey,
                        'name' => $meta['name'],
                        'outcome' => 'failed',
                        'message' => '当前小程序暂无可用服务类目，请先在「小程序类目」配置类目或改用手动填写模板ID',
                    ];
                    continue;
                }

                if ($publicTitles === null) {
                    $publicTitles = self::loadPublicTitles($tenantId, $catIds, $appid);
                }

                $candidates = self::findPublicCandidates($publicTitles, (array)$meta['title_keywords']);
                if (!$candidates) {
                    $results[] = [
                        'scene_key' => $sceneKey,
                        'name' => $meta['name'],
                        'outcome' => 'need_pick',
                        'candidates' => array_slice($publicTitles, 0, 15),
                        'message' => '当前类目下未找到标题精确匹配的公共模板，请从公共模板库手动挑选或直接填写模板ID',
                    ];
                    continue;
                }

                // Tier 3: Pick highest-scoring public template, resolve keywords, create via addtemplate
                $best = $candidates[0];
                $tid = (string)($best['tid'] ?? '');
                $keywords = MnpSubscribeWechatClient::getPubTemplateKeywords($tenantId, $tid);
                $kidList = MnpSubscribeFormatter::pickKidList($sceneKey, $keywords);
                if (count($kidList) < 2) {
                    $results[] = [
                        'scene_key' => $sceneKey,
                        'name' => $meta['name'],
                        'outcome' => 'need_pick',
                        'candidates' => array_slice($candidates, 0, 10),
                        'message' => '公共模板关键词不足，请手动选择字段创建',
                    ];
                    continue;
                }

                $priTmplId = MnpSubscribeWechatClient::addTemplate($tenantId, $tid, $kidList, $meta['name']);
                // Refresh "My Templates" to parse exact content & {{key.DATA}}
                $myTemplates = MnpSubscribeWechatClient::getMyTemplates($tenantId);
                $createdRow = null;
                foreach ($myTemplates as $tpl) {
                    if ((string)($tpl['priTmplId'] ?? '') === $priTmplId) {
                        $createdRow = $tpl;
                        break;
                    }
                }
                $content = (string)($createdRow['content'] ?? '');
                $mapping = $content !== '' ? MnpSubscribeFormatter::autoBuildMapping($sceneKey, $content) : [];

                self::saveScene($tenantId, [
                    'scene_key' => $sceneKey,
                    'appid' => $appid,
                    'tmpl_id' => $priTmplId,
                    'wechat_tid' => $tid,
                    'title' => (string)($createdRow['title'] ?? $best['title'] ?? $meta['name']),
                    'template_content' => $content,
                    'field_mapping' => $mapping,
                    'source_mode' => 'auto',
                    'status' => 1,
                    'page_path' => $meta['default_page'],
                ]);

                $results[] = [
                    'scene_key' => $sceneKey,
                    'name' => $meta['name'],
                    'outcome' => 'created',
                    'tmpl_id' => $priTmplId,
                    'wechat_tid' => $tid,
                    'title' => (string)($createdRow['title'] ?? $best['title'] ?? ''),
                    'message' => '已一键向微信添加模板并自动完成字段映射',
                ];
            } catch (\Throwable $e) {
                $results[] = [
                    'scene_key' => $sceneKey,
                    'name' => $meta['name'],
                    'outcome' => 'failed',
                    'message' => $e->getMessage(),
                ];
            }
        }

        return [
            'appid' => $appid,
            'mode' => $ctx['mode'],
            'results' => $results,
        ];
    }

    public static function createFromPublic(int $tenantId, string $sceneKey, string $tid, array $kidList, string $sceneDesc = ''): array
    {
        MnpSchemaService::ensureTables();
        $meta = MnpSubscribeSceneCatalog::get($sceneKey);
        if (!$meta) {
            throw new \InvalidArgumentException('无效通知场景');
        }
        $ctx = MnpSubscribeTokenService::resolveContext($tenantId);
        $priTmplId = MnpSubscribeWechatClient::addTemplate($tenantId, $tid, $kidList, $sceneDesc ?: $meta['name']);
        $myTemplates = MnpSubscribeWechatClient::getMyTemplates($tenantId);
        $created = null;
        foreach ($myTemplates as $tpl) {
            if ((string)($tpl['priTmplId'] ?? '') === $priTmplId) {
                $created = $tpl;
                break;
            }
        }
        $content = (string)($created['content'] ?? '');
        $mapping = $content !== '' ? MnpSubscribeFormatter::autoBuildMapping($sceneKey, $content) : [];

        return self::saveScene($tenantId, [
            'scene_key' => $sceneKey,
            'appid' => (string)$ctx['appid'],
            'tmpl_id' => $priTmplId,
            'wechat_tid' => $tid,
            'title' => (string)($created['title'] ?? $meta['name']),
            'template_content' => $content,
            'field_mapping' => $mapping,
            'source_mode' => 'auto',
            'status' => 1,
            'page_path' => $meta['default_page'],
        ]);
    }

    public static function bindFromMyTemplate(int $tenantId, string $sceneKey, string $priTmplId): array
    {
        MnpSchemaService::ensureTables();
        $meta = MnpSubscribeSceneCatalog::get($sceneKey);
        if (!$meta) {
            throw new \InvalidArgumentException('无效通知场景');
        }
        $ctx = MnpSubscribeTokenService::resolveContext($tenantId);
        $myTemplates = MnpSubscribeWechatClient::getMyTemplates($tenantId);
        $found = null;
        foreach ($myTemplates as $tpl) {
            if ((string)($tpl['priTmplId'] ?? '') === trim($priTmplId)) {
                $found = $tpl;
                break;
            }
        }
        if ($found === null) {
            throw new \RuntimeException('未在微信「我的模板」中找到该模板 ID');
        }
        $content = (string)($found['content'] ?? '');
        $mapping = MnpSubscribeFormatter::autoBuildMapping($sceneKey, $content);

        return self::saveScene($tenantId, [
            'scene_key' => $sceneKey,
            'appid' => (string)$ctx['appid'],
            'tmpl_id' => (string)$found['priTmplId'],
            'title' => (string)($found['title'] ?? $meta['name']),
            'template_content' => $content,
            'field_mapping' => $mapping,
            'source_mode' => 'sync',
            'status' => 1,
            'page_path' => $meta['default_page'],
        ]);
    }

    public static function searchPublicTemplates(int $tenantId, string $keyword = '', int $page = 1, int $limit = 30): array
    {
        $ctx = MnpSubscribeTokenService::resolveContext($tenantId);
        $appid = (string)($ctx['appid'] ?? '');
        $categories = self::loadCategories($tenantId, $appid);
        $catIds = array_values(array_filter(array_map(static fn($c) => (string)($c['id'] ?? ''), $categories)));
        if (!$catIds) {
            return ['categories' => [], 'lists' => [], 'count' => 0];
        }
        if (trim($keyword) === '') {
            $start = max(0, ($page - 1) * $limit);
            $res = MnpSubscribeWechatClient::getPubTemplateTitles($tenantId, $catIds, $start, $limit);
            return [
                'categories' => $categories,
                'lists' => $res['data'],
                'count' => $res['count'],
            ];
        }
        // Scan up to 3 pages (90 templates) for keyword filtering (cached 10 minutes per tenant/appid/categories)
        $all = self::loadPublicTitles($tenantId, $catIds, $appid);
        $needle = mb_strtolower(trim($keyword), 'UTF-8');
        $filtered = array_values(array_filter($all, static function (array $item) use ($needle): bool {
            return mb_stripos((string)($item['title'] ?? ''), $needle) !== false
                || (string)($item['tid'] ?? '') === $needle;
        }));
        return [
            'categories' => $categories,
            'lists' => $filtered,
            'count' => count($filtered),
        ];
    }

    /**
     * Compact config exposed in `/api/index/config` so mini-program can synchronously
     * invoke `uni.requestSubscribeMessage` inside user tap gestures without awaiting network!
     */
    public static function publicConfigForMiniapp(int $tenantId): array
    {
        try {
            MnpSchemaService::ensureTables();
        } catch (\Throwable) {
            return ['enabled' => 0, 'appid' => '', 'reject_cooldown_hours' => 12, 'groups' => []];
        }
        $settings = self::settings($tenantId);
        if (!$settings['enabled']) {
            return [
                'enabled' => 0,
                'appid' => '',
                'reject_cooldown_hours' => $settings['reject_cooldown_hours'],
                'groups' => [],
            ];
        }
        $ctx = MnpSubscribeTokenService::resolveContext($tenantId);
        $appid = (string)$ctx['appid'];
        if ($appid === '') {
            return [
                'enabled' => 0,
                'appid' => '',
                'reject_cooldown_hours' => $settings['reject_cooldown_hours'],
                'groups' => [],
            ];
        }

        $rows = Db::name('tenant_mnp_subscribe_template')
            ->where(['tenant_id' => $tenantId, 'appid' => $appid, 'status' => 1])
            ->where('tmpl_id', '<>', '')
            ->field('scene_key,group_key,tmpl_id,title')
            ->select()
            ->toArray();

        $groups = [];
        foreach ($rows as $r) {
            $g = (string)$r['group_key'];
            $groups[$g] ??= [];
            // WeChat allows at most 3 tmplIds per requestSubscribeMessage call
            if (count($groups[$g]) < 3) {
                $groups[$g][] = [
                    'scene_key' => (string)$r['scene_key'],
                    'tmpl_id' => (string)$r['tmpl_id'],
                    'title' => (string)$r['title'],
                ];
            }
        }

        return [
            'enabled' => count($rows) > 0 ? 1 : 0,
            'appid' => $appid,
            'reject_cooldown_hours' => $settings['reject_cooldown_hours'],
            'groups' => $groups,
        ];
    }

    /**
     * Records user's subscription decisions from `uni.requestSubscribeMessage` callback.
     *
     * @param array<string, string> $results Map of tmplId => 'accept'|'reject'|'ban'|'filter'
     */
    public static function reportSubscribe(int $tenantId, int $userId, array $results): array
    {
        MnpSchemaService::ensureTables();
        if ($tenantId <= 0 || $userId <= 0 || !$results) {
            return ['updated' => 0];
        }
        $ctx = MnpSubscribeTokenService::resolveContext($tenantId);
        $appid = (string)$ctx['appid'];
        if ($appid === '') {
            return ['updated' => 0];
        }
        $openid = self::resolveUserOpenid($tenantId, $userId);
        $templates = Db::name('tenant_mnp_subscribe_template')
            ->where(['tenant_id' => $tenantId, 'appid' => $appid])
            ->whereIn('tmpl_id', array_keys($results))
            ->select()
            ->toArray();

        $byTmpl = [];
        foreach ($templates as $t) {
            $byTmpl[(string)$t['tmpl_id']][] = (string)$t['scene_key'];
        }

        $now = time();
        $updated = 0;
        foreach ($results as $tmplId => $decision) {
            $decision = strtolower(trim((string)$decision));
            if (!in_array($decision, ['accept', 'reject', 'ban', 'filter', 'acceptwithaudio', 'acceptwithforcepush'], true)) {
                continue;
            }
            $isAccept = str_starts_with($decision, 'accept');
            $sceneKeys = $byTmpl[(string)$tmplId] ?? [];
            foreach ($sceneKeys as $sceneKey) {
                $existing = Db::name('tenant_mnp_subscribe_quota')
                    ->where([
                        'tenant_id' => $tenantId,
                        'appid' => $appid,
                        'user_id' => $userId,
                        'scene_key' => $sceneKey,
                        'tmpl_id' => (string)$tmplId,
                    ])
                    ->find();
                if ($existing) {
                    $nextRemain = $isAccept
                        ? min(999, (int)$existing['remain_count'] + 1)
                        : (int)$existing['remain_count'];
                    Db::name('tenant_mnp_subscribe_quota')
                        ->where('id', (int)$existing['id'])
                        ->update([
                            'openid' => $openid !== '' ? $openid : (string)$existing['openid'],
                            'remain_count' => $nextRemain,
                            'last_status' => $isAccept ? 'accept' : $decision,
                            'last_subscribe_time' => $now,
                            'update_time' => $now,
                        ]);
                } else {
                    Db::name('tenant_mnp_subscribe_quota')->insert([
                        'tenant_id' => $tenantId,
                        'appid' => $appid,
                        'user_id' => $userId,
                        'openid' => $openid,
                        'scene_key' => $sceneKey,
                        'tmpl_id' => (string)$tmplId,
                        'remain_count' => $isAccept ? 1 : 0,
                        'last_status' => $isAccept ? 'accept' : $decision,
                        'last_subscribe_time' => $now,
                        'last_send_time' => 0,
                        'create_time' => $now,
                        'update_time' => $now,
                    ]);
                }
                $updated++;
            }
        }
        return ['updated' => $updated];
    }

    public static function userQuotaSummary(int $tenantId, int $userId): array
    {
        MnpSchemaService::ensureTables();
        $ctx = MnpSubscribeTokenService::resolveContext($tenantId);
        $appid = (string)$ctx['appid'];
        if ($appid === '' || $userId <= 0) {
            return [];
        }
        $rows = Db::name('tenant_mnp_subscribe_quota')
            ->where(['tenant_id' => $tenantId, 'appid' => $appid, 'user_id' => $userId])
            ->field('scene_key,tmpl_id,remain_count,last_status,last_subscribe_time,last_send_time')
            ->select()
            ->toArray();
        $out = [];
        foreach ($rows as $r) {
            $out[(string)$r['scene_key']] = $r;
        }
        return $out;
    }

    /**
     * Non-blocking, idempotent enqueue invoked from business terminal hooks.
     * Never throws exceptions into payment/task callers.
     */
    public static function enqueue(
        int $tenantId,
        int $userId,
        string $sceneKey,
        string $bizType,
        string $bizId,
        array $vars,
        ?string $pageOverride = null,
        bool $dispatchImmediately = false
    ): ?int {
        try {
            if ($tenantId <= 0 || $userId <= 0 || $sceneKey === '') {
                return null;
            }
            MnpSchemaService::ensureTables();
            $settings = self::settings($tenantId);
            if (!$settings['enabled']) {
                return null;
            }
            $ctx = MnpSubscribeTokenService::resolveContext($tenantId);
            $appid = (string)$ctx['appid'];
            if (!$ctx['can_call_wechat_api'] || $appid === '') {
                return null;
            }
            $tpl = Db::name('tenant_mnp_subscribe_template')
                ->where([
                    'tenant_id' => $tenantId,
                    'appid' => $appid,
                    'scene_key' => $sceneKey,
                    'status' => 1,
                ])
                ->find();
            if (!$tpl || trim((string)$tpl['tmpl_id']) === '') {
                return null;
            }

            $openid = self::resolveUserOpenid($tenantId, $userId);
            if ($openid === '') {
                return null;
            }

            // Only enqueue if user holds at least 1 unused subscription quota
            $quota = Db::name('tenant_mnp_subscribe_quota')
                ->where([
                    'tenant_id' => $tenantId,
                    'appid' => $appid,
                    'user_id' => $userId,
                    'scene_key' => $sceneKey,
                    'tmpl_id' => (string)$tpl['tmpl_id'],
                ])
                ->find();
            if (!$quota || (int)$quota['remain_count'] <= 0) {
                return null;
            }

            $idempotencyKey = md5($tenantId . ':' . $appid . ':' . $sceneKey . ':' . $bizType . ':' . $bizId);
            $exists = Db::name('tenant_mnp_subscribe_log')
                ->where('idempotency_key', $idempotencyKey)
                ->value('id');
            if ($exists) {
                return (int)$exists;
            }

            $mapping = json_decode((string)($tpl['field_mapping_json'] ?? '[]'), true);
            $dataPayload = MnpSubscribeFormatter::buildPayloadData(is_array($mapping) ? $mapping : [], $vars);
            if (!$dataPayload) {
                return null;
            }

            $pagePath = ltrim(trim((string)($pageOverride ?: $tpl['page_path'])), '/');
            $now = time();
            $logId = (int)Db::name('tenant_mnp_subscribe_log')->insertGetId([
                'tenant_id' => $tenantId,
                'appid' => $appid,
                'user_id' => $userId,
                'openid' => $openid,
                'scene_key' => $sceneKey,
                'tmpl_id' => (string)$tpl['tmpl_id'],
                'biz_type' => mb_substr($bizType, 0, 48, 'UTF-8'),
                'biz_id' => mb_substr($bizId, 0, 96, 'UTF-8'),
                'idempotency_key' => $idempotencyKey,
                'page_path' => mb_substr($pagePath, 0, 255, 'UTF-8'),
                'miniprogram_state' => (string)($tpl['miniprogram_state'] ?: $settings['miniprogram_state']),
                'payload_json' => json_encode($dataPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'status' => self::STATUS_PENDING,
                'attempts' => 0,
                'next_retry_time' => $now,
                'wechat_errcode' => 0,
                'wechat_errmsg' => '',
                'sent_time' => 0,
                'create_time' => $now,
                'update_time' => $now,
            ]);

            if ($dispatchImmediately && $logId > 0) {
                self::deliverSingleLog($logId);
            }
            return $logId;
        } catch (\Throwable $e) {
            Log::warning('MnpSubscribeService::enqueue skipped: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Dispatches pending/retryable subscribe messages in batches.
     */
    public static function dispatchPending(int $limit = 50): array
    {
        MnpSchemaService::ensureTables();
        $now = time();
        $rows = Db::name('tenant_mnp_subscribe_log')
            ->where('status', self::STATUS_PENDING)
            ->where('next_retry_time', '<=', $now)
            ->order('id asc')
            ->limit(max(1, min(200, $limit)))
            ->select()
            ->toArray();

        $stats = ['processed' => 0, 'sent' => 0, 'failed' => 0, 'retrying' => 0];
        foreach ($rows as $row) {
            $res = self::deliverSingleLog((int)$row['id']);
            if ($res === null) {
                continue;
            }
            $stats['processed']++;
            if ($res === self::STATUS_SENT) {
                $stats['sent']++;
            } elseif ($res === self::STATUS_PENDING) {
                $stats['retrying']++;
            } else {
                $stats['failed']++;
            }
        }
        return $stats;
    }

    public static function deliverSingleLog(int $logId): ?int
    {
        MnpSchemaService::ensureTables();
        $now = time();
        // Optimistic claim to prevent concurrent workers double-sending
        $claimed = Db::name('tenant_mnp_subscribe_log')
            ->where(['id' => $logId, 'status' => self::STATUS_PENDING])
            ->update(['status' => self::STATUS_SENDING, 'update_time' => $now]);
        if (!$claimed) {
            return null;
        }

        $row = Db::name('tenant_mnp_subscribe_log')->where('id', $logId)->find();
        if (!$row) {
            return null;
        }

        $tenantId = (int)$row['tenant_id'];
        $attempts = (int)$row['attempts'] + 1;
        $dataPayload = json_decode((string)($row['payload_json'] ?? '{}'), true);
        $payload = [
            'touser' => (string)$row['openid'],
            'template_id' => (string)$row['tmpl_id'],
            'data' => is_array($dataPayload) ? $dataPayload : [],
            'miniprogram_state' => (string)($row['miniprogram_state'] ?: 'formal'),
            'lang' => 'zh_CN',
        ];
        if (trim((string)$row['page_path']) !== '') {
            $payload['page'] = ltrim(trim((string)$row['page_path']), '/');
        }

        try {
            $res = MnpSubscribeWechatClient::sendSubscribeMessage($tenantId, $payload);
            $errcode = (int)($res['errcode'] ?? 0);
            $errmsg = (string)($res['errmsg'] ?? '');

            if ($errcode === 0) {
                Db::name('tenant_mnp_subscribe_log')->where('id', $logId)->update([
                    'status' => self::STATUS_SENT,
                    'attempts' => $attempts,
                    'wechat_errcode' => 0,
                    'wechat_errmsg' => 'ok',
                    'sent_time' => time(),
                    'update_time' => time(),
                ]);
                // Decrement one-time quota
                Db::name('tenant_mnp_subscribe_quota')
                    ->where([
                        'tenant_id' => $tenantId,
                        'appid' => (string)$row['appid'],
                        'user_id' => (int)$row['user_id'],
                        'scene_key' => (string)$row['scene_key'],
                        'tmpl_id' => (string)$row['tmpl_id'],
                    ])
                    ->where('remain_count', '>', 0)
                    ->dec('remain_count', 1)
                    ->update(['last_send_time' => time(), 'update_time' => time()]);
                return self::STATUS_SENT;
            }

            // 43101 means user refused or quota exhausted -> zero quota, do not retry
            if ($errcode === 43101) {
                Db::name('tenant_mnp_subscribe_quota')
                    ->where([
                        'tenant_id' => $tenantId,
                        'appid' => (string)$row['appid'],
                        'user_id' => (int)$row['user_id'],
                        'scene_key' => (string)$row['scene_key'],
                        'tmpl_id' => (string)$row['tmpl_id'],
                    ])
                    ->update(['remain_count' => 0, 'last_status' => 'reject', 'update_time' => time()]);
            }

            $retryable = in_array($errcode, [-1, 45009], true) && $attempts < 3;
            $nextStatus = $retryable ? self::STATUS_PENDING : self::STATUS_FAILED;
            Db::name('tenant_mnp_subscribe_log')->where('id', $logId)->update([
                'status' => $nextStatus,
                'attempts' => $attempts,
                'next_retry_time' => $retryable ? (time() + $attempts * 60) : 0,
                'wechat_errcode' => $errcode,
                'wechat_errmsg' => mb_substr(MnpSubscribeTokenService::translateWechatError($errcode, $errmsg), 0, 250, 'UTF-8'),
                'update_time' => time(),
            ]);
            return $nextStatus;
        } catch (\Throwable $e) {
            $retryable = $attempts < 3;
            $nextStatus = $retryable ? self::STATUS_PENDING : self::STATUS_FAILED;
            Db::name('tenant_mnp_subscribe_log')->where('id', $logId)->update([
                'status' => $nextStatus,
                'attempts' => $attempts,
                'next_retry_time' => $retryable ? (time() + $attempts * 60) : 0,
                'wechat_errcode' => (int)$e->getCode(),
                'wechat_errmsg' => mb_substr($e->getMessage(), 0, 250, 'UTF-8'),
                'update_time' => time(),
            ]);
            return $nextStatus;
        }
    }

    /**
     * Scans paid memberships expiring within each tenant's configured advance window
     * and idempotently enqueues `member_expire` reminders.
     */
    public static function scanMemberExpiring(int $tenantId = 0): int
    {
        MnpSchemaService::ensureTables();
        $enqueued = 0;
        try {
            $query = Db::name('tenant_mnp_subscribe_template')
                ->where(['scene_key' => MnpSubscribeSceneCatalog::SCENE_MEMBER_EXPIRE, 'status' => 1])
                ->where('tmpl_id', '<>', '');
            if ($tenantId > 0) {
                $query->where('tenant_id', $tenantId);
            }
            $templates = $query->select()->toArray();
            $now = time();

            foreach ($templates as $tpl) {
                $tid = (int)$tpl['tenant_id'];
                $settings = self::settings($tid);
                if (!$settings['enabled']) {
                    continue;
                }
                $advanceDays = max(1, (int)$settings['member_expire_advance_days']);
                $windowEnd = $now + $advanceDays * 86400;

                $members = Db::name('user_membership')
                    ->where('tenant_id', $tid)
                    ->where('expire_time', '>', $now)
                    ->where('expire_time', '<=', $windowEnd)
                    ->limit(200)
                    ->select()
                    ->toArray();

                foreach ($members as $m) {
                    $uid = (int)($m['user_id'] ?? 0);
                    $expireTime = (int)($m['expire_time'] ?? 0);
                    if ($uid <= 0 || $expireTime <= $now) {
                        continue;
                    }
                    $planName = trim((string)($m['plan_name'] ?? ''));
                    if ($planName === '' && !empty($m['plan_id'])) {
                        $planName = (string)Db::name('membership_plan')->where('id', (int)$m['plan_id'])->value('name');
                    }
                    $remainDays = max(1, (int)ceil(($expireTime - $now) / 86400));
                    $bizId = $uid . ':' . date('Ymd', $expireTime);
                    $id = self::enqueue($tid, $uid, MnpSubscribeSceneCatalog::SCENE_MEMBER_EXPIRE, 'membership_expire', $bizId, [
                        'plan_name' => $planName ?: '会员套餐',
                        'expire_time' => date('Y年m月d日 H:i', $expireTime),
                        'remain_days' => $remainDays . '天',
                        'remark' => '会员即将到期，续费享持续权益',
                    ]);
                    if ($id !== null) {
                        $enqueued++;
                    }
                }
            }
        } catch (\Throwable $e) {
            Log::warning('MnpSubscribeService::scanMemberExpiring warning: ' . $e->getMessage());
        }
        return $enqueued;
    }

    public static function sendTest(int $tenantId, string $sceneKey, string $target, array $vars = []): array
    {
        MnpSchemaService::ensureTables();
        $meta = MnpSubscribeSceneCatalog::get($sceneKey);
        if (!$meta) {
            throw new \InvalidArgumentException('无效通知场景');
        }
        $ctx = MnpSubscribeTokenService::resolveContext($tenantId);
        $appid = (string)$ctx['appid'];
        $tpl = Db::name('tenant_mnp_subscribe_template')
            ->where(['tenant_id' => $tenantId, 'appid' => $appid, 'scene_key' => $sceneKey])
            ->find();
        if (!$tpl || trim((string)$tpl['tmpl_id']) === '') {
            throw new \RuntimeException('该场景尚未配置模板 ID');
        }

        $openid = trim($target);
        if (ctype_digit($openid)) {
            $resolved = self::resolveUserOpenid($tenantId, (int)$openid);
            if ($resolved === '') {
                throw new \RuntimeException('未找到该用户ID对应的小程序 OpenID，请确认用户已在小程序登录');
            }
            $openid = $resolved;
        }
        if ($openid === '') {
            throw new \InvalidArgumentException('请填写测试接收者的用户ID或小程序 OpenID');
        }

        // Fill default examples for any missing vars
        $mergedVars = [];
        foreach ((array)$meta['available_vars'] as $v) {
            $mergedVars[(string)$v['key']] = (string)$v['example'];
        }
        foreach ($vars as $k => $v) {
            if ($v !== null && $v !== '') {
                $mergedVars[(string)$k] = (string)$v;
            }
        }
        $mapping = json_decode((string)($tpl['field_mapping_json'] ?? '[]'), true);
        $dataPayload = MnpSubscribeFormatter::buildPayloadData(is_array($mapping) ? $mapping : [], $mergedVars);
        if (!$dataPayload) {
            throw new \RuntimeException('该模板尚未配置任何字段映射，请先编辑字段映射');
        }

        $payload = [
            'touser' => $openid,
            'template_id' => (string)$tpl['tmpl_id'],
            'data' => $dataPayload,
            'miniprogram_state' => (string)($tpl['miniprogram_state'] ?: 'formal'),
            'lang' => 'zh_CN',
        ];
        if (trim((string)$tpl['page_path']) !== '') {
            $payload['page'] = ltrim(trim((string)$tpl['page_path']), '/');
        }

        $res = MnpSubscribeWechatClient::sendSubscribeMessage($tenantId, $payload);
        $errcode = (int)($res['errcode'] ?? 0);
        if ($errcode !== 0) {
            throw new \RuntimeException(
                MnpSubscribeTokenService::translateWechatError($errcode, (string)($res['errmsg'] ?? ''), (string)$ctx['mode'])
            );
        }
        return ['sent' => true, 'openid' => $openid, 'data' => $dataPayload];
    }

    public static function logs(int $tenantId, array $filters = []): array
    {
        MnpSchemaService::ensureTables();
        $page = max(1, (int)($filters['page_no'] ?? $filters['page'] ?? 1));
        $size = max(1, min(100, (int)($filters['page_size'] ?? $filters['size'] ?? 20)));

        $query = Db::name('tenant_mnp_subscribe_log')->where('tenant_id', $tenantId);
        if (!empty($filters['scene_key'])) {
            $query->where('scene_key', trim((string)$filters['scene_key']));
        }
        if (isset($filters['status']) && $filters['status'] !== '' && $filters['status'] !== null) {
            $query->where('status', (int)$filters['status']);
        }
        $count = (int)(clone $query)->count();
        $lists = $query->order('id desc')->page($page, $size)->select()->toArray();
        $catalog = MnpSubscribeSceneCatalog::all();
        foreach ($lists as &$item) {
            $item['scene_name'] = $catalog[(string)$item['scene_key']]['name'] ?? (string)$item['scene_key'];
            $item['payload'] = json_decode((string)($item['payload_json'] ?? '{}'), true) ?: [];
        }
        unset($item);

        return ['lists' => $lists, 'count' => $count, 'page_no' => $page, 'page_size' => $size];
    }

    public static function retryLog(int $tenantId, int $logId): array
    {
        MnpSchemaService::ensureTables();
        $row = Db::name('tenant_mnp_subscribe_log')
            ->where(['id' => $logId, 'tenant_id' => $tenantId])
            ->find();
        if (!$row) {
            throw new \RuntimeException('未找到发送记录');
        }
        Db::name('tenant_mnp_subscribe_log')->where('id', $logId)->update([
            'status' => self::STATUS_PENDING,
            'next_retry_time' => time(),
            'update_time' => time(),
        ]);
        $status = self::deliverSingleLog($logId);
        $latest = Db::name('tenant_mnp_subscribe_log')->where('id', $logId)->find();
        return ['status' => $status, 'log' => $latest];
    }

    public static function resolveUserOpenid(int $tenantId, int $userId): string
    {
        if ($userId <= 0) {
            return '';
        }
        $openid = (string)Db::name('user_auth')
            ->where([
                'tenant_id' => $tenantId,
                'user_id' => $userId,
                'terminal' => UserTerminalEnum::WECHAT_MMP,
            ])
            ->order('id desc')
            ->value('openid');
        return trim($openid);
    }

    private static function loadCategories(int $tenantId, string $appid = ''): array
    {
        $useCache = !MnpSubscribeWechatClient::hasTransportHook() && $appid !== '';
        $cacheKey = 'mnp_sub_cat_' . $tenantId . '_' . md5($appid);
        if ($useCache) {
            $cached = Cache::get($cacheKey);
            if (is_array($cached) && $cached !== []) {
                return $cached;
            }
        }
        $categories = MnpSubscribeWechatClient::getCategory($tenantId);
        if ($useCache && $categories !== []) {
            Cache::set($cacheKey, $categories, 600);
        }
        return $categories;
    }

    private static function loadPublicTitles(int $tenantId, array $catIds, string $appid = ''): array
    {
        $sortedIds = array_values(array_unique(array_filter(array_map('strval', $catIds), static fn($v) => $v !== '')));
        sort($sortedIds);
        $useCache = !MnpSubscribeWechatClient::hasTransportHook() && $appid !== '' && $sortedIds !== [];
        $cacheKey = 'mnp_sub_pub_titles_' . $tenantId . '_' . md5($appid . '|' . implode(',', $sortedIds));
        if ($useCache) {
            $cached = Cache::get($cacheKey);
            if (is_array($cached) && $cached !== []) {
                return $cached;
            }
        }
        $all = [];
        for ($start = 0; $start < 90; $start += 30) {
            $res = MnpSubscribeWechatClient::getPubTemplateTitles($tenantId, $catIds, $start, 30);
            $batch = (array)($res['data'] ?? []);
            if (!$batch) {
                break;
            }
            $all = array_merge($all, $batch);
            if (count($batch) < 30 || count($all) >= (int)($res['count'] ?? 0)) {
                break;
            }
        }
        if ($useCache && $all !== []) {
            Cache::set($cacheKey, $all, 600);
        }
        return $all;
    }

    private static function matchTemplateByKeywords(array $templates, array $keywords): ?array
    {
        $best = null;
        $bestScore = 0;
        foreach ($templates as $tpl) {
            $title = (string)($tpl['title'] ?? '');
            if ($title === '') {
                continue;
            }
            $score = self::scoreTitle($title, $keywords);
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $tpl;
            }
        }
        return $bestScore > 0 ? $best : null;
    }

    private static function findPublicCandidates(array $publicTitles, array $keywords): array
    {
        $scored = [];
        foreach ($publicTitles as $item) {
            $title = (string)($item['title'] ?? '');
            $score = self::scoreTitle($title, $keywords);
            if ($score > 0) {
                $scored[] = ['score' => $score, 'item' => $item];
            }
        }
        usort($scored, static fn($a, $b) => $b['score'] <=> $a['score']);
        return array_map(static fn($x) => $x['item'], $scored);
    }

    private static function scoreTitle(string $title, array $keywords): int
    {
        $score = 0;
        foreach ($keywords as $idx => $kw) {
            $kw = trim((string)$kw);
            if ($kw === '') {
                continue;
            }
            if ($title === $kw) {
                $score += 100 - $idx * 5;
            } elseif (mb_stripos($title, $kw) !== false) {
                $score += 40 - $idx * 3;
            }
        }
        return $score;
    }

    /**
     * Helper to format point amounts safely in background workers.
     */
    public static function formatPoints(int $tenantId, float $points): string
    {
        $unit = trim((string)MnpSubscribeTokenService::tenantConfigValue($tenantId, 'recharge', 'point_unit', ''));
        if ($unit === '') {
            $unit = '算力';
        }
        return rtrim(rtrim(number_format($points, 2, '.', ''), '0'), '.') . $unit;
    }
}
