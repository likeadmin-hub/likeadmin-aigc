<?php
namespace app\common\service\home;

use app\common\enum\FileEnum;
use app\common\model\file\TenantFile;
use app\common\model\TenantConfig;
use app\common\service\FileService;
use RuntimeException;
use think\facade\Db;

final class WorkspaceAnnouncementService
{
    private const PAGES = ['create', 'tools', 'canvas', 'drama'];
    private const TYPE = 'workspace_announcement';
    private const DEFAULTS = [
        'enabled' => 0, 'title' => '', 'button_text' => '', 'link' => '',
        'background_id' => 0, 'background_color' => '', 'text_color' => '',
        'background_mode' => 'solid', 'gradient_start' => '#4338ca', 'gradient_end' => '#0e7490', 'gradient_angle' => 90,
        'countdown_end_at' => 0,
    ];

    private static function images(int $tenantId)
    {
        return TenantFile::where(['tenant_id' => $tenantId, 'type' => FileEnum::IMAGE_TYPE, 'source' => FileEnum::SOURCE_ADMIN]);
    }

    public static function lists(int $tenantId, bool $public = false): array
    {
        $pages = [];
        if ($tenantId > 0) {
            $rows = TenantConfig::where(['tenant_id' => $tenantId, 'type' => self::TYPE])
                ->whereIn('name', self::PAGES)->column('value', 'name');
            foreach (self::PAGES as $page) {
                $item = array_replace(self::DEFAULTS, json_decode($rows[$page] ?? '', true) ?: []);
                $deadline = $item['countdown_end_at'];
                if ($public && (!$item['enabled'] || $item['title'] === '' || ($deadline && $deadline <= time()))) {
                    continue;
                }
                // Keep untimed announcements dismissed across the countdown upgrade.
                $revision = $item;
                if (!$deadline) {
                    unset($revision['countdown_end_at']);
                }
                $item['revision'] = substr(hash('sha256', json_encode($revision)), 0, 24);
                $item['background_url'] = '';
                if ($item['background_id']) {
                    $file = self::images($tenantId)->where('id', $item['background_id'])->find();
                    if ($file) {
                        $item['background_url'] = FileService::getFileUrlByStorage($file['uri'], $file['storage_scope'] ?? 'tenant',
                            $file['storage_engine'] ?? '', $file['storage_domain'] ?? '', $tenantId);
                    }
                }
                $pages[$page] = $item;
            }
        }
        return ['tenant_id' => $tenantId, 'pages' => (object)$pages];
    }

    public static function save(int $tenantId, string $page, array $input): void
    {
        if ($tenantId <= 0 || !in_array($page, self::PAGES, true)) {
            throw new RuntimeException('请选择有效的公告页面');
        }
        $item = self::DEFAULTS;
        $item['enabled'] = empty($input['enabled']) ? 0 : 1;
        foreach (['title' => 120, 'button_text' => 24, 'link' => 2048] as $key => $max) {
            $value = $input[$key] ?? '';
            if (!is_string($value) || mb_strlen(trim($value)) > $max) {
                throw new RuntimeException('公告文案或链接超出长度限制');
            }
            $item[$key] = trim($value);
        }
        if ($item['enabled'] && $item['title'] === '') {
            throw new RuntimeException('请填写公告标题');
        }
        if (($item['button_text'] === '') !== ($item['link'] === '')) {
            throw new RuntimeException('请同时填写按钮文字和跳转链接');
        }
        $link = $item['link'];
        if ($link !== '' && (preg_match('~[\\\\\x00-\x20]~', $link)
            || !(preg_match('~^/(?!/)~', $link) || (preg_match('~^https?://~i', $link) && filter_var($link, FILTER_VALIDATE_URL))))) {
            throw new RuntimeException('请使用站内路径或完整的 HTTP(S) 链接');
        }
        $deadline = filter_var($input['countdown_end_at'] ?? 0, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 0, 'max_range' => 253402300799],
        ]);
        if ($deadline === false) {
            throw new RuntimeException('请选择有效的倒计时截止时间');
        }
        $item['countdown_end_at'] = $deadline;
        $mode = $input['background_mode'] ?? 'solid';
        $angle = filter_var($input['gradient_angle'] ?? 90, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 360]]);
        if (!in_array($mode, ['solid', 'gradient'], true) || $angle === false) {
            throw new RuntimeException('请选择有效的背景样式和渐变角度');
        }
        $item['background_mode'] = $mode;
        $item['gradient_angle'] = $angle;
        foreach (['background_color', 'text_color', 'gradient_start', 'gradient_end'] as $key) {
            $value = $input[$key] ?? $item[$key];
            if ($value === '' && $item[$key] !== '') $value = $item[$key];
            if (!is_string($value) || ($value !== '' && !preg_match('/^#[0-9a-f]{6}$/iD', $value))) {
                throw new RuntimeException('请选择有效的颜色');
            }
            $item[$key] = strtolower($value);
        }
        $id = filter_var($input['background_id'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($id === false || ($id && !self::images($tenantId)->where('id', $id)->find())) {
            throw new RuntimeException('请从当前租户的素材库选择背景图片');
        }
        $item['background_id'] = $id;
        Db::transaction(function () use ($tenantId, $page, $item) {
            // Serialize first-time inserts as tenant_config has no unique key on (tenant_id, type, name).
            if (!Db::name('tenant')->where('id', $tenantId)->lock(true)->find()) {
                throw new RuntimeException('租户不存在');
            }
            $where = ['tenant_id' => $tenantId, 'type' => self::TYPE, 'name' => $page];
            $row = TenantConfig::where($where)->findOrEmpty();
            $values = ['value' => json_encode($item, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
            if ($row->isEmpty()) {
                TenantConfig::create($where + $values);
            } else {
                $row->save($values);
            }
        });
    }
}
