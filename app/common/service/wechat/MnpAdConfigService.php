<?php

namespace app\common\service\wechat;

use app\common\service\membership\MembershipService;
use app\common\service\PointUnitService;

/**
 * Manages tenant-scoped WeChat Mini Program Traffic Master (流量主) configuration
 * covering all 7 official ad formats, VIP ad-free switches, global slot pool,
 * interstitial policies, flexible rewarded video settings, and video pre-roll config.
 */
final class MnpAdConfigService
{
    public const CONFIG_TYPE = 'mnp_ad';
    public const CONFIG_NAME = 'settings';

    public const AD_TYPES = [
        'banner' => 'Banner广告',
        'custom' => '原生模板广告',
        'video' => '视频广告',
        'grid' => '格子广告',
        'rewarded_video' => '激励视频广告',
        'interstitial' => '插屏广告',
        'video_patch' => '视频前贴广告',
    ];

    public static function defaultConfig(): array
    {
        return [
            'enabled' => 0,
            'vip_ad_free' => 0,
            'vip_keep_rewarded' => 1,
            'slots' => [],
            'interstitial' => [
                'enabled' => 0,
                'slot_key' => '',
                'unit_id' => '',
                'pages' => ['home', 'creation', 'profile'],
                'delay_seconds' => 3,
                'daily_limit' => 3,
                'cooldown_minutes' => 15,
                'new_user_protect_hours' => 0,
            ],
            'rewarded_video' => [
                'enabled' => 0,
                'slot_key' => '',
                'unit_id' => '',
                'grant_points_enabled' => 1,
                'allow_widget_override' => 1,
                'reward_points' => 5.00,
                'daily_limit' => 5,
                'cooldown_seconds' => 60,
                'min_watch_seconds' => 15,
                'tip_text' => '完整观看激励视频即可获得算力奖励',
            ],
            'video_patch' => [
                'enabled' => 0,
                'slot_key' => '',
                'unit_id' => '',
                'apply_decorate_video' => 1,
                'apply_work_player' => 1,
            ],
        ];
    }

    public static function getConfig(int $tenantId): array
    {
        $saved = MnpSubscribeTokenService::tenantConfigValue($tenantId, self::CONFIG_TYPE, self::CONFIG_NAME, []);
        return self::normalize(is_array($saved) ? $saved : []);
    }

    public static function saveConfig(int $tenantId, array $input): array
    {
        $normalized = self::normalize($input);
        MnpSubscribeTokenService::setTenantConfigValue($tenantId, self::CONFIG_TYPE, self::CONFIG_NAME, $normalized);
        return $normalized;
    }

