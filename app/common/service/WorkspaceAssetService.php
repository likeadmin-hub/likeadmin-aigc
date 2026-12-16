<?php
namespace app\common\service;

use app\common\enum\FileEnum;
use app\common\model\file\TenantFile;
use think\facade\Db;
use InvalidArgumentException;

/** Account-wide library metadata. Generation records and their physical files remain authoritative. */
final class WorkspaceAssetService
{
    private const TABLE = 'user_asset_state';
    public const SOURCES = [
        'image' => 'aigc_image', 'video' => 'aigc_video', 'agent' => 'aigc_llm_agent',
        'digital_human' => 'aigc_digital_human', 'image_human' => 'image_human',
        'action_transfer' => 'aigc_action_transfer', 'person_replacement' => 'aigc_person_replacement',
        'short_drama' => 'aigc_short_drama', 'canvas' => 'aigc_canvas',
        'pic_lipsync' => 'aigc_pic_lipsync', 'smart_clip' => 'smart_clip',
        'music' => 'aigc_music', 'music_cover' => 'aigc_music_cover',
        'product_image' => 'aigc_product_image', 'product_suite' => 'aigc_product_suite',
        'product_multi_angle' => 'aigc_product_multi_angle', 'product_promo_video' => 'aigc_product_promo_video',
        'store_visit' => 'aigc_store_visit', 'story_commerce' => 'aigc_story_commerce', 'product_video' => 'aigc_product_video', 'sale_video' => 'aigc_sale_video', 'video_replication' => 'aigc_video_replication', 'motion_sync' => 'aigc_motion_sync',
        'animate_replace' => 'aigc_animate_replace',
        'fashion_lookbook' => 'aigc_fashion_lookbook', 'model_wear' => 'aigc_model_wear',
        'local_redraw' => 'aigc_local_redraw', 'outpaint' => 'aigc_outpaint',
        'photo_restore' => 'aigc_photo_restore', 'image_translate' => 'aigc_image_translate',
        'background_removal' => 'aigc_background_removal', 'one_click_cleanup' => 'aigc_one_click_cleanup',
        'style_transfer' => 'aigc_style_transfer', 'watermark_removal' => 'aigc_watermark_removal',
        'fitting' => 'aigc_fitting',
    ];
    // These tools store their final work directly on the task, without a result table.
    private const TASK_OUTPUTS = ['copywriting' => 'aigc_copywriting_task', 'micro_video' => 'aigc_micro_video_task'];
    public const LABELS = ['', 'todo', 'in_progress', 'review', 'done'];

    public static function normalize(array $params): array
    {
        if (array_diff(array_keys($params), ['refs', 'favorite', 'label', 'action'])) throw new InvalidArgumentException('资产操作包含无效字段');
        $refs = $params['refs'] ?? [];
        if (!is_array($refs) || !$refs || count($refs) > 100) throw new InvalidArgumentException('每次请选择1至100项资产');
        foreach ($refs as $ref) {
            if (!is_string($ref) || !preg_match('/^(?:[a-z_]+:(result|task):[1-9][0-9]{0,10}|(?:canvas|sale_video|video_replication|product_video|story_commerce|store_visit):task:[1-9][0-9]{0,10}:[1-9][0-9]{0,4})$/D', $ref)) throw new InvalidArgumentException('资产标识无效');
            [$source, $kind] = explode(':', $ref);
            if($source==='micro_video'&&!\app\common\service\app\RetiredAppService::historyAvailable())throw new InvalidArgumentException('历史作品不存在');
            if ($source !== 'upload' && !isset(self::SOURCES[$source]) && !isset(self::TASK_OUTPUTS[$source])) throw new InvalidArgumentException('资产标识无效');
            if ($source === 'canvas' && $kind === 'task' && count(explode(':', $ref)) !== 4) throw new InvalidArgumentException('资产标识无效');
            if (in_array($source,['sale_video','video_replication','product_video','story_commerce','store_visit'],true) && ($kind !== 'task' || count(explode(':',$ref)) !== 4)) throw new InvalidArgumentException('资产标识无效');
            if (($source === 'fitting' || isset(self::TASK_OUTPUTS[$source])) && $kind !== 'task') throw new InvalidArgumentException('资产标识无效');
            if (in_array($source, ['short_drama', 'upload', 'agent'], true) && $kind !== 'result') throw new InvalidArgumentException('资产标识无效');
        }
        $patch = [];
        if (array_key_exists('favorite', $params)) {
            $patch['favorite'] = self::normalizeFavorite($params['favorite']);
        }
        if (array_key_exists('label', $params)) {
            if (!is_string($params['label']) || (!in_array($params['label'], self::LABELS, true) && !preg_match('/^l_[0-9a-f]{16}$/D', $params['label']))) throw new InvalidArgumentException('资产标签无效');
            $patch['label'] = $params['label'];
        }
        $action = $params['action'] ?? '';
        if (!in_array($action, ['', 'trash', 'restore', 'remove'], true)) throw new InvalidArgumentException('资产操作无效');
        if (!$patch && !$action) throw new InvalidArgumentException('请选择资产操作');
        return [array_values(array_unique($refs)), $patch, $action];
    }

