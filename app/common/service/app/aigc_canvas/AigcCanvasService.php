<?php

namespace app\common\service\app\aigc_canvas;

use app\common\service\power\MarketGenerationControls;
use app\common\service\power\MarketGenerationRuntime;
use app\common\service\ai\GenerationTaskResultService;

use app\common\enum\FileEnum;
use app\common\model\app\TenantAppConfig;
use app\common\model\app\aigc_canvas\AigcCanvasAsset;
use app\common\model\app\aigc_canvas\AigcCanvasProject;
use app\common\model\app\aigc_canvas\AigcCanvasRun;
use app\common\model\ai\AiConsumptionLog;
use app\common\model\file\TenantFile;
use app\common\service\app\AppDisplayConfigService;
use app\common\service\ai\ReferenceMentionPromptService;
use app\common\service\FileService;

use app\common\service\app\aigc_canvas\prompt\PromptSubmissionService;
use app\common\service\app\aigc_canvas\prompt\PromptSubmissionException;
use app\common\service\app\aigc_canvas\prompt\ProviderSubmissionValidator;
use app\common\service\power\MarketImageModelRuntimeService;
use app\common\service\power\MarketMusicAppRuntimeService;
use app\common\service\power\MarketNanoBananaAppRuntimeService;
use app\common\service\power\MarketTextModelRuntimeService;
use app\common\service\power\MarketVideoAppRuntimeService;
use app\common\service\power\MarketVideoModelRuntimeService;
use app\common\service\power\PowerMarketService;
use app\common\service\storage\Driver as StorageDriver;
use app\common\service\storage\StorageConfigService;
use Exception;
use think\facade\Db;

class AigcCanvasService
{
    public const APP_CODE = 'aigc_canvas';

    /** Publish a local terminal receipt without polling or submitting to a provider. */
    public static function syncManagedConsumption(array $consumption, int $runId): void
    {
        $owner = ['tenant_id' => (int)$consumption['tenant_id'], 'user_id' => (int)$consumption['user_id']];
        $identity = $owner + ['id' => $runId, 'source_task_id' => (int)$consumption['id'], 'delete_time' => 0];
        $run = AigcCanvasRun::where($identity)->find();
        $status = (string)($consumption['run_status'] ?? '');
        if (!$run || ($consumption['app_code'] ?? '') !== self::APP_CODE
            || !in_array($run['run_type'], ['image', 'video', 'music'], true)
            || !in_array($status, ['success', 'failed', 'canceled', 'cancelled'], true)) return;
        $status = $status === 'cancelled' ? 'canceled' : $status;
        $kind = $run['run_type'] === 'music' ? 'audio' : $run['run_type'];
        $summary = array_replace(self::normalizeRunPayload($consumption['response_summary'] ?? []), ['status' => $status]);
        if ($status !== 'success' && empty($summary['error'])) $summary['error'] = (string)($consumption['error_message'] ?? '');
        $result = match ($kind) {
            'image' => self::formatMarketImageResult((int)$consumption['id'], [], $summary),
            'video' => self::formatMarketVideoResult((int)$consumption['id'], [], $summary),
            'audio' => self::formatMarketMusicResult((int)$consumption['id'], [], $summary),
        };
        // A direct caller may arrive before transfer_result. Never publish a raw supplier URL.
        $stored = Db::name('ai_task_result_asset')->where($owner + ['consumption_id' => (int)$consumption['id'],
            'asset_type' => $kind, 'transfer_status' => 'stored'])->select()->toArray();
        $byUri = array_column($stored, null, 'local_uri');
        if ($status === 'success') {
            if (empty($result['results'])) return;
            foreach ($result['results'] as &$item) {
                $asset = $byUri[(string)($item[$kind . '_uri'] ?? '')] ?? null;
                if (!$asset) return;
                // Summaries may retain an expired url alias alongside the hydrated URI.
                // Delivery identity and domain always come from the owned storage receipt.
                foreach (['storage_scope', 'storage_engine', 'storage_domain'] as $key) $item[$key] = (string)$asset[$key];
                $url = FileService::getFileUrlByStorage($asset['local_uri'], $item['storage_scope'], $item['storage_engine'], $item['storage_domain']);
                $item['url'] = $item[$kind . '_url'] = $url;
                if ($kind !== 'image') $item['file_url'] = $url;
            }
            unset($item);
            $result[match ($kind) {'image' => 'images', 'video' => 'videos', 'audio' => 'items'}] = $result['results'];
            if ($kind === 'audio') $result['audios'] = $result['results'];
        }
        $result = self::sanitizeRunPayload($result);
        Db::transaction(function () use ($identity, $owner, $run, $consumption, $result, $status, $kind): void {
            $project = AigcCanvasProject::where($owner + ['id' => (int)$run['project_id'], 'delete_time' => 0])->lock(true)->find();
            $current = AigcCanvasRun::where($identity)->lock(true)->find();
            if (!$current || (in_array($current['status'], ['success', 'failed', 'canceled'], true) && $current['status'] !== $status)) return;
            $finish = (int)$current['finish_time'] ?: ((int)($consumption['finish_time'] ?? 0) ?: time());
            $patch = ['status' => $status, 'result_json' => $result, 'error' => (string)($result['error'] ?? ''), 'finish_time' => $finish];
            if ($current['status'] !== $status || (array)$current['result_json'] !== $result
                || (string)$current['error'] !== $patch['error'] || (int)$current['finish_time'] !== $finish) {
                $current->save($patch + ['update_time' => time()]);
            }
            if (!$project) return;
            $nodes = self::normalizeRunPayload($project['nodes_json']);
            foreach ($nodes as &$node) {
                if ((string)($node['id'] ?? '') !== (string)$current['node_id'] || ($node['type'] ?? '') !== $kind) continue;
                $metadata = (array)($node['metadata'] ?? []);
                if ((string)($metadata['taskId'] ?? '') !== (string)$consumption['id']
                    || !in_array($metadata['status'] ?? '', ['running', 'queued', 'pending'], true)) return;
                if ($status === 'success') {
                    $collection = is_array($metadata['mediaItems'] ?? null) ? $metadata['mediaItems'] : [];
                    if (!isset($metadata['mediaItems'])) {
                        $previous = (string)($metadata['url'] ?? $metadata[$kind . '_url'] ?? ($kind === 'image' ? ($metadata['image'] ?? '') : ''));
                        if ($previous !== '' && !preg_match('~^(?:blob|data|javascript|file):~i', $previous)) {
                            $collection[] = ['id' => 'legacy-' . $kind, 'type' => $kind, 'url' => $previous,
                                'assetUri' => (string)($metadata['uri'] ?? $previous), 'mediaSource' => 'generated'];
                        }
                    }
                    foreach ($result['results'] as $item) {
                        $uri = (string)$item[$kind . '_uri'];
                        $media = ['id' => 'result-' . $kind . '-' . substr(hash('sha256', $item['url']), 0, 12),
                            'type' => $kind, 'url' => $item['url'], 'assetUri' => $uri, 'mediaSource' => 'generated'];
                        foreach (['storage_scope', 'storage_engine', 'storage_domain', 'width', 'height', 'duration'] as $key) {
                            if (isset($item[$key])) $media[$key] = $item[$key];
                        }
                        if (!empty($item['mime_type'])) $media['mimeType'] = $item['mime_type'];
                        if (!empty($item['file_size'])) $media['fileSize'] = (int)$item['file_size'];
                        $found = false;
                        foreach ($collection as &$old) {
                            if (($old['url'] ?? '') !== $media['url']) continue;
                            $media['id'] = $old['id']; $old = array_replace($old, $media); $found = true; break;
                        }
                        unset($old);
                        if (!$found) $collection[] = $media;
                        if (!isset($active)) $active = $media;
                    }
                    // Match the collection editor: old preview aliases and dimensions must not shadow the new active item.
                    foreach (['image', 'image_url', 'video_url', 'audio_url', 'file_url', 'output_url', 'download_url', 'media_url',
                        'video', 'audio_uri', 'preview_url', 'localPreviewUrl', 'poster', 'poster_url', 'cover_url', 'cover', 'thumbnail'] as $key) $metadata[$key] = '';
                    foreach (['width', 'height', 'imageWidth', 'imageHeight', 'videoWidth', 'videoHeight'] as $key) $metadata[$key] = 0;
                    $metadata = array_replace($metadata, ['mediaItems' => $collection, 'activeMediaId' => $active['id'],
                        'url' => $active['url'], $kind . '_url' => $active['url'], 'uri' => $active['assetUri'],
                        'assetUri' => $active['assetUri'], 'mediaSource' => 'generated', 'generatedAt' => $finish * 1000,
                        'fileId' => '', 'file_id' => '', 'fileName' => '', 'filename' => '',
                        'mimeType' => $active['mimeType'] ?? '', 'mime_type' => $active['mimeType'] ?? '',
                        'fileSize' => $active['fileSize'] ?? 0, 'file_size' => $active['fileSize'] ?? 0,
                        'poster' => '', 'poster_url' => '', 'cover_url' => '', 'thumbnail' => '',
                        'storage_scope' => $active['storage_scope'] ?? '', 'storage_engine' => $active['storage_engine'] ?? '',
                        'storage_domain' => $active['storage_domain'] ?? '', 'mediaWidth' => $active['width'] ?? 0,
                        'mediaHeight' => $active['height'] ?? 0, 'width' => $active['width'] ?? 0, 'height' => $active['height'] ?? 0,
                        'mediaDuration' => $active['duration'] ?? 0]);
                    if ($kind === 'image') $metadata['image'] = $active['url'];
                    if ($kind !== 'audio') {$metadata[$kind . 'Width'] = $active['width'] ?? 0; $metadata[$kind . 'Height'] = $active['height'] ?? 0;}
                }
                $node['metadata'] = array_replace($metadata, ['status' => $status, 'pending' => false,
                    'errorDetails' => (string)($result['error'] ?? '')]);
                if ((int)($consumption['app_task_id'] ?? 0) > 0) $node['metadata']['generationTaskRef'] = 'app_task:' . (int)$consumption['app_task_id'];
                $project->save(['nodes_json' => $nodes, 'update_time' => time()]);
                return;
            }
        });
    }
    private const LEGACY_TEXT_REPLACEMENTS = [
        "\u{74A7}\u{52EA}\u{9A87}\u{7459}\u{55DB}\u{E576}" => '资产视频',
        '璧勪骇鍥剧墖' => '资产图片',
        '鍓湰' => '副本',
        '宸茶嚜鍔ㄤ繚瀛?' => '已自动保存',
    ];

    public static function resourceStatus(int $tenantId = 0): array
    {
        $text = self::textConfig($tenantId);
        $market = CanvasModelRouterService::marketOverview($tenantId);
        $textModels = array_values((array)($text['models'] ?? []));
        $defaultModel = (string)($text['defaults']['model'] ?? ($textModels[0]['code'] ?? ''));
        $defaultModelName = $defaultModel;
        foreach ($textModels as $model) {
            if ((string)($model['code'] ?? '') === $defaultModel) {
                $defaultModelName = (string)($model['name'] ?? $model['code'] ?? $defaultModel);
                break;
            }
        }

        $items = [
            self::resourceStatusItem(
                'Agent 文本模型',
                '用于意图理解、任务规划与文本节点生成',
                '模型 API',
                $textModels,
                'model_api',
                empty($textModels)
                    ? (string)($text['message'] ?? '暂无租户可用的文本模型')
                    : ($defaultModelName !== '' ? '已配置为 ' . $defaultModelName : '已配置 ' . count($textModels) . ' 个')
            ),
            self::resourceStatusItem(
                '图片模型 API',
                '用于图片节点、局部重绘和参考图生成',
                '算力市场模型 API',
                (array)($market['image']['options'] ?? []),
                'model_api'
            ),
            self::resourceStatusItem(
                '视频模型API/应用API',
                '用于视频节点和图生视频生成',
                '算力市场模型API和应用API',
                (array)($market['video']['options'] ?? []),
                'mixed'
            ),
            self::resourceStatusItem(
                '音乐生成应用 API',
                '用于音频节点、配乐和音乐生成',
                '算力市场应用 API',
                (array)($market['music']['options'] ?? []),
                'app_api'
            ),
        ];

        return [
            'items' => $items,
            'ready' => count(array_filter($items, fn($item) => !empty($item['ready']))) === count($items),
            'mode' => 'power_market',
            'mode_label' => '算力市场模型 API 和应用 API',
        ];
    }

    /**
     * Platform dependency view backed by the same live market data used by
     * the tenant configuration and generation runtime.
     */
    public static function dependencies(int $tenantId = 0): array
    {
        $status = self::resourceStatus($tenantId);
        $items = array_map(static function (array $item): array {
            $available = !empty($item['available']);
            return array_merge($item, [
                'installed' => $available,
                'channel_ready' => $available,
            ]);
        }, (array)($status['items'] ?? []));

        return [
            'items' => $items,
            'ready' => !empty($status['ready']),
            'mode' => (string)($status['mode'] ?? 'power_market'),
        ];
    }

    public static function config(int $tenantId): array
    {
        return \app\common\service\power\MarketCatalogReadScope::run(static fn(): array => self::buildConfig($tenantId));
    }

    private static function buildConfig(int $tenantId): array
    {
        $resourceStatus = self::resourceStatus($tenantId);
        $text = self::textConfig($tenantId);
        $marketRouter = CanvasModelRouterService::marketOverview($tenantId);
        foreach ($marketRouter as $type => &$group) {
            foreach ($group['options'] as &$option) $option['canvas_parameters'] = MarketGenerationControls::definitions($option, $type);
            unset($option);
        }
        unset($group);
        return AppDisplayConfigService::appendToConfig($tenantId, self::APP_CODE, [
            'app_code' => self::APP_CODE,
            'name' => '无限画布',
            'storage' => 'backend',
            'proxy_enabled' => true,
            'text' => $text,
            'prompt_enrichment' => self::promptEnrichmentConfig($tenantId),
            'skill_configs' => CanvasAgentSkillConfigService::detail($tenantId),
            'resource_status' => $resourceStatus,
            'market_router' => $marketRouter,
        ]);
    }

    public static function saveConfig(int $tenantId, array $params): void
    {
        AppDisplayConfigService::saveFromConfigPayload($tenantId, self::APP_CODE, $params);
        CanvasAgentSkillConfigService::save($tenantId, $params);
        if (isset($params['prompt_enrichment']) && is_array($params['prompt_enrichment'])) {
            self::savePromptEnrichmentConfig($tenantId, $params['prompt_enrichment']);
        }
    }

    /** Native image/video prompt enrichment; independent of conversation execution. */
    public static function promptEnrichmentConfig(int $tenantId): array
    {
        $text = self::textConfig($tenantId);
        $models = array_values((array)($text['models'] ?? []));
        $saved = self::savedAgentConfig($tenantId);
        $code = (string)($saved['router_model_code'] ?? '');
        if (!in_array($code, array_column($models, 'code'), true)) $code = (string)($text['defaults']['model'] ?? ($models[0]['code'] ?? ''));
        return ['router_enabled' => (bool)($saved['router_enabled'] ?? true), 'router_model_code' => $code,
            'router_models' => $models, 'router_available' => !empty($text['enabled']) && $code !== ''];
    }

    private static function savePromptEnrichmentConfig(int $tenantId, array $params): void
    {
        $current = AppDisplayConfigService::detail($tenantId, self::APP_CODE);
        $extra = is_array($current['extra'] ?? null) ? $current['extra'] : [];
        $code = trim((string)($params['router_model_code'] ?? ''));
        if ($code !== '' && !in_array($code, array_column(self::promptEnrichmentConfig($tenantId)['router_models'], 'code'), true)) throw new Exception('所选文本模型未上架或当前租户不可用');
        // Preserve historical settings as data; no retired engine consumes them.
        $extra['agent'] = array_replace((array)($extra['agent'] ?? []), ['router_enabled' => (bool)($params['router_enabled'] ?? true), 'router_model_code' => $code]);
        AppDisplayConfigService::save($tenantId, self::APP_CODE, array_merge($current, ['extra' => $extra]));
    }

    private static function savedAgentConfig(int $tenantId): array
    {
        $row = TenantAppConfig::where([
            'tenant_id' => $tenantId,
            'app_code' => self::APP_CODE,
        ])->findOrEmpty();
        if ($row->isEmpty()) {
            return [];
        }
        $extra = is_array($row['extra'] ?? null) ? $row['extra'] : [];
        return is_array($extra['agent'] ?? null) ? $extra['agent'] : [];
    }

    public static function projectLists(int $tenantId, int $userId = 0, array $params = []): array
    {
        $query = AigcCanvasProject::where('tenant_id', $tenantId)->where('delete_time', 0);
        if ($userId > 0) {
            $query->where('user_id', $userId);
        }
        $keyword = trim((string)($params['keyword'] ?? ''));
        if ($keyword !== '') {
            $query->whereLike('name', '%' . $keyword . '%');
        }
        $paged = isset($params['page_no']) || isset($params['page_size']);
        $pageNo = max(1, (int)($params['page_no'] ?? 1));
        $pageSize = max(1, min(100, (int)($params['page_size'] ?? 24)));
        $count = $paged ? (int)(clone $query)->count() : 0;
        $limit = $paged ? $pageSize : max(1, min(100, (int)($params['limit'] ?? 60)));
        $rows = $query
            ->field([
                'id',
                'tenant_id',
                'user_id',
                'name',
                'thumbnail',
                'nodes_json',
                'sort',
                'status',
                'create_time',
                'update_time',
            ])
            ->fieldRaw("IF(JSON_VALID(COALESCE(nodes_json, '[]')), JSON_LENGTH(COALESCE(nodes_json, '[]')), 0) AS node_count")
            ->fieldRaw("IF(JSON_VALID(COALESCE(edges_json, '[]')), JSON_LENGTH(COALESCE(edges_json, '[]')), 0) AS edge_count")
            ->order(['sort' => 'desc', 'update_time' => 'desc', 'id' => 'desc'])
            ->limit($paged ? ($pageNo - 1) * $pageSize : 0, $limit)
            ->select()
            ->toArray();
        $lists = array_map([self::class, 'formatProject'], $rows);
        return $paged ? ['lists'=>$lists, 'count'=>$count, 'page_no'=>$pageNo, 'page_size'=>$pageSize] : $lists;
    }

