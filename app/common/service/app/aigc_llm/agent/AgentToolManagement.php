<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_llm\agent;

use app\common\model\app\App;
use app\common\service\app\{AppAccessService, AppAvailabilityConfigService, AppDisplayConfigService, AppRegistryService};
use app\common\service\app\aigc_ppt\Projects;
use app\common\service\power\MarketCatalogReadScope;

/** Read-only service inventory. Never impersonate a member or grant access from this list. */
final class AgentToolManagement
{
    public static function overview(int $tenant): array
    {
        $tools = [];
        foreach (CreativeToolRegistry::codes() as $code) {
            $tools[$code] = match ($code) {
                'document' => 'aigc_word',
                'text', 'speech_synthesis', 'audio_transcription' => 'aigc_llm',
                'presentation' => 'aigc_ppt',
                default => $code,
            };
        }
        $apps = array_values(array_unique($tools));
        $registered = App::whereIn('code', $apps)->column('status', 'code');
        $installed = array_keys(array_filter($registered, static fn($status) => $status === AppRegistryService::STATUS_INSTALLED));
        $platform = AppAvailabilityConfigService::filterAvailable(0, $installed);
        $granted = $tenant ? AppAccessService::purchasedTenantAppCodes($tenant) : [];
        $enabled = $tenant ? AppAccessService::enabledTenantAppCodes($tenant) : $platform;
        $hidden = AppDisplayConfigService::closedAppCodes($tenant, $apps);

        return MarketCatalogReadScope::run(static function () use ($tenant, $tools, $registered, $platform, $granted, $enabled, $hidden) {
            $rows = [];
            $ready = [];
            foreach ($tools as $code => $app) {
                $authorized = $tenant ? in_array($app, $granted, true) : null;
                [$permission, $component] = self::destination($code, $app, !$tenant);
                $state = $registered[$app] ?? '';
                if ($state === AppRegistryService::STATUS_DISABLED) {
                    $result = [false, '平台已停用', '请联系平台管理员启用应用'];
                } elseif ($state !== AppRegistryService::STATUS_INSTALLED) {
                    $result = [false, '未安装', '应用尚未安装'];
                } elseif ($authorized === false) {
                    $result = [false, '未授权', '请检查租户授权及有效期'];
                } elseif (!in_array($app, $platform, true)) {
                    $result = [false, '平台已关闭', '请检查平台应用开关及展示状态'];
                } elseif (in_array($app, $hidden, true)) {
                    $result = [false, '已隐藏', $app === 'aigc_ppt' ? '旧版展示设置已关闭幻灯片，请在创作配置中恢复' : '请检查应用展示状态'];
                } elseif (!in_array($app, $enabled, true)) {
                    $result = [false, '已关闭', '请检查租户应用上下架、启用状态及服务开关'];
                } elseif (!in_array('aigc_llm', $enabled, true)) {
                    $result = [false, '对话已关闭', '需先启用 AIGC 对话才能在 Agent 中使用'];
                } else {
                    $check = $code === 'document' ? 'text' : $code;
                    $result = $ready[$check] ??= self::readiness($tenant, $check);
                }
                [$available, $status, $reason] = $result;
                $rows[] = [
                    'code' => $code, 'name' => CreativeToolRegistry::definition($code)['name'], 'app_code' => $app,
                    'authorized' => $authorized, 'available' => $available, 'status' => $status, 'reason' => $reason,
                    'config_permission' => $permission, 'config_component' => $component,
                ];
            }
            return $rows;
        });
    }

    private static function readiness(int $tenant, string $code): array
    {
        if (!$tenant) return [true, '平台已启用', '租户可用性取决于授权和租户配置'];
        try {
            if ($code === 'presentation') {
                $slides = Projects::config($tenant);
                $ready = $slides['ai_ready'];
                $actions = ['导入和编辑'];
                if ($ready && $slides['max_new_images'] > 0) $actions[] = '生成配图';
                if ($ready && $slides['document_ready']) $actions[] = '参考图识别';
                if ($slides['can_edit_image']) $actions[] = '改图';
                if ($slides['vision_ready']) $actions[] = '手动审稿';
                if ($ready && $slides['auto_review_ready']) $actions[] = '自动审稿';
                if ($slides['redesign_ready']) $actions[] = '整页重设计';
                return [$ready, $ready ? '已启用' : '制稿待配置',
                    ($ready ? '可制稿，支持' : '请检查制作模型及分工。仍支持').implode('、', $actions)];
            }
            if ($code === 'speech_synthesis' && !AgentSpeechTool::models($tenant)['models']) {
                return [false, '待配置', '算力市场暂无可用的配音服务'];
            }
            if ($code === 'audio_transcription') {
                try {
                    AgentTranscriptionTool::quote($tenant);
                } catch (\InvalidArgumentException) {
                    return [false, '待配置', '算力市场暂无可用的语音转文字服务'];
                }
            }
            if ($code === 'text') {
                try {
                    AgentComposerSettings::textModel($tenant);
                } catch (\InvalidArgumentException) {
                    return [false, '待配置', '请在基础配置中检查 Agent 对话模型'];
                }
            }
        } catch (\Throwable $e) {
            \think\facade\Log::warning('Agent tool status: '.$code.' '.get_class($e));
            return [null, '读取失败', '无法核对模型状态，请稍后刷新'];
        }
        return [true, '已启用', match ($code) {
            'text', 'document' => '使用 Agent 对话模型',
            'speech_synthesis', 'audio_transcription' => '使用算力市场的语音服务',
            default => '使用应用自身的模型和计费配置',
        }];
    }

    private static function destination(string $code, string $app, bool $platform): array
    {
        if ($code === 'document') return $platform ? ['', ''] : ['app.aigc_word.manage/detail', 'apps/aigc_word/detail'];
        if ($code === 'presentation') return ['app.aigc_ppt.manage/detail', 'apps/aigc_ppt/detail'];
        if (in_array($code, ['speech_synthesis', 'audio_transcription'], true)) return ['', ''];
        if ($platform && in_array($code, ['aigc_image', 'aigc_music'], true)) {
            return ['app.'.$app.'.channel/lists', 'apps/'.$app.'/channel'];
        }
        if ($platform && $code === 'aigc_fitting') return ['app.aigc_fitting.config/dependencies', 'apps/aigc_fitting/dependencies'];
        return ['app.'.$app.'.config/detail', 'apps/'.$app.'/config'];
    }
}