    /** Request trim filters and form encoding turn numeric flags into strings. */
    public static function normalizeFavorite(mixed $value): int
    {
        if (!in_array($value, [0, 1, '0', '1', false, true], true)) throw new InvalidArgumentException('收藏状态无效');
        return (int)$value;
    }

    public static function read(int $tenant, int $user): array
    {
        self::identity($tenant, $user);
        self::synchronizeDeleted($tenant, $user);
        \app\common\service\app\aigc_llm\agent\AgentArtifactService::syncLibraryFavorites($tenant, $user);
        $states = Db::name(self::TABLE)->where(['tenant_id' => $tenant, 'user_id' => $user])->select()->toArray();
        $supplemental = [];
        // Read saved references independently of the source's recent-results limit.
        foreach ($states as $state) {
            if ($state['hidden_at'] || (!$state['trashed_at'] && !$state['favorite'] && !$state['label'])) continue;
            $asset = self::owned($tenant, $user, $state['asset_ref'], (bool)$state['trashed_at']);
            if ($asset) $supplemental[] = $asset;
        }
        return ['states' => array_map(fn($row) => array_intersect_key($row, array_flip(['asset_ref','favorite','label','trashed_at','hidden_at'])), $states), 'supplemental' => $supplemental, 'labels' => WorkspaceAssetLabelService::read($tenant,$user)];
    }

    public static function update(int $tenant, int $user, array $params): array
    {
        self::identity($tenant, $user);
        [$refs, $patch, $action] = self::normalize($params);
        return Db::transaction(function () use ($tenant, $user, $refs, $patch, $action) {
            if (isset($patch['label']) && $patch['label'] !== '') {
                $labels=WorkspaceAssetLabelService::read($tenant,$user,true);
                if (!in_array($patch['label'],array_column($labels,'value'),true)) throw new InvalidArgumentException('标签不存在或无权操作');
            }
            $output = [];
            foreach ($refs as $ref) {
                if (!self::owned($tenant, $user, $ref, true)) throw new InvalidArgumentException('资产不存在或无权操作');
                $scope = ['tenant_id' => $tenant, 'user_id' => $user, 'asset_ref' => $ref];
                // Insert-ignore + row lock also serializes first writes from different devices.
                Db::name(self::TABLE)->extra('IGNORE')->insert($scope + ['create_time' => time(), 'update_time' => time()]);
                $row = Db::name(self::TABLE)->where($scope)->lock(true)->find();
                if ($row['hidden_at']) throw new InvalidArgumentException('资产已从资产库移除');
                if (!$row['trashed_at'] && !self::owned($tenant, $user, $ref)) throw new InvalidArgumentException('资产不存在或无权操作');
                $data = $patch + ['update_time' => time()];
                if ($action === 'trash') $data['trashed_at'] = (int)$row['trashed_at'] ?: time();
                if ($action === 'restore') $data['trashed_at'] = 0;
                if ($action === 'remove') {
                    if (!$row['trashed_at']) throw new InvalidArgumentException('请先将资产移到最近删除');
                    $data['hidden_at'] = time();
                }
                if ($action === 'trash') self::syncDeletion($tenant, $user, $ref, (int)$data['trashed_at']);
                if ($action === 'restore') self::syncDeletion($tenant, $user, $ref, (int)$row['trashed_at'], true);
                Db::name(self::TABLE)->where($scope)->update($data);
                $output[] = array_intersect_key(array_replace($row, $data), array_flip(['asset_ref','favorite','label','trashed_at','hidden_at']));
            }
            return ['states' => $output];
        });
    }