    public static function projectDetail(int $tenantId, int $userId, int $id): array
    {
        $project = self::projectQuery($tenantId, $userId, $id)->findOrEmpty();
        if ($project->isEmpty()) {
            throw new Exception('项目不存在');
        }
        $row = CanvasProjectCompatibility::upgrade($project->toArray());
        $warnings=[];
        try { CanvasHistoryImportService::importProject($tenantId, (int)$row['user_id'], $row); }
        catch (\Throwable $e) {
            \think\facade\Log::warning('Canvas history import deferred for project '.$id.': '.get_class($e));
            $warnings[]='历史对话暂未完成适配，项目内容仍可使用，请稍后重试。';
        }
        return self::formatProject($row, true) + ['compatibility_warnings'=>$warnings];
    }

    public static function createProject(int $tenantId, int $userId, array $params): array
    {
        $name = trim(self::repairLegacyProjectText((string)($params['name'] ?? '')));
        if ($name === '') {
            $name = '未命名项目';
        }
        $project = AigcCanvasProject::create([
            'tenant_id' => $tenantId,
            'user_id' => $userId,
            'name' => mb_substr($name, 0, 120),
            'thumbnail' => self::normalizeThumbnail((string)($params['thumbnail'] ?? ''), $tenantId, $userId),
            'nodes_json' => self::repairLegacyProjectText(self::normalizeList($params['nodes'] ?? [])),
            'edges_json' => CanvasProjectCompatibility::normalizeEdges(self::repairLegacyProjectText(self::normalizeList($params['edges'] ?? []))),
            'viewport_json' => array_replace(self::normalizeViewport($params['viewport'] ?? []), ['saveRevision' => 0, 'saveReceipt' => []]),
            'sort' => (int)($params['sort'] ?? 0),
            'status' => 1,
            'create_time' => time(),
            'update_time' => time(),
            'delete_time' => 0,
        ]);
        return self::formatProject($project->toArray(), true);
    }