    public static function normalize(array $input): array
    {
        $defaults = self::defaultConfig();

        $slots = [];
        $seenKeys = [];
        foreach ((array)($input['slots'] ?? []) as $index => $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $adType = trim((string)($raw['ad_type'] ?? 'banner'));
            if (!array_key_exists($adType, self::AD_TYPES)) {
                continue;
            }
            $key = trim((string)($raw['key'] ?? ''));
            if ($key === '') {
                $key = 'slot_' . $adType . '_' . ($index + 1);
            }
            $key = preg_replace('/[^a-zA-Z0-9_\-]/', '_', $key) ?: ('slot_' . ($index + 1));
            if (isset($seenKeys[$key])) {
                $key .= '_' . ($index + 1);
            }
            $seenKeys[$key] = true;

            $intervals = (int)($raw['ad_intervals'] ?? 0);
            if ($intervals > 0 && $intervals < 30) {
                $intervals = 30;
            }
            $gridCount = (int)($raw['grid_count'] ?? 5);
            if (!in_array($gridCount, [5, 8], true)) {
                $gridCount = 5;
            }
            $theme = (string)($raw['ad_theme'] ?? 'auto');
            if (!in_array($theme, ['auto', 'white', 'black'], true)) {
                $theme = 'auto';
            }

            $slots[] = [
                'key' => substr($key, 0, 64),
                'name' => mb_substr(trim((string)($raw['name'] ?? self::AD_TYPES[$adType])), 0, 60, 'UTF-8'),
                'ad_type' => $adType,
                'unit_id' => trim((string)($raw['unit_id'] ?? '')),
                'enabled' => isset($raw['enabled']) ? ((int)$raw['enabled'] ? 1 : 0) : 1,
                'ad_theme' => $theme,
                'ad_intervals' => min(3600, max(0, $intervals)),
                'grid_count' => $gridCount,
                'grid_opacity' => round(min(1.0, max(0.1, (float)($raw['grid_opacity'] ?? 0.8))), 2),
                'remark' => mb_substr(trim((string)($raw['remark'] ?? '')), 0, 120, 'UTF-8'),
            ];
        }

        $inter = is_array($input['interstitial'] ?? null) ? $input['interstitial'] : [];
        $interPages = array_values(array_unique(array_filter(
            array_map('strval', (array)($inter['pages'] ?? $defaults['interstitial']['pages'])),
            static fn($p) => in_array($p, ['home', 'creation', 'profile', 'results', 'tools'], true)
        )));

        $reward = is_array($input['rewarded_video'] ?? null) ? $input['rewarded_video'] : [];
        $patch = is_array($input['video_patch'] ?? null) ? $input['video_patch'] : [];

        return [
            'enabled' => (int)($input['enabled'] ?? $defaults['enabled']) ? 1 : 0,
            'vip_ad_free' => (int)($input['vip_ad_free'] ?? $defaults['vip_ad_free']) ? 1 : 0,
            'vip_keep_rewarded' => (int)($input['vip_keep_rewarded'] ?? $defaults['vip_keep_rewarded']) ? 1 : 0,
            'slots' => $slots,
            'interstitial' => [
                'enabled' => (int)($inter['enabled'] ?? $defaults['interstitial']['enabled']) ? 1 : 0,
                'slot_key' => trim((string)($inter['slot_key'] ?? '')),
                'unit_id' => trim((string)($inter['unit_id'] ?? '')),
                'pages' => $interPages,
                'delay_seconds' => max(0, min(60, (int)($inter['delay_seconds'] ?? $defaults['interstitial']['delay_seconds']))),
                'daily_limit' => max(0, min(50, (int)($inter['daily_limit'] ?? $defaults['interstitial']['daily_limit']))),
                'cooldown_minutes' => max(0, min(1440, (int)($inter['cooldown_minutes'] ?? $defaults['interstitial']['cooldown_minutes']))),
                'new_user_protect_hours' => max(0, min(720, (int)($inter['new_user_protect_hours'] ?? $defaults['interstitial']['new_user_protect_hours']))),
            ],
            'rewarded_video' => [
                'enabled' => (int)($reward['enabled'] ?? $defaults['rewarded_video']['enabled']) ? 1 : 0,
                'slot_key' => trim((string)($reward['slot_key'] ?? '')),
                'unit_id' => trim((string)($reward['unit_id'] ?? '')),
                'grant_points_enabled' => (int)($reward['grant_points_enabled'] ?? $defaults['rewarded_video']['grant_points_enabled']) ? 1 : 0,
                'allow_widget_override' => (int)($reward['allow_widget_override'] ?? $defaults['rewarded_video']['allow_widget_override']) ? 1 : 0,
                'reward_points' => round(max(0.0, min(100000.0, (float)($reward['reward_points'] ?? $defaults['rewarded_video']['reward_points']))), 2),
                'daily_limit' => max(0, min(100, (int)($reward['daily_limit'] ?? $defaults['rewarded_video']['daily_limit']))),
                'cooldown_seconds' => max(0, min(86400, (int)($reward['cooldown_seconds'] ?? $defaults['rewarded_video']['cooldown_seconds']))),
                'min_watch_seconds' => max(0, min(120, (int)($reward['min_watch_seconds'] ?? $defaults['rewarded_video']['min_watch_seconds']))),
                'tip_text' => mb_substr(trim((string)($reward['tip_text'] ?? $defaults['rewarded_video']['tip_text'])), 0, 120, 'UTF-8'),
            ],
            'video_patch' => [
                'enabled' => (int)($patch['enabled'] ?? $defaults['video_patch']['enabled']) ? 1 : 0,
                'slot_key' => trim((string)($patch['slot_key'] ?? '')),
                'unit_id' => trim((string)($patch['unit_id'] ?? '')),
                'apply_decorate_video' => (int)($patch['apply_decorate_video'] ?? $defaults['video_patch']['apply_decorate_video']) ? 1 : 0,
                'apply_work_player' => (int)($patch['apply_work_player'] ?? $defaults['video_patch']['apply_work_player']) ? 1 : 0,
            ],
        ];
    }