    public static function taskOutputs(int $tenant, int $user, string $source, int $page): array
    {
        self::identity($tenant, $user);
        if ($source==='store_visit') return WorkspaceStoreVisitAssetService::lists($tenant,$user,$page);
        if ($source==='story_commerce') return WorkspaceStoryCommerceAssetService::lists($tenant,$user,$page);
        if ($source==='product_video') return WorkspaceProductVideoAssetService::lists($tenant,$user,$page);
        if ($source==='sale_video') return WorkspaceSaleVideoAssetService::lists($tenant,$user,$page);
        if ($source==='video_replication') return WorkspaceVideoReplicationAssetService::lists($tenant,$user,$page);
        if ($source === 'animate_replace') return WorkspaceAnimateReplaceAssetService::lists($tenant, $user, $page);
        if (!isset(self::TASK_OUTPUTS[$source])) throw new InvalidArgumentException('资产来源无效');
        $rows = self::taskOutputQuery($tenant, $user, $source)->order('id', 'desc')
            ->limit((max(1, $page) - 1) * 30, 31)->select()->toArray();
        return [
            'lists' => array_map(fn($row) => self::presentTaskOutput($source, $row), array_slice($rows, 0, 30)),
            'has_more' => count($rows) > 30,
        ];
    }

    private static function taskOutputQuery(int $tenant, int $user, string $source, bool $includeDeleted = false)
    {
        $copy = $source === 'copywriting';
        $query = Db::name(self::TASK_OUTPUTS[$source])->where([
            'tenant_id' => $tenant, 'user_id' => $user, 'status' => 'success',
        ])->where($copy ? 'result_text' : 'result_uri', '<>', '')
          ->field($copy ? 'id,result_text,create_time' : 'id,title,result_uri,cover_uri,storage_scope,storage_engine,storage_domain,create_time');
        return $includeDeleted ? $query : $query->where('delete_time', 0);
    }

    private static function presentTaskOutput(string $source, array $row): array
    {
        $copy = $source === 'copywriting';
        $raw = [
            'id' => (int)$row['id'], 'task_id' => (int)$row['id'], 'create_time' => (int)$row['create_time'],
            'status' => 'success', 'asset_type' => $copy ? 'document' : 'video',
            'title' => $copy ? mb_substr(trim($row['result_text']), 0, 60) : $row['title'],
        ];
        if ($copy) $raw['content'] = $row['result_text'];
        else {
            $raw['video_url'] = self::url($row, 'result_uri');
            $raw['cover_url'] = self::url($row, 'cover_uri');
        }
        return ['ref' => $source . ':task:' . $row['id'], 'source' => $source, 'raw' => $raw];
    }

    public static function uploads(int $tenant, int $user, int $page): array
    {
        self::identity($tenant, $user);
        $rows = TenantFile::where(['tenant_id' => $tenant, 'source' => FileEnum::SOURCE_USER, 'source_id' => $user, 'upload_origin' => 'local'])
            ->whereRaw('(type IN (10, 20) OR (type = 30 AND LOWER(uri) LIKE ?))', ['%.webm'])
            ->order('id', 'desc')->page(max(1, $page), 100)->select()->toArray();
        return ['lists' => array_map(fn($row) => self::presentUpload($row), $rows), 'has_more' => count($rows) === 100];
    }

    private static function identity(int $tenant, int $user): void
    {
        if ($tenant <= 0 || $user <= 0) throw new InvalidArgumentException('请先登录');
    }

    public static function sourceForApp(string $app): ?string
    {
        $source = array_search($app, self::SOURCES, true);
        return $source === false ? null : $source;
    }

