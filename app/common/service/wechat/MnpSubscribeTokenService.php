<?php

namespace app\common\service\wechat;

use app\common\model\TenantConfig;
use think\facade\Cache;
use think\facade\Db;

/**
 * Resolves mini-program identity and access_token uniformly across both
 * Open Platform authorized mode and manual AppID + AppSecret mode.
 */
final class MnpSubscribeTokenService
{
    private const STABLE_TOKEN_URL = 'https://api.weixin.qq.com/cgi-bin/stable_token';

    /** @var callable|null */
    private static $httpPostHook = null;

    public static function setHttpPostHook(?callable $hook): void
    {
        self::$httpPostHook = $hook;
    }

    /**
     * Reads tenant-scoped config safely even in CLI workers without an HTTP request.
     */
    public static function tenantConfigValue(int $tenantId, string $type, string $name, mixed $default = null): mixed
    {
        if ($tenantId <= 0) {
            return $default;
        }
        $value = TenantConfig::withoutGlobalScope()
            ->where(['tenant_id' => $tenantId, 'type' => $type, 'name' => $name])
            ->value('value');
        if ($value === null) {
            return $default;
        }
        $decoded = json_decode((string)$value, true);
        return json_last_error() === JSON_ERROR_NONE && is_array($decoded) ? $decoded : $value;
    }

    public static function setTenantConfigValue(int $tenantId, string $type, string $name, mixed $value): void
    {
        if ($tenantId <= 0) {
            throw new \InvalidArgumentException('无效租户ID');
        }
        $stored = is_array($value)
            ? json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : (string)$value;
        $now = time();
        $row = TenantConfig::withoutGlobalScope()
            ->where(['tenant_id' => $tenantId, 'type' => $type, 'name' => $name])
            ->findOrEmpty();
        if ($row->isEmpty()) {
            Db::name('tenant_config')->insert([
                'tenant_id' => $tenantId,
                'type' => $type,
                'name' => $name,
                'value' => $stored,
                'create_time' => $now,
                'update_time' => $now,
            ]);
            return;
        }
        TenantConfig::withoutGlobalScope()
            ->where('id', (int)$row['id'])
            ->update(['value' => $stored, 'update_time' => $now]);
    }

    /**
     * Resolves the effective mini-program mode & credentials for a tenant.
     */
    public static function resolveContext(int $tenantId): array
    {
        $authorized = \app\common\model\wechat\WechatAuthorizer::withoutGlobalScope()
            ->where([
                'tenant_id' => $tenantId,
                'authorizer_type' => 'miniprogram',
                'authorization_status' => 1,
            ])
            ->order('id desc')
            ->findOrEmpty();

        if (!$authorized->isEmpty()) {
            return [
                'mode' => 'authorized',
                'appid' => trim((string)$authorized['authorizer_appid']),
                'authorizer_id' => (int)$authorized['id'],
                'authorizer_name' => trim((string)($authorized['authorizer_name'] ?? '')),
                'secret' => '',
                'can_call_wechat_api' => true,
            ];
        }

        $appId = trim((string)self::tenantConfigValue($tenantId, 'mnp_setting', 'app_id', ''));
        $appSecret = trim((string)self::tenantConfigValue($tenantId, 'mnp_setting', 'app_secret', ''));
        if ($appId !== '' && $appSecret !== '') {
            return [
                'mode' => 'manual',
                'appid' => $appId,
                'authorizer_id' => 0,
                'authorizer_name' => trim((string)self::tenantConfigValue($tenantId, 'mnp_setting', 'name', '')),
                'secret' => $appSecret,
                'can_call_wechat_api' => true,
            ];
        }

        return [
            'mode' => 'unconfigured',
            'appid' => $appId,
            'authorizer_id' => 0,
            'authorizer_name' => '',
            'secret' => '',
            'can_call_wechat_api' => false,
        ];
    }

