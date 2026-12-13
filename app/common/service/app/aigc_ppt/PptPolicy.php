<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

use app\common\model\Config;
use app\common\service\ConfigService;
use app\common\service\power\MarketTextModelRuntimeService;
use InvalidArgumentException;
use think\facade\Db;

final class PptPolicy
{
    private const DEFAULTS = ['status' => 1, 'workflow' => 'both', 'max_pages' => PptDeck::MAX_PAGES];
    private const SUCCESS_STAGES = [
        'awaiting_template' => ['template', 'design'],
        'awaiting_outline' => ['outline'],
        'completed' => ['render'],
    ];
    private const ACTIVE_OR_FAILED = ['pending', 'running', 'failed'];

    public static function communityEnabled(): bool
    {
        return (int)Config::where(['type'=>'aigc_ppt', 'name'=>'community_enabled'])->value('value') === 1;
    }

    public static function detail(int $tenant): array
    {
        $rows = Db::name('aigc_ppt_config')->whereIn('tenant_id', [0, $tenant])->column('*', 'tenant_id');
        $platform = $rows[0] ?? self::DEFAULTS;
        $local = $rows[$tenant] ?? self::DEFAULTS;
        $modes = static fn(string $mode): array => $mode === 'both' ? ['standard', 'smart'] : [$mode];
        return [
            'settings' => array_intersect_key($local, self::DEFAULTS) + ($tenant === 0 ? ['community_enabled'=>(int)self::communityEnabled()] : []),
            'modes' => array_values(array_intersect($modes($platform['workflow']), $modes($local['workflow']))),
            'max_pages' => min((int)$platform['max_pages'], (int)$local['max_pages']),
            'platform_workflow' => $platform['workflow'],
            'platform_max_pages' => (int)$platform['max_pages'],
        ];
    }

    /** Management reads the same ordered model catalogue as new PPT jobs. */
    public static function management(int $tenant): array
    {
        $texts = [];
        $rateFields = array_flip(['usage_unit','usage_unit_size','tenant_price','platform_price','cached_tenant_price','cached_platform_price']);
        foreach (MarketTextModelRuntimeService::textOptions($tenant) as $model) {
            $texts[] = [
                'id'=>$model['id'], 'name'=>$model['name'], 'model_code'=>$model['model_code'],
                'input'=>array_intersect_key($model['input'] ?? [],$rateFields),
                'output'=>array_intersect_key($model['output'] ?? [],$rateFields),
            ];
        }
        $images = array_map(static fn(array $model): array => array_intersect_key($model,array_flip(['id','label','price_label'])),PptCover::models($tenant));
        return self::detail($tenant) + [
            'text_models'=>$texts, 'image_models'=>$images,
            'available_templates'=>array_map(static fn(array $template): array =>
                array_intersect_key($template,array_flip(['key','name','category','layout_count'])),PptTemplateCatalog::lists()),
        ];
    }

    public static function save(int $tenant, array $input): void
    {
        $mode = $input['workflow'] ?? '';
        $count = (int)($input['max_pages'] ?? 0);
        if (!in_array($mode, ['both','standard','smart'], true) || $count < 1 || $count > PptDeck::MAX_PAGES || !in_array($input['status'] ?? null, [0,1,'0','1'],true)) {
            throw new InvalidArgumentException('请选择有效的创作模式、服务状态和页数');
        }
        $row = ['tenant_id' => $tenant, 'workflow' => $mode, 'max_pages' => $count, 'status' => (int)$input['status']];
        Db::transaction(static function () use ($row, $tenant, $input): void {
            if ($tenant === 0 && array_key_exists('community_enabled', $input)) {
                if (!in_array($input['community_enabled'], [0, 1, '0', '1'], true)) throw new InvalidArgumentException('无效的社区设计设置');
                ConfigService::set('aigc_ppt', 'community_enabled', (int)$input['community_enabled']);
            }
            Db::name('aigc_ppt_config')->replace()->insert($row);
        });
    }

    public static function recordStatus(string $stage, string $status): string
    {
        if ($status !== 'success') return $status;
        foreach (self::SUCCESS_STAGES as $label => $stages) {
            if (in_array($stage, $stages, true)) return $label;
        }
        return $status;
    }