    public static function isFileVisible(int $tenant, int $user, array $file): bool
    {
        $query = Db::name('tenant_file')->where(['tenant_id'=>$tenant,'source_id'=>$user,'source'=>FileEnum::SOURCE_USER,'uri'=>$file['uri']]);
        foreach (['storage_scope','storage_engine','storage_domain'] as $field) $query->where($field,$file[$field] ?? '');
        $rows = $query->field('id,delete_time')->select()->toArray();
        if (!$rows) return true; // Legacy managed outputs may have no upload record.
        foreach ($rows as $row) if ((int)$row['delete_time'] > 0) return false;
        $refs = array_map(static fn($row)=>'upload:result:'.$row['id'],$rows);
        return !Db::name(self::TABLE)->where(['tenant_id'=>$tenant,'user_id'=>$user])->whereIn('asset_ref',$refs)
            ->where(function($q) { $q->where('trashed_at','>',0)->whereOr('hidden_at','>',0); })->count();
    }

    /**
     * Batch counterpart to isFileVisible for already owned storage receipts.
     * Compare all four fields in the database with the same column collations
     * as the single-file path. One removed duplicate blocks the whole receipt,
     * while an unrelated copy at another storage origin must not block it.
     * No uploaded row at all is valid for a managed legacy result.
     */
    public static function visibleUploadReceipts(int $tenant, int $user, array $files): array
    {
        self::identity($tenant, $user);
        if (!$files) return [];
        $owner = ['tenant_id'=>$tenant, 'source_id'=>$user, 'source'=>FileEnum::SOURCE_USER];
        $rows = Db::name('tenant_file')->where($owner)->whereIn('uri', array_unique(array_column($files, 'uri')))
            ->field('id,delete_time')->select()->toArray();
        if (!$rows) return $files;

        $byReference = $blocked = [];
        foreach ($rows as $row) {
            if ((int)$row['delete_time'] > 0) $blocked[] = (int)$row['id'];
            else $byReference['upload:result:'.$row['id']] = (int)$row['id'];
        }
        if ($byReference) {
            $inactive = Db::name(self::TABLE)->where(['tenant_id'=>$tenant, 'user_id'=>$user])
                ->whereIn('asset_ref', array_keys($byReference))
                ->where(function ($q) { $q->where('trashed_at','>',0)->whereOr('hidden_at','>',0); })
                ->column('asset_ref');
            foreach ($inactive as $ref) {
                $id = $byReference[strtolower(trim($ref))] ?? null;
                if (!$id) return [];
                $blocked[] = $id;
            }
        }
        if (!$blocked) return $files;

        // Only exceptional pages with removed uploads need this lookup.
        // Aliases and field names are internal, all receipt values are bound.
        foreach (array_chunk($files, 64, true) as $chunk) {
            $query = Db::name('tenant_file')->where($owner)->whereIn('id', $blocked);
            $keys = array_keys($chunk);
            foreach ($keys as $i=>$key) {
                $parts = [];
                foreach (['uri','storage_scope','storage_engine','storage_domain'] as $field) {
                    $parts[] = $field.' = :'.$query->bindValue($chunk[$key][$field] ?? '');
                }
                $query->fieldRaw('MAX('.implode(' AND ', $parts).') AS removed_'.$i);
            }
            $flags = $query->find();
            foreach ($keys as $i=>$key) {
                if ((int)($flags['removed_'.$i] ?? 1) !== 0) unset($files[$key]);
            }
        }
        return $files;
    }

    public static function isVisible(int $tenant, int $user, string $ref): bool
    {
        $state = Db::name(self::TABLE)->where(['tenant_id'=>$tenant,'user_id'=>$user,'asset_ref'=>$ref])->find();
        return !($state['trashed_at'] ?? 0) && !($state['hidden_at'] ?? 0) && self::owned($tenant, $user, $ref) !== null;
    }

    /** Repair legacy library-only tombstones; never delete files or cancel live jobs. */
    public static function synchronizeDeleted(int $tenant, int $user): void
    {
        self::identity($tenant, $user);
        Db::transaction(function() use ($tenant, $user) {
            $rows = Db::name(self::TABLE)->where(['tenant_id'=>$tenant,'user_id'=>$user])->where('trashed_at','>',0)->order('id')->lock(true)->select()->toArray();
            foreach ($rows as $row) self::syncDeletion($tenant, $user, $row['asset_ref'], (int)$row['trashed_at']);
        });
    }

