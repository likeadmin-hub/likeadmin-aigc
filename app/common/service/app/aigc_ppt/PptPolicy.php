<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

use app\common\model\Config;
use app\common\service\ConfigService;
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

    public static function records(int $tenant, array $input): array
    {
        $query = Db::name(PptStudio::TABLE)->where('delete_time', 0);
        if ($tenant > 0) $query->where('tenant_id', $tenant);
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
        $rows = $query->field('id,tenant_id,user_id,title,page_count,stage,status,update_time')->order('id','desc')->page($page,$size)->select()->toArray();
        foreach ($rows as &$row) {
            $row['record_status'] = $row['status'];
            if ($row['status'] !== 'success') continue;
            foreach (self::SUCCESS_STAGES as $recordStatus => $stages) {
                if (in_array($row['stage'], $stages, true)) {
                    $row['record_status'] = $recordStatus;
                    break;
                }
            }
        }
        unset($row);
        return ['lists' => $rows, 'count' => $count];
    }
}