    public static function resolveUnitId(array $config, string $slotKey, string $fallbackUnitId = ''): string
    {
        if ($slotKey !== '') {
            foreach ((array)($config['slots'] ?? []) as $slot) {
                if ((string)($slot['key'] ?? '') === $slotKey) {
                    if (!(int)($slot['enabled'] ?? 0)) {
                        return '';
                    }
                    return trim((string)($slot['unit_id'] ?? ''));
                }
            }
        }
        return trim($fallbackUnitId);
    }

    public static function publicConfigForMiniapp(int $tenantId, int $userId = 0): array
    {
        $cfg = self::getConfig($tenantId);
        $slotsMap = [];
        foreach ($cfg['slots'] as $slot) {
            if (!(int)$slot['enabled'] || trim((string)$slot['unit_id']) === '') {
                continue;
            }
            $slotsMap[(string)$slot['key']] = [
                'key' => (string)$slot['key'],
                'name' => (string)$slot['name'],
                'ad_type' => (string)$slot['ad_type'],
                'unit_id' => (string)$slot['unit_id'],
                'ad_theme' => (string)$slot['ad_theme'],
                'ad_intervals' => (int)$slot['ad_intervals'],
                'grid_count' => (int)$slot['grid_count'],
                'grid_opacity' => (float)$slot['grid_opacity'],
            ];
        }

        $isVip = false;
        if ($userId > 0) {
            try {
                $status = MembershipService::status($tenantId, $userId);
                $isVip = !empty($status['is_member']) && empty($status['is_free']);
            } catch (\Throwable) {
                $isVip = false;
            }
        }

        $interUnitId = self::resolveUnitId($cfg, (string)$cfg['interstitial']['slot_key'], (string)$cfg['interstitial']['unit_id']);
        $rewardUnitId = self::resolveUnitId($cfg, (string)$cfg['rewarded_video']['slot_key'], (string)$cfg['rewarded_video']['unit_id']);
        $patchUnitId = self::resolveUnitId($cfg, (string)$cfg['video_patch']['slot_key'], (string)$cfg['video_patch']['unit_id']);

        return [
            'enabled' => (int)$cfg['enabled'],
            'vip_ad_free' => (int)$cfg['vip_ad_free'],
            'vip_keep_rewarded' => (int)$cfg['vip_keep_rewarded'],
            'is_vip' => $isVip ? 1 : 0,
            'point_unit' => PointUnitService::unit(),
            'slots_map' => $slotsMap,
            'interstitial' => [
                'enabled' => ($cfg['enabled'] && $cfg['interstitial']['enabled'] && $interUnitId !== '') ? 1 : 0,
                'unit_id' => $interUnitId,
                'pages' => $cfg['interstitial']['pages'],
                'delay_seconds' => $cfg['interstitial']['delay_seconds'],
                'daily_limit' => $cfg['interstitial']['daily_limit'],
                'cooldown_minutes' => $cfg['interstitial']['cooldown_minutes'],
                'new_user_protect_hours' => $cfg['interstitial']['new_user_protect_hours'],
            ],
            'rewarded_video' => [
                'enabled' => ($cfg['enabled'] && $cfg['rewarded_video']['enabled'] && $rewardUnitId !== '') ? 1 : 0,
                'unit_id' => $rewardUnitId,
                'grant_points_enabled' => (int)$cfg['rewarded_video']['grant_points_enabled'],
                'allow_widget_override' => (int)$cfg['rewarded_video']['allow_widget_override'],
                'reward_points' => (float)$cfg['rewarded_video']['reward_points'],
                'daily_limit' => (int)$cfg['rewarded_video']['daily_limit'],
                'cooldown_seconds' => (int)$cfg['rewarded_video']['cooldown_seconds'],
                'min_watch_seconds' => (int)$cfg['rewarded_video']['min_watch_seconds'],
                'tip_text' => (string)$cfg['rewarded_video']['tip_text'],
            ],
            'video_patch' => [
                'enabled' => ($cfg['enabled'] && $cfg['video_patch']['enabled'] && $patchUnitId !== '') ? 1 : 0,
                'unit_id' => $patchUnitId,
                'apply_decorate_video' => (int)$cfg['video_patch']['apply_decorate_video'],
                'apply_work_player' => (int)$cfg['video_patch']['apply_work_player'],
            ],
        ];
    }
}