    private static function syncDeletion(int $tenant, int $user, string $ref, int $stamp, bool $restore = false): void
    {
        if (!$stamp) return;
        [$source, $kind, $id] = explode(':', $ref);
        if ($source === 'canvas' && $kind === 'task') return;
        if (in_array($source,['sale_video','video_replication','product_video','story_commerce','store_visit','animate_replace'],true)) return; // Per-output library state; never delete the job or a physical video.
        // Agent-only documents/speech have no generation task to delete. Library state is authoritative.
        if ($source === 'agent') return;
        if (isset(self::TASK_OUTPUTS[$source])) {
            Db::name(self::TASK_OUTPUTS[$source])->where([
                'tenant_id' => $tenant, 'user_id' => $user, 'id' => (int)$id,
                'status' => 'success', 'delete_time' => $restore ? $stamp : 0,
            ])->update(['delete_time' => $restore ? 0 : $stamp]);
            return;
        }
        $owner = ['tenant_id'=>$tenant,'user_id'=>$user];
        if ($source === 'upload') {
            $file = Db::name('tenant_file')->where(['tenant_id'=>$tenant,'source_id'=>$user,'id'=>(int)$id,'source'=>FileEnum::SOURCE_USER,'upload_origin'=>'local']);
            if ($restore) $file->where('delete_time',$stamp);
            else $file->where(function($query) { $query->whereNull('delete_time')->whereOr('delete_time',0); });
            $file->update(['delete_time'=>$restore ? null : $stamp]);
            return;
        }
        $prefix = self::SOURCES[$source];
        $table = in_array($source, ['short_drama', 'canvas'], true) ? $prefix.'_asset' : $prefix.'_'.$kind;
        $record = Db::name($table)->where($owner)->where('id',(int)$id)->lock(true)->find();
        if (!$record) return;
        $taskId = $kind === 'task' ? (int)$id : (int)($record['task_id'] ?? 0);
        $task = !in_array($source, ['short_drama', 'canvas'], true) && $taskId ? Db::name($prefix.'_task')->where($owner)->where('id',$taskId)->lock(true)->find() : null;
        if ($kind === 'task' && !$restore && in_array($task['status'] ?? '', ['pending','running','queued','waiting_tasks','unknown'], true)) throw new InvalidArgumentException('任务仍在执行，请完成后再删除作品');
        Db::name($table)->where($owner)->where('id',(int)$id)->where('delete_time',$restore ? $stamp : 0)->update(['delete_time'=>$restore ? 0 : $stamp]);
        if (!$task || in_array($source, ['short_drama', 'canvas'], true)) return;
        if ($kind === 'task' && $source === 'fitting') {
            $ids = $task['image_task_ids'] ?? [];
            if (is_string($ids)) $ids = json_decode($ids,true) ?: [];
            $ids = array_unique(array_filter(array_map('intval',array_merge((array)$ids,[$task['image_task_id'] ?? 0]))));
            foreach ($ids as $child) self::syncDeletion($tenant,$user,'image:task:'.$child,$stamp,$restore);
            return;
        }
        if ($kind === 'task') {
            $results = Db::name($prefix.'_result')->where($owner)->where('task_id',$taskId)->where('delete_time',$restore ? $stamp : 0)->select()->toArray();
            foreach ($results as $result) {
                if ($restore) {
                    $state = Db::name(self::TABLE)->where($owner+['asset_ref'=>$source.':result:'.$result['id']])->find();
                    if (($state['trashed_at'] ?? 0) || ($state['hidden_at'] ?? 0)) continue;
                }
                Db::name($prefix.'_result')->where($owner)->where('id',$result['id'])->update(['delete_time'=>$restore ? 0 : $stamp]);
            }
        } elseif (!$restore) {
            if (!in_array($task['status'], ['pending','running','queued','waiting_tasks','unknown'], true) && !Db::name($prefix.'_result')->where($owner)->where('task_id',$taskId)->where('delete_time',0)->count())
                Db::name($prefix.'_task')->where($owner)->where('id',$taskId)->where('delete_time',0)->update(['delete_time'=>$stamp]);
        } elseif ((int)$task['delete_time'] > 0) {
            $explicit = Db::name(self::TABLE)->where($owner+['asset_ref'=>$source.':task:'.$taskId])->find();
            if (($explicit['trashed_at'] ?? 0) || ($explicit['hidden_at'] ?? 0)) return;
            $ids = Db::name($prefix.'_result')->where($owner)->where('task_id',$taskId)->column('id');
            $refs = array_map(static fn($id)=>$source.':result:'.$id, $ids);
            if ($refs && Db::name(self::TABLE)->where($owner)->whereIn('asset_ref',$refs)->where('trashed_at',(int)$task['delete_time'])->count())
                Db::name($prefix.'_task')->where($owner)->where('id',$taskId)->update(['delete_time'=>0]);
        }
    }

