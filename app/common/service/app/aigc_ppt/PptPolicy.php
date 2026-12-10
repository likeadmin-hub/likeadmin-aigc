<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

use InvalidArgumentException;
use think\facade\Db;

final class PptPolicy
{
    private const DEFAULTS = ['status' => 1, 'workflow' => 'both', 'max_pages' => PptDeck::MAX_PAGES];

    public static function detail(int $tenant): array
    {
        $rows = Db::name('aigc_ppt_config')->whereIn('tenant_id', [0, $tenant])->column('*', 'tenant_id');
        $platform = $rows[0] ?? self::DEFAULTS;
        $local = $rows[$tenant] ?? self::DEFAULTS;
        $modes = static fn(string $mode): array => $mode === 'both' ? ['standard', 'smart'] : [$mode];
        return [
            'settings' => array_intersect_key($local, self::DEFAULTS),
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
        if (!in_array($mode, ['both','standard','smart'], true) || $count < 2 || $count > PptDeck::MAX_PAGES || !in_array($input['status'] ?? null, [0,1,'0','1'],true)) {
            throw new InvalidArgumentException('请选择有效的创作模式、服务状态和页数');
        }
        $row = ['tenant_id' => $tenant, 'workflow' => $mode, 'max_pages' => $count, 'status' => (int)$input['status']];
        Db::name('aigc_ppt_config')->replace()->insert($row);
    }

    public static function records(int $tenant, array $input): array
    {
        $query = Db::name(PptStudio::TABLE)->where('delete_time', 0);
        if ($tenant > 0) $query->where('tenant_id', $tenant);
        $status = (string)($input['status'] ?? '');
        if (in_array($status, ['pending','running','success','failed'], true)) $query->where('status', $status);
        $page = max(1,(int)($input['page_no'] ?? 1));
        $size = max(1,min(100,(int)($input['page_size'] ?? 20)));
        $count = (clone $query)->count();
        $rows = $query->field('id,tenant_id,user_id,title,page_count,stage,status,update_time')->order('id','desc')->page($page,$size)->select()->toArray();
        return ['lists' => $rows, 'count' => $count];
    }
}