    public static function accessToken(int $tenantId, bool $forceRefresh = false): array
    {
        $ctx = self::resolveContext($tenantId);
        if (!$ctx['can_call_wechat_api'] || $ctx['appid'] === '') {
            throw new \RuntimeException('请先完成小程序授权绑定，或手动填写小程序 AppID 与 AppSecret');
        }

        if ($ctx['mode'] === 'authorized') {
            $token = OpenPlatformService::authorizerToken((int)$ctx['authorizer_id'], $forceRefresh);
            return $ctx + ['access_token' => $token];
        }

        $cacheKey = 'wechat.mnp.stable_token.' . $tenantId . '.' . md5($ctx['appid']);
        if (!$forceRefresh) {
            $cached = Cache::get($cacheKey);
            if (is_string($cached) && $cached !== '') {
                return $ctx + ['access_token' => $cached];
            }
        }

        $payload = [
            'grant_type' => 'client_credential',
            'appid' => $ctx['appid'],
            'secret' => $ctx['secret'],
            'force_refresh' => $forceRefresh,
        ];
        $res = self::postJson(self::STABLE_TOKEN_URL, $payload);
        $errcode = (int)($res['errcode'] ?? 0);
        if ($errcode !== 0 || empty($res['access_token'])) {
            throw new \RuntimeException(self::translateWechatError($errcode, (string)($res['errmsg'] ?? '获取小程序 access_token 失败'), 'manual'));
        }
        $token = (string)$res['access_token'];
        $ttl = max(60, (int)($res['expires_in'] ?? 7200) - 300);
        Cache::set($cacheKey, $token, $ttl);
        return $ctx + ['access_token' => $token];
    }

    public static function translateWechatError(int $errcode, string $errmsg, string $mode = ''): string
    {
        return match ($errcode) {
            40001, 42001 => '微信凭证已过期或无效，请稍后重试（' . $errcode . '）',
            40013 => '小程序 AppID 无效，请检查基本配置（40013）',
            40125 => '小程序 AppSecret 不正确，请检查基本配置（40125）',
            40164 => '当前服务器 IP 未加入小程序后台 IP 白名单，请在微信公众平台「开发管理 -> 开发设置 -> API IP白名单」中添加本服务器 IP（' . $errmsg . '）',
            43101 => '用户拒绝接收消息或一次性订阅额度已用完（43101）',
            47003 => '模板参数格式不合法（请检查字段长度、纯汉字短语或日期格式：' . $errmsg . '）',
            41030 => '跳转页面路径不存在于当前发布版本小程序中（41030）',
            200011 => '该账号已被封禁，无法操作订阅消息模板（200011）',
            200012 => '私有模板数量已达上限（25个），请先删除不用的微信模板后再添加（200012）',
            200013 => '模板已被封禁，无法选用（200013）',
            200014 => '模板编号与当前小程序服务类目不匹配，请先检查「小程序类目」或从「公共模板库」重新选择（200014）',
            200019 => '模板关键词列表（kidList）参数不合法，请重新选择 2~5 个字段（200019）',
            200020 => '当前小程序暂无可用服务类目，请先在「小程序类目」中配置类目后再一键获取（200020）',
            61007 => $mode === 'authorized'
                ? '当前开放平台授权未包含订阅消息接口权限（61007）。请在开放平台勾选消息/开发管理权限集并点击顶部「重新授权」，或改用手动填写模板 ID。'
                : '微信接口无调用权限（61007）：' . $errmsg,
            default => $errmsg !== '' ? ('微信接口错误（' . $errcode . '）：' . $errmsg) : ('微信接口调用失败（' . $errcode . '）'),
        };
    }

    private static function postJson(string $url, array $payload): array
    {
        if (self::$httpPostHook !== null) {
            return (array)(self::$httpPostHook)($url, $payload);
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json; charset=utf-8'],
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
        $raw = curl_exec($ch);
        $curlErr = curl_error($ch);
        curl_close($ch);
        if ($raw === false) {
            throw new \RuntimeException('请求微信接口失败：' . ($curlErr ?: '网络超时'));
        }
        $decoded = json_decode((string)$raw, true);
        if (!is_array($decoded)) {
            throw new \RuntimeException('微信接口返回格式异常');
        }
        return $decoded;
    }
}