    public static function saveProject(int $tenantId, int $userId, array $params): array
    {
        return \think\facade\Db::transaction(function()use($tenantId,$userId,$params){
        $id = (int)($params['id'] ?? 0);
        $project = self::projectQuery($tenantId, $userId, $id)->lock(true)->findOrEmpty();
        if ($project->isEmpty()) {
            throw new Exception('项目不存在');
        }
        $storedViewport = self::normalizeViewport($project['viewport_json'] ?? []);
        $incomingViewport = self::normalizeViewport($params['viewport'] ?? []);
        // A retry confirms only the exact last write, never a newer edit by another tab/Agent.
        $requestId = (string)($params['save_request_id'] ?? '');
        if ($requestId !== '' && !preg_match('/^[a-zA-Z0-9_-]{16,100}$/D', $requestId)) throw new Exception('保存请求标识无效');
        $fingerprint = hash('sha256', json_encode(array_intersect_key($params, array_flip(['name','nodes','edges','viewport','thumbnail'])), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $receipt = $storedViewport['saveReceipt'] ?? [];
        unset($incomingViewport['saveReceipt']);
        // The Agent patch log is server-owned; a browser can neither forge nor drop it.
        unset($incomingViewport['agentPatches']);
        if (isset($storedViewport['agentPatches'])) $incomingViewport['agentPatches'] = $storedViewport['agentPatches'];
        if ($requestId !== '' && ($receipt['id'] ?? '') === $requestId) {
            if (($receipt['hash'] ?? '') !== $fingerprint) throw new Exception('保存请求内容已变化，请保留草稿后重试');
            if (($receipt['revision'] ?? -1) === $storedViewport['saveRevision'] && ($receipt['agentRevision'] ?? -1) === $storedViewport['agentRevision']) return self::formatProject($project->toArray(), true);
        }
        $rebased = null;
        $storedAgent = (int)($storedViewport['agentRevision'] ?? 0);
        $incomingAgent = (int)($incomingViewport['agentRevision'] ?? 0);
        if ($storedAgent > $incomingAgent && (int)($storedViewport['saveRevision'] ?? 0) === (int)($incomingViewport['saveRevision'] ?? 0)) {
            // Behind the Agent only: replay the Agent's own edits instead of discarding the user's work.
            $rebased = CanvasAgentPatch::replay((array)($storedViewport['agentPatches'] ?? []), $incomingAgent, $storedAgent,
                self::normalizeList($params['nodes'] ?? []), self::normalizeList($params['edges'] ?? []), $incomingViewport['pages'] ?? null);
            if ($rebased !== null) {
                $params['nodes'] = $rebased['nodes'];
                $params['edges'] = $rebased['edges'];
                if ($rebased['pages'] !== null) $incomingViewport['pages'] = $rebased['pages'];
                $incomingViewport['agentRevision'] = $storedAgent;
            }
        }
        if ((int)($storedViewport['agentRevision']??0)!==(int)($incomingViewport['agentRevision']??0)) throw new Exception('Agent 已更新页面，请刷新后再保存，当前编辑尚未覆盖服务端');
        if (!empty($storedViewport['pages']) && empty($incomingViewport['pages'])) {
            throw new Exception('此项目包含多个画布，请刷新页面后再保存');
        }
        $data = [
            'nodes_json' => self::preserveTerminalGenerationMetadata(
                self::repairLegacyProjectText(self::normalizeList($params['nodes'] ?? [])),
                self::normalizeList($project['nodes_json'] ?? [])),
            'edges_json' => CanvasProjectCompatibility::normalizeEdges(self::repairLegacyProjectText(self::normalizeList($params['edges'] ?? []))),
            'viewport_json' => $incomingViewport,
            'thumbnail' => self::normalizeThumbnail(
                (string)($params['thumbnail'] ?? $project['thumbnail'] ?? ''),
                $tenantId,
                $userId,
                (string)($project['thumbnail'] ?? '')
            ),
            'update_time' => time(),
        ];
        if (isset($params['name'])) {
            $name = trim(self::repairLegacyProjectText((string)$params['name']));
            if ($name !== '') {
                $data['name'] = mb_substr($name, 0, 120);
            }
        }
        // Two tabs can submit the same normalization or retry after a lost receipt.
        // Acknowledge only a complete content match under the same row lock; never
        // rebase a stale edit or write its old viewport over a newer project.
        if (self::sameProjectSaveContent($project->toArray(), $data)) {
            return self::formatProject($project->toArray(), true);
        }
        if ((int)($storedViewport['saveRevision'] ?? 0) !== (int)($incomingViewport['saveRevision'] ?? 0)) {
            throw new Exception('项目已在其他标签页或窗口更新，当前修改保留在本地，请刷新后再编辑');
        }
        $incomingViewport['saveRevision'] = (int)($storedViewport['saveRevision'] ?? 0) + 1;
        if ($requestId !== '') $incomingViewport['saveReceipt'] = ['id'=>$requestId,'hash'=>$fingerprint,'revision'=>$incomingViewport['saveRevision'],'agentRevision'=>$incomingViewport['agentRevision']];
        $data['viewport_json'] = $incomingViewport;
        $project->save($data);
        $removedPages = array_values(array_diff(array_column($storedViewport['pages'] ?? [['id'=>'canvas_1']], 'id'), array_column($incomingViewport['pages'] ?? [['id'=>'canvas_1']], 'id')));
        if ($removedPages) \app\common\service\app\aigc_llm\agent\AgentExecutionService::cancelProject($tenantId, (int)$project['user_id'], $id, $removedPages);
        return self::formatProject($project->toArray(), true);
        });
    }

    /** A late autosave may contain the accepted pending node. Keep this attempt's durable result, while retaining all user edits. */
    private static function preserveTerminalGenerationMetadata(array $incoming, array $stored): array
    {
        $byId = [];
        foreach ($stored as $node) $byId[(string)($node['id'] ?? '')] = $node;
        $resultFields = ['status','pending','errorDetails','generationTaskRef','mediaItems','activeMediaId','url','uri','assetUri',
            'mediaSource','generatedAt','image','image_url','video_url','audio_url','file_url','output_url','download_url','media_url',
            'video','audio_uri','preview_url','localPreviewUrl','poster','poster_url','cover_url','cover','thumbnail',
            'fileId','file_id','fileName','filename','mimeType','mime_type','fileSize','file_size',
            'storage_scope','storage_engine','storage_domain','width','height','imageWidth','imageHeight','videoWidth','videoHeight',
            'mediaWidth','mediaHeight','mediaDuration'];
        foreach ($incoming as &$node) {
            $old = $byId[(string)($node['id'] ?? '')] ?? [];
            $m = (array)($node['metadata'] ?? []); $previous = (array)($old['metadata'] ?? []);
            if (($node['type'] ?? '') !== ($old['type'] ?? '')
                || !in_array($previous['status'] ?? '', ['success','failed','canceled'], true)
                || !in_array($m['status'] ?? '', ['running','queued','pending','processing'], true)
                || empty($m['taskId']) || (string)$m['taskId'] !== (string)($previous['taskId'] ?? '')
                || (string)($m['generationStartedAt'] ?? '') !== (string)($previous['generationStartedAt'] ?? '')
                || (!empty($m['generationTaskRef']) && !empty($previous['generationTaskRef']) && $m['generationTaskRef'] !== $previous['generationTaskRef'])) continue;
            foreach ($resultFields as $field) {
                if (array_key_exists($field, $previous)) $m[$field] = $previous[$field];
            }
            $node['metadata'] = $m;
        }
        unset($node);
        return $incoming;
    }

    private static function sameProjectSaveContent(array $stored, array $incoming): bool
    {
        $content = static function(array $row)use($stored): array {
            $viewport = self::normalizeViewport($row['viewport_json'] ?? []);
            unset($viewport['saveRevision'], $viewport['saveReceipt']);
            // snapshotProjectCanvas stamps this on every save, even without edits.
            foreach ($viewport['pages'] ?? [] as $index => $page) unset($viewport['pages'][$index]['updatedAt']);
            return [
                'name' => (string)($row['name'] ?? $stored['name']),
                'thumbnail' => (string)($row['thumbnail'] ?? ''),
                'nodes' => self::repairLegacyProjectText(self::normalizeList($row['nodes_json'] ?? [])),
                'edges' => CanvasProjectCompatibility::normalizeEdges(self::repairLegacyProjectText(self::normalizeList($row['edges_json'] ?? []))),
                'viewport' => $viewport,
            ];
        };
        // JSON object key order is immaterial; list order and scalar types are not.
        $canonical = static function($value)use(&$canonical) {
            if (is_array($value)) {
                if (!array_is_list($value)) ksort($value);
                foreach ($value as $key => $child) $value[$key] = $canonical($child);
            }
            return $value;
        };
        return json_encode($canonical($content($stored)), JSON_THROW_ON_ERROR)
            === json_encode($canonical($content($incoming)), JSON_THROW_ON_ERROR);
    }

    public static function renameProject(int $tenantId, int $userId, int $id, string $name): array
    {
        $name = trim(self::repairLegacyProjectText($name));
        if ($name === '') {
            throw new Exception('请输入项目名称');
        }
        return \think\facade\Db::transaction(function()use($tenantId,$userId,$id,$name){
        $project = self::projectQuery($tenantId, $userId, $id)->lock(true)->findOrEmpty();
        if ($project->isEmpty()) {
            throw new Exception('项目不存在');
        }
        $viewport = self::normalizeViewport($project['viewport_json'] ?? []);
        $viewport['saveRevision'] = (int)($viewport['saveRevision'] ?? 0) + 1;
        $project->save([
            'viewport_json' => $viewport,
            'name' => mb_substr($name, 0, 120),
            'update_time' => time(),
        ]);
        return self::formatProject($project->toArray(), true);
        });
    }

    public static function duplicateProject(int $tenantId, int $userId, int $id): array
    {
        $project = self::projectQuery($tenantId, $userId, $id)->findOrEmpty();
        if ($project->isEmpty()) {
            throw new Exception('项目不存在');
        }
        $data = $project->toArray();
        return self::createProject($tenantId, $userId, [
            'name' => ($data['name'] ?? '未命名项目') . ' (副本)',
            'thumbnail' => $data['thumbnail'] ?? '',
            'nodes' => $data['nodes_json'] ?? [],
            'edges' => $data['edges_json'] ?? [],
            'viewport' => $data['viewport_json'] ?? [],
        ]);
    }

    public static function deleteProject(int $tenantId, int $userId, int $id): void
    {
        $owner = Db::transaction(static function()use($tenantId,$userId,$id): int {
            $project = self::projectQuery($tenantId, $userId, $id)->lock(true)->findOrEmpty();
            if ($project->isEmpty()) throw new Exception('项目不存在');
            $project->save(['delete_time'=>time(),'update_time'=>time()]);
            AigcCanvasRun::where(['tenant_id'=>$tenantId,'project_id'=>$id])->update(['delete_time'=>time(),'update_time'=>time()]);
            return (int)$project['user_id'];
        });
        // No project lock while canceling runs. Workers also check persisted deletion.
        \app\common\service\app\aigc_llm\agent\AgentExecutionService::cancelProject($tenantId,$owner,$id);
    }

    public static function adminDeleteProject(int $tenantId, int $id): void
    {
        self::deleteProject($tenantId, 0, $id);
    }

    public static function clearProjects(int $tenantId, int $userId = 0): int
    {
        $query = AigcCanvasProject::where('tenant_id', $tenantId)->where('delete_time', 0);
        if ($userId > 0) {
            $query->where('user_id', $userId);
        }
        $ids = $query->column('id');
        if (empty($ids)) {
            return 0;
        }
        foreach($ids as $id)self::deleteProject($tenantId,$userId,(int)$id);
        return count($ids);
    }

    public static function runLists(int $tenantId, int $userId = 0, array $params = []): array
    {
        $query = AigcCanvasRun::alias('r')
            ->leftJoin('user u', 'u.id = r.user_id AND u.tenant_id = r.tenant_id')
            ->leftJoin('aigc_canvas_project p', 'p.id = r.project_id AND p.tenant_id = r.tenant_id')
            ->field('r.*,u.nickname user_nickname,u.account user_account,u.mobile user_mobile,p.name project_name')
            ->where('r.tenant_id', $tenantId)
            ->where('r.delete_time', 0);
        if ($userId > 0) {
            $query->where('r.user_id', $userId);
        }
        if (!empty($params['project_id'])) {
            $query->where('r.project_id', (int)$params['project_id']);
        }
        $runType = trim((string)($params['run_type'] ?? ''));
        if ($runType !== '') {
            $query->where('r.run_type', $runType);
        }
        $status = trim((string)($params['status'] ?? ''));
        if ($status !== '' && $status !== 'all') {
            $query->where('r.status', $status);
        }
        $taskId = (int)($params['task_id'] ?? 0);
        if ($taskId > 0) {
            $query->where(function ($query) use ($taskId) {
                $query->where('r.id', $taskId)->whereOr('r.source_task_id', $taskId);
            });
        }
        $sourceTaskId = (int)($params['source_task_id'] ?? 0);
        if ($sourceTaskId > 0) {
            $query->where('r.source_task_id', $sourceTaskId);
        }
        $userKeyword = trim((string)($params['user_keyword'] ?? ''));
        if ($userKeyword !== '') {
            $query->where(function ($query) use ($userKeyword) {
                $query->whereLike('u.nickname', '%' . $userKeyword . '%')
                    ->whereOr('u.account', 'like', '%' . $userKeyword . '%')
                    ->whereOr('u.mobile', 'like', '%' . $userKeyword . '%');
                if (ctype_digit($userKeyword)) {
                    $query->whereOr('r.user_id', (int)$userKeyword);
                }
            });
        }
        $usePage = isset($params['page_no']) || isset($params['page_size']);
        $pageNo = max(1, (int)($params['page_no'] ?? 1));
        $pageSize = max(1, min(100, (int)($params['page_size'] ?? 15)));
        $count = $usePage ? (int)(clone $query)->count() : 0;
        if ($usePage) {
            $query->limit(($pageNo - 1) * $pageSize, $pageSize);
        } else {
            $query->limit(max(1, min(100, (int)($params['limit'] ?? 80))));
        }
        $rows = array_map(static fn(array $row): array => self::formatRun($row, true), $query->order('r.id', 'desc')->select()->toArray());
        if ($usePage) {
            return [
                'lists' => $rows,
                'count' => $count,
                'page_no' => $pageNo,
                'page_size' => $pageSize,
            ];
        }
        return $rows;
    }

    public static function runDetail(int $tenantId, int $id): array
    {
        $run = AigcCanvasRun::where(['tenant_id' => $tenantId, 'id' => $id])->where('delete_time', 0)->findOrEmpty();
        if ($run->isEmpty()) {
            throw new Exception('任务不存在');
        }
        $runType = (string)$run['run_type'];
        $sourceTaskId = (int)$run['source_task_id'];
        if ($sourceTaskId <= 0) {
            throw new Exception('源任务不存在，无法查询');
        }
        if ($runType === 'image') {
            $detail = self::imageTaskDetail($tenantId, 0, $sourceTaskId);
        } elseif ($runType === 'video') {
            $detail = self::videoTaskDetail($tenantId, 0, $sourceTaskId);
        } elseif ($runType === 'music') {
            $detail = self::musicTaskDetail($tenantId, 0, $sourceTaskId);
        } else {
            throw new Exception('该任务类型不支持查询');
        }
        $status = (string)($detail['status'] ?? $run['status']);
        $now = time();
        $finishTime = in_array($status, ['success', 'failed', 'canceled'], true) ? ((int)$run['finish_time'] ?: $now) : (int)$run['finish_time'];
        $run->save([
            'status' => $status,
            'result_json' => self::sanitizeRunPayload($detail),
            'error' => (string)($detail['error'] ?? $detail['fail_reason'] ?? $run['error'] ?? ''),
            'update_time' => $now,
            'finish_time' => $finishTime,
        ]);
        $data = $run->toArray();
        $data['source_detail'] = $detail;
        return self::formatRun($data);
    }

    public static function stat(int $tenantId = 0): array
    {
        $runQuery = AigcCanvasRun::where('delete_time', 0);
        if ($tenantId > 0) {
            $runQuery->where('tenant_id', $tenantId);
        }
        $runs = (clone $runQuery)->field('status,run_type,count(*) as total')->group('status,run_type')->select()->toArray();
        $runTotal = 0;
        $success = 0;
        $failed = 0;
        $image = 0;
        $video = 0;
        $music = 0;
        $runUserTotal = (int)((clone $runQuery)->distinct(true)->count('user_id') ?: 0);
        $recentRunTime = (int)((clone $runQuery)->max('update_time') ?: 0);
        foreach ($runs as $row) {
            $count = (int)$row['total'];
            $runTotal += $count;
            if (($row['status'] ?? '') === 'success') {
                $success += $count;
            }
            if (($row['status'] ?? '') === 'failed') {
                $failed += $count;
            }
            if (($row['run_type'] ?? '') === 'image') {
                $image += $count;
            }
            if (($row['run_type'] ?? '') === 'video') {
                $video += $count;
            }
            if (($row['run_type'] ?? '') === 'music') {
                $music += $count;
            }
        }
        return [
            'run_total' => $runTotal,
            'run_user_total' => $runUserTotal,
            'run_success' => $success,
            'run_failed' => $failed,
            'image_run_total' => $image,
            'video_run_total' => $video,
            'music_run_total' => $music,
            'recent_run_time' => $recentRunTime,
        ];
    }

    public static function tenantUsageLists(array $params = []): array
    {
        $tenantId = (int)($params['tenant_id'] ?? 0);
        $query = AigcCanvasRun::where('delete_time', 0);
        if ($tenantId > 0) {
            $query->where('tenant_id', $tenantId);
        }
        return $query
            ->field('tenant_id,count(*) as run_total,count(distinct user_id) as run_user_total,max(update_time) as last_run_time')
            ->fieldRaw("SUM(CASE WHEN status = 'success' THEN 1 ELSE 0 END) AS run_success")
            ->fieldRaw("SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS run_failed")
            ->group('tenant_id')
            ->order('last_run_time', 'desc')
            ->limit(100)
            ->select()
            ->toArray();
    }

    /** Quote the canvas contract without creating a run, enriching a prompt or reserving points. */
    public static function estimateGeneration(int $tenantId, int $userId, array $params): array
    {
        $type = (string)($params['generationKind'] ?? '');
        if (!in_array($type, ['image', 'video'], true)) {
            throw new Exception('不支持的画布生成类型');
        }
        unset($params['generationKind']);
        self::assertGenerationProject($tenantId, $userId, $params);
        $params = self::applyAdvancedParameters($tenantId, $params, $type);
        $params = self::prepareMentionParams($params);
        $params = CanvasModelRouterService::applyToToolInput($tenantId, 'generate_' . $type, $params);
        $request = $type === 'image'
            ? self::normalizeImageParams($params, $tenantId, $userId, false)
            : self::normalizeVideoParams($params, $tenantId, $userId, false);
        $quote = CanvasModelRouterService::toolPricing($tenantId, 'generate_' . $type, array_replace($params, $request));
        if (empty($quote['available'])) {
            throw new Exception((string)($quote['message'] ?? '当前参数无法估价'));
        }
        return $quote;
    }

    public static function generateImage(int $tenantId, int $userId, array $params): array
    {
        self::assertGenerationProject($tenantId, $userId, $params);
        $params = self::applyAdvancedParameters($tenantId, $params, 'image');
        $params = self::prepareMentionParams($params);
        $modelSelectionExplicit = self::hasExplicitImageModelSelection($params);
        $params['__request_user_id'] = $userId;
        $params = PromptSubmissionService::prepareImageRequest($tenantId, $params);
        $params = CanvasModelRouterService::applyToToolInput($tenantId, 'generate_image', $params);
        $started = microtime(true);
        $run = self::createRun($tenantId, $userId, $params, 'image', 'power_market_image');
        try {
            $attempts = self::imageMarketAttemptInputs($tenantId, $params, $modelSelectionExplicit);
            if ($attempts === []) {
                throw new Exception('暂无可用的算力市场图片模型资源');
            }

            $errors = [];
            $lastError = null;
            foreach ($attempts as $index => $attemptParams) {
                try {
                    if (empty($attemptParams['market_sku_id']) && empty($attemptParams['sku_id'])) {
                        throw new Exception('暂无可用的算力市场图片模型资源');
                    }
                    if ($index > 0) {
                        $run->save([
                            'params_json' => self::sanitizeRunPayload($attemptParams),
                            'update_time' => time(),
                        ]);
                    }
                    // A fallback may use a different SKU with different ratio and
                    // reference-image capabilities, so its preflight cannot reuse
                    // the first channel's result.
                    $attemptParams['preflight'] = ProviderSubmissionValidator::validateImage($tenantId, $attemptParams);
                    $result = self::generateMarketImage($tenantId, $userId, $run, $attemptParams);
                    $result = self::withImageSubmissionSnapshot($result, $attemptParams);
                    if ($index > 0) {
                        $result['fallback_used'] = true;
                        $result['fallback_message'] = '已自动切换到可用的算力市场图片模型';
                    }
                    self::finishRun($run, $result, self::normalizeRunStatus((string)($result['status'] ?? ''), $result), (string)($result['error'] ?? ''), $started);
                    return $result;
                } catch (PromptSubmissionException $e) {
                    if ($index < count($attempts) - 1) {
                        $errors[] = self::imageMarketAttemptMessage($attemptParams, $e->getMessage());
                        $lastError = $e;
                        continue;
                    }
                    throw $e;
                } catch (Exception $e) {
                    $message = self::marketImageErrorMessage($e->getMessage());
                    $errors[] = self::imageMarketAttemptMessage($attemptParams, $message);
                    $lastError = new Exception($message);
                    if (!self::shouldTryNextImageMarket($e->getMessage()) || $index >= count($attempts) - 1) {
                        break;
                    }
                }
            }

            $message = self::imageMarketFallbackErrorMessage($errors, $lastError);
            throw new Exception($message);
        } catch (PromptSubmissionException $e) {
            self::finishRun($run, [], 'failed', $e->getMessage(), $started);
            throw $e;
        } catch (Exception $e) {
            $message = self::marketImageErrorMessage($e->getMessage());
            self::finishRun($run, [], 'failed', $message, $started);
            throw new Exception($message);
        }
    }

    private static function generateMarketImage(int $tenantId, int $userId, AigcCanvasRun $run, array $params): array
    {
        $request = self::normalizeImageParams($params, $tenantId, $userId);
        if (is_array($params['provider_params'] ?? null)) $request['provider_params'] = (array)$params['provider_params'];
        $runtime = MarketGenerationRuntime::selection('image', $params);
        $reserve = $runtime->reserve($tenantId,$userId,self::APP_CODE,'generate','aigc_canvas_run',(string)$run['id'],$request,(int)$request['quantity']);
        $runtime->bind((int)$reserve['app_task_id'],(int)$run['id'],$tenantId,$userId);
        $result = $runtime->submit((int)$reserve['consumption_id'],$request,$tenantId,$userId);
        return self::formatMarketImageResult((int)$reserve['consumption_id'],$reserve,$result);
    }

    private static function imageMarketAttemptInputs(int $tenantId, array $params, bool $modelSelectionExplicit = false): array
    {
        $attempts = [];
        $seen = [];
        $requestedRatio = self::normalizedImageAspectRatio((string)($params['ratio'] ?? $params['size'] ?? $params['aspect_ratio'] ?? ''));
        $push = static function (array $candidate) use (&$attempts, &$seen): void {
            $skuId = (int)($candidate['market_sku_id'] ?? $candidate['sku_id'] ?? 0);
            $productId = (int)($candidate['market_product_id'] ?? 0);
            $key = $skuId > 0 ? 'sku:' . $skuId : 'product:' . $productId . ':' . (string)($candidate['channel'] ?? $candidate['model_id'] ?? '');
            if ($key === 'product:0:' || isset($seen[$key])) {
                return;
            }
            $seen[$key] = true;
            $attempts[] = $candidate;
        };

        $push($params);
        // A user-selected model is also a billing and capability choice. Do not
        // silently submit the same request to another model when it is unavailable.
        if ($modelSelectionExplicit) {
            return $attempts;
        }
        try {
            foreach (MarketImageModelRuntimeService::options($tenantId) as $option) {
                if (!is_array($option)) {
                    continue;
                }
                if (!self::isMarketRuntimeOptionAvailable($option)) {
                    continue;
                }
                $candidate = $params;
                $candidate['channel'] = (string)($option['id'] ?? '');
                $candidate['model_id'] = (string)($option['id'] ?? '');
                $candidate['market_product_id'] = (int)($option['market_product_id'] ?? 0);
                unset($candidate['market_sku_id'], $candidate['sku_id']);
                if (is_array($option['skus'] ?? null) && $option['skus'] !== []) {
                    $sku = self::fallbackImageSkuForRatio((array)$option, $requestedRatio);
                    // Do not submit a different aspect ratio just because a fallback
                    // channel is available. The original request must remain intact.
                    if ($sku === []) {
                        continue;
                    }
                    $candidate['market_sku_id'] = (int)($sku['market_sku_id'] ?? 0);
                    $candidate['sku_id'] = (int)($sku['market_sku_id'] ?? 0);
                }
                $push(CanvasModelRouterService::applyToToolInput($tenantId, 'generate_image', $candidate));
            }
        } catch (\Throwable) {
        }
        return $attempts;
    }

    private static function isMarketRuntimeOptionAvailable(array $option): bool
    {
        $status = (int)($option['status'] ?? (($option['enabled'] ?? true) === false || ($option['available'] ?? true) === false ? 0 : 1));
        return $status === 1
            && ($option['enabled'] ?? true) !== false
            && ($option['available'] ?? true) !== false
            && !empty($option['skus']);
    }

    private static function hasExplicitImageModelSelection(array $params): bool
    {
        // Agent requests always send this flag, including false for a project default.
        // Older/direct callers remain compatible: an explicit model/SKU locks the task.
        if (array_key_exists('model_selection_explicit', $params)) {
            return filter_var($params['model_selection_explicit'], FILTER_VALIDATE_BOOL);
        }
        if (!empty($params['market_sku_id']) || !empty($params['sku_id']) || !empty($params['image_sku_id']) || !empty($params['market_product_id'])) {
            return true;
        }
        foreach (['channel', 'model', 'model_id', 'image_model_id'] as $key) {
            if (trim((string)($params[$key] ?? '')) !== '') {
                return true;
            }
        }
        return false;
    }

    /** Select a fallback SKU that can honor the user-requested aspect ratio. */
    private static function fallbackImageSkuForRatio(array $option, string $requestedRatio): array
    {
        $skus = array_values(array_filter((array)($option['skus'] ?? []), 'is_array'));
        if ($skus === []) {
            return [];
        }
        if ($requestedRatio === '') {
            return (array)$skus[0];
        }
        foreach ($skus as $sku) {
            $ratios = array_values(array_filter(array_map(
                static fn($value): string => self::normalizedImageAspectRatio(
                    is_array($value) ? (string)($value['value'] ?? $value['ratio'] ?? '') : (string)$value
                ),
                (array)($sku['ratio_options'] ?? [])
            )));
            // An SKU without a fixed ratio forwards the requested ratio to the provider.
            if ($ratios === [] || in_array($requestedRatio, $ratios, true)) {
                return (array)$sku;
            }
        }
        return [];
    }

    private static function normalizedImageAspectRatio(string $ratio): string
    {
        $ratio = trim($ratio);
        if (preg_match('/^(\d+(?:\.\d+)?)\s*(?::|x|X|\/)\s*(\d+(?:\.\d+)?)$/', $ratio, $matches) !== 1) {
            return $ratio;
        }
        $width = (float)$matches[1];
        $height = (float)$matches[2];
        if ($width <= 0 || $height <= 0) {
            return $ratio;
        }
        return rtrim(rtrim((string)$width, '0'), '.') . ':' . rtrim(rtrim((string)$height, '0'), '.');
    }

    private static function shouldTryNextImageMarket(string $message): bool
    {
        $message = trim($message);
        if ($message === '') {
            return false;
        }
        foreach (['暂无可用渠道', '无可用渠道', '可用渠道', '渠道不可用', 'no available channel', 'channel unavailable'] as $needle) {
            if (stripos($message, $needle) !== false) {
                return true;
            }
        }
        return false;
    }

    private static function imageMarketAttemptMessage(array $params, string $message): string
    {
        $parts = array_values(array_filter([
            (string)($params['channel'] ?? $params['model_id'] ?? ''),
            !empty($params['market_product_id']) ? 'product#' . (int)$params['market_product_id'] : '',
        ]));
        return ($parts === [] ? '图片模型' : implode(' / ', $parts)) . '：' . $message;
    }

    private static function imageMarketFallbackErrorMessage(array $errors, ?Exception $lastError): string
    {
        $errors = array_values(array_filter(array_unique(array_map('trim', $errors))));
        if ($errors === []) {
            return $lastError ? $lastError->getMessage() : '算力市场图片生成失败';
        }
        return '算力市场图片模型均暂不可用：' . implode('；', array_slice($errors, 0, 3));
    }

    private static function formatMarketImageResult(int $consumptionId, array $reserve, array $result): array
    {
        $items = [];
        foreach ((array)($result['images'] ?? []) as $index => $row) {
            if (!is_array($row)) {
                continue;
            }
            $rawUrl = (string)($row['image_url'] ?? $row['url'] ?? $row['file_url'] ?? $row['image_uri'] ?? '');
            $url = self::formatRunUrl($rawUrl, $row);
            if ($url === '') {
                continue;
            }
            $items[] = array_merge($row, [
                'id' => (int)($row['id'] ?? ($index + 1)),
                'url' => $url,
                'image_url' => $url,
            ]);
        }
        $snapshot = (array)($reserve['market_snapshot'] ?? []);
        $status = (string)($result['status'] ?? (empty($items) ? 'running' : 'success'));
        return GenerationTaskResultService::carry([
            'task_id' => $consumptionId,
            'provider_task_id' => (string)($result['provider_task_id'] ?? ''),
            'provider_request_id' => (string)($result['provider_request_id'] ?? ''),
            'status' => $status,
            'error' => $status === 'success' ? '' : (string)($result['error'] ?? ''),
            'market_product_id' => (int)($snapshot['product_id'] ?? 0),
            'market_sku_id' => (int)($snapshot['sku_id'] ?? 0),
            'images' => $items,
            'results' => $items,
        ], $result);
    }

    private static function marketImageErrorMessage(string $message): string
    {
        $message = trim($message);
        if (str_contains($message, '暂无可用渠道') || str_contains($message, '可用渠道')) {
            return '算力市场图片模型上游渠道不可用，请重新同步该模型资源，或改用已上架的图片应用 API';
        }
        return $message !== '' ? $message : '算力市场图片生成失败';
    }

    public static function generateVideo(int $tenantId, int $userId, array $params): array
    {
        self::assertGenerationProject($tenantId, $userId, $params);
        $params = self::applyAdvancedParameters($tenantId, $params, 'video');
        $params = self::prepareMentionParams($params);
        $params['__request_user_id'] = $userId;
        $params = \app\common\service\app\aigc_canvas\prompt\VideoPromptSubmissionService::prepareVideoRequest($tenantId, $params);
        $params = CanvasModelRouterService::applyToToolInput($tenantId, 'generate_video', $params);
        $started = microtime(true);
        $run = self::createRun($tenantId, $userId, $params, 'video', 'power_market_video');
        try {
            if (!self::hasMarketVideoSelection($params)) {
                throw new Exception('暂无可用的算力市场视频模型API或应用API资源');
            }
            $result = self::withVideoSubmissionSnapshot(self::generateMarketVideo($tenantId, $userId, $run, $params), $params);
            self::finishRun($run, $result, self::normalizeRunStatus((string)($result['status'] ?? ''), $result), (string)($result['error'] ?? ''), $started);
            return $result;
        } catch (Exception $e) {
            self::finishRun($run, [], 'failed', $e->getMessage(), $started);
            throw $e;
        }
    }

    public static function generateMusic(int $tenantId, int $userId, array $params): array
    {
        self::assertGenerationProject($tenantId, $userId, $params);
        $params = self::applyAdvancedParameters($tenantId, $params, 'music');
        $params = self::prepareMentionParams($params);
        $params = CanvasModelRouterService::applyToToolInput($tenantId, 'generate_music', $params);
        $started = microtime(true);
        $run = self::createRun($tenantId, $userId, $params, 'music', 'power_market_music');
        try {
            if (empty($params['market_sku_id']) && empty($params['sku_id'])) {
                throw new Exception('暂无可用的算力市场音乐生成 API 资源');
            }
            $result = self::generateMarketMusic($tenantId, $userId, $run, $params);
            self::finishRun($run, $result, self::normalizeRunStatus((string)($result['status'] ?? ''), $result), (string)($result['error'] ?? ''), $started);
            return $result;
        } catch (Exception $e) {
            self::finishRun($run, [], 'failed', $e->getMessage(), $started);
            throw $e;
        }
    }

    private static function generateMarketVideo(int $tenantId, int $userId, AigcCanvasRun $run, array $params): array
    {
        $request = self::normalizeVideoParams($params, $tenantId, $userId);
        if (is_array($params['provider_params'] ?? null)) $request['provider_params'] = (array)$params['provider_params'];
        $runtime = MarketGenerationRuntime::selection('video', $params);
        $reserve = $runtime->reserve($tenantId,$userId,self::APP_CODE,'video_generate','aigc_canvas_run',(string)$run['id'],$request);
        $runtime->bind((int)$reserve['app_task_id'],(int)$run['id'],$tenantId,$userId);
        $result = $runtime->submit((int)$reserve['consumption_id'],$request,$tenantId,$userId);
        return self::formatMarketVideoResult((int)$reserve['consumption_id'],$reserve,$result);
    }

    private static function formatMarketVideoResult(int $consumptionId, array $reserve, array $result): array
    {
        $items = [];
        foreach ((array)($result['videos'] ?? []) as $index => $row) {
            if (!is_array($row)) {
                continue;
            }
            $rawUrl = (string)($row['video_url'] ?? $row['url'] ?? $row['file_url'] ?? $row['video_uri'] ?? '');
            $url = self::formatRunUrl($rawUrl, $row);
            if ($url === '') {
                continue;
            }
            $items[] = array_merge($row, [
                'id' => (int)($row['id'] ?? ($index + 1)),
                'url' => $url,
                'video_url' => $url,
                'file_url' => $url,
            ]);
        }
        $snapshot = (array)($reserve['market_snapshot'] ?? []);
        $status = (string)($result['status'] ?? (empty($items) ? 'running' : 'success'));
        return GenerationTaskResultService::carry([
            'task_id' => $consumptionId,
            'provider_task_id' => (string)($result['provider_task_id'] ?? ''),
            'provider_request_id' => (string)($result['provider_request_id'] ?? ''),
            'status' => $status,
            'error' => (string)($result['error'] ?? $result['error_msg'] ?? ''),
            'market_product_id' => (int)($snapshot['product_id'] ?? 0),
            'market_sku_id' => (int)($snapshot['sku_id'] ?? 0),
            'videos' => $items,
            'results' => $items,
        ], $result);
    }

    private static function generateMarketMusic(int $tenantId, int $userId, AigcCanvasRun $run, array $params): array
    {
        $request = self::normalizeMusicParams($params);
        if (is_array($params['provider_params'] ?? null)) $request['provider_params'] = (array)$params['provider_params'];
        $runtime = MarketGenerationRuntime::selection('audio', $params + ['resource_type'=>'app_api','upstream_app_code'=>'music_generation']);
        $reserve = $runtime->reserve($tenantId,$userId,self::APP_CODE,'music_generate','aigc_canvas_run',(string)$run['id'],$request);
        $runtime->bind((int)$reserve['app_task_id'],(int)$run['id'],$tenantId,$userId);
        $result = $runtime->submit((int)$reserve['consumption_id'],$request,$tenantId,$userId);
        return self::formatMarketMusicResult((int)$reserve['consumption_id'],$reserve,$result);
    }

    private static function formatMarketMusicResult(int $consumptionId, array $reserve, array $result): array
    {
        $items = [];
        foreach ((array)($result['items'] ?? []) as $index => $row) {
            if (!is_array($row)) {
                continue;
            }
            $rawUrl = (string)($row['audio_url'] ?? $row['url'] ?? $row['file_url'] ?? $row['audio_uri'] ?? '');
            $url = self::formatRunUrl($rawUrl, $row);
            if ($url === '') {
                continue;
            }
            $items[] = array_merge($row, [
                'id' => (int)($row['id'] ?? ($index + 1)),
                'url' => $url,
                'audio_url' => $url,
                'file_url' => $url,
            ]);
        }
        $snapshot = (array)($reserve['market_snapshot'] ?? []);
        $status = (string)($result['status'] ?? (empty($items) ? 'running' : 'success'));
        return GenerationTaskResultService::carry([
            'task_id' => $consumptionId,
            'provider_task_id' => (string)($result['provider_task_id'] ?? ''),
            'provider_request_id' => (string)($result['provider_request_id'] ?? ''),
            'status' => $status,
            'error' => (string)($result['error'] ?? ''),
            'market_product_id' => (int)($snapshot['product_id'] ?? 0),
            'market_sku_id' => (int)($snapshot['sku_id'] ?? 0),
            'items' => $items,
            'audios' => $items,
            'results' => $items,
        ], $result);
    }

    public static function generateText(int $tenantId, int $userId, array $params): array
    {
        self::assertGenerationProject($tenantId, $userId, $params);
        $params = self::applyAdvancedParameters($tenantId, $params, 'text');
        $params = self::prepareMentionParams($params);
        $started = microtime(true);
        $run = self::createRun($tenantId, $userId, $params, 'text', 'power_market_text');
        try {
            $referenceImages = self::normalizeReferenceImages($params, $tenantId, $userId, false);
            $prompt = self::resolveTextPrompt($params, $referenceImages);
            if ($prompt === '') {
                throw new Exception('请填写系统提示词或补充输入，或连接文本节点/参考图');
            }
            $llmParams = [
                'content' => $prompt,
                'system_prompt' => self::resolveTextSystemPrompt($params),
                'model_code' => (string)($params['model_code'] ?? $params['model'] ?? ''),
                // A chosen canvas model must not silently bill a different model.
                '_disable_model_fallback' => self::textModelSelection($params) !== [],
                'business_id' => (int)$run['id'],
                'reference_images' => $referenceImages,
                'source_app_code' => self::APP_CODE,
                'source_type' => 'canvas_text',
                'source_id' => (string)($params['node_id'] ?? ''),
            ];
            foreach (['max_tokens', 'enable_thinking', 'request_timeout_seconds', 'model_config'] as $key) {
                if (array_key_exists($key, $params)) {
                    $llmParams[$key] = $params[$key];
                }
            }
            if (!empty($params['tools']) && is_array($params['tools'])) {
                $llmParams['tools'] = $params['tools'];
            }
            if (isset($params['tool_choice']) && (is_string($params['tool_choice']) || is_array($params['tool_choice']))) {
                $llmParams['tool_choice'] = $params['tool_choice'];
            }
            if (self::validTextResponseFormat($params['response_format'] ?? null)) {
                $llmParams['response_format'] = $params['response_format'];
            }
            $result = self::llmText($tenantId, $userId, $llmParams);
            if (empty($result['task_id']) && !empty($result['consumption_id'])) {
                $result['task_id'] = (int)$result['consumption_id'];
            }
            self::finishRun($run, $result, 'success', '', $started);
            return $result;
        } catch (Exception $e) {
            self::finishRun($run, [], 'failed', $e->getMessage(), $started);
            throw $e;
        }
    }

    public static function streamText(int $tenantId, int $userId, array $params, ?callable $onEvent = null): array
    {
        self::assertGenerationProject($tenantId, $userId, $params);
        $params = self::applyAdvancedParameters($tenantId, $params, 'text');
        $params = self::prepareMentionParams($params);
        $started = microtime(true);
        $run = self::createRun($tenantId, $userId, $params, 'text', 'power_market_text');
        try {
            $referenceImages = self::normalizeReferenceImages($params, $tenantId, $userId, false);
            $prompt = self::resolveTextPrompt($params, $referenceImages);
            if ($prompt === '') {
                throw new Exception('请填写系统提示词或补充输入，或连接文本节点/参考图');
            }
            $llmParams = [
                'content' => $prompt,
                'system_prompt' => self::resolveTextSystemPrompt($params),
                'model_code' => (string)($params['model_code'] ?? $params['model'] ?? ''),
                // A chosen canvas model must not silently bill a different model.
                '_disable_model_fallback' => self::textModelSelection($params) !== [],
                'business_id' => (int)$run['id'],
                'reference_images' => $referenceImages,
                'source_app_code' => self::APP_CODE,
                'source_type' => (string)($params['source_type'] ?? 'canvas_text'),
                'source_id' => (string)($params['node_id'] ?? $params['source_id'] ?? ''),
            ];
            foreach (['max_tokens', 'enable_thinking', 'request_timeout_seconds', 'model_config'] as $key) {
                if (array_key_exists($key, $params)) {
                    $llmParams[$key] = $params[$key];
                }
            }
            if (!empty($params['tools']) && is_array($params['tools'])) {
                $llmParams['tools'] = $params['tools'];
            }
            if (isset($params['tool_choice']) && (is_string($params['tool_choice']) || is_array($params['tool_choice']))) {
                $llmParams['tool_choice'] = $params['tool_choice'];
            }
            if (self::validTextResponseFormat($params['response_format'] ?? null)) {
                $llmParams['response_format'] = $params['response_format'];
            }
            $result = self::llmText($tenantId, $userId, $llmParams, $onEvent);
            if (empty($result['task_id']) && !empty($result['consumption_id'])) {
                $result['task_id'] = (int)$result['consumption_id'];
            }
            self::finishRun($run, $result, 'success', '', $started);
            return $result;
        } catch (Exception $e) {
            self::finishRun($run, [], 'failed', $e->getMessage(), $started);
            throw $e;
        }
    }

    public static function videoTaskDetail(int $tenantId, int $userId, int $taskId): array
    {
        $marketDetail = self::marketVideoTaskDetail($tenantId, $userId, $taskId);
        self::syncRunsForSourceTask($tenantId, 'video', $taskId, $marketDetail);
        return $marketDetail;
    }

    public static function musicTaskDetail(int $tenantId, int $userId, int $taskId): array
    {
        $marketDetail = self::marketMusicTaskDetail($tenantId, $userId, $taskId);
        self::syncRunsForSourceTask($tenantId, 'music', $taskId, $marketDetail);
        return $marketDetail;
    }

    public static function imageTaskDetail(int $tenantId, int $userId, int $taskId): array
    {
        $marketDetail = self::marketImageTaskDetail($tenantId, $userId, $taskId);
        self::syncRunsForSourceTask($tenantId, 'image', $taskId, $marketDetail);
        return $marketDetail;
    }

    public static function textTaskDetail(int $tenantId, int $userId, int $taskId): array
    {
        $run = self::findTextRunForTask($tenantId, $userId, $taskId);
        if (!$run->isEmpty()) {
            $result = self::repairLegacyProjectText(self::normalizeRunPayload($run['result_json'] ?? []));
            $content = (string)($result['content'] ?? $result['text'] ?? '');
            return [
                'id' => $taskId,
                'task_id' => (int)($run['source_task_id'] ?: $taskId),
                'run_id' => (int)$run['id'],
                'status' => (string)($result['status'] ?? $run['status'] ?? ($content !== '' ? 'success' : 'running')),
                'error' => (string)($result['error'] ?? $run['error'] ?? ''),
                'content' => $content,
                'text' => $content,
                'model_code' => (string)($result['model_code'] ?? ''),
                'channel_code' => (string)($result['channel_code'] ?? ''),
                'finish_reason' => (string)($result['finish_reason'] ?? ''),
                'usage' => $result['usage'] ?? [],
                'billing' => $result['billing'] ?? [],
                'charge_points' => $result['charge_points'] ?? '0.00',
            ];
        }

        $query = AiConsumptionLog::where([
            'id' => $taskId,
            'tenant_id' => $tenantId,
            'app_code' => self::APP_CODE,
            'provider' => 'power_market',
        ]);
        if ($userId > 0) {
            $query->where('user_id', $userId);
        }
        $consumption = $query->findOrEmpty();
        if ($consumption->isEmpty()) {
            return [];
        }
        return [
            'id' => $taskId,
            'task_id' => $taskId,
            'run_id' => 0,
            'status' => (string)($consumption['run_status'] ?? 'running'),
            'error' => (string)($consumption['error_message'] ?? ''),
            'content' => '',
            'text' => '',
        ];
    }

    private static function findTextRunForTask(int $tenantId, int $userId, int $taskId)
    {
        $query = AigcCanvasRun::where([
            'tenant_id' => $tenantId,
            'run_type' => 'text',
            'source_task_id' => $taskId,
            'delete_time' => 0,
        ]);
        if ($userId > 0) {
            $query->where('user_id', $userId);
        }
        $run = $query->findOrEmpty();
        if (!$run->isEmpty()) {
            return $run;
        }
        $query = AigcCanvasRun::where([
            'tenant_id' => $tenantId,
            'run_type' => 'text',
            'id' => $taskId,
            'delete_time' => 0,
        ]);
        if ($userId > 0) {
            $query->where('user_id', $userId);
        }
        return $query->findOrEmpty();
    }

    private static function marketImageTaskDetail(int $tenantId, int $userId, int $consumptionId): array
    {
        $query = AiConsumptionLog::where([
            'id' => $consumptionId,
            'tenant_id' => $tenantId,
            'app_code' => self::APP_CODE,
            'action_code' => 'generate',
            'provider' => 'power_market',
        ]);
        $query->whereIn('protocol', ['image_generate', 'application_api']);
        if ($userId > 0) {
            $query->where('user_id', $userId);
        }
        $consumption = $query->findOrEmpty();
        if ($consumption->isEmpty()) {
            throw new Exception('任务不存在或无权访问');
        }
        $result = MarketGenerationRuntime::consumption($consumptionId,$tenantId,(int)$consumption['user_id'])->refresh($consumptionId,$tenantId,(int)$consumption['user_id']);
        return self::formatMarketImageResult($consumptionId, [
            'market_snapshot' => (array)$consumption['price_snapshot'],
        ], $result + [
            'error' => (string)($consumption['error_message'] ?? ''),
        ]);
    }

    private static function marketMusicTaskDetail(int $tenantId, int $userId, int $consumptionId): array
    {
        $query = AiConsumptionLog::where([
            'id' => $consumptionId,
            'tenant_id' => $tenantId,
            'app_code' => self::APP_CODE,
            'action_code' => 'music_generate',
            'provider' => 'power_market',
            'protocol' => 'application_api',
        ]);
        if ($userId > 0) {
            $query->where('user_id', $userId);
        }
        $consumption = $query->findOrEmpty();
        if ($consumption->isEmpty()) {
            throw new Exception('任务不存在或无权访问');
        }
        $result = MarketGenerationRuntime::consumption($consumptionId,$tenantId,(int)$consumption['user_id'])->refresh($consumptionId,$tenantId,(int)$consumption['user_id']);
        return self::formatMarketMusicResult($consumptionId, [
            'market_snapshot' => (array)$consumption['price_snapshot'],
        ], $result + [
            'error' => (string)($consumption['error_message'] ?? ''),
        ]);
    }

    private static function marketVideoTaskDetail(int $tenantId, int $userId, int $consumptionId): array
    {
        $query = AiConsumptionLog::where([
            'id' => $consumptionId,
            'tenant_id' => $tenantId,
            'app_code' => self::APP_CODE,
            'action_code' => 'video_generate',
            'provider' => 'power_market',
        ]);
        if ($userId > 0) {
            $query->where('user_id', $userId);
        }
        $consumption = $query->findOrEmpty();
        if ($consumption->isEmpty()) {
            throw new Exception('任务不存在或无权访问');
        }
        $snapshot = (array)$consumption['price_snapshot'];
        $result = MarketGenerationRuntime::consumption($consumptionId,$tenantId,(int)$consumption['user_id'])->refresh($consumptionId,$tenantId,(int)$consumption['user_id']);
        return self::formatMarketVideoResult($consumptionId, [
            'market_snapshot' => $snapshot,
        ], $result + [
            'error' => (string)($consumption['error_message'] ?? ''),
        ]);
    }

    public static function clearAllBusinessData(): void
    {
        AigcCanvasProject::where('id', '>', 0)->delete();
        AigcCanvasRun::where('id', '>', 0)->delete();
    }

    private static function resourceStatusItem(string $name, string $requiredFor, string $resourceLabel, array $options, string $resourceType = 'model_api', string $message = ''): array
    {
        $count = count($options);
        return [
            'resource_type' => $resourceType,
            'resource_type_label' => $resourceLabel,
            'name' => $name,
            'required_for' => $requiredFor,
            'available' => $count > 0,
            'channel_ready' => $count > 0,
            'ready' => $count > 0,
            'channel_count' => $count,
            'message' => $message !== '' ? $message : ($count > 0 ? '算力市场已上架 ' . $count . ' 个可用资源' : '暂无租户可用的算力市场资源'),
        ];
    }

    private static function marketVideoRuntime(array $selection): string
    {
        $value = implode('|', array_map('strval', [
            $selection['resource_type'] ?? '',
            $selection['model_id'] ?? '',
            $selection['channel'] ?? '',
        ]));
        return str_contains($value, 'app_api') || str_contains($value, 'market_video_app:')
            ? MarketVideoAppRuntimeService::class
            : MarketVideoModelRuntimeService::class;
    }

    private static function hasMarketVideoSelection(array $selection): bool
    {
        if (!empty($selection['market_sku_id']) || !empty($selection['sku_id']) || !empty($selection['market_product_id'])) {
            return true;
        }
        foreach (['channel', 'model_id', 'video_model_id'] as $key) {
            $value = (string)($selection[$key] ?? '');
            if (str_starts_with($value, 'market_video_model:') || str_starts_with($value, 'market_video_app:')) {
                return true;
            }
        }
        return false;
    }

    private static function textConfig(int $tenantId): array
    {
        try {
            $groups = MarketTextModelRuntimeService::modelGroups($tenantId);
            $models = [];
            foreach ($groups as $group) {
                foreach ((array)($group['options'] ?? []) as $option) {
                    if (!is_array($option)) {
                        continue;
                    }
                    $code = (string)($option['id'] ?? $option['product_id'] ?? $option['model_code'] ?? '');
                    if ($code === '') {
                        continue;
                    }
                    $models[$code] = [
                        'code' => $code,
                        'resource_type' => PowerMarketService::TYPE_MODEL,
                        'model_type' => 'text',
                        'category_code' => 'text',
                        'category_name' => '文本生成',
                        'name' => (string)($option['name'] ?? $option['model_code'] ?? $code),
                        'description' => (string)($option['description'] ?? ''),
                        'display_icon' => (string)($option['display_icon'] ?? ''),
                        'marketing_tags' => $option['marketing_tags'] ?? [],
                        'channel_source' => (string)($option['channel_source'] ?? 'unknown'),
                        'channel_source_label' => (string)($option['channel_source_label'] ?? '其他渠道'),
                        'health_24h' => $option['health_24h'] ?? null,
                        'model_code' => (string)($option['model_code'] ?? ''),
                        'market_product_id' => (int)($option['product_id'] ?? 0),
                        'market_sku_id' => (int)($option['market_sku_id'] ?? 0),
                        'sku_id' => (int)($option['sku_id'] ?? $option['market_sku_id'] ?? 0),
                        'market_input_sku_id' => (int)($option['market_input_sku_id'] ?? 0),
                        'market_output_sku_id' => (int)($option['market_output_sku_id'] ?? 0),
                        'market_input_sku_key' => (string)($option['market_input_sku_key'] ?? ''),
                        'market_output_sku_key' => (string)($option['market_output_sku_key'] ?? ''),
                        'price_source' => (string)($option['price_source'] ?? 'power_market_text_model'),
                        'tenant_input_unit_price' => $option['tenant_input_unit_price'] ?? null,
                        'tenant_output_unit_price' => $option['tenant_output_unit_price'] ?? null,
                        'billing_unit' => $option['billing_unit'] ?? 'token',
                        'billing_unit_size' => $option['billing_unit_size'] ?? null,
                        'supports_vision' => !empty($option['supports_vision']),
                        'canvas_parameters' => MarketGenerationControls::definitions($option, 'text'),
                        'provider' => 'power_market',
                    ];
                }
            }
            $models = array_values($models);
            return [
                'enabled' => $models !== [],
                'models' => $models,
                'defaults' => ['model' => (string)($models[0]['code'] ?? '')],
                'message' => $models !== [] ? '可用' : '暂无租户可用的算力市场文本模型资源',
            ];
        } catch (Exception $e) {
            return [
                'enabled' => false,
                'models' => [],
                'defaults' => [],
                'message' => $e->getMessage(),
            ];
        }
    }

    public static function llmText(int $tenantId, int $userId, array $params, ?callable $onEvent = null): array
    {
        $params['source_app_code'] = (string)($params['source_app_code'] ?? self::APP_CODE);
        $params['business_table'] = (string)($params['business_table'] ?? 'aigc_canvas_run');
        $params['action_code'] = (string)($params['action_code'] ?? $params['source_type'] ?? 'canvas_text');
        $selection = self::textModelSelection($params);
        if ($selection !== []) {
            $params['model_selection'] = $selection;
        }
        return MarketTextModelRuntimeService::generate($tenantId, $userId, $params, $onEvent);
    }

    private static function textModelSelection(array $params): array
    {
        $selection = [];
        foreach (['id', 'product_id', 'model_code', 'model_id', 'model', 'market_product_id', 'market_sku_id', 'sku_id', 'market_input_sku_id', 'market_output_sku_id'] as $key) {
            $value = $params[$key] ?? null;
            if ($value === null || $value === '') {
                continue;
            }
            $selection[$key] = $value;
        }
        if (empty($selection['product_id']) && !empty($selection['market_product_id'])) {
            $selection['product_id'] = (int)$selection['market_product_id'];
        }
        if (empty($selection['id']) && !empty($selection['product_id'])) {
            $selection['id'] = (string)$selection['product_id'];
        }
        if (empty($selection['model_code'])) {
            $selection['model_code'] = (string)($selection['model_id'] ?? $selection['model'] ?? '');
        }
        return array_filter($selection, static fn($value) => $value !== '' && $value !== null);
    }

    private static function validTextResponseFormat($value): bool
    {
        return is_array($value) && !empty($value['type']) && is_string($value['type']);
    }

    private static function projectQuery(int $tenantId, int $userId, int $id)
    {
        $query = AigcCanvasProject::where(['tenant_id' => $tenantId, 'id' => $id])->where('delete_time', 0);
        if ($userId > 0) {
            $query->where('user_id', $userId);
        }
        return $query;
    }

    private static function normalizeList($value): array
    {
        return is_array($value) ? array_values(self::repairLegacyProjectText($value)) : [];
    }

    /**
     * Historic canvas payloads contain a small set of values that were saved
     * after a GBK/UTF-8 conversion mismatch. Repair only those verified values
     * while preserving arbitrary user prompts and URLs.
     *
     * @param mixed $value
     * @return mixed
     */
    private static function repairLegacyProjectText($value)
    {
        if (is_string($value)) {
            $value = str_replace(
                array_keys(self::LEGACY_TEXT_REPLACEMENTS),
                array_values(self::LEGACY_TEXT_REPLACEMENTS),
                $value
            );
            return self::repairUtf8DecodedAsGb18030($value);
        }
        if (!is_array($value)) {
            return $value;
        }
        foreach ($value as $key => $item) {
            $value[$key] = self::repairLegacyProjectText($item);
        }
        return $value;
    }

    /**
     * Applies the legacy canvas text compatibility rules to user-visible API
     * payloads that are stored outside a project snapshot.
     *
     * @param mixed $value
     * @return mixed
     */
    public static function repairLegacyCanvasText($value)
    {
        return self::repairLegacyProjectText($value);
    }

    /**
     * Repair historic text whose UTF-8 bytes were decoded as GBK/GB18030.
     *
     * The conversion is intentionally gated by the non-printable/private-use
     * characters produced by that failure. This prevents ordinary Chinese
     * prompts from being reinterpreted on every project read.
     */
    private static function repairUtf8DecodedAsGb18030(string $value): string
    {
        if ($value === '' || !function_exists('iconv') || !function_exists('mb_check_encoding') || !function_exists('mb_convert_encoding')) {
            return $value;
        }

        $parts = preg_split('/([\x{3002}\x{FF0C}\x{FF1B}\x{FF1A}\x{FF01}\x{FF1F}\r\n]+)/u', $value, -1, PREG_SPLIT_DELIM_CAPTURE);
        if (!is_array($parts) || count($parts) === 1) {
            return self::repairUtf8DecodedAsGb18030Fragment($value);
        }

        foreach ($parts as $index => $part) {
            if ($index % 2 === 0) {
                $parts[$index] = self::repairUtf8DecodedAsGb18030Fragment($part);
            }
        }
        return implode('', $parts);
    }

    private static function repairUtf8DecodedAsGb18030Fragment(string $value): string
    {
        $legacyMarkers = preg_match_all('/[\x{0080}-\x{009F}\x{20AC}\x{E000}-\x{F8FF}]/u', $value, $matches);
        if ($legacyMarkers === false || $legacyMarkers < 2) {
            return $value;
        }

        $singleByteMap = self::legacyGb18030SingleByteMap();
        $candidate = '';
        foreach (preg_split('//u', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $character) {
            $candidate .= $singleByteMap[$character]
                ?? (@iconv('UTF-8', 'GB18030//IGNORE', $character) ?: '');
        }
        if (!is_string($candidate) || $candidate === '') {
            return $value;
        }

        if (!mb_check_encoding($candidate, 'UTF-8')) {
            $candidate = @mb_convert_encoding($candidate, 'UTF-8', 'UTF-8');
        }
        if (!is_string($candidate) || $candidate === '' || !mb_check_encoding($candidate, 'UTF-8')) {
            return $value;
        }

        $candidateMarkers = preg_match_all('/[\x{0080}-\x{009F}\x{20AC}\x{E000}-\x{F8FF}]/u', $candidate, $matches);
        if ($candidateMarkers === false || $candidateMarkers >= $legacyMarkers) {
            return $value;
        }

        return $candidate;
    }

    private static function legacyGb18030SingleByteMap(): array
    {
        static $map = null;
        if (is_array($map)) {
            return $map;
        }

        $map = [];
        foreach (range(0x80, 0xFF) as $byte) {
            $decoded = @mb_convert_encoding(chr($byte), 'UTF-8', 'GB18030');
            if (is_string($decoded) && $decoded !== '' && preg_match('/^.$/us', $decoded)) {
                $map[$decoded] = chr($byte);
            }
        }
        return $map;
    }

    private static function normalizeViewport($value): array
    {
        if (!is_array($value)) {
            return ['x' => 100, 'y' => 50, 'zoom' => 0.82];
        }
        $viewport = [
            'x' => (float)($value['x'] ?? 100),
            'y' => (float)($value['y'] ?? 50),
            'zoom' => (float)($value['zoom'] ?? $value['k'] ?? 0.82),
        ];
        $viewport['agentRevision']=max(0,(int)($value['agentRevision']??0));
        $viewport['saveRevision']=max(0,(int)($value['saveRevision']??0));
        if (is_array($value['saveReceipt'] ?? null)) $viewport['saveReceipt'] = $value['saveReceipt'];
        if (is_array($value['agentPatches'] ?? null)) $viewport['agentPatches'] = array_values($value['agentPatches']);
        if (!empty($value['pages']) && is_array($value['pages'])) {
            $pages = [];
            foreach ($value['pages'] as $page) {
                if (!is_array($page) || empty($page['id'])) {
                    throw new Exception('画布信息无效');
                }
                $id = (string)$page['id'];
                if (isset($pages[$id])) {
                    throw new Exception('画布标识重复');
                }
                $pageViewport = is_array($page['viewport'] ?? null) ? $page['viewport'] : [];
                $pages[$id] = [
                    'id' => $id,
                    'name' => mb_substr(trim((string)($page['name'] ?? '')) ?: '未命名画布', 0, 120),
                    'nodeIds' => array_values(array_unique(array_map('strval', is_array($page['nodeIds'] ?? null) ? $page['nodeIds'] : []))),
                    'viewport' => [
                        'x' => (float)($pageViewport['x'] ?? 0),
                        'y' => (float)($pageViewport['y'] ?? 0),
                        'k' => (float)($pageViewport['k'] ?? $pageViewport['zoom'] ?? 1),
                    ],
                    'createdAt' => (int)($page['createdAt'] ?? 0),
                    'updatedAt' => (int)($page['updatedAt'] ?? 0),
                ];
            }
            $viewport['pages'] = array_values($pages);
            $active = (string)($value['currentCanvasId'] ?? '');
            $viewport['currentCanvasId'] = isset($pages[$active]) ? $active : (string)array_key_first($pages);
        }
        return $viewport;
    }

    private static function formatProject(array $row, bool $full = false): array
    {
        $nodeCount = array_key_exists('node_count', $row)
            ? max(0, (int)$row['node_count'])
            : count(self::normalizeList($row['nodes_json'] ?? []));
        $edgeCount = array_key_exists('edge_count', $row)
            ? max(0, (int)$row['edge_count'])
            : count(self::normalizeList($row['edges_json'] ?? []));
        $nodes = self::normalizeList($row['nodes_json'] ?? []);
        // Existing installations can use DATETIME while newer installs use an
        // integer timestamp. Normalize both forms before returning project data.
        $createTime = self::normalizeRunTime($row['create_time'] ?? 0);
        $updateTime = self::normalizeRunTime($row['update_time'] ?? 0);
        if ($updateTime <= 0) {
            $updateTime = $createTime;
        }
        if ($createTime <= 0) {
            $createTime = $updateTime;
        }
        $generatedThumbnail = self::firstGeneratedProjectImageThumbnail($nodes);
        $data = [
            'id' => (int)$row['id'],
            'name' => self::repairLegacyProjectText((string)($row['name'] ?? '未命名项目')),
            'thumbnail' => self::formatThumbnail($generatedThumbnail ?: (string)($row['thumbnail'] ?? '')),
            'node_count' => $nodeCount,
            'edge_count' => $edgeCount,
            'createdAt' => $createTime * 1000,
            'updatedAt' => $updateTime * 1000,
            'lastSavedAt' => $updateTime * 1000,
            'create_time' => $createTime,
            'update_time' => $updateTime,
            'last_saved_at' => $updateTime,
            'tenant_id' => (int)($row['tenant_id'] ?? 0),
            'user_id' => (int)($row['user_id'] ?? 0),
            'sort' => (int)($row['sort'] ?? 0),
            'status' => (int)($row['status'] ?? 1),
        ];
        if ($full) {
            $nodes = self::repairLegacyProjectText(self::normalizeList($row['nodes_json'] ?? []));
            $data['nodes'] = self::repairProjectNodesFromRuns(
                (int)($row['tenant_id'] ?? 0),
                (int)($row['id'] ?? 0),
                $nodes
            );
            $data['edges'] = self::repairLegacyProjectText(self::normalizeList($row['edges_json'] ?? []));
            foreach ($data['nodes'] as &$node) $node['metadata']=CanvasTemplateMediaStorage::refresh($node['metadata'] ?? [],(int)$row['tenant_id']);
            unset($node);
            $data['viewport'] = self::normalizeViewport($row['viewport_json'] ?? []);
            unset($data['viewport']['agentPatches']);
            $data['registered_assets'] = self::projectRegisteredAssets((int)$row['tenant_id'], (int)$row['user_id'], (int)$row['id']);
        }
        return $data;
    }

    private static function firstGeneratedProjectImageThumbnail(array $nodes): string
    {
        $candidates = [];
        foreach ($nodes as $index => $node) {
            if (!is_array($node) || (string)($node['type'] ?? '') !== 'image') {
                continue;
            }
            $metadata = is_array($node['metadata'] ?? null) ? $node['metadata'] : [];
            $url = self::nodeMetadataMediaUrl('image', $metadata);
            if ($url === '') {
                continue;
            }
            $source = strtolower((string)($metadata['source'] ?? $metadata['mediaSource'] ?? ''));
            if (empty($metadata['generatedAt']) && !in_array($source, ['generated', 'agent'], true)) {
                continue;
            }
            $time = (float)($metadata['generatedAt'] ?? $metadata['createdAt'] ?? $metadata['updatedAt'] ?? 0);
            $candidates[] = [
                'url' => $url,
                'time' => $time > 0 ? $time : $index,
                'index' => $index,
            ];
        }
        if (empty($candidates)) {
            return '';
        }
        usort($candidates, static function (array $left, array $right): int {
            $timeCompare = $left['time'] <=> $right['time'];
            return $timeCompare !== 0 ? $timeCompare : ($left['index'] <=> $right['index']);
        });
        return (string)($candidates[0]['url'] ?? '');
    }

    private static function repairProjectNodesFromRuns(int $tenantId, int $projectId, array $nodes): array
    {
        if ($tenantId <= 0 || $projectId <= 0 || empty($nodes)) {
            return $nodes;
        }

        $nodeIds = [];
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            $type = (string)($node['type'] ?? '');
            $id = trim((string)($node['id'] ?? ''));
            if ($id !== '' && in_array($type, ['image', 'video', 'audio'], true)) {
                $nodeIds[] = $id;
            }
        }
        $nodeIds = array_values(array_unique($nodeIds));
        if (empty($nodeIds)) {
            return $nodes;
        }

        $runs = AigcCanvasRun::where([
            'tenant_id' => $tenantId,
            'project_id' => $projectId,
            'delete_time' => 0,
        ])
            ->whereIn('node_id', $nodeIds)
            ->whereIn('run_type', ['image', 'video', 'music'])
            ->order('id', 'desc')
            ->limit(300)
            ->select()
            ->toArray();

        $runByNode = [];
        $seenNodes = [];
        foreach ($runs as $run) {
            $nodeId = trim((string)($run['node_id'] ?? ''));
            if ($nodeId === '' || isset($seenNodes[$nodeId])) {
                continue;
            }
            $seenNodes[$nodeId] = true;
            $formatted = self::formatRun($run, true);
            if ((string)($formatted['status'] ?? '') !== 'success') {
                continue;
            }
            $runType = (string)($formatted['run_type'] ?? $run['run_type'] ?? '');
            $url = (string)($formatted['file_url'] ?? $formatted['image_url'] ?? $formatted['video_url'] ?? $formatted['audio_url'] ?? '');
            if ($url === '') {
                continue;
            }
            $runByNode[$nodeId] = [
                'run_type' => $runType,
                'url' => $url,
                'source_task_id' => (int)($formatted['source_task_id'] ?? 0),
                'update_time' => (int)($formatted['update_time'] ?? time()),
            ];
        }
        if (empty($runByNode)) {
            return $nodes;
        }

        $changed = false;
        foreach ($nodes as $index => $node) {
            if (!is_array($node)) {
                continue;
            }
            $nodeId = trim((string)($node['id'] ?? ''));
            $type = (string)($node['type'] ?? '');
            $run = $runByNode[$nodeId] ?? null;
            if (!$run || !self::runTypeMatchesNodeType((string)$run['run_type'], $type)) {
                continue;
            }
            $metadata = is_array($node['metadata'] ?? null) ? $node['metadata'] : [];
            if (!self::canRestoreProjectRun($metadata, $run)) {
                continue;
            }
            // An explicit collection, including an empty one, is authoritative.
            if (isset($metadata['mediaItems']) && is_array($metadata['mediaItems'])) {
                continue;
            }
            if (self::nodeMetadataMediaUrl($type, $metadata) !== '') {
                continue;
            }

            $url = (string)$run['url'];
            if ($type === 'image') {
                $metadata['image'] = $url;
                $metadata['url'] = $url;
            } elseif ($type === 'video') {
                $metadata['url'] = $url;
            } else {
                $metadata['url'] = $url;
            }
            if (empty($metadata['taskId']) && !empty($run['source_task_id'])) {
                $metadata['taskId'] = (string)$run['source_task_id'];
            }
            $metadata['status'] = 'success';
            $metadata['errorDetails'] = '';
            $metadata['error'] = '';
            $metadata['pending'] = false;
            $metadata['mediaSource'] = $metadata['mediaSource'] ?? 'generated';
            $metadata['generatedAt'] = $metadata['generatedAt'] ?? ($run['update_time'] * 1000);
            $nodes[$index]['metadata'] = $metadata;
            $changed = true;
        }

        if ($changed) {
            $project = AigcCanvasProject::where([
                'tenant_id' => $tenantId,
                'id' => $projectId,
                'delete_time' => 0,
            ])->findOrEmpty();
            if (!$project->isEmpty()) {
                $project->save([
                    'nodes_json' => $nodes,
                    'update_time' => time(),
                ]);
            }
        }

        return $nodes;
    }

    private static function canRestoreProjectRun(array $metadata, array $run): bool
    {
        $status = strtolower(trim((string)($metadata['status'] ?? '')));
        // Live/failed/canceled attempts belong to their own task, not any older success.
        if (!empty($metadata['pending']) || in_array($status, ['running', 'queued', 'pending', 'submitted', 'loading', 'processing', 'failed', 'error', 'canceled', 'cancelled'], true)) {
            return false;
        }
        $taskId = (string)($metadata['taskId'] ?? $metadata['task_id'] ?? '');
        return $taskId === '' || $taskId === (string)($run['source_task_id'] ?? '');
    }

    private static function runTypeMatchesNodeType(string $runType, string $nodeType): bool
    {
        return ($runType === 'image' && $nodeType === 'image')
            || ($runType === 'video' && $nodeType === 'video')
            || ($runType === 'music' && $nodeType === 'audio');
    }

    private static function nodeMetadataMediaUrl(string $type, array $metadata): string
    {
        $keys = $type === 'image'
            ? ['image', 'url', 'image_url', 'preview_url', 'thumbnail', 'cover']
            : ($type === 'video'
                ? ['url', 'video_url', 'video', 'file_url']
                : ['url', 'audio_url', 'audio', 'file_url']);
        foreach ($keys as $key) {
            $url = trim((string)($metadata[$key] ?? ''));
            if ($url !== '') {
                return $url;
            }
        }
        return '';
    }

    private static function formatRun(array $row, bool $syncSource = false): array
    {
        $params = self::repairLegacyProjectText(self::normalizeRunPayload($row['params_json'] ?? []));
        $result = self::repairLegacyProjectText(self::normalizeRunPayload($row['result_json'] ?? []));
        $runType = (string)($row['run_type'] ?? '');
        if ($syncSource) {
            $result = self::syncSourceRunResult($row, $runType, $result);
        }
        $result = self::repairLegacyProjectText($result);
        $data = self::repairLegacyProjectText($row);
        $data['id'] = (int)($row['id'] ?? 0);
        $data['task_id'] = $data['id'];
        $data['tenant_id'] = (int)($row['tenant_id'] ?? 0);
        $data['user_id'] = (int)($row['user_id'] ?? 0);
        $data['project_id'] = (int)($row['project_id'] ?? 0);
        $data['source_task_id'] = (int)($row['source_task_id'] ?? 0);
        $data['status'] = (string)($result['status'] ?? $data['status'] ?? '');
        $data['provider_task_id'] = (string)($result['provider_task_id'] ?? '');
        $data['provider_request_id'] = (string)($result['provider_request_id'] ?? '');
        $data['params_json'] = $params;
        $data['result_json'] = $result;
        $data['prompt'] = (string)($data['prompt'] ?? $params['prompt'] ?? $params['content'] ?? '');
        $data['project_name'] = (string)($data['project_name'] ?? '');
        $data['user_nickname'] = (string)($data['user_nickname'] ?? '');
        $data['user_account'] = (string)($data['user_account'] ?? '');
        $data['user_mobile'] = (string)($data['user_mobile'] ?? '');
        $data['duration_ms'] = (int)($row['duration_ms'] ?? 0);
        // ORM serialization can return datetime strings even for integer columns.
        $data['create_time'] = max(0, self::normalizeRunTime($row['create_time'] ?? 0));
        $data['update_time'] = max(0, self::normalizeRunTime($row['update_time'] ?? 0));
        $data['finish_time'] = max(0, self::normalizeRunTime($row['finish_time'] ?? 0));
        $data['source_create_time'] = self::normalizeRunTime($result['create_time'] ?? 0);
        $data['source_update_time'] = self::normalizeRunTime($result['update_time'] ?? 0);
        // Upstream AI task dates must be >= 2000-01-01 UTC. Reject year-only
        // casts (e.g. 2026 seconds) so they cannot mask a valid local task date.
        foreach (['source_create_time', 'source_update_time'] as $key) {
            if ($data[$key] < 946684800) {
                $data[$key] = 0;
            }
        }
        $data['display_create_time'] = $data['source_create_time'] ?: $data['create_time'];
        $data['display_update_time'] = $data['source_update_time'] ?: $data['update_time'];
        $data['results'] = self::runResultItems($runType, $result);
        $data['result_count'] = count($data['results']);
        $first = $data['results'][0] ?? [];
        $data['image_url'] = (string)($first['image_url'] ?? '');
        $data['video_url'] = (string)($first['video_url'] ?? '');
        $data['audio_url'] = (string)($first['audio_url'] ?? '');
        $data['file_url'] = (string)($first['file_url'] ?? $data['audio_url'] ?? $data['video_url'] ?? $data['image_url'] ?? '');
        $data['image_urls'] = $runType === 'image'
            ? array_values(array_filter(array_map(static fn(array $item): string => (string)($item['image_url'] ?? $item['url'] ?? ''), $data['results'])))
            : [];
        return $data;
    }

    private static function syncSourceRunResult(array $row, string $runType, array $currentResult): array
    {
        $sourceTaskId = (int)($row['source_task_id'] ?? ($currentResult['task_id'] ?? 0));
        if ($sourceTaskId <= 0 || !in_array($runType, ['image', 'video', 'music'], true)) {
            return $currentResult;
        }

        $currentResults = self::runResultItems($runType, $currentResult);
        $currentStatus = (string)($row['status'] ?? ($currentResult['status'] ?? ''));
        if ($currentResults && $currentStatus === 'success') {
            return $currentResult;
        }

        try {
            if ($runType === 'image') {
                $detail = self::imageTaskDetail((int)$row['tenant_id'], 0, $sourceTaskId);
            } elseif ($runType === 'video') {
                $detail = self::videoTaskDetail((int)$row['tenant_id'], 0, $sourceTaskId);
            } else {
                $detail = self::musicTaskDetail((int)$row['tenant_id'], 0, $sourceTaskId);
            }
        } catch (\Throwable) {
            return $currentResult;
        }

        $detailResults = self::runResultItems($runType, $detail);
        $detailStatus = (string)($detail['status'] ?? '');
        if (!$detailResults && $detailStatus === '') {
            return $currentResult;
        }

        $now = time();
        $nextStatus = $detailStatus !== '' ? $detailStatus : $currentStatus;
        $finishTime = in_array($nextStatus, ['success', 'failed', 'canceled'], true)
            ? ((int)($row['finish_time'] ?? 0) ?: $now)
            : (int)($row['finish_time'] ?? 0);
        AigcCanvasRun::where(['tenant_id' => (int)$row['tenant_id'], 'id' => (int)$row['id']])->update([
            'status' => $nextStatus,
            'result_json' => self::sanitizeRunPayload($detail),
            'error' => (string)($detail['error'] ?? $detail['fail_reason'] ?? $row['error'] ?? ''),
            'update_time' => $now,
            'finish_time' => $finishTime,
        ]);

        $detail['status'] = $nextStatus;
        return $detail;
    }

    private static function syncRunsForSourceTask(int $tenantId, string $runType, int $sourceTaskId, array $detail): void
    {
        if ($tenantId <= 0 || $sourceTaskId <= 0 || !in_array($runType, ['image', 'video', 'music'], true)) {
            return;
        }
        $status = (string)($detail['status'] ?? '');
        $hasResults = !empty(self::runResultItems($runType, $detail));
        if ($status === '' && !$hasResults) {
            return;
        }
        if ($status === '') {
            $status = 'success';
        }
        $now = time();
        $isTerminal = in_array($status, ['success', 'failed', 'canceled'], true);
        $rows = AigcCanvasRun::where([
            'tenant_id' => $tenantId,
            'run_type' => $runType,
            'source_task_id' => $sourceTaskId,
            'delete_time' => 0,
        ])->select();
        foreach ($rows as $run) {
            $run->save([
                'status' => $status,
                'result_json' => self::sanitizeRunPayload($detail),
                'error' => (string)($detail['error'] ?? $detail['fail_reason'] ?? ''),
                'update_time' => $now,
                'finish_time' => $isTerminal ? ((int)$run['finish_time'] ?: $now) : (int)$run['finish_time'],
            ]);
        }
    }

    private static function normalizeRunPayload($value): array
    {
        if (is_array($value)) {
            return $value;
        }
        if (is_string($value) && trim($value) !== '') {
            $decoded = json_decode($value, true);
            return is_array($decoded) ? $decoded : [];
        }
        return [];
    }

    public static function runResultItems(string $runType, array $payload): array
    {
        $keys = $runType === 'image'
            ? ['image_url', 'image_uri', 'image', 'url', 'result_url']
            : ($runType === 'video'
                ? ['video_url', 'video_uri', 'video', 'file_url', 'file_uri', 'url', 'result_url']
                : ['audio_url', 'audio_uri', 'file_url', 'file_uri', 'url', 'result_url']);
        $source = !empty($payload['results']) && is_array($payload['results']) ? ['results' => $payload['results']] : $payload;
        $urls = self::collectRunUrls($source, $keys);
        $items = [];
        foreach ($urls as $index => $url) {
            if ($runType === 'image') {
                $items[] = ['id' => $index + 1, 'image_url' => $url, 'url' => $url];
            } elseif ($runType === 'video') {
                $items[] = ['id' => $index + 1, 'video_url' => $url, 'file_url' => $url, 'url' => $url];
            } else {
                $items[] = ['id' => $index + 1, 'audio_url' => $url, 'file_url' => $url, 'url' => $url];
            }
        }
        return $items;
    }

    private static function collectRunUrls($value, array $keys): array
    {
        $urls = [];
        $walker = function ($item) use (&$walker, &$urls, $keys) {
            if (is_string($item)) {
                return;
            }
            if (!is_array($item)) {
                return;
            }
            foreach ($keys as $key) {
                $url = trim((string)($item[$key] ?? ''));
                if ($url !== '' && !str_starts_with($url, '[')) {
                    $urls[] = self::formatRunUrl($url, $item);
                }
            }
            foreach ($item as $child) {
                if (is_array($child)) {
                    $walker($child);
                }
            }
        };
        $walker($value);
        return array_values(array_unique(array_filter($urls)));
    }

    private static function formatRunUrl(string $url, array $item = []): string
    {
        if ($url === '' || str_starts_with($url, 'http://') || str_starts_with($url, 'https://') || str_starts_with($url, 'data:')) {
            return $url;
        }
        if (!empty($item['storage_scope']) || !empty($item['storage_engine']) || !empty($item['storage_domain'])) {
            return FileService::getFileUrlByStorage(
                $url,
                (string)($item['storage_scope'] ?? ''),
                (string)($item['storage_engine'] ?? ''),
                (string)($item['storage_domain'] ?? '')
            );
        }
        return FileService::getFileUrl($url);
    }

    private static function normalizeRunTime($value): int
    {
        if (is_numeric($value)) {
            $time = (int)$value;
            return $time > 100000000000 ? (int)floor($time / 1000) : $time;
        }
        if (is_string($value) && trim($value) !== '') {
            $time = strtotime($value);
            return $time === false ? 0 : $time;
        }
        return 0;
    }

    private static function projectRegisteredAssets(int $tenantId, int $userId, int $projectId): array
    {
        if ($projectId <= 0) {
            return [];
        }
        $rows = AigcCanvasAsset::where([
            'tenant_id' => $tenantId,
            'user_id' => $userId,
            'project_id' => $projectId,
            'delete_time' => 0,
        ])
            ->where('status', '<>', 'deleted')
            ->order('id', 'desc')
            ->limit(200)
            ->select()
            ->toArray();

        return array_map(
            static fn(array $row): array => self::repairLegacyProjectText(CanvasAssetService::formatAsset($row)),
            $rows
        );
    }

    private static function normalizeThumbnail(string $thumbnail, int $tenantId, int $userId, string $fallback = ''): string
    {
        $thumbnail = trim($thumbnail);
        if ($thumbnail === '') {
            return '';
        }
        if (str_starts_with($thumbnail, 'data:image/')) {
            $asset = self::persistCanvasImageAsset($thumbnail, $tenantId, $userId);
            return (string)($asset['uri'] ?? '');
        }
        return strlen($thumbnail) > 500 ? $fallback : $thumbnail;
    }

    private static function formatThumbnail(string $thumbnail): string
    {
        if ($thumbnail === '') {
            return '';
        }
        if (str_starts_with($thumbnail, 'data:')) {
            return '';
        }
        return FileService::getFileUrl($thumbnail);
    }

    private static function assertGenerationProject(int $tenantId, int $userId, array $params): void
    {
        $projectId = (int)($params['project_id'] ?? 0);
        if ($projectId > 0 && self::projectQuery($tenantId, $userId, $projectId)->findOrEmpty()->isEmpty()) {
            throw new Exception('画布项目不存在或已删除，请刷新后在新画布中生成');
        }
    }

    private static function createRun(int $tenantId, int $userId, array $params, string $type, string $sourceApp): AigcCanvasRun
    {
        self::ensureRunSchema();
        $params = self::repairLegacyProjectText($params);
        if (in_array($type, ['image', 'video'], true)) {
            $params['submitted_model_label'] = (string)\app\common\model\power\PowerMarketProduct::where('id', (int)($params['market_product_id'] ?? 0))->value('name');
        }
        return AigcCanvasRun::create([
            'tenant_id' => $tenantId,
            'user_id' => $userId,
            'project_id' => (int)($params['project_id'] ?? 0),
            'node_id' => (string)($params['node_id'] ?? ''),
            'run_type' => $type,
            'source_app_code' => $sourceApp,
            'source_task_id' => 0,
            'status' => 'running',
            'prompt' => (string)($params['prompt'] ?? ''),
            'params_json' => self::sanitizeRunPayload($params),
            'result_json' => [],
            'error' => '',
            'duration_ms' => 0,
            'create_time' => time(),
            'update_time' => time(),
            'finish_time' => 0,
            'delete_time' => 0,
        ]);
    }

    private static function finishRun(AigcCanvasRun $run, array $result, string $status, string $error, float $started): void
    {
        $isTerminal = in_array($status, ['success', 'failed', 'canceled'], true);
        $run->save([
            'source_task_id' => (int)($result['task_id'] ?? 0),
            'status' => $status,
            'result_json' => self::sanitizeRunPayload($result),
            'error' => $error,
            'duration_ms' => (int)round((microtime(true) - $started) * 1000),
            'update_time' => time(),
            'finish_time' => $isTerminal ? time() : 0,
        ]);
    }

    private static function normalizeRunStatus(string $status, array $result): string
    {
        $status = strtolower(trim($status));
        if (in_array($status, ['canceled', 'cancelled', 'cancel'], true)) {
            return 'canceled';
        }
        if (in_array($status, ['failed', 'error'], true)) {
            return 'failed';
        }
        if (in_array($status, ['running', 'queued', 'pending', 'processing', 'loading'], true)) {
            return 'running';
        }
        return !empty($result['results']) ? 'success' : ($status ?: 'success');
    }

    private static function prepareMentionParams(array $params): array
    {
        $mentions = self::normalizeMentions($params['selected_mentions'] ?? []);
        $mentionPrompts = self::normalizeStringList($params['mention_prompts'] ?? []);
        foreach ($mentions as $mention) {
            $prompt = trim((string)($mention['prompt'] ?? ''));
            if ($prompt !== '') {
                $name = trim((string)($mention['name'] ?? ''));
                $mentionPrompts[] = $name !== '' ? $name . ': ' . $prompt : $prompt;
            }
        }
        $mentionPrompts = array_values(array_unique(array_filter(array_map('trim', $mentionPrompts))));

        $referenceImages = array_values(array_filter((array)($params['reference_images'] ?? $params['image_urls'] ?? [])));
        $referenceAssets = is_array($params['reference_assets'] ?? null) ? (array)$params['reference_assets'] : [];
        foreach ($mentions as $mention) {
            $image = self::mentionReferenceImage($mention);
            if ($image !== '' && !in_array($image, $referenceImages, true)) {
                $referenceImages[] = $image;
            }
            $asset = self::mentionReferenceAsset($mention);
            if (!empty($asset)) {
                $referenceAssets[] = $asset;
            }
        }

        $params['selected_mentions'] = $mentions;
        $params['mention_prompts'] = $mentionPrompts;
        $params['reference_images'] = $referenceImages;
        if (!empty($referenceAssets)) {
            $params['reference_assets'] = self::uniqueReferenceAssets($referenceAssets);
        }
        if (!empty($mentionPrompts)) {
            $basePrompt = trim((string)($params['prompt'] ?? $params['content'] ?? ''));
            $params['prompt'] = self::mergePromptWithMentionPrompts($basePrompt, $mentionPrompts);
        }
        return ReferenceMentionPromptService::compile($params);
    }

    private static function normalizeMentions($value): array
    {
        $items = is_array($value) ? $value : [];
        $result = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $type = strtolower(trim((string)($item['type'] ?? 'text')));
            if (!in_array($type, ['text', 'image', 'video', 'audio', 'asset'], true)) {
                $type = 'text';
            }
            $name = mb_substr(trim((string)($item['name'] ?? '')), 0, 120, 'UTF-8');
            if ($name === '') {
                continue;
            }
            $normalized = [
                'id' => mb_substr(trim((string)($item['id'] ?? '')), 0, 180, 'UTF-8'),
                'type' => $type,
                'source' => mb_substr(trim((string)($item['source'] ?? 'mention')), 0, 60, 'UTF-8'),
                'name' => $name,
                'prompt' => trim((string)($item['prompt'] ?? '')),
                'url' => trim((string)($item['url'] ?? '')),
                'asset_id' => $item['asset_id'] ?? '',
                'node_id' => mb_substr(trim((string)($item['node_id'] ?? '')), 0, 120, 'UTF-8'),
                'role' => mb_substr(trim((string)($item['role'] ?? '')), 0, 80, 'UTF-8'),
                'mime_type' => mb_substr(trim((string)($item['mime_type'] ?? '')), 0, 120, 'UTF-8'),
                'asset_type' => mb_substr(trim((string)($item['asset_type'] ?? '')), 0, 120, 'UTF-8'),
            ];
            $result[] = $normalized;
        }
        return $result;
    }

    private static function normalizeStringList($value): array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : [$value];
        }
        if (!is_array($value)) {
            return [];
        }
        return array_values(array_filter(array_map(static fn($item): string => trim((string)$item), $value)));
    }

    private static function mentionReferenceImage(array $mention): string
    {
        $url = trim((string)($mention['url'] ?? ''));
        if ($url === '') {
            return '';
        }
        if (($mention['type'] ?? '') === 'image') {
            return $url;
        }
        if (($mention['type'] ?? '') !== 'asset') {
            return '';
        }
        $assetType = strtolower((string)($mention['asset_type'] ?? $mention['role'] ?? ''));
        $mimeType = strtolower((string)($mention['mime_type'] ?? ''));
        return (str_contains($assetType, 'image') || str_starts_with($mimeType, 'image/') || (!str_contains($assetType, 'video') && !str_starts_with($mimeType, 'video/'))) ? $url : '';
    }

    private static function mentionReferenceAsset(array $mention): array
    {
        $url = trim((string)($mention['url'] ?? ''));
        if ($url === '') {
            return [];
        }
        $assetType = strtolower((string)($mention['asset_type'] ?? $mention['role'] ?? ''));
        $mimeType = strtolower((string)($mention['mime_type'] ?? ''));
        $type = '';
        if (($mention['type'] ?? '') === 'video' || str_contains($assetType, 'video') || str_starts_with($mimeType, 'video/')) {
            $type = 'video';
        } elseif (($mention['type'] ?? '') === 'audio' || str_contains($assetType, 'audio') || str_starts_with($mimeType, 'audio/')) {
            $type = 'audio';
        } elseif (($mention['type'] ?? '') === 'image' || ($mention['type'] ?? '') === 'asset') {
            $type = 'image';
        }
        if ($type === '') {
            return [];
        }
        return [
            'type' => $type,
            'uri' => $url,
            'url' => $url,
            'name' => (string)($mention['name'] ?? ''),
        ];
    }

    private static function uniqueReferenceAssets(array $assets): array
    {
        $result = [];
        $seen = [];
        foreach ($assets as $asset) {
            if (!is_array($asset)) {
                continue;
            }
            $type = trim((string)($asset['type'] ?? $asset['media_type'] ?? 'image'));
            $url = trim((string)($asset['uri'] ?? $asset['url'] ?? $asset['path'] ?? ''));
            if ($url === '') {
                continue;
            }
            $slot = \app\common\service\ai\ReferenceMaterialSlot::id($asset);
            $role = trim((string)($asset['role'] ?? '')) ?: 'reference_' . $type;
            $key = $type . '|' . $url . '|' . (string)($asset['field'] ?? '') . '|' . $role;
            foreach ($seen[$key] ?? [] as $index) {
                if (\app\common\service\ai\ReferenceMaterialSlot::distinct($asset, $result[$index])) continue;
                if ($slot !== '') $result[$index]['reference_slot_id'] = $slot;
                continue 2;
            }
            $seen[$key][] = count($result);
            $result[] = $asset;
        }
        return $result;
    }

    private static function mergePromptWithMentionPrompts(string $prompt, array $mentionPrompts): string
    {
        $lines = array_values(array_filter(array_map('trim', $mentionPrompts)));
        if (empty($lines)) {
            return trim($prompt);
        }
        $referenceText = "引用参考：\n" . implode("\n", array_map(static fn($line) => '- ' . $line, $lines));
        $prompt = trim($prompt);
        return $prompt === '' ? $referenceText : $prompt . "\n\n" . $referenceText;
    }

    private static function applyAdvancedParameters(int $tenantId, array $params, string $type): array
    {
        if ($type === 'text') unset($params['model_config']);
        if (empty($params['advanced_params'])) return $params;
        if ($type === 'text') {
            $model = MarketTextModelRuntimeService::resolveModel($tenantId, $params['model_code'] ?? $params['model'] ?? '');
        } else {
            $options = CanvasModelRouterService::marketOverview($tenantId)[$type]['options'] ?? [];
            $selection = (string)($params['channel'] ?? $params['model_id'] ?? $params['model'] ?? '');
            $model = [];
            foreach ($options as $option) {
                if (in_array($selection, array_map('strval', [$option['id'] ?? '', $option['value'] ?? '', $option['code'] ?? '']), true)) { $model = $option; break; }
            }
            if ($model === []) throw new Exception('所选模型已不可用，请重新选择');
            $skuId = (int)($params['market_sku_id'] ?? $params['sku_id'] ?? 0);
            foreach ((array)($model['skus'] ?? []) as $sku) {
                if ($skuId > 0 && (int)($sku['market_sku_id'] ?? $sku['sku_id'] ?? 0) === $skuId) {
                    $model['locked_params'] = array_replace_recursive((array)($model['locked_params'] ?? []), (array)($sku['locked_params'] ?? []));
                    break;
                }
            }
        }
        return MarketGenerationControls::apply($params, $model, $type);
    }

    private static function normalizeImageParams(array $params, int $tenantId, int $userId, bool $persistInlineImages = true): array
    {
        return [
            'prompt' => trim((string)($params['prompt'] ?? '')),
            'negative_prompt' => (string)($params['negative_prompt'] ?? ''),
            'reference_images' => self::normalizeReferenceImages($params, $tenantId, $userId, $persistInlineImages),
            ...array_intersect_key($params, ['material_mode' => true]),
            ...(!empty($params['style']) ? ['style' => (string)$params['style']] : []),
            'channel' => (string)($params['channel'] ?? $params['model'] ?? ''),
            'quality' => (string)($params['quality'] ?? ''),
            'ratio' => (string)($params['ratio'] ?? $params['aspect_ratio'] ?? $params['size'] ?? ''),
            'quantity' => max(1, (int)($params['quantity'] ?? $params['count'] ?? 1)),
        ];
    }

    private static function normalizeVideoParams(array $params, int $tenantId, int $userId, bool $persistInlineImages = true): array
    {
        $referenceImages = self::normalizeReferenceImages($params, $tenantId, $userId, $persistInlineImages);
        $referenceAssets = self::normalizeReferenceAssets(array_merge($params, [
            'reference_images' => $referenceImages,
        ]));
        return array_replace(array_intersect_key($params, array_flip(['material_mode', 'seed', 'audio', 'audio_setting', 'watermark', 'aigc_watermark', 'is_rec', 'wm_position', 'wm_url', 'camera_fixed', 'prompt_extend', 'draft', 'frames', 'fps', 'motion_bucket_id', 'cfg_scale', 'enhance_prompt', 'service_tier', 'tools', 'metadata', 'payload', 'meta_data'])), [
            'prompt' => trim((string)($params['prompt'] ?? '')),
            'negative_prompt' => (string)($params['negative_prompt'] ?? ''),
            'reference_images' => $referenceImages,
            'reference_assets' => $referenceAssets,
            ...(!empty($params['style']) ? ['style' => (string)$params['style']] : []),
            'channel' => (string)($params['channel'] ?? $params['model'] ?? ''),
            'quality' => (string)($params['quality'] ?? $params['resolution'] ?? ''),
            'resolution' => (string)($params['resolution'] ?? $params['quality'] ?? ''),
            'ratio' => (string)($params['ratio'] ?? ''),
            'duration' => (int)($params['duration'] ?? 0),
            ...(!empty($params['mode'] ?? $params['videoMode'] ?? '')
                ? ['mode' => (string)($params['mode'] ?? $params['videoMode'])] : []),
            'generation_method' => (string)($params['generation_method'] ?? $params['generationMethod'] ?? ''),
            ...self::videoAudioParameter($params),
            'first_frame_image' => (string)($params['first_frame_image'] ?? ''),
            'last_frame_image' => (string)($params['last_frame_image'] ?? ''),
            'quantity' => max(1, (int)($params['quantity'] ?? 1)),
        ]);
    }

    /** Absence means provider default, never an implicit mute request. */
    private static function videoAudioParameter(array $params): array
    {
        $raw = $params['generate_audio'] ?? $params['generateAudio'] ?? null;
        if ($raw === null || $raw === '') return [];
        if (!is_scalar($raw)) throw new Exception('生成音频参数格式不正确');
        $value = filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($value === null) throw new Exception('生成音频参数格式不正确');
        return ['generate_audio' => $value];
    }

    private static function normalizeMusicParams(array $params): array
    {
        $referenceAssets = is_array($params['reference_assets'] ?? null) ? (array)$params['reference_assets'] : [];
        $audioUrl = trim((string)($params['audio_url'] ?? $params['reference_audio'] ?? ''));
        foreach ($referenceAssets as $asset) {
            if (!is_array($asset)) {
                continue;
            }
            $type = strtolower(trim((string)($asset['type'] ?? $asset['media_type'] ?? '')));
            $url = trim((string)($asset['uri'] ?? $asset['url'] ?? $asset['path'] ?? ''));
            if ($audioUrl === '' && $type === 'audio' && $url !== '') {
                $audioUrl = $url;
            }
        }
        return [
            'prompt' => trim((string)($params['prompt'] ?? $params['content'] ?? '')),
            'lyrics' => trim((string)($params['lyrics'] ?? $params['lyric'] ?? '')),
            'style' => (string)($params['style'] ?? ''),
            'genre' => (string)($params['genre'] ?? $params['style'] ?? ''),
            'title' => (string)($params['title'] ?? ''),
            'custom' => $params['custom'] ?? false,
            'instrumental' => $params['instrumental'] ?? false,
            'vocal_gender' => (string)($params['vocal_gender'] ?? ''),
            'language' => (string)($params['language'] ?? ''),
            'duration' => (int)($params['duration'] ?? 30),
            'channel' => (string)($params['channel'] ?? $params['model'] ?? ''),
            'quality' => (string)($params['quality'] ?? ''),
            'audio_url' => $audioUrl,
            'reference_audio' => $audioUrl,
            'reference_asset_id' => (int)($params['reference_asset_id'] ?? 0),
        ];
    }

    private static function normalizeReferenceImages(array $params, int $tenantId, int $userId, bool $persistInlineImages = true): array
    {
        $images = array_values(array_filter((array)($params['reference_images'] ?? $params['image_urls'] ?? [])));
        foreach (['image', 'first_frame_image', 'last_frame_image'] as $key) {
            $value = trim((string)($params[$key] ?? ''));
            if ($value !== '' && !in_array($value, $images, true)) {
                $images[] = $value;
            }
        }
        $normalized = [];
        foreach ($images as $image) {
            $image = trim((string)$image);
            if ($image === '') {
                continue;
            }
            if ($persistInlineImages && str_starts_with($image, 'data:image/')) {
                $stored = self::persistCanvasImageAsset($image, $tenantId, $userId);
                $image = (string)($stored['uri'] ?? '');
            }
            if ($image !== '' && !in_array($image, $normalized, true)) {
                $normalized[] = $image;
            }
        }
        return $normalized;
    }

    private static function normalizeReferenceAssets(array $params): array
    {
        // Share durable URLs, occurrence identity and bounds with video admission.
        return \app\common\service\app\aigc_video\AigcVideoReferenceAssetService::normalizeForMarket($params);
    }

    private static function normalizeReferenceAssetItem(array $asset): array
    {
        $type = strtolower(trim((string)($asset['type'] ?? $asset['media_type'] ?? 'image')));
        $type = match ($type) {
            'img', 'picture', 'photo' => 'image',
            'movie', 'mp4' => 'video',
            'sound', 'voice', 'music' => 'audio',
            default => $type,
        };
        if (!in_array($type, ['image', 'video', 'audio'], true)) {
            return [];
        }
        $uri = trim((string)($asset['uri'] ?? $asset['url'] ?? $asset['path'] ?? ''));
        $url = trim((string)($asset['url'] ?? $asset['uri'] ?? $asset['path'] ?? ''));
        if ($uri === '' && $url === '') {
            return [];
        }
        $normalized = [
            'type' => $type,
            'uri' => $uri !== '' ? $uri : $url,
            'url' => $url !== '' ? $url : $uri,
            'name' => trim((string)($asset['name'] ?? '')),
        ];
        $role = trim((string)($asset['role'] ?? ''));
        $allowedRoles = match ($type) {
            'video' => ['reference_video'],
            'audio' => ['reference_audio'],
            default => ['reference_image', 'first_frame_image', 'last_frame_image', 'mask', 'mask_image', 'loop', 'loop_image', 'keyframe', 'keyframe_image'],
        };
        if (in_array($role, $allowedRoles, true)) {
            $normalized['role'] = $role;
        }
        // Native field bindings and structured frame properties are validated by the selected model contract.
        $field = trim((string)($asset['field'] ?? ''));
        if ($field !== '' && preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $field)) {
            $normalized['field'] = $field;
        }
        if (isset($asset['parameters']) && is_array($asset['parameters'])) {
            $normalized['parameters'] = $asset['parameters'];
        }
        $generationMethod = strtolower(trim((string)($asset['generation_method'] ?? '')));
        if (in_array($generationMethod, ['omni_reference', 'start_end', 'multi_frame'], true)) {
            $normalized['generation_method'] = $generationMethod;
        }
        foreach (['duration', 'start', 'end'] as $key) {
            if (isset($asset[$key]) && is_numeric($asset[$key])) {
                $normalized[$key] = max(0, (float)$asset[$key]);
            }
        }
        return $normalized;
    }

    /**
     * Crop a canvas image in managed storage when the browser cannot export it
     * because an external image server does not expose CORS headers.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     * @throws Exception
     */
    public static function cropImage(int $tenantId, int $userId, array $params): array
    {
        $sourceUrl = trim((string)($params['source_url'] ?? $params['url'] ?? ''));
        if ($sourceUrl === '') {
            throw new Exception('缺少待裁剪图片');
        }
        if (!function_exists('imagecreatefromstring') || !function_exists('imagepng')) {
            throw new Exception('服务器未安装 GD 图片处理扩展');
        }

        $content = self::readCanvasCropImageContent($sourceUrl);
        if ($content === '') {
            throw new Exception('无法读取待裁剪图片');
        }
        $imageInfo = @getimagesizefromstring($content);
        if (!$imageInfo || !in_array((int)($imageInfo[2] ?? 0), [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP], true)) {
            throw new Exception('仅支持 JPG、PNG、GIF 或 WebP 图片裁剪');
        }
        $source = @imagecreatefromstring($content);
        if (!$source) {
            throw new Exception('待裁剪图片解析失败');
        }

        $sourceWidth = imagesx($source);
        $sourceHeight = imagesy($source);
        if ($sourceWidth <= 0 || $sourceHeight <= 0 || $sourceWidth * $sourceHeight > 100000000) {
            imagedestroy($source);
            throw new Exception('图片尺寸超出裁剪范围');
        }
        $x = max(0, (int)round((float)($params['x'] ?? 0)));
        $y = max(0, (int)round((float)($params['y'] ?? 0)));
        $width = max(1, (int)round((float)($params['width'] ?? 0)));
        $height = max(1, (int)round((float)($params['height'] ?? 0)));
        if ($x >= $sourceWidth || $y >= $sourceHeight) {
            imagedestroy($source);
            throw new Exception('裁剪区域超出图片范围');
        }
        $width = min($width, $sourceWidth - $x);
        $height = min($height, $sourceHeight - $y);

        $cropped = imagecreatetruecolor($width, $height);
        if (!$cropped) {
            imagedestroy($source);
            throw new Exception('裁剪图片创建失败');
        }
        imagealphablending($cropped, false);
        imagesavealpha($cropped, true);
        $transparent = imagecolorallocatealpha($cropped, 0, 0, 0, 127);
        imagefilledrectangle($cropped, 0, 0, $width, $height, $transparent);
        imagecopyresampled($cropped, $source, 0, 0, $x, $y, $width, $height, $width, $height);
        imagedestroy($source);

        $tmp = tempnam(sys_get_temp_dir(), 'aigc_canvas_crop_');
        if ($tmp === false) {
            imagedestroy($cropped);
            throw new Exception('裁剪临时文件创建失败');
        }
        $tmpPath = $tmp . '.png';
        @rename($tmp, $tmpPath);
        $saved = imagepng($cropped, $tmpPath, 6);
        imagedestroy($cropped);
        if (!$saved) {
            @unlink($tmpPath);
            throw new Exception('裁剪图片保存失败');
        }
        try {
            $stored = self::uploadCanvasLocalFile($tmpPath, $tenantId, $userId, FileEnum::IMAGE_TYPE);
        } finally {
            @unlink($tmpPath);
        }
        return [
            'uri' => $stored['uri'],
            'url' => FileService::getFileUrlByStorage(
                $stored['uri'],
                $stored['storage_scope'],
                $stored['storage_engine'],
                $stored['storage_domain']
            ),
            'width' => $width,
            'height' => $height,
            'mime_type' => 'image/png',
            'storage_scope' => $stored['storage_scope'],
            'storage_engine' => $stored['storage_engine'],
            'storage_domain' => $stored['storage_domain'],
        ];
    }

    private static function withImageSubmissionSnapshot(array $result, array $params): array
    {
        $keys = [
            'prompt', 'compiled_prompt', 'prompt_spec_json', 'creative_spec_json', 'prompt_hash', 'compiler_version',
            'prompt_mode', 'evidence_ids', 'claim_ids', 'preflight', 'ratio', 'quantity', 'reference_images',
            'reference_assets', 'channel', 'model_id', 'market_product_id', 'market_sku_id', 'sku_id',
            'target_element_id', 'section_key', 'section_index', 'batch_id', 'request_id',
            'original_user_request', 'prompt_enrichment', 'prompt_language',
        ];
        $snapshot = array_intersect_key($params, array_flip($keys));
        return $result + [
            'preflight' => (array)($params['preflight'] ?? []),
            'compiled_prompt' => (string)($params['compiled_prompt'] ?? $params['prompt'] ?? ''),
            'prompt_hash' => (string)($params['prompt_hash'] ?? ''),
            'compiler_version' => (string)($params['compiler_version'] ?? ''),
            'prompt_spec_json' => (array)($params['prompt_spec_json'] ?? []),
            'creative_spec_json' => (array)($params['creative_spec_json'] ?? []),
            'evidence_ids' => array_values((array)($params['evidence_ids'] ?? [])),
            'claim_ids' => array_values((array)($params['claim_ids'] ?? [])),
            'submitted_input' => $snapshot,
        ];
    }

    private static function withVideoSubmissionSnapshot(array $result, array $params): array
    {
        $keys = [
            'prompt', 'compiled_prompt', 'prompt_spec_json', 'creative_spec_json', 'prompt_hash', 'compiler_version',
            'prompt_mode', 'video_prompt_mode', 'evidence_ids', 'claim_ids', 'preflight', 'ratio', 'duration', 'quantity',
            'reference_images', 'reference_assets', 'video_urls', 'audio_urls', 'channel', 'model_id', 'market_product_id',
            'market_sku_id', 'sku_id', 'target_element_id', 'request_id', 'camera_movement', 'motion', 'continuity_constraints',
        ];
        $snapshot = array_intersect_key($params, array_flip($keys));
        return $result + [
            'preflight' => (array)($params['preflight'] ?? []),
            'compiled_prompt' => (string)($params['compiled_prompt'] ?? $params['prompt'] ?? ''),
            'prompt_hash' => (string)($params['prompt_hash'] ?? ''),
            'compiler_version' => (string)($params['compiler_version'] ?? ''),
            'prompt_spec_json' => (array)($params['prompt_spec_json'] ?? []),
            'creative_spec_json' => (array)($params['creative_spec_json'] ?? []),
            'evidence_ids' => array_values((array)($params['evidence_ids'] ?? [])),
            'submitted_input' => $snapshot,
        ];
    }

    /**
     * Rotate and mirror a canvas image in managed storage when browser canvas export
     * is unavailable because the source image does not allow CORS access.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     * @throws Exception
     */
    public static function rotateImage(int $tenantId, int $userId, array $params): array
    {
        $sourceUrl = trim((string)($params['source_url'] ?? $params['url'] ?? ''));
        if ($sourceUrl === '') {
            throw new Exception('缺少待旋转图片');
        }
        if (!function_exists('imagecreatefromstring') || !function_exists('imagepng') || !function_exists('imagerotate')) {
            throw new Exception('服务器未安装 GD 图片处理扩展');
        }

        $content = self::readCanvasCropImageContent($sourceUrl);
        if ($content === '') {
            throw new Exception('无法读取待旋转图片');
        }
        $imageInfo = @getimagesizefromstring($content);
        if (!$imageInfo || !in_array((int)($imageInfo[2] ?? 0), [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP], true)) {
            throw new Exception('仅支持 JPG、PNG、GIF 或 WebP 图片旋转');
        }
        $source = @imagecreatefromstring($content);
        if (!$source) {
            throw new Exception('待旋转图片解析失败');
        }
        $sourceWidth = imagesx($source);
        $sourceHeight = imagesy($source);
        if ($sourceWidth <= 0 || $sourceHeight <= 0 || $sourceWidth * $sourceHeight > 100000000) {
            imagedestroy($source);
            throw new Exception('图片尺寸超出旋转范围');
        }

        $angle = ((int)round(((float)($params['angle'] ?? 0)) / 90) * 90) % 360;
        if ($angle < 0) {
            $angle += 360;
        }
        $flipX = filter_var($params['flip_x'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $flipY = filter_var($params['flip_y'] ?? false, FILTER_VALIDATE_BOOLEAN);
        imagealphablending($source, false);
        imagesavealpha($source, true);
        if ($flipX && function_exists('imageflip')) {
            imageflip($source, IMG_FLIP_HORIZONTAL);
        }
        if ($flipY && function_exists('imageflip')) {
            imageflip($source, IMG_FLIP_VERTICAL);
        }

        $output = $source;
        if ($angle !== 0) {
            $transparent = imagecolorallocatealpha($source, 0, 0, 0, 127);
            // GD uses counter-clockwise angles; the editor exposes clockwise turns.
            $output = imagerotate($source, 360 - $angle, $transparent);
            imagedestroy($source);
            if (!$output) {
                throw new Exception('图片旋转失败');
            }
        }
        imagealphablending($output, false);
        imagesavealpha($output, true);
        $outputWidth = imagesx($output);
        $outputHeight = imagesy($output);

        $tmp = tempnam(sys_get_temp_dir(), 'aigc_canvas_rotate_');
        if ($tmp === false) {
            imagedestroy($output);
            throw new Exception('旋转临时文件创建失败');
        }
        $tmpPath = $tmp . '.png';
        @rename($tmp, $tmpPath);
        $saved = imagepng($output, $tmpPath, 6);
        imagedestroy($output);
        if (!$saved) {
            @unlink($tmpPath);
            throw new Exception('旋转图片保存失败');
        }
        try {
            $stored = self::uploadCanvasLocalFile($tmpPath, $tenantId, $userId, FileEnum::IMAGE_TYPE);
        } finally {
            @unlink($tmpPath);
        }
        return [
            'uri' => $stored['uri'],
            'url' => FileService::getFileUrlByStorage(
                $stored['uri'],
                $stored['storage_scope'],
                $stored['storage_engine'],
                $stored['storage_domain']
            ),
            'width' => $outputWidth,
            'height' => $outputHeight,
            'mime_type' => 'image/png',
            'storage_scope' => $stored['storage_scope'],
            'storage_engine' => $stored['storage_engine'],
            'storage_domain' => $stored['storage_domain'],
        ];
    }

    private static function readCanvasCropImageContent(string $sourceUrl): string
    {
        $maxBytes = 20 * 1024 * 1024;
        if (str_starts_with($sourceUrl, 'data:image/')) {
            if (!preg_match('/^data:image\/[a-zA-Z0-9.+-]+;base64,(.+)$/', $sourceUrl, $matches)) {
                return '';
            }
            $content = base64_decode($matches[1], true);
            return is_string($content) && strlen($content) <= $maxBytes ? $content : '';
        }
        $parts = parse_url($sourceUrl);
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        if (in_array($scheme, ['http', 'https'], true)) {
            $host = strtolower(trim((string)($parts['host'] ?? '')));
            $port = (int)($parts['port'] ?? 0);
            if ($host === '' || in_array($host, ['localhost', 'localhost.localdomain'], true) || ($port > 0 && !in_array($port, [80, 443], true)) || !self::isCanvasCropPublicHost($host)) {
                return '';
            }
            $context = stream_context_create([
                'http' => [
                    'timeout' => 20,
                    'follow_location' => 0,
                    'max_redirects' => 0,
                    'ignore_errors' => false,
                    'header' => "User-Agent: LikeAdminAigcCanvas/1.0\r\nAccept: image/*\r\n",
                ],
            ]);
            $content = @file_get_contents($sourceUrl, false, $context, 0, $maxBytes + 1);
            return is_string($content) && strlen($content) <= $maxBytes ? $content : '';
        }
        if (str_contains($sourceUrl, "\0") || str_contains($sourceUrl, '..')) {
            return '';
        }
        $publicRoot = realpath(public_path());
        $path = realpath(public_path() . ltrim($sourceUrl, '/'));
        if (!$publicRoot || !$path || !str_starts_with($path, $publicRoot . DIRECTORY_SEPARATOR) || !is_file($path) || filesize($path) > $maxBytes) {
            return '';
        }
        $content = @file_get_contents($path);
        return is_string($content) ? $content : '';
    }

    private static function isCanvasCropPublicHost(string $host): bool
    {
        $ips = [];
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $ips[] = $host;
        } else {
            $records = @dns_get_record($host, DNS_A | DNS_AAAA);
            foreach ((array)$records as $record) {
                $ip = (string)($record['ip'] ?? $record['ipv6'] ?? '');
                if ($ip !== '') {
                    $ips[] = $ip;
                }
            }
        }
        foreach (array_values(array_filter((array)($params['reference_images'] ?? $params['image_urls'] ?? []))) as $image) {
            $normalized = self::normalizeReferenceAssetItem([
                'type' => 'image',
                'uri' => $image,
                'url' => $image,
                'role' => 'reference_image',
            ]);
            if ($normalized !== []) {
                $assets[] = $normalized;
            }
        }
        if (!$ips) {
            return false;
        }
        foreach (array_unique($ips) as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return false;
            }
        }
        return true;
    }

    private static function persistCanvasImageAsset(string $url, int $tenantId, int $userId = 0): array
    {
        if (!str_starts_with($url, 'data:image/')) {
            return ['uri' => $url, 'width' => 0, 'height' => 0, 'stored' => false];
        }
        if (!preg_match('/^data:image\/([a-zA-Z0-9.+-]+);base64,(.+)$/', $url, $matches)) {
            throw new Exception('画布图片格式错误');
        }
        $content = base64_decode($matches[2], true);
        if ($content === false || $content === '') {
            throw new Exception('画布图片解析失败');
        }
        $ext = strtolower((string)$matches[1]);
        $ext = $ext === 'jpeg' ? 'jpg' : $ext;
        $ext = in_array($ext, ['jpg', 'png', 'webp', 'gif'], true) ? $ext : 'png';
        $tmp = tempnam(sys_get_temp_dir(), 'aigc_canvas_');
        if ($tmp === false) {
            throw new Exception('画布图片临时文件创建失败');
        }
        $tmpPath = $tmp . '.' . $ext;
        @rename($tmp, $tmpPath);
        file_put_contents($tmpPath, $content);
        $size = @getimagesize($tmpPath) ?: [];
        try {
            $stored = self::uploadCanvasLocalFile($tmpPath, $tenantId, $userId, FileEnum::IMAGE_TYPE);
        } finally {
            @unlink($tmpPath);
        }
        return [
            'uri' => $stored['uri'],
            'width' => (int)($size[0] ?? 0),
            'height' => (int)($size[1] ?? 0),
            'stored' => true,
            'storage_scope' => $stored['storage_scope'],
            'storage_engine' => $stored['storage_engine'],
            'storage_domain' => $stored['storage_domain'],
        ];
    }

    /** Internal server-created reference file; callers must validate ownership and bytes first. */
    public static function storeProjectReferenceFile(string $filePath, int $tenantId, int $userId, int $projectId, int $fileType): array
    {
        self::projectQuery($tenantId, $userId, $projectId)->findOrFail();
        return self::uploadCanvasLocalFile($filePath, $tenantId, $userId, $fileType, 'uploads/aigc_canvas/references/' . $tenantId . '/' . $userId . '/' . $projectId . '/' . date('Ymd'));
    }

    private static function uploadCanvasLocalFile(string $filePath, int $tenantId, int $userId, int $fileType, string $referenceDir = ''): array
    {
        $config = StorageConfigService::getEffectiveConfig($tenantId);
        $saveDir = $referenceDir ?: 'uploads/aigc_canvas/' . date('Ymd');
        $driver = new StorageDriver($config);
        $driver->setUploadFileByReal($filePath);
        if (!$driver->upload($saveDir)) {
            throw new Exception($driver->getError() ?: '画布文件保存失败');
        }
        $uri = $saveDir . '/' . str_replace('\\', '/', $driver->getFileName());
        $scope = (string)($config['scope'] ?? 'tenant');
        $engine = (string)($config['default'] ?? 'local');
        $domain = (string)StorageConfigService::getEffectiveDomain($tenantId);
        TenantFile::create([
            'tenant_id' => $tenantId,
            'cid' => 0,
            'type' => $fileType,
            'name' => basename($uri),
            'uri' => $uri,
            'storage_scope' => $scope,
            'storage_engine' => $engine,
            'storage_domain' => $domain,
            'source' => FileEnum::SOURCE_USER,
            'source_id' => $userId,
            'create_time' => time(),
        ]);
        return [
            'uri' => $uri,
            'storage_scope' => $scope,
            'storage_engine' => $engine,
            'storage_domain' => $domain,
        ];
    }

    private static function resolveTextPrompt(array $params, array $referenceImages): string
    {
        $prompt = trim((string)($params['prompt'] ?? $params['content'] ?? ''));
        if ($prompt !== '') {
            return $prompt;
        }
        $instruction = trim((string)($params['system_prompt'] ?? ''));
        if ($instruction !== '') {
            return $instruction;
        }
        return $referenceImages ? '请根据参考图片生成内容。' : '';
    }

    private static function resolveTextSystemPrompt(array $params): string
    {
        $systemPrompt = trim((string)($params['system_prompt'] ?? ''));
        if ((string)($params['output_contract'] ?? '') !== 'final_only') {
            return $systemPrompt;
        }

        $finalOnlyPolicy = '你正在为无限画布的文本节点生成内容。只输出一份可直接使用的最终结果，不要解释、分析过程、多个版本、标题、前后缀或 Markdown 包装。';
        return $systemPrompt === '' ? $finalOnlyPolicy : $systemPrompt . "\n\n" . $finalOnlyPolicy;
    }

    private static function ensureRunSchema(): void
    {
        static $checked = false;
        if ($checked) {
            return;
        }
        $checked = true;
        try {
            $table = str_replace('`', '``', (new AigcCanvasRun())->db()->getTable());
            $columns = Db::query("SHOW COLUMNS FROM `" . $table . "` WHERE Field IN ('params_json', 'result_json')");
            $sql = [];
            foreach ($columns as $column) {
                $field = (string)($column['Field'] ?? '');
                $type = strtolower((string)($column['Type'] ?? ''));
                if (in_array($field, ['params_json', 'result_json'], true) && !str_contains($type, 'longtext')) {
                    $comment = $field === 'params_json' ? '调用参数' : '执行结果';
                    $sql[] = "MODIFY COLUMN `" . $field . "` longtext COMMENT '" . $comment . "'";
                }
            }
            if ($sql) {
                Db::execute('ALTER TABLE `' . $table . '` ' . implode(', ', $sql));
            }
        } catch (Exception $e) {
            // Schema migration may be unavailable in restricted runtimes; sanitized logs still keep inserts small.
        }
    }

    private static function sanitizeRunPayload(array $payload): array
    {
        $payload=GenerationTaskResultService::withoutView($payload);
        $result = self::truncateRunPayload($payload);
        foreach (['reference_images', 'image_urls'] as $key) {
            if (isset($payload[$key]) && is_array($payload[$key])) {
                $result[$key . '_count'] = count($payload[$key]);
                $result[$key] = array_map([self::class, 'summarizeRunImage'], array_slice($payload[$key], 0, 12));
            }
        }
        foreach (['image', 'first_frame_image', 'last_frame_image'] as $key) {
            if (isset($payload[$key]) && is_string($payload[$key])) {
                $result[$key] = self::summarizeRunImage($payload[$key]);
            }
        }
        return $result;
    }

    private static function truncateRunPayload($value, int $depth = 0)
    {
        if ($depth > 5) {
            return '[depth_limited]';
        }
        if (is_array($value)) {
            $result = [];
            foreach ($value as $key => $item) {
                $result[$key] = self::truncateRunPayload($item, $depth + 1);
            }
            return $result;
        }
        if (is_string($value)) {
            if (str_starts_with($value, 'data:image/')) {
                return '[inline_image:' . strlen($value) . ' bytes]';
            }
            return mb_strlen($value, 'UTF-8') > 2000 ? mb_substr($value, 0, 2000, 'UTF-8') . '...' : $value;
        }
        return $value;
    }

    private static function summarizeRunImage(string $image): string
    {
        $image = trim($image);
        if ($image === '') {
            return '';
        }
        if (str_starts_with($image, 'data:image/')) {
            return '[inline_image:' . strlen($image) . ' bytes]';
        }
        return strlen($image) > 500 ? substr($image, 0, 500) . '...' : $image;
    }
}