    private static function owned(int $tenant, int $user, string $ref, bool $includeDeleted = false): ?array
    {
        [$source, $kind, $id] = explode(':', $ref);
        if ($source === 'canvas' && $kind === 'task') return WorkspaceCanvasAssetService::owned($tenant, $user, $ref);
        if ($source === 'store_visit') return WorkspaceStoreVisitAssetService::owned($tenant,$user,$ref);
        if ($source === 'story_commerce') return WorkspaceStoryCommerceAssetService::owned($tenant,$user,$ref);
        if ($source === 'product_video') return WorkspaceProductVideoAssetService::owned($tenant,$user,$ref);
        if ($source === 'sale_video') return WorkspaceSaleVideoAssetService::owned($tenant,$user,$ref);
        if ($source === 'video_replication') return WorkspaceVideoReplicationAssetService::owned($tenant,$user,$ref);
        if ($source === 'animate_replace') return WorkspaceAnimateReplaceAssetService::owned($tenant, $user, $kind, (int)$id);
        if (isset(self::TASK_OUTPUTS[$source])) {
            $row = self::taskOutputQuery($tenant, $user, $source, $includeDeleted)->where('id', (int)$id)->find();
            return $row ? self::presentTaskOutput($source, $row) : null;
        }
        if ($source === 'agent') return self::ownedAgentArtifact($tenant, $user, (int)$id);
        if ($source === 'upload') {
            $file = ($includeDeleted ? TenantFile::withTrashed() : TenantFile::where([]))->where(['id' => (int)$id, 'tenant_id' => $tenant, 'source' => FileEnum::SOURCE_USER, 'source_id' => $user, 'upload_origin' => 'local'])
                ->whereRaw('(type IN (10, 20) OR (type = 30 AND LOWER(uri) LIKE ?))', ['%.webm'])->find();
            return $file ? self::presentUpload($file->toArray()) : null;
        }
        $prefix = self::SOURCES[$source] ?? null;
        if (!$prefix) return null;
        $table = in_array($source, ['short_drama', 'canvas'], true) ? $prefix . '_asset' : $prefix . '_' . $kind;
        $scope = ['tenant_id' => $tenant, 'user_id' => $user];
        if (!$includeDeleted) $scope['delete_time'] = 0;
        $record = Db::name($table)->where($scope)->where('id', (int)$id)->find();
        if (!$record) return null;
        $task = [];
        if ($kind === 'result' && !in_array($source, ['short_drama', 'canvas'], true)) {
            $task = Db::name($prefix . '_task')->where($scope)->where('id', (int)$record['task_id'])->find();
            if (!$task) return null;
        }
        // Only presentation fields may leave this service, never provider payloads or credentials.
        $fields = ['id','task_id','title','prompt','script_text','status','create_time','width','height','duration','ratio','aspect_ratio','resolution','quality','model_name','model_id','channel_name','channel','style','asset_type','mime_type','project_id'];
        $raw = array_intersect_key(array_replace($task ?: [], $record), array_flip($fields));
        $metadata = array_replace($task ?: [], $record);
        $displayFields = array_flip(['ratio','aspect_ratio','resolution','quality','model_name','model_label','model_id','image_model_id','channel_name','channel_code','model','submitted_model_label','width','height','duration','quantity','generate_audio','background','generation_method','mode','seed','output_format']);
        foreach (['params','provider_params_json','request_snapshot','image_params'] as $field) {
            $value = $metadata[$field] ?? [];
            if (is_string($value)) $value = json_decode($value, true) ?: [];
            if (is_array($value)) $raw[$field] = array_intersect_key(array_replace(is_array($value['params'] ?? null) ? $value['params'] : [], $value), $displayFields);
        }
        $referenceRoots=[$metadata];
        foreach (['params','provider_params_json','request_snapshot','image_params','video_params'] as $field) {
            $value=WorkspaceAssetReferenceService::object($metadata[$field] ?? []);
            $referenceRoots[]=$value;$referenceRoots[]=WorkspaceAssetReferenceService::object($value['params'] ?? []);
        }
        $raw['reference_assets']=WorkspaceAssetReferenceService::resolveGroups($tenant,$user,[WorkspaceAssetReferenceService::inputs($referenceRoots)])[0];
        if (in_array($source,['image','video'],true)) {
            $originTask = $task ?: $record;
            $raw['creation_source'] = \app\common\service\ai\GenerationWorkSourceService::appendRows([$originTask],$prefix)[0]['creation_source'];
        }
        $raw['result_id'] = $kind === 'result' ? (int)$id : 0;
        $raw['task_id'] = $kind === 'task' ? (int)$id : ($record['task_id'] ?? 0);
        foreach (['image', 'video', 'audio', 'cover'] as $type) {
            $raw[$type . '_url'] = self::url($record, $type . '_uri');
        }
        if (in_array($source, ['short_drama', 'canvas'], true)) {
            $raw['url'] = self::url($record, 'uri');
            $meta = json_decode($record['meta_json'] ?? '{}', true) ?: [];
            $raw['meta'] = array_intersect_key($meta, array_flip(['title','message','visible_prompt','prompt','model','ratio','source','source_app_code','media_source','node_type','source_subject_id','model_name','submitted_model_label','resolution','quality','duration','quantity','generate_audio','background','consumption_id','reused_from_asset_id','canvas_run_id']));
            if ($source === 'short_drama') {
                $raw['uri'] = $record['uri'];
                $raw = WorkspaceShortDramaAssetService::appendRows($tenant,$user,[$raw])[0];
                unset($raw['uri']);
            }
        }
        return ['source' => $source, 'ref' => $ref, 'raw' => $raw];
    }