    public static function records(int $tenant, array $input): array
    {
        $query = Db::name(PptStudio::TABLE)->where('delete_time', 0);
        if ($tenant > 0) $query->where('tenant_id', $tenant);
        if (($input['project_id'] ?? '') !== '') {
            $id=filter_var($input['project_id'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
            $query->where('id', $id ?: -1);
        }
        $status = $input['status'] ?? '';
        if (in_array($status, [...self::ACTIVE_OR_FAILED, 'success'], true)) $query->where('status', $status);
        $recordStatus = $input['record_status'] ?? '';
        if (in_array($recordStatus, self::ACTIVE_OR_FAILED, true)) {
            $query->where('status', $recordStatus);
        } elseif (is_string($recordStatus) && isset(self::SUCCESS_STAGES[$recordStatus])) {
            $query->where('status', 'success')->whereIn('stage', self::SUCCESS_STAGES[$recordStatus]);
        }
        $page = max(1,(int)($input['page_no'] ?? 1));
        $size = max(1,min(100,(int)($input['page_size'] ?? 20)));
        $count = (clone $query)->count();
        $rows = $query->field('id,tenant_id,user_id,title,page_count,stage,status,update_time,error,attempt')->order('id','desc')->page($page,$size)->select()->toArray();
        $usage = self::settledUsage($rows);
        // Only read the mode of projects already filtered by owner and pagination.
        // Avoid returning or decoding source files, chats and layouts in management.
        $modes = $rows ? array_column(Db::name(PptWorkflow::TABLE)
            ->whereIn('project_id', array_column($rows, 'id'))
            ->fieldRaw("project_id, JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(`options`), `options`, '{}'), '$.workflow')) AS workflow")
            ->select()->toArray(), 'workflow', 'project_id') : [];
        foreach ($rows as &$row) {
            $row['usage'] = $usage[(int)$row['id']] ?? ['breakdown'=>[], 'models'=>[], 'calls'=>0, 'settled'=>0, 'pending'=>0, 'user_points'=>0, 'tenant_points'=>0];
            $row['record_status'] = self::recordStatus($row['stage'], $row['status']);
            $row['workflow'] = PptWorkflow::displayMode($row['stage'], $modes[$row['id']] ?? null);
        }
        unset($row);
        return ['lists' => $rows, 'count' => $count];
    }
    private static function settledUsage(array $projects): array
    {
        if ($projects === []) return [];
        $receipts = Db::name('ai_app_task')->alias('t')
            ->join('ai_consumption_log l','l.app_task_id=t.id AND l.tenant_id=t.tenant_id AND l.user_id=t.user_id AND l.app_code=t.app_code')
            ->where(['t.business_table'=>PptStudio::TABLE,'t.app_code'=>PptStudio::CODE])
            ->whereIn('t.business_id',array_column($projects,'id'))
            ->field('t.business_id,t.tenant_id,t.user_id,t.action_code,l.model_code,l.billing_status,count(*) AS calls,sum(l.actual_user_price) AS user_points,sum(l.actual_tenant_cost) AS tenant_points')
            ->group('t.business_id,t.tenant_id,t.user_id,t.action_code,l.model_code,l.billing_status')->select()->toArray();
        $owners = array_column($projects,null,'id');
        $out = [];
        foreach ($receipts as $entry) {
            $id = (int)$entry['business_id'];
            if ((int)$owners[$id]['tenant_id'] !== (int)$entry['tenant_id'] || (int)$owners[$id]['user_id'] !== (int)$entry['user_id']) continue;
            $out[$id] ??= ['breakdown'=>[], 'models'=>[], 'calls'=>0, 'settled'=>0, 'pending'=>0, 'user_points'=>0, 'tenant_points'=>0];
            $row = &$out[$id];
            $calls = (int)$entry['calls'];
            $row['calls'] += $calls;
            $settled = $entry['billing_status'] === 'settled';
            $row['breakdown'][] = [
                'action'=>(string)$entry['action_code'], 'model'=>(string)$entry['model_code'],
                'status'=>(string)$entry['billing_status'], 'calls'=>$calls,
                'user_points'=>$settled ? round((float)$entry['user_points'],6) : null,
                'tenant_points'=>$settled ? round((float)$entry['tenant_points'],6) : null,
            ];
            $model = (string)$entry['model_code'];
            if ($model !== '' && !in_array($model,$row['models'],true)) $row['models'][] = $model;
            if ($entry['billing_status'] === 'settled') {
                $row['settled'] += $calls;
                $row['user_points'] = round($row['user_points'] + (float)$entry['user_points'],6);
                $row['tenant_points'] = round($row['tenant_points'] + (float)$entry['tenant_points'],6);
            } elseif (in_array($entry['billing_status'],['pending_usage','reserved','settlement_failed'],true)) {
                $row['pending'] += $calls;
            }
            unset($row);
        }
        return $out;
    }

}
