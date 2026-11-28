<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_product_detail;

use app\common\cache\{AdminAuthCache, TenantAdminAuthCache};
use app\common\service\app\AppDisplayConfigService;
use think\db\Query;
use think\facade\Db;
use think\helper\Str;

final class DetailAdministration
{
    private const STATES = ['draft', 'planning', 'awaiting_confirmation', 'confirmed', 'generating', 'ready', 'failed', 'canceled'];
    private const PROJECT_FIELDS = 'id,tenant_id,user_id,title,status,revision,error_code,create_time,update_time';
    private const JOB_FIELDS = 'id,phase,state,error_code,create_time,update_time,result_json';

    public static function mayAccess(array $admin, string $uri, bool $platform): bool
    {
        $id = (int)($admin['admin_id'] ?? 0);
        if ($id < 1) {
            return false;
        }
        if ((int)($admin['root'] ?? 0) === 1) {
            return true;
        }
        // Match the menu permission even before the new route appears in a warmed all-routes cache.
        $auth = $platform ? new AdminAuthCache($id) : new TenantAdminAuthCache($id);
        foreach ($auth->getAdminUri() as $permission) {
            if (strtolower(Str::camel($permission)) === $uri) {
                return true;
            }
        }
        return false;
    }

    public static function config(int $tenant): array
    {
        $settings = DetailSettings::options() + DetailMarketConfig::admin($tenant);
        return $tenant > 0 ? AppDisplayConfigService::appendToConfig($tenant, Projects::APP, $settings) : $settings;
    }

    public static function saveDisplay(int $tenant, mixed $display): void
    {
        if ($tenant < 1 || !is_array($display)) {
            throw new DetailError('INPUT_INVALID', '展示配置无效');
        }
        AppDisplayConfigService::save($tenant, Projects::APP, $display);
    }

    /** Null is reserved for platform-wide records. Tenant routes pass their authenticated tenant ID. */
    public static function lists(?int $tenant, int $page, string $status): array
    {
        $query = self::projects($tenant);
        if ($status !== '') {
            $status = Projects::publicStatus($status);
            if (!in_array($status, self::STATES, true)) {
                throw new DetailError('INPUT_INVALID', '请选择有效的项目状态');
            }
            if ($status === 'failed') {
                $query->where(static function (Query $where): void {
                    $where->whereIn('status', ['failed', 'needs_attention'])->whereOr(static function (Query $draft): void {
                        $draft->where('status', 'draft')->where('error_code', '<>', '');
                    });
                });
            } else {
                $query->where('status', $status);
                if ($status === 'draft') {
                    $query->where('error_code', '');
                }
            }
        }
        $count = (clone $query)->count();
        $rows = $query->field(self::PROJECT_FIELDS)->order('id', 'desc')->page(max(1, $page), 20)->select()->toArray();
        foreach ($rows as &$row) {
            $row['status'] = Projects::publicStatus($row['status'], $row['error_code']);
        }
        return [
            'count' => $count,
            'lists' => $rows,
        ];
    }

    public static function detail(?int $tenant, int $projectId): array
    {
        $project = self::projects($tenant)->where('id', $projectId)
            ->field(self::PROJECT_FIELDS . ',profile_json')->find();
        if (!$project) {
            throw new DetailError('INPUT_INVALID', '项目不存在');
        }
        $profile = DetailPlan::decode($project['profile_json']);
        $project['status'] = Projects::publicStatus($project['status'], $project['error_code']);
        unset($project['profile_json']);
        $jobs = Db::name(Projects::JOB)->where([
            'project_id' => $projectId, 'tenant_id' => $project['tenant_id'], 'user_id' => $project['user_id'],
        ])->field(self::JOB_FIELDS)->order('id', 'desc')->limit(100)->select()->toArray();
        foreach ($jobs as &$job) {
            $receipt = DetailPlan::decode($job['result_json']);
            unset($job['result_json']);
            $job += array_intersect_key($receipt, array_flip(['market_app_task_id', 'consumption_id', 'background_task_id', 'panel_tasks', 'points']));
        }
        return $project + [
            'section_count' => (int)$profile['section_count'],
            'language' => $profile['language'],
            'jobs' => $jobs,
        ];
    }

    private static function projects(?int $tenant): Query
    {
        $query = Db::name(Projects::PROJECT)->where('delete_time', 0);
        if ($tenant !== null) {
            $query->where('tenant_id', $tenant);
        }
        return $query;
    }
}