    private static function ownedAgentArtifact(int $tenant, int $user, int $id): ?array
    {
        $row = Db::name('aigc_llm_agent_artifact')->where(['tenant_id'=>$tenant,'user_id'=>$user,'id'=>$id])->find();
        if (!$row) return null;
        $data = json_decode($row['data'] ?? '{}', true) ?: [];
        try { $file = \app\common\service\open_platform\OpenAssets::detail($tenant, $user, (string)($data['file_id'] ?? '')); }
        catch (\app\common\service\open_platform\OpenException $error) {
            if ($error->errorType === 'not_found') return null;
            throw $error;
        }
        return ['source'=>'agent', 'ref'=>'agent:result:'.$id, 'raw'=>[
            'id'=>$id, 'result_id'=>$id, 'title'=>$row['title'], 'asset_type'=>$row['kind'],
            'create_time'=>$row['create_time'], 'status'=>'success', 'url'=>$file['url'],
            'mime_type'=>$file['mime'], 'content'=>$row['kind'] === 'document' ? (string)($data['content'] ?? '') : '',
        ]];
    }

    private static function presentUpload(array $row): array
    {
        return ['source' => 'upload', 'ref' => 'upload:result:' . $row['id'], 'raw' => [
            'id' => (int)$row['id'], 'title' => $row['name'], 'type' => (int)$row['type'],
            'url' => self::url($row, 'uri'), 'create_time' => $row['create_time'],
        ]];
    }

    private static function url(array $row, string $field): string
    {
        if (empty($row[$field])) return '';
        return FileService::getFileUrlByStorage($row[$field], $row['storage_scope'] ?? '', $row['storage_engine'] ?? '', $row['storage_domain'] ?? '');
    }
}
