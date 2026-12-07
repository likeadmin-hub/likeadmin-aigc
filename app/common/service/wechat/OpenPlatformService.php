<?php

namespace app\common\service\wechat;

use app\common\model\wechat\WechatApiLog;
use app\common\model\wechat\WechatArtifact;
use app\common\model\wechat\WechatAuthorizer;
use app\common\model\wechat\WechatMnpReview;
use app\common\model\wechat\WechatMnpVersion;
use app\common\model\wechat\WechatOpenPlatform;
use app\common\model\wechat\WechatTemplate;
use app\common\model\wechat\WechatTemplateDraft;
use app\common\model\wechat\WechatCredential;
use app\common\service\FileService;
use app\common\service\SubmitLockService;
use app\common\service\ConfigService;
use think\facade\Cache;
use WpOrg\Requests\Requests;

/** Open-platform facade. Legacy direct WeChat services are not touched. */
class OpenPlatformService
{
    private const API = 'https://api.weixin.qq.com/';
    private const AUTH_STATE_TTL = 600;
    private const AUTH_STATE_COOKIE = 'wechat_open_platform_auth_state';
    private const AUTH_RETURN_ORIGIN_COOKIE = 'wechat_open_platform_return_origin';
    private const SECRET_FIELDS = ['app_secret', 'token', 'encoding_aes_key', 'developer_secret', 'upload_private_key', 'upload_certificate', 'upload_private_pem'];
    private const CONFIG_MASK_FIELDS = ['app_secret', 'token', 'encoding_aes_key', 'developer_secret', 'upload_private_key', 'upload_certificate', 'upload_private_pem', 'component_verify_ticket', 'component_access_token'];

    private static function rawConfig(): array { return WechatOpenPlatform::withoutGlobalScope()->findOrEmpty(1)->toArray(); }
    /**
     * Execute a write operation once for an Idempotency-Key.
     * Only the operation result is cached; credentials and provider tokens are never stored here.
     */
    public static function runIdempotent(string $operation, string $key, int $tenantId, callable $callback)
    {
        $key = trim($key);
        if ($key === '') return $callback();
        $cacheKey = 'wechat.idempotency.' . sha1($operation . '|' . $tenantId . '|' . $key);
        $cached = Cache::get($cacheKey);
        if (is_array($cached) && array_key_exists('result', $cached)) return $cached['result'];
        $lock = SubmitLockService::acquire('wechat.idempotency.lock.' . $operation . '.' . sha1($key), $tenantId, 0, true);
        try {
            $cached = Cache::get($cacheKey);
            if (is_array($cached) && array_key_exists('result', $cached)) return $cached['result'];
            $result = $callback();
            if (is_array($result) || is_bool($result) || is_int($result) || is_string($result) || $result === null) {
                Cache::set($cacheKey, ['result' => $result, 'stored_at' => time()], 86400);
            }
            return $result;
        } finally {
            SubmitLockService::release($lock);
        }
    }
    public static function config(): array
    {
        // Keep the raw record until readiness has been determined. Credentials
        // returned to the console are masked below, and masked values are
        // intentionally rejected by credentialValue().
        $raw = self::rawConfig();
        $row = $raw;
        $row['draft_miniprogram_configured'] = self::draftMiniprogramConfigured($raw);
        foreach (self::CONFIG_MASK_FIELDS as $key) {
            if (array_key_exists($key, $row)) {
                $row[$key] = WechatCredentialService::mask(self::credentialValue($row[$key]));
            }
        }
        // WeChat uses two different callbacks: the component callback is fixed,
        // while authorizer messages must contain the literal $APPID$ segment.
        $urls = self::callbackUrls(self::rawConfig());
        $row['callback_url_display'] = $urls['authorization'];
        $row['message_callback_url_display'] = $urls['message'];
        $row['authorization_domain_display'] = (string)(parse_url($urls['authorization'], PHP_URL_HOST) ?: '');
        return $row;
    }

    /**
     * Expose only whether the platform configuration is ready for authorization.
     * No credential values are returned to tenant clients.
     */
    public static function configStatus(): array
    {
        $config = self::rawConfig();
        $labels = [
            'app_id' => 'AppID',
            'app_secret' => 'AppSecret',
            'token' => '消息校验 Token',
            'encoding_aes_key' => '消息加密 Key',
        ];
        $missing = [];
        foreach ($labels as $field => $label) {
            $value = self::credentialValue($config[$field] ?? '');
            if (trim($value) === '') {
                $missing[] = $label;
            }
        }
        return ['configured' => $missing === [], 'missing' => $missing];
    }

    public static function saveConfig(array $data): array
    {
        $old = self::rawConfig();
        $hasCallbackInput = array_key_exists('callback_url', $data);
        $callbackInput = array_key_exists('callback_url', $data)
            ? trim((string)$data['callback_url'])
            : '';
        // The platform administrator saves this form on the platform host.
        // Persist that host once so tenant-domain requests never become the
        // WeChat redirect_uri fallback later.
        if ($callbackInput === '') {
            $callbackInput = self::defaultCallbackUrl('/wechat/open-platform/callback');
        }
        if ($hasCallbackInput && $callbackInput !== '' && self::normalizeCallbackUrl($callbackInput) === null) {
            throw new \InvalidArgumentException('授权事件接收 URL 必须是 HTTPS 地址，且不能包含查询参数或非标准端口');
        }
        $normalizedCallback = self::normalizeCallbackUrl($callbackInput);
        $developerAppId = trim((string)($data['developer_app_id'] ?? ($old['developer_app_id'] ?? '')));
        if ($developerAppId !== '' && !preg_match('/^wx[a-zA-Z0-9]{16,}$/', $developerAppId)) {
            throw new \InvalidArgumentException('草稿小程序 AppID 格式无效');
        }
        if (array_key_exists('upload_private_key', $data) && trim((string)$data['upload_private_key']) !== '' && !str_contains((string)$data['upload_private_key'], '*')) {
            $privateKey = trim((string)$data['upload_private_key']);
            if (strlen($privateKey) > 20000 || !str_contains($privateKey, 'PRIVATE KEY') || !openssl_pkey_get_private($privateKey)) {
                throw new \InvalidArgumentException('草稿小程序代码上传密钥格式无效');
            }
        }
        $payload = ['app_id' => trim((string)($data['app_id'] ?? ($old['app_id'] ?? ''))), 'callback_url' => $normalizedCallback ?: '', 'developer_app_id' => $developerAppId, 'status' => (int)($data['status'] ?? ($old['status'] ?? 1)), 'update_time' => time()];
        foreach (self::SECRET_FIELDS as $key) if (array_key_exists($key, $data) && trim((string)$data[$key]) !== '' && !str_contains((string)$data[$key], '*')) $payload[$key] = WechatCredentialService::encrypt((string)$data[$key]);
        $row = WechatOpenPlatform::withoutGlobalScope()->findOrEmpty(1);
        if ($row->isEmpty()) { $payload['id'] = 1; $payload['create_time'] = time(); WechatOpenPlatform::withoutGlobalScope()->insert($payload); } else $row->save($payload);
        return self::config();
    }

    public static function startTicket(): array
    {
        $config = self::rawConfig(); self::requireConfig($config, ['app_id', 'app_secret', 'token', 'encoding_aes_key']);
        return self::request('cgi-bin/component/api_start_push_ticket', ['component_appid' => $config['app_id'], 'component_secret' => self::credentialValue($config['app_secret'] ?? '')], 'ticket.start');
    }

    /** Temporary safe diagnostics for startTicket failures; never exposes the secret itself. */
    public static function credentialDiagnostics(): array
    {
        $config = self::rawConfig();
        $secret = self::credentialValue($config['app_secret'] ?? '');
        return [
            'app_id' => (string)($config['app_id'] ?? ''),
            'app_secret_present' => $secret !== '',
            'app_secret_len' => strlen($secret),
            'app_secret_sha256' => hash('sha256', $secret),
            'app_secret_suffix' => $secret === '' ? '' : substr($secret, -4),
        ];
    }

    public static function componentAccessToken(bool $force = false): string
    {
        $lock = SubmitLockService::acquire('wechat.token.component', 0, 0, true);
        try {
            $config = self::rawConfig(); self::requireConfig($config, ['app_id', 'app_secret']); $now = time();
            $cached = self::credentialValue($config['component_access_token'] ?? '');
            if (!$force && $cached !== '' && (int)($config['component_token_expire_time'] ?? 0) > $now + 60) return $cached;
            $ticket = self::credentialValue($config['component_verify_ticket'] ?? ''); if ($ticket === '') throw new \RuntimeException('尚未收到 component_verify_ticket，请先启动 Ticket 推送');
            $result = self::request('cgi-bin/component/api_component_token', ['component_appid' => $config['app_id'], 'component_appsecret' => self::credentialValue($config['app_secret'] ?? ''), 'component_verify_ticket' => $ticket], 'token.component');
            $token = (string)$result['component_access_token']; $ttl = max(60, (int)($result['expires_in'] ?? 7200) - 300);
            WechatOpenPlatform::withoutGlobalScope()->where('id', 1)->update(['component_access_token' => WechatCredentialService::encrypt($token), 'component_token_expire_time' => $now + $ttl, 'update_time' => $now]); Cache::set('wechat.open_platform.component_token', $token, $ttl); return $token;
        } finally { SubmitLockService::release($lock); }
    }

    public static function preAuthCode(): string
    {
        $config = self::rawConfig(); $result = self::request('cgi-bin/component/api_create_preauthcode', ['component_appid' => $config['app_id']], 'auth.preauth', ['component_access_token' => self::componentAccessToken()]); return (string)$result['pre_auth_code'];
    }

    public static function authUrl(?int $tenantId = null, ?string $authorizerType = null): array
    {
        if ($authorizerType !== 'official') (new \app\common\service\license\MiniprogramAccessService())->assertEnabled();
        $status = self::configStatus();
        if (!$status['configured']) {
            throw new \RuntimeException('请先完善开放平台配置：缺少 ' . implode('、', $status['missing']));
        }
        $config = self::rawConfig(); self::requireConfig($config, ['app_id', 'app_secret']);
        $authorizerType = in_array($authorizerType, ['official', 'miniprogram'], true) ? $authorizerType : null;
        $context = ['tenant_id' => max(0, (int)$tenantId), 'authorizer_type' => $authorizerType, 'return_origin' => self::currentRequestOrigin(), 'created_at' => time()];
        // WeChat's component-login callback only guarantees auth_code and
        // expires_in.  Preserve the tenant context in a short-lived signed
        // state as well as cache, so an OPC callback can recover after a
        // browser/node cache boundary without trusting client-supplied data.
        $state = self::signedAuthState($context, $config);
        Cache::set('wechat.open_platform.auth_state.' . $state, $context, self::AUTH_STATE_TTL);
        // The WeChat console validates the browser's authorization-entry host,
        // not only redirect_uri.  A tenant browser must therefore first load a
        // page on the configured platform host before that page enters WeChat.
        return ['url' => self::authorizationLaunchUrl($state, $config), 'state' => $state, 'authorizer_type' => $authorizerType];
    }

    public static function authorizationLaunchUrl(string $state, array $config = []): string
    {
        $state = trim($state);
        if (!self::isAuthStateFormat($state)) {
            throw new \InvalidArgumentException('授权状态无效');
        }
        $callback = self::callbackUrls($config ?: self::rawConfig())['authorization'];
        return self::originFromUrl($callback) . '/wechat/open-platform/authorize?state=' . rawurlencode($state);
    }

    /**
     * Render a same-origin relay page instead of issuing an HTTP redirect.
     * A server redirect preserves the tenant Referer in some browsers, while
     * this document makes the configured platform host the actual entry page.
     */
    public static function authorizationLaunchPage(string $state): string
    {
        $auth = self::authState($state);
        if (($auth['authorizer_type'] ?? '') !== 'official') (new \app\common\service\license\MiniprogramAccessService())->assertEnabled();
        $config = self::rawConfig();
        self::requireConfig($config, ['app_id']);
        $callback = self::callbackUrls($config)['authorization'];
        $query = [
            'component_appid' => $config['app_id'],
            'pre_auth_code' => self::preAuthCode(),
            'redirect_uri' => $callback,
            'state' => trim($state),
        ];
        $authorizerType = (string)($auth['authorizer_type'] ?? '');
        if (in_array($authorizerType, ['official', 'miniprogram'], true)) {
            $query['auth_type'] = $authorizerType === 'official' ? 1 : 2;
        }
        $wechatUrl = 'https://mp.weixin.qq.com/cgi-bin/componentloginpage?' . http_build_query($query);
        $encodedUrl = json_encode($wechatUrl, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        return '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><meta name="referrer" content="origin"><title>正在跳转微信授权</title></head><body><script>window.location.replace(' . $encodedUrl . ');</script></body></html>';
    }
    public static function authState(string $state): array
    {
        $state = trim($state);
        $value = Cache::get('wechat.open_platform.auth_state.' . $state);
        if (is_array($value) && time() - (int)($value['created_at'] ?? 0) <= self::AUTH_STATE_TTL) return $value;
        $signedContext = self::signedAuthStateContext($state);
        if ($signedContext !== null) return $signedContext;
        throw new \RuntimeException('授权状态已失效');
    }

    public static function consumeAuthState(string $state): array
    {
        $value = self::authState($state);
        Cache::delete('wechat.open_platform.auth_state.' . trim($state));
        return $value;
    }

    public static function clearAuthState(string $state): void
    {
        if (trim($state) !== '') Cache::delete('wechat.open_platform.auth_state.' . trim($state));
    }

    public static function authStateCookieName(): string
    {
        return self::AUTH_STATE_COOKIE;
    }

    public static function authStateCookieOptions(int $expire = self::AUTH_STATE_TTL): array
    {
        return ['expire' => $expire, 'path' => '/wechat/open-platform/', 'secure' => true, 'httponly' => true, 'samesite' => 'lax'];
    }

    public static function authReturnOriginCookieName(): string
    {
        return self::AUTH_RETURN_ORIGIN_COOKIE;
    }

    public static function authReturnOriginCookieValue(string $origin): string
    {
        $origin = self::normalizeReturnOrigin($origin);
        if ($origin === '') return '';
        $encoded = rtrim(strtr(base64_encode($origin), '+/', '-_'), '=');
        return $encoded . '.' . self::authReturnOriginSignature($encoded, self::rawConfig());
    }

    public static function authReturnOriginFromCookie(string $value): string
    {
        $value = trim($value);
        if ($value === '' || !preg_match('/^([A-Za-z0-9_-]{1,512})\.([a-f0-9]{32})$/', $value, $matches)) return '';
        if (!hash_equals(self::authReturnOriginSignature($matches[1], self::rawConfig()), $matches[2])) return '';
        $raw = base64_decode(strtr($matches[1], '-_', '+/'), true);
        return $raw === false ? '' : self::normalizeReturnOrigin($raw);
    }

    private static function currentRequestOrigin(): string
    {
        try {
            return self::normalizeReturnOrigin('https://' . (string)request()->host());
        } catch (\Throwable $ignored) {
            return '';
        }
    }

    public static function normalizeReturnOrigin(string $origin): string
    {
        $parts = parse_url(trim($origin));
        if (!is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'https' || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) return '';
        $host = strtolower((string)$parts['host']);
        if (!preg_match('/^(?:[a-z0-9](?:[a-z0-9.-]{0,251}[a-z0-9])?|\[[0-9a-f:]+\])$/i', $host)) return '';
        return 'https://' . $host . (isset($parts['port']) && (int)$parts['port'] !== 443 ? ':' . (int)$parts['port'] : '');
    }

    private static function signedAuthState(array $context, array $config): string
    {
        $nonce = bin2hex(random_bytes(16));
        $tenantId = max(0, (int)($context['tenant_id'] ?? 0));
        $type = match ((string)($context['authorizer_type'] ?? '')) {
            'official' => 'o',
            'miniprogram' => 'm',
            default => 'n',
        };
        $createdAt = (int)($context['created_at'] ?? time());
        $payload = implode('.', [$nonce, $tenantId, $type, $createdAt]);
        return $payload . '.' . self::authStateSignature($payload, $config);
    }

    private static function signedAuthStateContext(string $state, array $config = []): ?array
    {
        if (!preg_match('/^([a-f0-9]{32})\.(0|[1-9][0-9]{0,9})\.([omn])\.([1-9][0-9]{9})\.([a-f0-9]{32})$/', $state, $matches)) return null;
        $createdAt = (int)$matches[4];
        if ($createdAt > time() + 60 || time() - $createdAt > self::AUTH_STATE_TTL) return null;
        $payload = implode('.', array_slice($matches, 1, 4));
        $config = $config ?: self::rawConfig();
        if (!hash_equals(self::authStateSignature($payload, $config), $matches[5])) return null;
        return [
            'tenant_id' => (int)$matches[2],
            'authorizer_type' => ['o' => 'official', 'm' => 'miniprogram'][$matches[3]] ?? null,
            'created_at' => $createdAt,
        ];
    }

    private static function authStateSignature(string $payload, array $config): string
    {
        $secret = self::credentialValue($config['app_secret'] ?? '');
        if ($secret === '') throw new \RuntimeException('开放平台 AppSecret 不完整');
        return substr(hash_hmac('sha256', 'wechat.open_platform.auth_state.v1|' . $payload, $secret), 0, 32);
    }

    private static function authReturnOriginSignature(string $payload, array $config): string
    {
        $secret = self::credentialValue($config['app_secret'] ?? '');
        if ($secret === '') throw new \RuntimeException('开放平台 AppSecret 不完整');
        return substr(hash_hmac('sha256', 'wechat.open_platform.return_origin.v1|' . $payload, $secret), 0, 32);
    }

    private static function isAuthStateFormat(string $state): bool
    {
        return preg_match('/^[a-f0-9]{32}$/', $state) === 1
            || preg_match('/^[a-f0-9]{32}\.(0|[1-9][0-9]{0,9})\.[omn]\.[1-9][0-9]{9}\.[a-f0-9]{32}$/', $state) === 1;
    }
    public static function saveVerifyTicket(string $ticket): void { if ($ticket === '') throw new \InvalidArgumentException('Ticket 为空'); WechatOpenPlatform::withoutGlobalScope()->where('id', 1)->update(['component_verify_ticket' => WechatCredentialService::encrypt($ticket), 'ticket_expire_time' => time() + 7200, 'update_time' => time()]); Cache::set('wechat.open_platform.verify_ticket', $ticket, 7200); }

    public static function queryAuthorization(string $authorizationCode): array
    {
        if ($authorizationCode === '') throw new \InvalidArgumentException('授权码不能为空'); $config = self::rawConfig(); $result = self::request('cgi-bin/component/api_query_auth', ['component_appid' => $config['app_id'], 'authorization_code' => $authorizationCode], 'auth.query', ['component_access_token' => self::componentAccessToken()]); $info = (array)($result['authorization_info'] ?? []); if (empty($info['authorizer_appid'])) throw new \RuntimeException('微信未返回授权账号'); return $info;
    }

    /** Reply to WeChat's whole-network access test through the authorizer API. */
    public static function sendAuthorizerCustomText(string $accessToken, string $toUser, string $content): array
    {
        if ($accessToken === '' || $toUser === '') throw new \InvalidArgumentException('全网检测消息参数不完整');
        return self::request('cgi-bin/message/custom/send', [
            'touser' => $toUser,
            'msgtype' => 'text',
            'text' => ['content' => $content],
        ], 'callback.test.custom', ['access_token' => $accessToken]);
    }
    /**
     * Query the authorizer profile after authorization. The profile is the
     * reliable source for distinguishing a mini program from an official
     * account; authorization scope values alone are not sufficient.
     */
    public static function authorizerProfileByAppid(string $appid): array
    {
        $appid = trim($appid);
        if ($appid === '') throw new \InvalidArgumentException('授权账号 AppID 不能为空');
        $config = self::rawConfig();
        $result = self::request(
            'cgi-bin/component/api_get_authorizer_info',
            ['component_appid' => $config['app_id'], 'authorizer_appid' => $appid],
            'auth.info.callback',
            ['component_access_token' => self::componentAccessToken()]
        );
        return (array)($result['authorizer_info'] ?? []);
    }
    public static function markUnauthorized(string $appid): void { if ($appid !== '') WechatAuthorizer::withoutGlobalScope()->where('authorizer_appid', $appid)->update(['authorization_status' => 0, 'unbind_time' => time(), 'update_time' => time()]); }

    public static function authorizerToken(int $id, bool $force = false): string
    {
        $lock = SubmitLockService::acquire('wechat.token.authorizer.' . $id, 0, 0, true);
        try {
            $row = WechatAuthorizer::withoutGlobalScope()->findOrEmpty($id); if ($row->isEmpty() || (int)$row['authorization_status'] !== 1) throw new \RuntimeException('授权账号不存在或已失效'); $now = time();
            $cached = self::credentialValue($row['access_token_ciphertext'] ?? '');
            if (!$force && (int)$row['access_token_expire_time'] > $now + 60 && $cached !== '') return $cached;
            $refresh = self::credentialValue($row['authorizer_refresh_token_ciphertext'] ?? ''); if ($refresh === '') throw new \RuntimeException('授权账号缺少刷新令牌'); $config = self::rawConfig();
            $result = self::request('cgi-bin/component/api_authorizer_token', ['component_appid' => $config['app_id'], 'authorizer_appid' => $row['authorizer_appid'], 'authorizer_refresh_token' => $refresh], 'token.authorizer', ['component_access_token' => self::componentAccessToken()]); $token = (string)$result['authorizer_access_token']; $ttl = max(60, (int)($result['expires_in'] ?? 7200) - 300);
            $row->save(['access_token_ciphertext' => WechatCredentialService::encrypt($token), 'access_token_expire_time' => $now + $ttl, 'update_time' => $now]); return $token;
        } finally { SubmitLockService::release($lock); }
    }

    /**
     * Whether this request belongs to a mini-program authorized through the
     * open platform.  Login must use the component APIs in this mode; sending
     * its login code to a directly configured mini-program causes 40029.
     */
    public static function hasAuthorizedMiniprogram(int $tenantId): bool
    {
        if ($tenantId <= 0) return false;
        return !WechatAuthorizer::withoutGlobalScope()->where([
            'tenant_id' => $tenantId,
            'authorizer_type' => 'miniprogram',
            'authorization_status' => 1,
        ])->findOrEmpty()->isEmpty();
    }

    public static function hasAuthorizedOfficialAccount(int $tenantId): bool
    {
        if ($tenantId <= 0) return false;
        return !WechatAuthorizer::withoutGlobalScope()->where([
            'tenant_id' => $tenantId,
            'authorizer_type' => 'official',
            'authorization_status' => 1,
        ])->findOrEmpty()->isEmpty();
    }

    private static function officialAuthorizer(int $tenantId): WechatAuthorizer
    {
        $authorizer = WechatAuthorizer::withoutGlobalScope()->where([
            'tenant_id' => $tenantId,
            'authorizer_type' => 'official',
            'authorization_status' => 1,
        ])->findOrEmpty();
        if ($authorizer->isEmpty()) throw new \RuntimeException('当前租户未授权公众号');
        return $authorizer;
    }

    public static function authorizedOfficialCodeUrl(int $tenantId, string $redirectUrl): string
    {
        $result = (new OfficialAccountOAuthRelayService())->start($tenantId, $redirectUrl, (string)request()->domain());
        \think\facade\Cookie::set(OfficialAccountOAuthRelayService::BROWSER_COOKIE, $result['browser_nonce'], OfficialAccountOAuthRelayService::cookieOptions());
        return $result['url'];
    }

    public static function authorizedOfficialOAuthIdentity(int $tenantId): array
    {
        $authorizer = self::officialAuthorizer($tenantId);
        $config = self::rawConfig();
        self::requireConfig($config, ['app_id', 'callback_url']);
        return [
            'authorizer_appid' => (string)$authorizer['authorizer_appid'],
            'component_appid' => (string)$config['app_id'],
            'platform_origin' => self::originFromUrl(self::callbackUrls($config)['authorization']),
        ];
    }

    public static function authorizedOfficialUserByCode(int $tenantId, string $code): array
    {
        $user = (new OfficialAccountOAuthRelayService())->consume($tenantId, $code, (string)request()->cookie(OfficialAccountOAuthRelayService::BROWSER_COOKIE, ''));
        \think\facade\Cookie::delete(OfficialAccountOAuthRelayService::BROWSER_COOKIE, OfficialAccountOAuthRelayService::cookieOptions());
        return $user;
    }

    /** Only the validated platform callback exchanges a provider code. */
    public static function exchangeAuthorizedOfficialUserByCode(int $tenantId, string $code): array
    {
        $authorizer = self::officialAuthorizer($tenantId);
        $config = self::rawConfig();
        self::requireConfig($config, ['app_id']);
        if (trim($code) === '') throw new \InvalidArgumentException('公众号登录 code 不能为空');
        $session = self::officialOauthGet('sns/oauth2/component/access_token', [
            'appid' => (string)$authorizer['authorizer_appid'],
            'code' => $code,
            'grant_type' => 'authorization_code',
            'component_appid' => (string)$config['app_id'],
            'component_access_token' => self::componentAccessToken(),
        ]);
        if (empty($session['access_token']) || empty($session['openid'])) {
            throw new \RuntimeException('公众号登录凭证获取失败');
        }
        $user = self::officialOauthGet('sns/userinfo', [
            'access_token' => $session['access_token'],
            'openid' => $session['openid'],
            'lang' => 'zh_CN',
        ]);
        if (empty($user['openid']) || $user['openid'] !== $session['openid']) {
            throw new \RuntimeException('公众号用户信息获取失败');
        }
        return $user;
    }

    private static function officialOauthGet(string $path, array $query): array
    {
        // OAuth access tokens and one-time codes must never enter API audit logs.
        $url = self::API . $path . '?' . http_build_query($query);
        $response = Requests::get($url, [], ['timeout' => 15]);
        $data = json_decode((string)$response->body, true);
        if (!is_array($data)) throw new \RuntimeException('公众号授权响应格式错误');
        if (!empty($data['errcode'])) {
            throw new \RuntimeException('公众号授权失败：' . (string)($data['errmsg'] ?? $data['errcode']));
        }
        return $data;
    }

    public static function authorizedOfficialJsConfig(int $tenantId, string $url, array $jsApiList, array $openTagList = [], bool $debug = false): array
    {
        $authorizer = self::officialAuthorizer($tenantId);
        $cacheKey = 'wechat.open_platform.official.jsapi_ticket.' . (int)$authorizer['id'];
        $ticket = (string)Cache::get($cacheKey, '');
        if ($ticket === '') {
            $result = self::request('cgi-bin/ticket/getticket', [], 'official.jsapi.ticket', [
                'access_token' => self::authorizerToken((int)$authorizer['id']),
                'type' => 'jsapi',
            ], $tenantId, (int)$authorizer['id'], 'GET');
            $ticket = (string)($result['ticket'] ?? '');
            if ($ticket === '') throw new \RuntimeException('公众号 JSAPI 凭证获取失败');
            Cache::set($cacheKey, $ticket, max(60, (int)($result['expires_in'] ?? 7200) - 300));
        }
        $nonce = bin2hex(random_bytes(12));
        $timestamp = time();
        $url = explode('#', $url, 2)[0];
        $signature = sha1('jsapi_ticket=' . $ticket . '&noncestr=' . $nonce . '&timestamp=' . $timestamp . '&url=' . $url);
        return [
            'appId' => (string)$authorizer['authorizer_appid'],
            'timestamp' => $timestamp,
            'nonceStr' => $nonce,
            'signature' => $signature,
            'jsApiList' => $jsApiList,
            'openTagList' => $openTagList,
            'debug' => $debug,
        ];
    }

    /** Exchange a tenant-authorized mini-program login code through component mode. */
    public static function authorizedMnpSessionByCode(int $tenantId, string $code): array
    {
        $code = trim($code);
        if ($code === '') throw new \InvalidArgumentException('小程序登录 code 不能为空');
        $authorizer = self::effectiveMiniprogramAuthorizer($tenantId);
        $config = self::rawConfig();
        self::requireConfig($config, ['app_id']);
        $result = self::request(
            'sns/component/jscode2session',
            [],
            'login.mnp.session',
            [
                'appid' => (string)$authorizer['authorizer_appid'],
                'js_code' => $code,
                'grant_type' => 'authorization_code',
                'component_appid' => (string)$config['app_id'],
                'component_access_token' => self::componentAccessToken(),
            ],
            $tenantId,
            (int)$authorizer['id'],
            'GET'
        );
        if (empty($result['openid'])) throw new \RuntimeException('获取openID失败');
        return $result;
    }

    /** Resolve getPhoneNumber codes for an authorized mini-program. */
    public static function authorizedMnpPhoneNumber(int $tenantId, string $code): array
    {
        $code = trim($code);
        if ($code === '') throw new \InvalidArgumentException('手机号授权 code 不能为空');
        $authorizer = self::effectiveMiniprogramAuthorizer($tenantId);
        return self::request(
            'wxa/business/getuserphonenumber',
            ['code' => $code],
            'login.mnp.phone',
            ['access_token' => self::authorizerToken((int)$authorizer['id'])],
            $tenantId,
            (int)$authorizer['id']
        );
    }

    public static function authorizerInfo(int $id): array
    {
        $row = WechatAuthorizer::withoutGlobalScope()->findOrEmpty($id);
        if ($row->isEmpty()) throw new \RuntimeException('授权账号不存在');
        $result = self::request('cgi-bin/component/api_get_authorizer_info', ['component_appid' => self::rawConfig()['app_id'], 'authorizer_appid' => $row['authorizer_appid']], 'auth.info', ['component_access_token' => self::componentAccessToken()], (int)$row['tenant_id'], $id);
        $profile = (array)($result['authorizer_info'] ?? []);
        if ($profile) $row->save(array_merge(self::authorizerProfilePayload($profile), ['last_sync_time' => time(), 'update_time' => time()]));
        return $profile;
    }

    public static function syncAuthorizers(): array
    {
        $items = self::authorizers();
        foreach ($items as $item) {
            try { self::authorizerInfo((int)$item['id']); } catch (\Throwable $ignored) { /* one stale authorizer must not block the others */ }
        }
        return self::authorizers();
    }

    public static function uploadTemplate(int $artifactId, int $draftId, string $description = ''): array
    {
        return self::addTemplateFromDraft($draftId, $description, $artifactId);
    }

    /** Add a real WeChat component draft to the template library. */
    public static function addTemplateFromDraft(int $draftId, string $description = '', int $artifactId = 0): array
    {
        if ($draftId < 0) throw new \InvalidArgumentException('draft_id 无效');
        $artifact = null;
        if ($artifactId > 0) {
            $artifact = WechatArtifact::withoutGlobalScope()->findOrEmpty($artifactId);
            if ($artifact->isEmpty() || (int)$artifact['verify_status'] !== 1) throw new \RuntimeException('产物不存在或未通过校验');
            $source = self::artifactPath((string)$artifact['artifact_dir'], (string)$artifact['version']);
            $manifest = json_decode((string)$artifact['sha256_manifest'], true);
            if (!is_dir($source) || !is_array($manifest) || self::fileManifest($source) !== $manifest) throw new \RuntimeException('产物校验失败');
        }
        $drafts = self::templateDrafts();
        $draft = null;
        foreach ($drafts as $item) {
            if ((int)($item['draft_id'] ?? 0) === $draftId) {
                $draft = $item;
                break;
            }
        }
        if ($draft === null) {
            throw new \RuntimeException('微信草稿库中不存在该草稿 ID；请刷新草稿列表后选择。草稿 ID 不是本地产品版本号');
        }
        $lock = SubmitLockService::acquire('wechat.template.upload.' . $draftId, 0, 0);
        $row = WechatTemplate::withoutGlobalScope()->where('draft_id', $draftId)->where('artifact_id', $artifactId)->order('id desc')->findOrEmpty();
        if (!$row->isEmpty() && (string)$row['upload_status'] === 'success' && (int)$row['draft_id'] === $draftId && (string)$row['template_id'] !== '') {
            SubmitLockService::release($lock);
            return $row->toArray();
        }
        $payload = ['draft_id' => $draftId, 'template_version' => (string)($draft['user_version'] ?? ($artifact['version'] ?? '')), 'template_desc' => $description !== '' ? $description : (string)($draft['user_desc'] ?? ''), 'artifact_id' => $artifactId, 'upload_status' => 'uploading', 'update_time' => time(), 'error_message' => ''];
        if ($row->isEmpty()) { $payload['create_time'] = time(); $row = WechatTemplate::create($payload); } else $row->save($payload);
        try {
            // addtotemplate only returns errcode/errmsg. Capture the template
            // library before and after the call to resolve its generated ID.
            $beforeTemplateIds = [];
            foreach (self::syncTemplates() as $template) {
                $templateId = trim((string)($template['template_id'] ?? ''));
                if ($templateId !== '') $beforeTemplateIds[$templateId] = true;
            }
            self::request('wxa/addtotemplate', ['draft_id' => $draftId], 'template.add', ['component_access_token' => self::componentAccessToken()]);
            $newTemplates = array_values(array_filter(self::syncTemplates(), static function (array $template) use ($beforeTemplateIds): bool {
                $templateId = trim((string)($template['template_id'] ?? ''));
                return $templateId !== '' && !isset($beforeTemplateIds[$templateId]);
            }));
            if (count($newTemplates) !== 1) throw new \RuntimeException('微信已处理加入模板请求，但模板库同步未发现唯一的新模板；请刷新模板列表后确认。');
            $templateId = trim((string)$newTemplates[0]['template_id']);
            $row->save(['template_id' => $templateId, 'upload_status' => 'success', 'upload_time' => time(), 'update_time' => time(), 'error_message' => '']);
            return $row->toArray();
        } catch (\Throwable $e) {
            $row->save(['upload_status' => 'failed', 'error_message' => mb_substr($e->getMessage(), 0, 2000), 'update_time' => time()]);
            throw $e;
        } finally {
            SubmitLockService::release($lock);
        }
    }

    private static function versionForTenant(int $tenantId, int $id): array
    {
        $row = WechatMnpVersion::withoutGlobalScope()->where(['id' => $id, 'tenant_id' => $tenantId])->findOrEmpty(); if ($row->isEmpty()) throw new \RuntimeException('版本不存在');
        if ((string)$row['upload_mode'] !== 'template' || (int)$row['authorizer_id'] <= 0) throw new \RuntimeException('手动配置版本请使用代码上传，不能执行开放平台发布操作');
        $authorizer = self::effectiveMiniprogramAuthorizer($tenantId);
        if ((int)$row['authorizer_id'] !== (int)$authorizer['id']) throw new \RuntimeException('此版本属于旧授权小程序，请为当前小程序创建新版本');
        return [$row, $authorizer];
    }
    public static function submitExperience(int $tenantId, int $id): array
    {
        $lock = SubmitLockService::acquire('wechat.version.experience.' . $id, $tenantId, 0);
        try {
            [$row, $authorizer] = self::versionForTenant($tenantId, $id);
            $template = WechatTemplate::withoutGlobalScope()->findOrEmpty((int)$row['template_id']);
            if ($template->isEmpty() || (string)$template['upload_status'] !== 'success') throw new \RuntimeException('模板不存在或未上传成功');
            $extJson = self::versionExtJson($row);
            // Also repair existing experience builds whose domains were never synchronized.
            self::syncTenantServerDomains($tenantId);
            if ((string)$row['experience_status'] !== 'success') {
                if (!in_array((string)$row['experience_status'], ['pending', 'failed'], true)) return self::formatVersion($row->toArray());
                $row->save(['experience_status' => 'running', 'update_time' => time()]);
                try {
                    // Templates remain tenant-neutral. Generate this payload only
                    // for the tenant that is committing its own mini-program.
                    $runtimeConfig = self::tenantRuntimeConfig($tenantId, true);
                    $runtimeHash = hash('sha256', json_encode($runtimeConfig, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                    self::request('wxa/commit', ['template_id' => $template['template_id'], 'ext_json' => json_encode(self::templateExtJson($runtimeConfig, $authorizer), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'user_version' => (string)$row['version'], 'user_desc' => (string)$row['description']], 'release.experience', ['access_token' => self::authorizerToken((int)$authorizer['id'])]);
                    // Keep only an auditable summary of the payload. Do not reuse
                    // stored ext_json as a later tenant's live runtime config.
                    $row->save(['experience_status' => 'success', 'api_base_url' => (string)$runtimeConfig['apiBaseUrl'], 'runtime_config_version' => (string)$runtimeConfig['configVersion'], 'runtime_config_hash' => $runtimeHash, 'update_time' => time()]);
                } catch (\Throwable $e) {
                    $row->save(['experience_status' => 'failed', 'update_time' => time()]);
                    throw $e;
                }
            }
            if (empty($extJson['experience_qr_uri'])) {
                try {
                    $extJson['experience_qr_uri'] = self::downloadExperienceQrcode($authorizer, $tenantId, $id);
                    unset($extJson['experience_qr_error']);
                } catch (\Throwable $e) {
                    $extJson['experience_qr_error'] = $e->getMessage();
                }
                $row->save(['ext_json' => json_encode($extJson, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'update_time' => time()]);
            }
            return self::formatVersion($row->toArray());
        } finally { SubmitLockService::release($lock); }
    }
    public static function submitAudit(int $tenantId, int $id): array
    {
        $lock = SubmitLockService::acquire('wechat.version.audit.' . $id, $tenantId, 0);
        try {
            [$row, $authorizer] = self::versionForTenant($tenantId, $id);
            if ((string)$row['experience_status'] !== 'success') throw new \RuntimeException('请先提交体验版');

            // A successful WeChat submission can outlive a local persistence
            // failure.  Recover that audit before sending another submission.
            $latestAudit = self::syncLatestAudit($tenantId, $id, $row, $authorizer);
            if ($latestAudit !== null && in_array((string)$latestAudit['audit_status'], ['pending', 'approved'], true)) {
                return $latestAudit;
            }

            $token = self::authorizerToken((int)$authorizer['id']);
            $categoryResult = self::request('wxa/get_category', [], 'release.audit.category', ['access_token' => $token], $tenantId, (int)$authorizer['id'], 'GET');
            $pageResult = self::request('wxa/get_page', [], 'release.audit.page', ['access_token' => $token], $tenantId, (int)$authorizer['id'], 'GET');
            $category = (array)($categoryResult['category_list'][0] ?? []);
            $page = trim((string)($pageResult['page_list'][0] ?? ''));
            if ($page === '' || !$category) throw new \RuntimeException('微信未返回可用于审核的页面或类目，请先在小程序后台完成基础设置');
            $tag = trim((string)($category['second_class'] ?? $category['first_class'] ?? ''));
            $title = trim((string)($authorizer['authorizer_name'] ?? $authorizer['principal_name'] ?? '小程序首页'));
            if ($tag === '') throw new \RuntimeException('微信未返回可用于审核的类目标签，请先在小程序后台完成基础设置');
            $item = array_filter([
                'address' => $page,
                'tag' => mb_substr($tag, 0, 20),
                'first_class' => (string)($category['first_class'] ?? ''),
                'second_class' => (string)($category['second_class'] ?? ''),
                'third_class' => (string)($category['third_class'] ?? ''),
                'first_id' => (int)($category['first_id'] ?? 0),
                'second_id' => (int)($category['second_id'] ?? 0),
                'third_id' => (int)($category['third_id'] ?? 0),
                'title' => mb_substr($title, 0, 32),
            ], static fn($value) => $value !== '' && $value !== 0);
            try {
                $result = self::request('wxa/submit_audit', ['item_list' => [$item]], 'release.audit.submit', ['access_token' => $token], $tenantId, (int)$authorizer['id']);
            } catch (\Throwable $e) {
                if (self::isAuditAlreadyPendingError($e)) {
                    $latestAudit = self::syncLatestAudit($tenantId, $id, $row, $authorizer, true);
                    if ($latestAudit !== null) return $latestAudit;
                }
                throw $e;
            }
            $auditNo = trim((string)($result['auditid'] ?? ''));
            if ($auditNo === '') throw new \RuntimeException('微信未返回审核编号');
            self::saveMnpReview(['version_id' => $id, 'audit_no' => $auditNo, 'audit_status' => 'pending', 'detail' => json_encode(['item' => $item, 'response' => $result], JSON_UNESCAPED_UNICODE), 'response_summary' => json_encode(['auditid' => $auditNo], JSON_UNESCAPED_UNICODE), 'submit_time' => time(), 'finish_time' => 0, 'create_time' => time()]);
            $row->save(['audit_status' => 'pending', 'update_time' => time()]);
            return self::formatVersion($row->toArray());
        } finally { SubmitLockService::release($lock); }
    }
    public static function queryAudit(int $tenantId, int $id): array
    {
        [$row, $authorizer] = self::versionForTenant($tenantId, $id);
        if ((string)$row['experience_status'] !== 'success') throw new \RuntimeException('请先提交体验版');
        $review = WechatMnpReview::withoutGlobalScope()->where('version_id', $id)->order('id desc')->findOrEmpty();
        if ($review->isEmpty()) {
            $latestAudit = self::syncLatestAudit($tenantId, $id, $row, $authorizer, true);
            if ($latestAudit !== null) return $latestAudit;
            throw new \RuntimeException('请先提交审核');
        }
        $auditNo = (string)$review['audit_no'];
        $detail = json_decode((string)$review['detail'], true);
        if (is_array($detail) && array_key_exists('user_version', $detail) && !self::auditMatchesVersion($detail, $row)) {
            self::discardMismatchedAudit($row, $review);
            throw new \RuntimeException('历史审核不属于当前版本，错误审核状态已校正，请重新提交审核');
        }
        $result = self::request('wxa/get_auditstatus', ['auditid' => (int)$auditNo], 'release.audit.status', ['access_token' => self::authorizerToken((int)$authorizer['id'])], $tenantId, (int)$authorizer['id']);
        $auditStatus = [0 => 'approved', 1 => 'rejected', 2 => 'pending', 3 => 'rejected'][(int)($result['status'] ?? -1)] ?? 'pending';
        $payload = ['audit_status' => $auditStatus, 'reason' => (string)($result['reason'] ?? ''), 'detail' => json_encode($result, JSON_UNESCAPED_UNICODE), 'response_summary' => json_encode(['auditid' => $auditNo], JSON_UNESCAPED_UNICODE), 'finish_time' => $auditStatus === 'pending' ? 0 : time()];
        $review->save($payload);
        $row->save(['audit_status' => $auditStatus, 'update_time' => time()]);
        return self::formatVersion($row->toArray());
    }

    /**
     * Reconcile a WeChat audit that was accepted but was not persisted locally.
     * WeChat exposes only the latest audit, so never assign it to an older
     * experience version for the same tenant and authorizer.
     */
    private static function syncLatestAudit(int $tenantId, int $id, WechatMnpVersion $row, WechatAuthorizer $authorizer, bool $required = false): ?array
    {
        $latestExperienceId = (int)WechatMnpVersion::withoutGlobalScope()
            ->where(['tenant_id' => $tenantId, 'authorizer_id' => (int)$authorizer['id'], 'upload_mode' => 'template', 'experience_status' => 'success'])
            ->order('id desc')
            ->value('id');
        if ($latestExperienceId !== $id) {
            throw new \RuntimeException('仅可提交或同步最近一次已提交体验版的微信审核结果');
        }

        try {
            $result = self::request('wxa/get_latest_auditstatus', [], 'release.audit.latest', ['access_token' => self::authorizerToken((int)$authorizer['id'])], $tenantId, (int)$authorizer['id'], 'GET');
        } catch (\Throwable $e) {
            if ($required) throw $e;
            return null;
        }
        $auditNo = trim((string)($result['auditid'] ?? ''));
        if ($auditNo === '') {
            if ($required) throw new \RuntimeException('微信暂无审核记录，请先提交审核');
            return null;
        }

        // The account's latest audit may still belong to a previously released
        // build. A new experience upload does not create a new audit.
        if (!self::auditMatchesVersion($result, $row)) {
            $review = WechatMnpReview::withoutGlobalScope()->where(['version_id' => $id, 'audit_no' => $auditNo])->findOrEmpty();
            if (!$review->isEmpty()) self::discardMismatchedAudit($row, $review);
            if ($required) throw new \RuntimeException('微信最近一次审核不属于当前版本，错误审核状态已校正，请重新提交审核');
            return null;
        }

        $auditStatus = [0 => 'approved', 1 => 'rejected', 2 => 'pending', 3 => 'rejected'][(int)($result['status'] ?? -1)] ?? 'pending';
        $review = WechatMnpReview::withoutGlobalScope()->where(['version_id' => $id, 'audit_no' => $auditNo])->findOrEmpty();
        $payload = ['audit_status' => $auditStatus, 'reason' => (string)($result['reason'] ?? ''), 'detail' => json_encode($result, JSON_UNESCAPED_UNICODE), 'response_summary' => json_encode(['auditid' => $auditNo], JSON_UNESCAPED_UNICODE), 'finish_time' => $auditStatus === 'pending' ? 0 : time()];
        self::saveMnpReview($payload + ($review->isEmpty() ? ['version_id' => $id, 'audit_no' => $auditNo, 'submit_time' => time(), 'create_time' => time()] : []), $review);
        $row->save(['audit_status' => $auditStatus, 'update_time' => time()]);
        return self::formatVersion($row->toArray());
    }

    private static function auditMatchesVersion(array $audit, WechatMnpVersion $row): bool
    {
        return trim((string)($audit['user_version'] ?? '')) !== ''
            && trim((string)($audit['user_version'] ?? '')) === trim((string)$row['version'])
            && array_key_exists('user_desc', $audit)
            && (string)$audit['user_desc'] === (string)$row['description']
            && (int)($audit['submit_audit_time'] ?? 0) > 0
            && (int)$audit['submit_audit_time'] >= (int)$row['create_time'];
    }

    private static function discardMismatchedAudit(WechatMnpVersion $row, WechatMnpReview $review): void
    {
        // Keep the remote response and audit number as evidence of the old bug.
        $review->save(['audit_status' => 'none', 'reason' => '历史审核不属于当前版本，已解除错误关联', 'finish_time' => time()]);
        $row->save(['audit_status' => 'none', 'update_time' => time()]);
    }

    private static function isAuditAlreadyPendingError(\Throwable $e): bool
    {
        return str_contains(strtolower($e->getMessage()), 'already submit a version under auditing');
    }

    private static function saveMnpReview(array $payload, ?WechatMnpReview $review = null): WechatMnpReview
    {
        if ($review === null || $review->isEmpty()) {
            $review = new WechatMnpReview();
            $review->save($payload);
            return $review;
        }
        $review->save($payload);
        return $review;
    }

    /**
     * Backward-compatible data endpoint for tenants still running the
     * pre-channel-overview console.  Keep it until the corresponding tenant
     * frontend bundle has been upgraded everywhere.
     */
    public static function miniprogramManagement(int $tenantId): array
    {
        $authorizer = self::effectiveMiniprogramAuthorizer($tenantId);
        $token = self::authorizerToken((int)$authorizer['id']);
        $categories = self::request('cgi-bin/wxopen/getcategory', [], 'miniprogram.category.list', ['access_token' => $token], $tenantId, (int)$authorizer['id'], 'GET');
        $pages = self::request('wxa/get_page', [], 'miniprogram.page.list', ['access_token' => $token], $tenantId, (int)$authorizer['id'], 'GET');
        $privacy = self::request('cgi-bin/component/getprivacysetting', ['privacy_ver' => 2], 'miniprogram.privacy.get', ['access_token' => $token], $tenantId, (int)$authorizer['id']);
        return [
            'authorizer_appid' => (string)$authorizer['authorizer_appid'],
            'categories' => array_values(array_filter((array)($categories['category_list'] ?? []), 'is_array')),
            'pages' => array_values(array_filter((array)($pages['page_list'] ?? []), 'is_string')),
            'privacy' => $privacy,
            'synced_at' => time(),
        ];
    }

    /** Read the actual WeChat guide for this tenant's effective authorized app. */
    public static function miniprogramPrivacy(int $tenantId, int $privacyVer = 2): array
    {
        if (!in_array($privacyVer, [1, 2], true)) throw new \InvalidArgumentException('隐私指引版本无效');
        $authorizer = self::effectiveMiniprogramAuthorizer($tenantId);
        $result = self::request(
            'cgi-bin/component/getprivacysetting',
            ['privacy_ver' => $privacyVer],
            'miniprogram.privacy.get',
            ['access_token' => self::authorizerToken((int)$authorizer['id'])],
            $tenantId,
            (int)$authorizer['id']
        );
        return ['authorizer_appid' => (string)$authorizer['authorizer_appid'], 'privacy_ver' => $privacyVer] + $result;
    }

    /** Privacy settings have no separate review; WeChat reviews them with the next code audit. */
    public static function miniprogramPrivacyAuditStatus(int $tenantId): array
    {
        $authorizer = self::effectiveMiniprogramAuthorizer($tenantId);
        $result = self::request(
            'wxa/get_latest_auditstatus',
            [],
            'miniprogram.privacy.latest_audit',
            ['access_token' => self::authorizerToken((int)$authorizer['id'])],
            $tenantId,
            (int)$authorizer['id'],
            'GET'
        );
        return [
            'authorizer_appid' => (string)$authorizer['authorizer_appid'],
            'auditid' => (string)($result['auditid'] ?? ''),
            'status' => isset($result['status']) ? (int)$result['status'] : null,
            'reason' => (string)($result['reason'] ?? ''),
            'user_version' => (string)($result['user_version'] ?? ''),
            'user_desc' => (string)($result['user_desc'] ?? ''),
            'submit_audit_time' => (int)($result['submit_audit_time'] ?? 0),
        ];
    }

    /** Submit the complete development guide; the live guide is read-only here. */
    public static function setMiniprogramPrivacy(int $tenantId, array $data): array
    {
        $payload = self::normalizePrivacySetting($data);
        $authorizer = self::effectiveMiniprogramAuthorizer($tenantId);
        self::request(
            'cgi-bin/component/setprivacysetting',
            $payload,
            'miniprogram.privacy.set',
            ['access_token' => self::authorizerToken((int)$authorizer['id'])],
            $tenantId,
            (int)$authorizer['id']
        );
        try {
            $readback = self::miniprogramPrivacy($tenantId, 2);
            $submitted = array_column($payload['setting_list'], 'privacy_text', 'privacy_key');
            $returned = [];
            foreach ((array)($readback['setting_list'] ?? []) as $item) {
                if (is_array($item) && isset($item['privacy_key'])) $returned[(string)$item['privacy_key']] = (string)($item['privacy_text'] ?? '');
            }
            ksort($submitted);
            ksort($returned);
            $ownerMatches = true;
            foreach (['contact_email', 'contact_phone', 'contact_qq', 'contact_weixin', 'notice_method', 'store_expire_timestamp', 'ext_file_media_id'] as $field) {
                if ((string)($payload['owner_setting'][$field] ?? '') !== (string)($readback['owner_setting'][$field] ?? '')) {
                    $ownerMatches = false;
                    break;
                }
            }
            return ['submitted' => true, 'verified' => $submitted === $returned && $ownerMatches] + $readback;
        } catch (\Throwable $ignored) {
            // The write succeeded. Let the tenant refresh later if WeChat's readback is delayed.
            return ['submitted' => true, 'verified' => false, 'privacy_ver' => 2]
                + $payload;
        }
    }

    /** Keep validation independent of WeChat access so it can be checked locally. */
    public static function normalizePrivacySetting(array $data): array
    {
        if ((int)($data['privacy_ver'] ?? 2) !== 2) throw new \InvalidArgumentException('只能编辑开发版隐私指引');
        $input = $data['owner_setting'] ?? null;
        if (!is_array($input)) throw new \InvalidArgumentException('请填写开发者信息');
        $owner = [];
        foreach (['contact_email', 'contact_phone', 'contact_qq', 'contact_weixin', 'notice_method', 'store_expire_timestamp', 'ext_file_media_id'] as $key) {
            $owner[$key] = trim((string)($input[$key] ?? ''));
            if (mb_strlen($owner[$key]) > 200) throw new \InvalidArgumentException('开发者信息过长');
        }
        if (!array_filter(array_intersect_key($owner, array_flip(['contact_email', 'contact_phone', 'contact_qq', 'contact_weixin'])))) {
            throw new \InvalidArgumentException('请至少填写一种开发者联系方式');
        }
        if ($owner['notice_method'] === '') throw new \InvalidArgumentException('请填写信息变更通知方式');
        if ($owner['store_expire_timestamp'] !== '' && !preg_match('/^[1-9][0-9]{0,4}天$/u', $owner['store_expire_timestamp'])) {
            throw new \InvalidArgumentException('固定存储期限请填写数字加“天”，例如30天');
        }
        if ($owner['ext_file_media_id'] !== '' && !preg_match('/^[a-zA-Z0-9_+\/=.-]{1,256}$/', $owner['ext_file_media_id'])) {
            throw new \InvalidArgumentException('补充文档媒体 ID 无效');
        }
        if (array_key_exists('store_region', $input)) {
            $region = filter_var($input['store_region'], FILTER_VALIDATE_INT);
            if ($region === false || $region < 0 || $region > 3) throw new \InvalidArgumentException('存储地区配置无效');
            $owner['store_region'] = $region;
        }
        $rawList = $data['setting_list'] ?? null;
        if (!is_array($rawList)) throw new \InvalidArgumentException('请选择使用的用户信息类型');
        $settings = [];
        $seen = [];
        foreach ($rawList as $item) {
            if (!is_array($item)) throw new \InvalidArgumentException('用户信息类型格式错误');
            $key = trim((string)($item['privacy_key'] ?? ''));
            $purpose = trim((string)($item['privacy_text'] ?? ''));
            if (!preg_match('/^[a-zA-Z][a-zA-Z0-9]{0,63}$/', $key) || isset($seen[$key])) {
                throw new \InvalidArgumentException('用户信息类型无效或重复');
            }
            if ($purpose === '' || mb_strlen($purpose) > 200) throw new \InvalidArgumentException('请填写每项用户信息的用途（不超过200字）');
            $seen[$key] = true;
            $settings[] = ['privacy_key' => $key, 'privacy_text' => $purpose];
        }
        if (!$settings) throw new \InvalidArgumentException('请至少选择一项用户信息类型');
        return ['privacy_ver' => 2, 'owner_setting' => $owner, 'setting_list' => $settings];
    }

    public static function uploadMiniprogramPrivacyFile(int $tenantId, string $filename, string $content): array
    {
        if (strtolower(pathinfo($filename, PATHINFO_EXTENSION)) !== 'txt' || $content === '' || strlen($content) > 102400 || !preg_match('//u', $content)) {
            throw new \InvalidArgumentException('补充文档仅支持 UTF-8 TXT 文件，大小不超过100KB');
        }
        $authorizer = self::effectiveMiniprogramAuthorizer($tenantId);
        $token = self::authorizerToken((int)$authorizer['id']);
        $url = self::API . 'cgi-bin/component/uploadprivacyextfile?' . http_build_query(['access_token' => $token]);
        $boundary = '----likeadmin-' . bin2hex(random_bytes(12));
        $body = '--' . $boundary . "\r\nContent-Disposition: form-data; name=\"file\"; filename=\"privacy.txt\"\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n" . $content . "\r\n--" . $boundary . "--\r\n";
        $started = microtime(true);
        $requestId = bin2hex(random_bytes(12));
        try {
            $response = Requests::post($url, ['Content-Type' => 'multipart/form-data; boundary=' . $boundary], $body, ['timeout' => 30]);
            $result = json_decode((string)$response->body, true);
            if (!is_array($result)) throw new \RuntimeException('微信接口返回格式错误');
            $code = (int)($result['errcode'] ?? 0);
            if ($code !== 0) throw new \RuntimeException('微信接口调用失败：' . (string)($result['errmsg'] ?? $code));
            $mediaId = trim((string)($result['ext_file_media_id'] ?? ''));
            if ($mediaId === '') throw new \RuntimeException('微信未返回补充文档媒体 ID');
            self::logApi($requestId, 'miniprogram.privacy.upload', 0, $started, 'success', $tenantId, (int)$authorizer['id']);
            return ['ext_file_media_id' => $mediaId];
        } catch (\Throwable $e) {
            self::logApi($requestId, 'miniprogram.privacy.upload', -1, $started, 'failed', $tenantId, (int)$authorizer['id']);
            throw new \RuntimeException(str_replace($token, '[redacted]', $e->getMessage()), 0, $e);
        }
    }

    /** Upload category evidence only when the tenant submits it, so the temporary media ID is fresh. */
    public static function uploadMiniprogramCategoryImage(int $tenantId, string $filename, string $content): array
    {
        $image = self::categoryImageType($filename, $content);
        $authorizer = self::effectiveMiniprogramAuthorizer($tenantId);
        $token = self::authorizerToken((int)$authorizer['id']);
        $url = self::API . 'cgi-bin/media/upload?' . http_build_query(['access_token' => $token, 'type' => 'image']);
        $boundary = '----likeadmin-' . bin2hex(random_bytes(12));
        $body = '--' . $boundary . "\r\n"
            . 'Content-Disposition: form-data; name="media"; filename="qualification.' . $image['extension'] . '"' . "\r\n"
            . 'Content-Type: ' . $image['mime'] . "\r\n\r\n"
            . $content . "\r\n--" . $boundary . "--\r\n";
        $started = microtime(true);
        $requestId = bin2hex(random_bytes(12));
        try {
            $response = Requests::post($url, ['Content-Type' => 'multipart/form-data; boundary=' . $boundary], $body, ['timeout' => 30]);
            $result = json_decode((string)$response->body, true);
            if (!is_array($result)) throw new \RuntimeException('微信素材接口返回格式错误');
            $code = (int)($result['errcode'] ?? 0);
            if ($code !== 0) throw new \RuntimeException('微信素材上传失败：' . (string)($result['errmsg'] ?? $code));
            $mediaId = trim((string)($result['media_id'] ?? ''));
            if ($mediaId === '') throw new \RuntimeException('微信未返回资质图片素材标识');
            self::logApi($requestId, 'miniprogram.category.media.upload', 0, $started, 'success', $tenantId, (int)$authorizer['id']);
            return ['media_id' => $mediaId];
        } catch (\Throwable $e) {
            self::logApi($requestId, 'miniprogram.category.media.upload', -1, $started, 'failed', $tenantId, (int)$authorizer['id']);
            throw new \RuntimeException(str_replace($token, '[redacted]', $e->getMessage()), 0, $e);
        }
    }

    /** Keep file validation independent of WeChat so invalid uploads never consume an API call. */
    public static function categoryImageType(string $filename, string $content): array
    {
        if ($content === '' || strlen($content) > 2 * 1024 * 1024) {
            throw new \InvalidArgumentException('资质图片大小不能超过 2MB');
        }
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $allowed = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif'];
        if (!isset($allowed[$extension])) throw new \InvalidArgumentException('资质图片仅支持 JPG、PNG、GIF');
        $info = @getimagesizefromstring($content);
        if (!is_array($info) || ($info['mime'] ?? '') !== $allowed[$extension]) {
            throw new \InvalidArgumentException('资质图片内容与文件类型不符');
        }
        return ['mime' => $allowed[$extension], 'extension' => $extension === 'jpeg' ? 'jpg' : $extension];
    }

    /** Tenant-scoped WeChat mini program management. Paths are deliberately allowlisted. */
    public static function miniprogramManagementApi(int $tenantId, string $operation, array $input = []): array
    {
        $endpoints = [
            'illegal_records' => ['wxa/getillegalrecords', 'POST'],
            'appeal_records' => ['wxa/getappealrecords', 'POST'],
            'testers' => ['wxa/memberauth', 'POST'],
            'bind_tester' => ['wxa/bind_tester', 'POST'],
            'unbind_tester' => ['wxa/unbind_tester', 'POST'],
            'privacy_interfaces' => ['wxa/security/get_privacy_interface', 'GET'],
            'apply_privacy_interface' => ['wxa/security/apply_privacy_interface', 'POST'],
            'all_categories' => ['cgi-bin/wxopen/getallcategories', 'GET'],
            'setting_categories' => ['cgi-bin/wxopen/getcategory', 'GET'],
            'categories_by_type' => ['cgi-bin/wxopen/getcategoriesbytype', 'POST'],
            'category_names' => ['wxa/get_category', 'GET'],
            'add_category' => ['cgi-bin/wxopen/addcategory', 'POST'],
            'delete_category' => ['cgi-bin/wxopen/deletecategory', 'POST'],
            'modify_category' => ['cgi-bin/wxopen/modifycategory', 'POST'],
        ];
        if (!isset($endpoints[$operation])) throw new \InvalidArgumentException('不支持的小程序管理操作');
        $payload = self::normalizeMiniprogramManagementInput($operation, $input);
        $authorizer = self::effectiveMiniprogramAuthorizer($tenantId);
        [$path, $method] = $endpoints[$operation];
        $result = self::request($path, $payload, 'miniprogram.management.' . $operation,
            ['access_token' => self::authorizerToken((int)$authorizer['id'])], $tenantId, (int)$authorizer['id'], $method);
        return ['authorizer_appid' => (string)$authorizer['authorizer_appid']] + $result;
    }

    public static function normalizeMiniprogramManagementInput(string $operation, array $input): array
    {
        if ($operation === 'testers') return ['action' => 'get_experiencer'];
        if (in_array($operation, ['illegal_records', 'privacy_interfaces', 'all_categories', 'setting_categories', 'category_names'], true)) return [];
        if ($operation === 'appeal_records') {
            $id = trim((string)($input['illegal_record_id'] ?? ''));
            if ($id === '' || strlen($id) > 128) throw new \InvalidArgumentException('请选择违规记录');
            return ['illegal_record_id' => $id];
        }
        if ($operation === 'bind_tester' || $operation === 'unbind_tester') {
            $wechatid = trim((string)($input['wechatid'] ?? ''));
            $userstr = trim((string)($input['userstr'] ?? ''));
            if ($operation === 'bind_tester' && ($wechatid === '' || mb_strlen($wechatid) > 80)) throw new \InvalidArgumentException('请填写有效的体验者微信号');
            if ($operation === 'unbind_tester' && $wechatid === '' && $userstr === '') throw new \InvalidArgumentException('请填写体验者微信号或唯一标识');
            if (mb_strlen($wechatid) > 80 || strlen($userstr) > 256) throw new \InvalidArgumentException('体验者标识过长');
            return array_filter(['wechatid' => $wechatid, 'userstr' => $userstr], fn($value) => $value !== '');
        }
        if ($operation === 'apply_privacy_interface') {
            $name = trim((string)($input['api_name'] ?? ''));
            $content = trim((string)($input['content'] ?? ''));
            if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_.]{1,99}$/', $name) || $content === '' || mb_strlen($content) > 1000) throw new \InvalidArgumentException('请填写接口名称和申请理由');
            $pictures = self::stringList($input['pic_list'] ?? [], 10, 1024);
            foreach ($pictures as $picture) if (!filter_var($picture, FILTER_VALIDATE_URL) || !str_starts_with($picture, 'https://')) throw new \InvalidArgumentException('辅助图片必须为 HTTPS 地址');
            return ['api_name' => $name, 'content' => $content, 'pic_list' => $pictures];
        }
        if ($operation === 'categories_by_type') {
            $type = trim((string)($input['verify_type'] ?? ''));
            if (!in_array($type, ['0', '1', '2', '3', '4'], true)) throw new \InvalidArgumentException('主体类型无效');
            return ['verify_type' => (int)$type];
        }
        if (in_array($operation, ['add_category', 'delete_category', 'modify_category'], true)) {
            $first = filter_var($input['first'] ?? null, FILTER_VALIDATE_INT);
            $second = filter_var($input['second'] ?? null, FILTER_VALIDATE_INT);
            if (!$first || !$second || $first < 1 || $second < 1) throw new \InvalidArgumentException('请选择有效的一级和二级类目');
            if ($operation === 'delete_category') return ['first' => $first, 'second' => $second];
            $certicates = [];
            foreach ((array)($input['certicates'] ?? []) as $item) {
                if (!is_array($item)) throw new \InvalidArgumentException('类目资质格式错误');
                $key = trim((string)($item['key'] ?? ''));
                $value = trim((string)($item['value'] ?? ''));
                if ($key === '' || mb_strlen($key) > 100 || $value === '' || strlen($value) > 256) throw new \InvalidArgumentException('请填写资质名称和微信素材 ID');
                $certicates[] = ['key' => $key, 'value' => $value];
            }
            if (count($certicates) > 20) throw new \InvalidArgumentException('类目资质最多20项');
            $category = ['first' => $first, 'second' => $second, 'certicates' => $certicates];
            return $operation === 'add_category' ? ['categories' => [$category]] : $category;
        }
        throw new \InvalidArgumentException('不支持的小程序管理操作');
    }

    private static function stringList($input, int $maxCount, int $maxLength): array
    {
        if (!is_array($input) || count($input) > $maxCount) throw new \InvalidArgumentException('材料数量超出限制');
        $result = [];
        foreach ($input as $item) {
            if (!is_string($item) || trim($item) === '' || strlen(trim($item)) > $maxLength) throw new \InvalidArgumentException('材料内容无效');
            $result[] = trim($item);
        }
        return array_values(array_unique($result));
    }

    /** WeChat management POST APIs expect a JSON object even when no fields are supplied. */
    public static function encodeWechatRequestBody(array $payload): string
    {
        $json = json_encode((object)$payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) throw new \InvalidArgumentException('微信接口请求参数无法编码');
        return $json;
    }

    public static function undoAudit(int $tenantId, int $id): array
    {
        $lock = SubmitLockService::acquire('wechat.version.audit.undo.' . $id, $tenantId, 0);
        try {
            [$row, $authorizer] = self::versionForTenant($tenantId, $id);
            if ((string)$row['audit_status'] !== 'pending') throw new \RuntimeException('当前版本没有可撤回的审核');
            $review = WechatMnpReview::withoutGlobalScope()->where('version_id', $id)->order('id desc')->findOrEmpty();
            if ($review->isEmpty() || trim((string)$review['audit_no']) === '') throw new \RuntimeException('未找到微信审核编号');
            self::request('wxa/undocodeaudit', [], 'release.audit.undo', ['access_token' => self::authorizerToken((int)$authorizer['id'])], $tenantId, (int)$authorizer['id'], 'GET');
            $review->save(['audit_status' => 'withdrawn', 'reason' => '已撤回审核', 'finish_time' => time()]);
            $row->save(['audit_status' => 'none', 'update_time' => time()]);
            return self::formatVersion($row->toArray());
        } finally { SubmitLockService::release($lock); }
    }

    public static function posterIdentity(int $tenantId): string
    {
        $row=self::effectiveMiniprogramAuthorizer($tenantId);
        return 'authorized:'.$row['id'].':'.$row['authorizer_appid'];
    }

    public static function authorizedPosterCode(int $tenantId,array $payload): string
    {
        $row=self::effectiveMiniprogramAuthorizer($tenantId);
        // Fixed WeChat endpoint; never log credentials or return request URLs.
        $url=self::API.'wxa/getwxacodeunlimit?access_token='.rawurlencode(self::authorizerToken((int)$row['id']));
        $response=Requests::post($url,['Content-Type'=>'application/json'],self::encodeWechatRequestBody($payload),['timeout'=>30]);
        return (string)$response->body;
    }

    private static function effectiveMiniprogramAuthorizer(int $tenantId): WechatAuthorizer
    {
        $authorizer = WechatAuthorizer::withoutGlobalScope()->where([
            'tenant_id' => $tenantId,
            'authorizer_type' => 'miniprogram',
            'authorization_status' => 1,
        ])->order('id desc')->findOrEmpty();
        if ($authorizer->isEmpty()) throw new \RuntimeException('当前租户未授权小程序');
        return $authorizer;
    }

    public static function releaseVersion(int $tenantId, int $id): array
    {
        [$row, $authorizer] = self::versionForTenant($tenantId, $id);
        // WeChat releases the account's latest approved audit, not a local row ID.
        $lock = SubmitLockService::acquire('wechat.version.release.authorizer.' . (int)$authorizer['id'], $tenantId, 0);
        try {
            [$row, $authorizer] = self::versionForTenant($tenantId, $id);
            if ((string)$row['audit_status'] !== 'approved') throw new \RuntimeException('审核尚未通过');
            if ((string)$row['release_status'] === 'released') return $row->toArray();
            $latestApprovedId = (int)WechatMnpVersion::withoutGlobalScope()
                ->where(['tenant_id' => $tenantId, 'authorizer_id' => (int)$authorizer['id'], 'upload_mode' => 'template', 'audit_status' => 'approved'])
                ->order('id desc')->value('id');
            if ($latestApprovedId !== $id) throw new \RuntimeException('此记录不是最近一次审核通过的版本，请刷新后发布最新审核版本');

            self::syncLatestAudit($tenantId, $id, $row, $authorizer, true);
            if ((string)$row['audit_status'] !== 'approved') throw new \RuntimeException('审核尚未通过');

            $token = self::authorizerToken((int)$authorizer['id']);
            try {
                self::request('wxa/release', [], 'release.publish', ['access_token' => $token], $tenantId, (int)$authorizer['id']);
            } catch (\Throwable $e) {
                if ($e->getCode() !== 85052) throw $e;
                // A successful remote release may outlive a local save failure,
                // or may have been performed in the WeChat console. Verify its
                // identity before recovering this record, including reused versions.
                $result = self::request('wxa/getversioninfo', [], 'release.version.info', ['access_token' => $token], $tenantId, (int)$authorizer['id']);
                $online = (array)($result['release_info'] ?? []);
                if (trim((string)($online['release_version'] ?? '')) === ''
                    || trim((string)($online['release_version'] ?? '')) !== trim((string)$row['version'])
                    || !array_key_exists('release_desc', $online)
                    || (string)$online['release_desc'] !== (string)$row['description']
                    || (int)($online['release_time'] ?? 0) <= 0
                    || (int)($online['release_time'] ?? 0) < (int)$row['create_time']) {
                    throw new \RuntimeException('微信提示已发布，但线上版本与当前记录不一致，未更新本地发布状态；请核对微信线上版本及最新审核记录', 85052, $e);
                }
            }
            $row->save(['release_status' => 'released', 'update_time' => time()]);
            return $row->toArray();
        } finally { SubmitLockService::release($lock); }
    }
    public static function rollbackVersion(int $tenantId, int $id, int $fromId = 0): array { $lock = SubmitLockService::acquire('wechat.version.rollback.' . $id, $tenantId, 0); try { [$row, $authorizer] = self::versionForTenant($tenantId, $id); if ((string)$row['release_status'] !== 'released') throw new \RuntimeException('当前版本未发布'); self::request('wxa/revertcoderelease', [], 'release.rollback', ['access_token' => self::authorizerToken((int)$authorizer['id'])]); $row->save(['release_status' => 'rolled_back', 'rollback_from_id' => $fromId, 'update_time' => time()]); return $row->toArray(); } finally { SubmitLockService::release($lock); } }

    private static function request(string $path, array $payload, string $apiName, array $query = [], int $tenantId = 0, int $authorizerId = 0, string $method = 'POST'): array
    {
        $url = self::API . ltrim($path, '/'); if ($query) $url .= '?' . http_build_query($query); $requestId = bin2hex(random_bytes(12)); $started = microtime(true);
        $method = strtoupper(trim($method));
        if (!in_array($method, ['GET', 'POST'], true)) throw new \InvalidArgumentException('不支持的微信接口请求方法');
        try {
            $headers = ['Content-Type' => 'application/json'];
            $response = $method === 'GET'
                ? Requests::get($url, $headers, ['timeout' => 30])
                : Requests::post($url, $headers, self::encodeWechatRequestBody($payload), ['timeout' => 30]);
            $body = json_decode((string)$response->body, true); if (!is_array($body)) throw new \RuntimeException('微信接口返回格式错误'); $code = (int)($body['errcode'] ?? 0); self::logApi($requestId, $apiName, $code, $started, $code === 0 ? 'success' : 'failed', $tenantId, $authorizerId); if ($code !== 0) throw new \RuntimeException('微信接口调用失败：' . (string)($body['errmsg'] ?? $code), $code); return $body;
        } catch (\Throwable $e) { self::logApi($requestId, $apiName, -1, $started, 'failed', $tenantId, $authorizerId); throw $e; }
    }

    public static function callbackUrls(array $config = []): array
    {
        $config = $config ?: self::rawConfig();
        $configured = self::normalizeCallbackUrl((string)($config['callback_url'] ?? ''));
        if ($configured !== null) {
            $configuredParts = parse_url($configured);
            $configuredPath = (string)($configuredParts['path'] ?? '');
            if (str_contains($configuredPath, '/$APPID$')) {
                $configured = self::originFromUrl($configured) . (preg_replace('#/\$APPID\$#', '', $configuredPath) ?: '/wechat/open-platform/callback');
            }
        }
        $authorization = $configured ?: self::defaultCallbackUrl('/wechat/open-platform/callback');
        $parts = parse_url($authorization);
        $path = rtrim((string)($parts['path'] ?? '/wechat/open-platform/callback'), '/');
        $messagePath = preg_replace('#/callback$#', '/$APPID$/callback', $path) ?: $path . '/$APPID$/callback';
        $message = self::originFromUrl($authorization) . $messagePath;
        return ['authorization' => $authorization, 'message' => $message];
    }

    private static function normalizeCallbackUrl(string $url): ?string
    {
        $url = rtrim(trim($url), '/');
        if ($url === '') return null;
        $parts = parse_url($url);
        if (!is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'https' || empty($parts['host']) || array_key_exists('user', $parts) || array_key_exists('pass', $parts) || array_key_exists('query', $parts) || array_key_exists('fragment', $parts)) return null;
        if (isset($parts['port']) && (int)$parts['port'] !== 443) return null;
        $path = '/' . ltrim((string)($parts['path'] ?? ''), '/');
        return 'https://' . $parts['host'] . $path;
    }

    private static function defaultCallbackUrl(string $path): string
    {
        $domain = (string)request()->domain();
        $parts = parse_url($domain);
        $host = (string)($parts['host'] ?? request()->host());
        if ($host === '') throw new \RuntimeException('无法确定开放平台回调域名');
        return 'https://' . $host . '/' . ltrim($path, '/');
    }

    private static function originFromUrl(string $url): string
    {
        $parts = parse_url($url);
        return 'https://' . (string)$parts['host'];
    }
    private static function versionExtJson(WechatMnpVersion $row): array
    {
        $data = json_decode((string)$row['ext_json'], true);
        return is_array($data) ? $data : [];
    }

    private static function formatVersion(array $row): array
    {
        $ext = json_decode((string)($row['ext_json'] ?? ''), true);
        $uri = is_array($ext) ? trim((string)($ext['experience_qr_uri'] ?? '')) : '';
        $row['experience_qr_code'] = $uri === '' ? '' : FileService::getFileUrl($uri);
        $row['experience_qr_error'] = is_array($ext) ? trim((string)($ext['experience_qr_error'] ?? '')) : '';
        return $row;
    }

    private static function downloadExperienceQrcode(WechatAuthorizer $authorizer, int $tenantId, int $versionId): string
    {
        $requestId = bin2hex(random_bytes(12));
        $started = microtime(true);
        try {
            $url = self::API . 'wxa/get_qrcode?' . http_build_query(['access_token' => self::authorizerToken((int)$authorizer['id'])]);
            $response = Requests::get($url, [], ['timeout' => 30]);
            $body = (string)$response->body;
            $error = json_decode($body, true);
            if (is_array($error)) throw new \RuntimeException('微信接口调用失败：' . (string)($error['errmsg'] ?? '获取体验二维码失败'));
            $image = @getimagesizefromstring($body);
            if ($image === false || !in_array((int)$image[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) throw new \RuntimeException('微信未返回有效的体验二维码图片');
            $extension = (int)$image[2] === IMAGETYPE_PNG ? 'png' : 'jpg';
            $uri = 'uploads/wechat/experience/' . date('Ymd') . '/' . $tenantId . '-' . $versionId . '-' . bin2hex(random_bytes(6)) . '.' . $extension;
            $path = rtrim(public_path(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $uri;
            $directory = dirname($path);
            if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) throw new \RuntimeException('无法创建体验二维码目录');
            if (file_put_contents($path, $body, LOCK_EX) === false) throw new \RuntimeException('无法保存体验二维码');
            self::logApi($requestId, 'release.experience.qrcode', 0, $started, 'success', $tenantId, (int)$authorizer['id']);
            return $uri;
        } catch (\Throwable $e) {
            self::logApi($requestId, 'release.experience.qrcode', -1, $started, 'failed', $tenantId, (int)$authorizer['id']);
            throw $e;
        }
    }
    private static function logApi(string $requestId, string $apiName, int $code, float $started, string $result, int $tenantId = 0, int $authorizerId = 0): void { try { WechatApiLog::withoutGlobalScope()->insert(['request_id' => $requestId, 'tenant_id' => $tenantId, 'authorizer_id' => $authorizerId, 'api_name' => $apiName, 'wechat_code' => $code, 'elapsed_ms' => (int)((microtime(true) - $started) * 1000), 'retry_count' => 0, 'result' => $result, 'create_time' => time()]); } catch (\Throwable $ignored) {} }
    /**
     * Read an encrypted credential while remaining compatible with installations
     * created before credential encryption was introduced. Masked values are
     * never accepted as credentials and therefore cannot be sent to WeChat.
     */
    public static function credentialValue(?string $value): string
    {
        $value = trim((string)$value);
        if ($value === '' || str_contains($value, '*')) return '';
        return WechatCredentialService::decrypt($value) ?: $value;
    }

    private static function draftMiniprogramConfigured(array $config): bool
    {
        return trim((string)($config['developer_app_id'] ?? '')) !== ''
            && self::credentialValue($config['upload_private_key'] ?? '') !== '';
    }

    private static function requireConfig(array $config, array $fields): void { foreach ($fields as $field) if (self::credentialValue($config[$field] ?? '') === '') throw new \RuntimeException('请先完善开放平台配置'); }

    public static function registerArtifact(string $version, string $sourceSha = ''): array
    {
        if (!preg_match('/^\d+\.\d+\.\d+$/', $version)) throw new \InvalidArgumentException('版本号格式错误');
        $relativeDir = 'mp-weixin.pre-release-' . $version;
        $root = self::artifactPath($relativeDir, $version);
        $promoted = 0;
        // A promoted artifact no longer has a pre-release directory. Allow
        // the platform to repair its missing registry row from the formal
        // directory, but only when its signed metadata names this version.
        if (!is_dir($root)) {
            $formal = self::artifactPath('mp-weixin', $version);
            $formalMetadata = is_file($formal . '/.artifact.meta.json')
                ? json_decode((string)file_get_contents($formal . '/.artifact.meta.json'), true)
                : null;
            if (is_dir($formal) && is_array($formalMetadata) && (string)($formalMetadata['version'] ?? '') === $version) {
                $relativeDir = 'mp-weixin';
                $root = $formal;
                $promoted = 1;
            }
        }
        if (!is_dir($root)) throw new \RuntimeException('产物目录不存在'); $files = self::fileManifest($root); foreach (['app.json', 'project.config.json'] as $required) if (!isset($files[$required])) throw new \RuntimeException('缺少关键文件: ' . $required);
        $metadataPath = $root . '/.artifact.meta.json'; $metadata = is_file($metadataPath) ? json_decode((string)file_get_contents($metadataPath), true) : null; $manifestHash = hash('sha256', json_encode($files, JSON_UNESCAPED_SLASHES)); if (!is_array($metadata) || (string)($metadata['version'] ?? '') !== $version || (int)($metadata['file_count'] ?? -1) !== count($files) || (string)($metadata['sha256'] ?? '') !== $manifestHash || (array)($metadata['files'] ?? []) !== $files) throw new \RuntimeException('产物元数据校验失败，请重新生成版本产物'); if ($sourceSha !== '' && (string)($metadata['source_sha'] ?? '') !== $sourceSha) throw new \RuntimeException('产物源提交 SHA 与元数据不一致'); $sourceSha = (string)($metadata['source_sha'] ?? $sourceSha);
        $payload = ['version' => $version, 'artifact_dir' => $relativeDir, 'source_sha' => $sourceSha, 'file_count' => count($files), 'sha256_manifest' => json_encode($files, JSON_UNESCAPED_SLASHES), 'built_at' => strtotime((string)($metadata['built_at'] ?? '')) ?: time(), 'verify_status' => 1, 'promoted' => $promoted, 'update_time' => time()]; $row = WechatArtifact::withoutGlobalScope()->where('version', $version)->findOrEmpty(); if ($row->isEmpty()) { $payload['create_time'] = time(); return WechatArtifact::create($payload)->toArray(); } $row->save($payload); return $row->toArray();
    }
    private static function fileManifest(string $root): array { $files = []; $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)); foreach ($iterator as $file) { if (!$file->isFile() || $file->getFilename() === '.artifact.meta.json') continue; $relative = ltrim(str_replace($root, '', $file->getPathname()), DIRECTORY_SEPARATOR); $files[str_replace(DIRECTORY_SEPARATOR, '/', $relative)] = hash_file('sha256', $file->getPathname()); } ksort($files); return $files; }
    /** Resolve the formal output and a pending public pre-release directory. */
    private static function artifactPath(string $artifactDir, string $version = ''): string
    {
        $artifactDir = trim(str_replace('\\', '/', $artifactDir), '/');
        if ($artifactDir === 'mp-weixin') return root_path() . 'public/mp-weixin';
        if (preg_match('/^mp-weixin\\.pre-release-(\\d+\\.\\d+\\.\\d+)$/', basename($artifactDir), $match)) {
            $version = $version !== '' ? $version : $match[1];
            return root_path() . 'public/' . basename($artifactDir);
        }
        // Keep historical runtime records readable after the artifact storage
        // contract moved to public/mp-weixin.pre-release-{version}. New
        // artifacts are never created in this compatibility location.
        if (preg_match('#^runtime/wechat-artifacts/(\\d+\\.\\d+\\.\\d+)$#', $artifactDir, $match)) {
            $version = $version !== '' ? $version : $match[1];
            return root_path() . 'runtime/wechat-artifacts/' . $version;
        }
        return root_path() . 'public/' . basename($artifactDir);
    }
    /** Build a consistent presentation row for a registered or discovered artifact. */
    private static function inspectArtifact(array $row, ?array $formalManifest, array &$manifests): array
    {
        $version = (string)($row['version'] ?? '');
        $artifactDir = (string)($row['artifact_dir'] ?? '');
        $directory = self::artifactPath($artifactDir, $version);
        if (!is_dir($directory) && preg_match('/^\d+\.\d+\.\d+$/', $version)) {
            $fallbackDir = 'mp-weixin.pre-release-' . $version;
            $fallback = self::artifactPath($fallbackDir, $version);
            if (is_dir($fallback)) {
                $artifactDir = $fallbackDir;
                $directory = $fallback;
            }
        }
        $files = is_dir($directory) ? ($manifests[$directory] ??= self::fileManifest($directory)) : [];
        $metadataPath = $directory . '/.artifact.meta.json';
        $metadata = is_file($metadataPath) ? json_decode((string)file_get_contents($metadataPath), true) : null;
        $manifestHash = hash('sha256', json_encode($files, JSON_UNESCAPED_SLASHES));
        $verifyMessage = '校验通过';
        $valid = true;
        if (!isset($files['app.json'], $files['project.config.json'])) {
            $valid = false;
            $verifyMessage = '缺少关键文件';
        } elseif (!is_array($metadata)) {
            $valid = false;
            $verifyMessage = '缺少产物元数据';
        } elseif ((string)($metadata['version'] ?? '') !== $version) {
            $valid = false;
            $verifyMessage = '版本元数据不匹配';
        } elseif ((int)($metadata['file_count'] ?? -1) !== count($files)) {
            $valid = false;
            $verifyMessage = '文件数量不匹配';
        } elseif ((string)($metadata['sha256'] ?? '') !== $manifestHash || (array)($metadata['files'] ?? []) !== $files) {
            $valid = false;
            $verifyMessage = '文件清单校验失败';
        }
        return array_merge($row, [
            'id' => (int)($row['id'] ?? 0),
            'version' => $version,
            'artifact_dir' => $artifactDir,
            'source_sha' => (string)($metadata['source_sha'] ?? ($row['source_sha'] ?? '')),
            'file_count' => count($files),
            'sha256_manifest' => json_encode($files, JSON_UNESCAPED_SLASHES),
            'built_at' => strtotime((string)($metadata['built_at'] ?? '')) ?: (int)@filemtime($directory),
            'verify_status' => $valid ? 1 : 0,
            'verify_message' => $verifyMessage,
            'promoted' => $valid && (int)($row['promoted'] ?? 0) === 1 && $formalManifest === $files ? 1 : 0,
        ]);
    }

    /**
     * Return registered artifacts and discover versioned build directories that
     * have not been registered yet. Discovery is deliberately limited to the
     * two controlled artifact roots and never scans the formal mp-weixin tree.
     */
    public static function artifacts(bool $includeManifest = true, string $onlyVersion = ''): array
    {
        if ($onlyVersion !== '' && !preg_match('/^\d+\.\d+\.\d+$/D', $onlyVersion)) throw new \InvalidArgumentException('版本号格式错误');
        $artifacts = [];
        // Historical registry rows can share the formal directory. Hash its contents once
        // within this listing, while every subsequent request still verifies fresh bytes.
        $manifests = [];
        $formalDirectory = root_path() . 'public/mp-weixin';
        $formalManifest = is_dir($formalDirectory) ? ($manifests[$formalDirectory] = self::fileManifest($formalDirectory)) : null;
        $registered = [];
        foreach (WechatArtifact::withoutGlobalScope()->order('version desc')->select()->toArray() as $row) {
            $version = (string)($row['version'] ?? '');
            if ($onlyVersion !== '' && $version !== $onlyVersion) continue;
            $registered[$version] = true;
            $artifacts[] = self::inspectArtifact($row, $formalManifest, $manifests);
        }

        $discovered = [];
        $publicRoot = root_path() . 'public';
        if (is_dir($publicRoot)) {
            foreach (scandir($publicRoot) ?: [] as $name) {
                if (!preg_match('/^mp-weixin\.pre-release-(\d+\.\d+\.\d+)$/', $name, $match)) continue;
                if ($onlyVersion !== '' && $match[1] !== $onlyVersion) continue;
                if (!isset($discovered[$match[1]]) && is_dir($publicRoot . DIRECTORY_SEPARATOR . $name)) {
                    $discovered[$match[1]] = ['id' => 0, 'version' => $match[1], 'artifact_dir' => $name, 'promoted' => 0];
                }
            }
        }
        foreach ($discovered as $version => $row) {
            if (!isset($registered[$version])) $artifacts[] = self::inspectArtifact($row, $formalManifest, $manifests);
        }

        // A promoted formal artifact is intentionally no longer present under
        // a versioned pre-release directory. Surface it when its metadata is
        // valid but the registry row was lost during deployment.
        $formalMetadataPath = $formalDirectory . '/.artifact.meta.json';
        $formalMetadata = is_file($formalMetadataPath)
            ? json_decode((string)file_get_contents($formalMetadataPath), true)
            : null;
        $formalVersion = is_array($formalMetadata) ? (string)($formalMetadata['version'] ?? '') : '';
        if (preg_match('/^\d+\.\d+\.\d+$/', $formalVersion) && ($onlyVersion === '' || $onlyVersion === $formalVersion) && !isset($registered[$formalVersion]) && !isset($discovered[$formalVersion])) {
            $artifacts[] = self::inspectArtifact([
                'id' => 0,
                'version' => $formalVersion,
                'artifact_dir' => 'mp-weixin',
                'promoted' => 1,
            ], $formalManifest, $manifests);
        }

        usort($artifacts, static fn(array $left, array $right): int => version_compare((string)$right['version'], (string)$left['version']));
        if (!$includeManifest) foreach ($artifacts as &$artifact) unset($artifact['sha256_manifest']);
        unset($artifact);
        return $artifacts;
    }
    /**
     * The component template library is owned by WeChat.  A local upload row
     * only records our attempt and must never be presented as the library
     * source of truth.
     */
    public static function templates(): array
    {
        return self::syncTemplates();
    }

    /**
     * Return only local add-to-template attempts. Remote templates cached by
     * synchronization have no artifact and are not upload attempts.
     */
    public static function templateRecords(): array
    {
        return WechatTemplate::withoutGlobalScope()->where('artifact_id', '>', 0)->order('id desc')->select()->toArray();
    }

    /** Tenant version creation reads the verified local cache, without a remote call. */
    public static function availableTemplates(): array
    {
        return WechatTemplate::withoutGlobalScope()
            ->where('upload_status', 'success')
            ->where('template_id', '<>', '')
            ->order('upload_time desc')
            ->order('id desc')
            ->select()
            ->toArray();
    }

    /**
     * Read WeChat's template library and upsert the returned templates locally
     * so tenants can subsequently select a verified template by internal ID.
     */
    public static function syncTemplates(): array
    {
        $result = self::request('wxa/gettemplatelist', [], 'template.list', ['component_access_token' => self::componentAccessToken()], 0, 0, 'GET');
        $items = $result['template_list'] ?? [];
        if (!is_array($items)) return [];

        $templates = [];
        foreach ($items as $item) {
            if (!is_array($item)) continue;
            $templateId = trim((string)($item['template_id'] ?? ''));
            if ($templateId === '') continue;
            $payload = [
                'template_id' => $templateId,
                'template_version' => trim((string)($item['user_version'] ?? $item['template_version'] ?? '')),
                'template_desc' => trim((string)($item['user_desc'] ?? $item['template_desc'] ?? '')),
                'upload_status' => 'success',
                'upload_time' => (int)($item['create_time'] ?? 0),
                'error_message' => '',
                'update_time' => time(),
            ];
            $row = WechatTemplate::withoutGlobalScope()
                ->where('template_id', $templateId)
                ->order('id desc')
                ->findOrEmpty();
            if ($row->isEmpty()) {
                $row = WechatTemplate::create(array_merge($payload, [
                    'draft_id' => 0,
                    'artifact_id' => 0,
                    'create_time' => time(),
                ]));
            } else {
                $row->save($payload);
            }
            $templates[] = $row->toArray();
        }
        usort($templates, static fn(array $left, array $right): int => (int)($right['upload_time'] ?? 0) <=> (int)($left['upload_time'] ?? 0));
        return $templates;
    }
    /**
     * Draft IDs belong to the WeChat component draft box. They must never be
     * inferred from an internal artifact/version number.
     */
    public static function templateDrafts(): array
    {
        $result = self::request('wxa/gettemplatedraftlist', [], 'template.drafts', ['component_access_token' => self::componentAccessToken()], 0, 0, 'GET');
        $items = $result['drafttemplate_list'] ?? $result['draft_list'] ?? [];
        if (!is_array($items)) return [];
        $drafts = [];
        foreach ($items as $item) {
            if (!is_array($item) || !array_key_exists('draft_id', $item) || (int)$item['draft_id'] < 0) continue;
            $drafts[] = [
                'draft_id' => (int)$item['draft_id'],
                'user_version' => (string)($item['user_version'] ?? ''),
                'user_desc' => (string)($item['user_desc'] ?? ''),
                'create_time' => (int)($item['create_time'] ?? 0),
            ];
        }
        usort($drafts, static fn(array $left, array $right): int => $right['create_time'] <=> $left['create_time']);
        return $drafts;
    }
    public static function uploadTemplateForArtifact(int $artifactId, int $draftId, string $description = ''): array { return self::uploadTemplate($artifactId, $draftId, $description); }
    public static function uploadDraftForArtifact(int $artifactId, array $data = []): array
    {
        self::cleanupStaleDraftUploadDirs();
        $config = self::rawConfig();
        $appId = trim((string)($config['developer_app_id'] ?? ''));
        $privateKey = self::credentialValue($config['upload_private_key'] ?? '');
        if ($appId === '' || $privateKey === '') {
            throw new \RuntimeException('请先在平台配置中完成草稿小程序 AppID 与代码上传私钥配置');
        }
        $artifact = WechatArtifact::withoutGlobalScope()->findOrEmpty($artifactId);
        if ($artifact->isEmpty() || (int)$artifact['verify_status'] !== 1) throw new \RuntimeException('产物不存在或未通过校验');
        $source = self::artifactPath((string)$artifact['artifact_dir'], (string)$artifact['version']);
        $manifest = json_decode((string)$artifact['sha256_manifest'], true);
        if (!is_dir($source) || !is_array($manifest) || self::fileManifest($source) !== $manifest) throw new \RuntimeException('产物校验失败');
        $version = trim((string)($data['version'] ?? $artifact['version']));
        $description = trim((string)($data['description'] ?? ('小程序 ' . $version)));
        if ($version === '' || !preg_match('/^\d+\.\d+\.\d+(?:[-+][A-Za-z0-9._-]+)?$/', $version)) throw new \InvalidArgumentException('草稿版本号格式无效');
        if (mb_strlen($description) > 255) throw new \InvalidArgumentException('草稿说明不能超过 255 个字符');
        $lock = SubmitLockService::acquire('wechat.draft.upload', 0, 0, false);
        $workRoot = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'likeadmin-wechat-draft-upload' . DIRECTORY_SEPARATOR . bin2hex(random_bytes(12));
        $projectPath = $workRoot . DIRECTORY_SEPARATOR . 'project';
        if (!mkdir($projectPath, 0700, true) && !is_dir($projectPath)) {
            SubmitLockService::release($lock);
            throw new \RuntimeException('无法创建草稿上传临时目录');
        }
        $record = null;
        try {
            self::copyTree($source, $projectPath);
            self::replaceProjectAppId($projectPath, $appId);
            $keyPath = $workRoot . DIRECTORY_SEPARATOR . 'private.key';
            if (file_put_contents($keyPath, $privateKey, LOCK_EX) === false) throw new \RuntimeException('无法写入草稿上传临时密钥');
            @chmod($keyPath, 0600);
            $record = WechatTemplateDraft::create([
                'artifact_id' => $artifactId,
                'draft_id' => 0,
                'developer_app_id' => $appId,
                'version' => $version,
                'description' => $description,
                'source_sha' => (string)$artifact['source_sha'],
                'upload_status' => 'running',
                'output' => '',
                'error_message' => '',
                'create_time' => time(),
                'update_time' => time(),
            ]);
            $scriptPath = $workRoot . DIRECTORY_SEPARATOR . 'upload.mjs';
            if (file_put_contents($scriptPath, self::manualUploadScript($workRoot, $projectPath, $keyPath, $appId, $version, $description), LOCK_EX) === false) throw new \RuntimeException('无法生成草稿上传脚本');
            @chmod($scriptPath, 0700);
            $result = self::executeManualUpload($workRoot, $scriptPath, (string)($data['package_manager'] ?? 'npm'));
            $payload = [
                'upload_status' => $result['success'] ? 'success' : 'failed',
                'output' => mb_substr((string)($result['log_tail'] ?? $result['output'] ?? ''), -16000),
                'error_message' => mb_substr((string)($result['error_summary'] ?? ''), 0, 2000),
                'update_time' => time(),
            ];
            if ($result['success']) {
                try {
                    $candidates = array_values(array_filter(self::templateDrafts(), static fn(array $draft): bool =>
                        (string)$draft['user_version'] === $version && (string)$draft['user_desc'] === $description
                    ));
                    if (count($candidates) === 1) {
                        $payload['draft_id'] = (int)$candidates[0]['draft_id'];
                    } else {
                        $payload['upload_status'] = 'uploaded_unconfirmed';
                        $payload['error_message'] = '代码上传已完成，但未能唯一确认微信草稿。请先刷新微信草稿列表，避免重复上传。';
                    }
                } catch (\Throwable $verificationError) {
                    $payload['upload_status'] = 'uploaded_unconfirmed';
                    $payload['error_message'] = '代码上传已完成，但微信草稿核验失败：' . mb_substr(self::sanitizeProcessOutput($verificationError->getMessage()), 0, 1000);
                }
            }
            $record->save($payload);
            return array_merge($record->toArray(), [
                'draft_id' => (int)($payload['draft_id'] ?? $record['draft_id'] ?? 0),
                'message' => $payload['upload_status'] === 'success' ? '已上传至微信草稿箱，请在代码模板页添加代码模板。' : ($payload['error_message'] ?: '上传草稿失败，请查看错误日志。'),
            ]);
        } catch (\Throwable $e) {
            if ($record !== null) {
                $record->save(['upload_status' => 'failed', 'error_message' => mb_substr(self::sanitizeProcessOutput($e->getMessage()), 0, 2000), 'update_time' => time()]);
            }
            throw $e;
        } finally {
            self::removeTree($workRoot);
            SubmitLockService::release($lock);
        }
    }
    /**
     * Account data used by platform and tenant management pages.
     *
     * Refresh tokens and access tokens are credentials, not account metadata.
     * Keep them out of every list response, including their encrypted forms.
     */
    public static function authorizers(?int $tenantId = null): array
    {
        $query = WechatAuthorizer::withoutGlobalScope()
            ->field([
                'id',
                'tenant_id',
                'authorizer_appid',
                'authorizer_type',
                'authorizer_name',
                'principal_name',
                'head_img',
                'original_id',
                'qrcode_url',
                'alias',
                'service_type',
                'verify_type',
                'business_info',
                'mini_program_info',
                'profile_json',
                'func_info',
                'authorization_status',
                'unbind_time',
                'last_sync_time',
                'create_time',
                'update_time',
            ]);
        if ($tenantId !== null) {
            $query->where('tenant_id', $tenantId);
        }
        if (!(new \app\common\service\license\MiniprogramAccessService())->enabled()) {
            $query->where('authorizer_type', 'official');
        }
        return $query->order('id desc')->select()->toArray();
    }

    /**
     * Use the effective open-platform account for tenant-scoped operations.
     * Direct-mode callers keep using their existing credentials and services.
     */
    public static function authorizerRequest(int $tenantId, string $authorizerType, string $path, array $payload, string $apiName): array
    {
        $authorizer = WechatAuthorizer::withoutGlobalScope()
            ->where([
                'tenant_id' => $tenantId,
                'authorizer_type' => $authorizerType,
                'authorization_status' => 1,
            ])
            ->order('id desc')
            ->findOrEmpty();
        if ($authorizer->isEmpty()) {
            throw new \RuntimeException('当前租户未授权对应微信账号');
        }

        return self::request(
            $path,
            $payload,
            $apiName,
            ['access_token' => self::authorizerToken((int)$authorizer['id'])],
            $tenantId,
            (int)$authorizer['id']
        );
    }

    public static function syncTenantServerDomains(int $tenantId, ?array $settings = null): array
    {
        // Resolve authorization before changing any third-party platform settings.
        self::effectiveMiniprogramAuthorizer($tenantId);
        $runtime = self::tenantRuntimeConfig($tenantId, true);
        if ($settings === null) {
            $raw = WechatCredential::withoutGlobalScope()->where('tenant_id',$tenantId)->value('settings_json');
            $settings = json_decode((string)$raw,true) ?: [];
        }
        $required = WechatDomainSettings::serverDomains($runtime['apiBaseUrl'],$settings);
        $hosts = [];
        foreach ($required as $domains) foreach ($domains as $domain) $hosts[]=(string)parse_url($domain,PHP_URL_HOST);
        MiniProgramServerDomainService::ensurePlatform(array_values(array_unique($hosts)), static function (array $payload): array {
            return self::request('cgi-bin/component/modify_wxa_server_domain', $payload, 'miniprogram.platform.domain.' . $payload['action'], ['access_token' => self::componentAccessToken()]);
        });
        $result = MiniProgramServerDomainService::ensure($runtime['apiBaseUrl'], static function (array $payload) use ($tenantId): array {
            return self::authorizerRequest($tenantId, 'miniprogram', 'wxa/modify_domain', $payload, 'miniprogram.domain.' . $payload['action']);
        },$settings);
        // Web-view domains have their own platform whitelist and WeChat API.
        $webview = !empty($settings['_managed_business_domain']) ? WechatDomainSettings::lines(WechatDomainSettings::normalize($settings,'miniprogram')['business_domain'] ?? '') : [];
        if ($webview) {
            MiniProgramServerDomainService::ensurePlatformWebview($webview, static function(array $payload):array {
                return self::request('cgi-bin/component/modify_wxa_jump_domain',$payload,'miniprogram.platform.webview.'.$payload['action'],['access_token'=>self::componentAccessToken()]);
            });
            $result['webviewdomain'] = MiniProgramServerDomainService::ensureWebview($webview,static function(array $payload)use($tenantId):array {
                return self::authorizerRequest($tenantId,'miniprogram','wxa/setwebviewdomain',$payload,'miniprogram.webview.'.$payload['action']);
            })['webviewdomain'];
        }
        return $result;
    }

    public static function saveCredentials(int $tenantId, array $data): array
    {
        $allowed = ['authorizer_id', 'app_secret', 'token', 'encoding_aes_key', 'api_key', 'upload_private_key', 'upload_certificate', 'upload_private_pem'];
        if (!empty($data['authorizer_id'])) {
            $authorizer = WechatAuthorizer::withoutGlobalScope()->where(['id' => (int)$data['authorizer_id'], 'tenant_id' => $tenantId, 'authorization_status' => 1])->findOrEmpty();
            if ($authorizer->isEmpty()) throw new \RuntimeException('授权账号不存在或不属于当前租户');
        }
        $row = WechatCredential::withoutGlobalScope()->where('tenant_id', $tenantId)->findOrEmpty(); $payload = ['tenant_id' => $tenantId, 'update_time' => time()];
        foreach ($allowed as $key) if (array_key_exists($key, $data) && trim((string)$data[$key]) !== '' && !str_contains((string)$data[$key], '*')) $payload[$key] = $key === 'authorizer_id' ? (string)$data[$key] : WechatCredentialService::encrypt((string)$data[$key]);
        if (array_key_exists('upload_mode', $data) && in_array((string)$data['upload_mode'], ['template', 'key'], true)) $payload['upload_mode'] = (string)$data['upload_mode'];
        if (!empty($data['upload_private_key']) && !str_contains((string)$data['upload_private_key'], '*')) {
            $privateKey = trim((string)$data['upload_private_key']);
            if (strlen($privateKey) > 20000 || !str_contains($privateKey, 'PRIVATE KEY') || !openssl_pkey_get_private($privateKey)) {
                throw new \InvalidArgumentException('代码上传密钥格式无效');
            }
            $payload['upload_private_key'] = WechatCredentialService::encrypt($privateKey);
            $payload['verify_status'] = 1;
            $payload['last_verify_time'] = time();
        }
        foreach (['settings_json', 'filing_json'] as $jsonField) {
            if (array_key_exists($jsonField, $data)) {
                $value = is_string($data[$jsonField]) ? json_decode($data[$jsonField], true) : $data[$jsonField];
                if (!is_array($value)) throw new \InvalidArgumentException('设置数据格式错误');
                if ($jsonField === 'settings_json') {
                    $previous = json_decode((string)($row['settings_json'] ?? ''), true) ?: [];
                    $submittedBusiness = array_key_exists('business_domain',$value);
                    $value = array_replace($previous,$value);
                    $value = array_replace($value,WechatDomainSettings::normalize($value,'miniprogram'));
                    // Historical read-only forms posted a suggested domain that was never
                    // assigned to WeChat. Do not let an unrelated download-domain edit
                    // trigger business-domain verification for that old suggestion.
                    $beforeBusiness = WechatDomainSettings::normalize(['business_domain'=>$previous['business_domain'] ?? MiniProgramDomainService::host($tenantId)],'miniprogram')['business_domain'];
                    $value['_managed_business_domain'] = !empty($previous['_managed_business_domain']) || ($submittedBusiness && ($value['business_domain'] ?? '') !== $beforeBusiness);
                    $popup = $value['qr_popup'] ?? ($previous['qr_popup'] ?? []);
                    if (!is_array($popup)) throw new \InvalidArgumentException('小程序码弹窗配置格式错误');
                    $value['qr_popup'] = MiniProgramPopupService::normalize($popup);
                }
                $payload[$jsonField] = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        }
        if (array_key_exists('settings_json', $data)) {
            $authorized = WechatAuthorizer::withoutGlobalScope()->where(['tenant_id' => $tenantId, 'authorizer_type' => 'miniprogram', 'authorization_status' => 1])->findOrEmpty();
            if (!$authorized->isEmpty()) self::syncTenantServerDomains($tenantId, json_decode($payload['settings_json'],true));
        }
        if ($row->isEmpty()) { $payload['create_time'] = time(); $row = WechatCredential::create($payload); } else $row->save($payload); return self::credentialView($row->toArray());
    }
    public static function credentials(int $tenantId): array { $row = WechatCredential::withoutGlobalScope()->where('tenant_id', $tenantId)->findOrEmpty(); return $row->isEmpty() ? [] : self::credentialView($row->toArray()); }

    /**
     * Upload a manually configured mini program through an isolated
     * miniprogram-ci workspace. The workspace is never shared between tenants
     * and is removed by both the child script and the PHP parent process.
     */
    public static function prepareManualUpload(int $tenantId, array $data = []): array
    {
        self::cleanupStaleManualUploadDirs();
        $state = self::tenantMiniprogramStatus($tenantId);
        if (($state['mode'] ?? '') === 'authorized') throw new \RuntimeException('当前小程序已授权，请使用开放平台模板提交');
        if (($state['mode'] ?? '') !== 'manual') throw new \RuntimeException('请先完成小程序手动配置');
        $artifact = self::latestManualArtifact();
        $version = trim((string)($data['version'] ?? ($artifact['version'] ?? '')));
        if ($version === '' || !preg_match('/^\d+\.\d+\.\d+$/', $version)) throw new \InvalidArgumentException('未找到有效的小程序版本产物，请先完成本地构建');
        $packageManager = (string)($data['package_manager'] ?? 'npm');
        if (!in_array($packageManager, ['npm', 'pnpm', 'yarn'], true)) $packageManager = 'npm';
        $sourceName = trim(str_replace('\\', '/', (string)($data['artifact_dir'] ?? ($artifact['dir'] ?? 'mp-weixin'))), '/');
        if ($sourceName !== 'mp-weixin' && !preg_match('/^(?:runtime\/wechat-artifacts\/\d+\.\d+\.\d+|mp-weixin\.pre-release-\d+\.\d+\.\d+)$/', $sourceName)) throw new \InvalidArgumentException('产物目录无效');
        $source = self::artifactPath($sourceName, $version);
        if (!is_dir($source) || !is_file($source . '/app.json') || !is_file($source . '/project.config.json')) throw new \RuntimeException('小程序产物目录不存在或缺少关键文件');
        $credential = WechatCredential::withoutGlobalScope()->where('tenant_id', $tenantId)->findOrEmpty()->toArray();
        $privateKey = '';
        foreach (['upload_private_key', 'upload_private_pem'] as $key) {
            $privateKey = self::credentialValue($credential[$key] ?? '');
            if ($privateKey !== '') break;
        }
        if ($privateKey === '') throw new \RuntimeException('请先上传小程序代码上传密钥');
        $appId = trim((string)ConfigService::get('mnp_setting', 'app_id', ''));
        if ($appId === '') throw new \RuntimeException('请先配置小程序 AppID');
        $workRoot = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'likeadmin-wechat-upload' . DIRECTORY_SEPARATOR . $tenantId . '-' . bin2hex(random_bytes(12));
        $projectPath = $workRoot . DIRECTORY_SEPARATOR . 'project';
        if (!mkdir($projectPath, 0700, true) && !is_dir($projectPath)) throw new \RuntimeException('无法创建上传临时目录');
        $versionRow = null;
        try {
            self::copyTree($source, $projectPath);
            $runtimeConfig = self::tenantRuntimeConfig($tenantId);
            self::replaceTenantRuntimeMarkers($projectPath, $runtimeConfig);
            $runtimeHash = hash('sha256', json_encode($runtimeConfig, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $keyPath = $workRoot . DIRECTORY_SEPARATOR . 'private.key';
            if (file_put_contents($keyPath, $privateKey, LOCK_EX) === false) throw new \RuntimeException('无法写入临时密钥');
            @chmod($keyPath, 0600);
            $scriptPath = $workRoot . DIRECTORY_SEPARATOR . 'upload.mjs';
            $script = self::manualUploadScript($workRoot, $projectPath, $keyPath, $appId, $version, trim((string)($data['description'] ?? '')));
            if (file_put_contents($scriptPath, $script, LOCK_EX) === false) throw new \RuntimeException('无法生成上传脚本');
            @chmod($scriptPath, 0700);
            $versionRow = WechatMnpVersion::create([
                'tenant_id' => $tenantId,
                'authorizer_id' => 0,
                'template_id' => 0,
                'version' => $version,
                'description' => trim((string)($data['description'] ?? '')),
                'ext_json' => json_encode(['artifact_dir' => $sourceName, 'runtime_config' => $runtimeConfig], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'upload_mode' => 'key',
                'upload_status' => 'running',
                'upload_command' => 'node upload.mjs',
                'api_base_url' => (string)$runtimeConfig['apiBaseUrl'],
                'runtime_config_version' => (string)$runtimeConfig['configVersion'],
                'runtime_config_hash' => $runtimeHash,
                'experience_status' => 'pending',
                'audit_status' => 'none',
                'release_status' => 'none',
                'create_time' => time(),
                'update_time' => time(),
            ]);

            $result = self::executeManualUpload($workRoot, $scriptPath, $packageManager);
            $versionRow->save([
                'upload_status' => $result['success'] ? 'success' : 'failed',
                'update_time' => time(),
            ]);
            return [
                'version_id' => $versionRow->id,
                'version' => $version,
                'upload_status' => $result['success'] ? 'success' : 'failed',
                'output' => $result['output'],
                'log_tail' => $result['log_tail'] ?? $result['output'],
                'error_summary' => $result['error_summary'] ?? '',
                'error_code' => $result['error_code'] ?? '',
                'exit_code' => $result['exit_code'] ?? null,
                'timed_out' => $result['timed_out'],
                'install_hint' => $result['install_hint'],
            ];
        } catch (\Throwable $e) {
            if ($versionRow !== null && !empty($versionRow->id)) {
                try { $versionRow->save(['upload_status' => 'failed', 'update_time' => time()]); } catch (\Throwable $ignored) {}
            }
            self::removeTree($workRoot);
            throw $e;
        } finally {
            self::removeTree($workRoot);
        }
    }

    private static function executeManualUpload(string $workRoot, string $scriptPath, string $packageManager): array
    {
        $node = self::findNodeBinary();
        $package = self::findPackageManagerBinary($node, $packageManager) ?: self::findPackageManagerBinary($node);
        $modulePaths = self::findNodeModulePaths($node, $package);
        $installHint = self::manualInstallHint((string)($package['name'] ?? $packageManager));
        if ($node === null) {
            return self::manualUploadFailure('服务端未找到 Node.js，请先安装后重试。', $installHint);
        }
        $setupOutput = '';
        if ($modulePaths === []) {
            $setup = self::installMiniprogramCi($workRoot, $node, (string)($package['name'] ?? $packageManager));
            $setupOutput = $setup['output'];
            if (!$setup['success']) {
                return self::manualUploadFailure($setupOutput, $installHint);
            }
            $modulePaths = [$workRoot . DIRECTORY_SEPARATOR . 'node_modules'];
        }

        $process = null;
        $closed = false;
        $processPid = 0;
        $processGroup = (bool)config('wechat_ci.process_group', false) && function_exists('posix_kill');
        register_shutdown_function(static function () use (&$process, &$closed, &$processPid, $processGroup, $workRoot): void {
            if (is_resource($process)) {
                if ($processGroup && $processPid > 0) @posix_kill(-$processPid, 9);
                @proc_terminate($process, 15);
                @proc_close($process);
                $process = null;
            }
            if (!$closed) self::removeTree($workRoot);
        });

        $pipes = [];
        $descriptor = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $baseEnv = getenv();
        if (!is_array($baseEnv)) $baseEnv = [];
        $env = array_merge($baseEnv, [
            'PATH' => dirname($node) . PATH_SEPARATOR . (string)(getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin'),
            'NODE_PATH' => implode(PATH_SEPARATOR, $modulePaths),
            'TMPDIR' => rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR),
        ]);
        $process = @proc_open([$node, $scriptPath], $descriptor, $pipes, $workRoot, $env, ['bypass_shell' => true]);
        if (!is_resource($process)) {
            return self::manualUploadFailure('无法启动 Node.js 上传进程。', $installHint);
        }
        $processPid = (int)(proc_get_status($process)['pid'] ?? 0);
        fclose($pipes[0]);
        foreach ([1, 2] as $index) stream_set_blocking($pipes[$index], false);
        $stdout = '';
        $stderr = '';
        $timedOut = false;
        $deadline = microtime(true) + 180;
        while (true) {
            $status = proc_get_status($process);
            self::appendProcessOutput($pipes[1], $stdout);
            self::appendProcessOutput($pipes[2], $stderr);
            if (!$status['running']) break;
            if (microtime(true) >= $deadline) {
                $timedOut = true;
                @proc_terminate($process, 15);
                usleep(500000);
                if (proc_get_status($process)['running'] ?? false) @proc_terminate($process, 9);
                break;
            }
            usleep(100000);
        }
        // A configured setsid wrapper gives this upload its own process group.
        // Kill only its descendants before draining inherited pipes.
        if ($processGroup && $processPid > 0) @posix_kill(-$processPid, 9);
        foreach ([1, 2] as $index) {
            stream_set_blocking($pipes[$index], true);
            if ($index === 1) self::appendProcessOutput($pipes[$index], $stdout);
            else self::appendProcessOutput($pipes[$index], $stderr);
            fclose($pipes[$index]);
        }
        // PHP may return -1 from proc_close after proc_get_status() has already
        // reaped an exited child. Prefer the final status exit code in that case
        // so a completed miniprogram-ci upload is not recorded as failed.
        $exitCode = proc_close($process);
        if ($exitCode === -1 && isset($status['exitcode']) && (int)$status['exitcode'] >= 0) {
            $exitCode = (int)$status['exitcode'];
        }
        $process = null;
        $closed = true;
        $output = self::sanitizeProcessOutput(trim($setupOutput . ($setupOutput !== '' && ($stdout !== '' || $stderr !== '') ? "\n" : '') . $stdout . ($stderr !== '' ? "\n" . $stderr : '')));
        if ($timedOut) $output = '上传进程超过 180 秒，已终止。' . ($output !== '' ? "\n" . $output : '');
        // miniprogram-ci prints this confirmation only after the provider has
        // accepted the upload. Some PHP builds report -1 from proc_close after
        // the child has already been reaped, so use the provider confirmation
        // as the authoritative fallback for that specific exit-code anomaly.
        $providerConfirmed = str_contains($stdout, '微信小程序代码上传成功');
        $success = !$timedOut && $providerConfirmed && in_array($exitCode, [0, -1], true);
        $logTail = mb_substr($output, -16000);
        if ($success) {
            return [
                'success' => true,
                'timed_out' => false,
                'output' => $logTail,
                'log_tail' => $logTail,
                'error_summary' => '',
                'error_code' => '',
                'exit_code' => $exitCode,
                'install_hint' => $installHint,
            ];
        }
        return self::manualUploadFailure($logTail, $installHint, $timedOut, $exitCode, $stderr);
    }

    private static function appendProcessOutput($stream, string &$buffer): void
    {
        $chunk = stream_get_contents($stream);
        if ($chunk !== false && $chunk !== '') $buffer = mb_substr($buffer . $chunk, -32768);
    }

    /**
     * Return a compact, sanitized upload failure contract without losing the
     * provider's final diagnostic behind miniprogram-ci compilation progress.
     */
    private static function manualUploadFailure(string $output, string $installHint, bool $timedOut = false, ?int $exitCode = null, string $stderr = ''): array
    {
        $logTail = mb_substr(self::sanitizeProcessOutput(trim($output)), -16000);
        $diagnostic = self::extractManualUploadDiagnostic($stderr, $logTail);
        // miniprogram-ci can leave compiler handles alive after it has already
        // returned a provider error. Preserve that actionable error rather than
        // overwriting it with our process deadline message.
        $summary = $diagnostic['summary'] !== ''
            ? $diagnostic['summary']
            : ($timedOut ? '上传进程超过 180 秒，已终止。' : '');
        if ($summary === '') $summary = '微信小程序代码上传失败，请查看详细日志。';
        return [
            'success' => false,
            'timed_out' => $timedOut,
            // Keep the historical field for clients which have not yet updated.
            'output' => $logTail,
            'log_tail' => $logTail,
            'error_summary' => $summary,
            'error_code' => $diagnostic['code'],
            'exit_code' => $exitCode,
            'install_hint' => $installHint,
        ];
    }

    /** Extract the intentionally emitted Node marker, with a safe stderr fallback. */
    private static function extractManualUploadDiagnostic(string $stderr, string $logTail): array
    {
        $summary = '';
        $code = '';
        if (preg_match_all('/WECHAT_UPLOAD_ERROR:(\\{[^\\r\\n]*\\})/', $stderr, $matches) && !empty($matches[1])) {
            $marker = $matches[1][count($matches[1]) - 1];
            $payload = json_decode((string)$marker, true);
            if (is_array($payload)) {
                $code = trim((string)($payload['errCode'] ?? $payload['code'] ?? ''));
                $summary = trim((string)($payload['errMsg'] ?? $payload['message'] ?? $payload['name'] ?? ''));
            }
        }
        if ($summary === '') {
            // Byte-mode \R treats UTF-8 continuation byte 0x85 as a newline.
            // Splitting Chinese diagnostics there corrupts the JSON response.
            $lines = preg_split('/\\R/u', $logTail) ?: [];
            for ($index = count($lines) - 1; $index >= 0; $index--) {
                $line = trim((string)$lines[$index]);
                if ($line === '' || str_starts_with($line, 'WECHAT_UPLOAD_ERROR:')) continue;
                $summary = preg_replace('/^微信小程序代码上传失败：\\s*/u', '', $line) ?: $line;
                break;
            }
        }
        return [
            'summary' => mb_substr(self::sanitizeProcessOutput($summary), 0, 1000),
            'code' => mb_substr(self::sanitizeProcessOutput($code), 0, 200),
        ];
    }

    /** Install only miniprogram-ci inside the already isolated upload directory. */
    private static function installMiniprogramCi(string $workRoot, string $node, string $preferredManager = ''): array
    {
        $package = self::findPackageManagerBinary($node, $preferredManager);
        if ($package === null) return ['success' => false, 'output' => '未找到 npm、pnpm 或 yarn，无法自动安装 miniprogram-ci。'];
        $arguments = match ($package['name']) {
            'pnpm' => [$package['path'], 'add', '--ignore-workspace', 'miniprogram-ci'],
            'yarn' => [$package['path'], 'add', '--ignore-workspace', 'miniprogram-ci'],
            default => [$package['path'], 'install', '--no-save', '--no-package-lock', 'miniprogram-ci'],
        };
        $pipes = [];
        $installEnv = getenv();
        if (!is_array($installEnv)) $installEnv = [];
        $installEnv['PATH'] = dirname($node) . PATH_SEPARATOR . (string)(getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin');
        $process = @proc_open($arguments, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $workRoot, $installEnv, ['bypass_shell' => true]);
        if (!is_resource($process)) return ['success' => false, 'output' => '无法启动 miniprogram-ci 自动安装进程。'];
        fclose($pipes[0]);
        foreach ([1, 2] as $index) stream_set_blocking($pipes[$index], false);
        $stdout = '';
        $stderr = '';
        $deadline = microtime(true) + 120;
        $timedOut = false;
        while (true) {
            $status = proc_get_status($process);
            self::appendProcessOutput($pipes[1], $stdout);
            self::appendProcessOutput($pipes[2], $stderr);
            if (!$status['running']) break;
            if (microtime(true) >= $deadline) {
                $timedOut = true;
                @proc_terminate($process, 15);
                break;
            }
            usleep(100000);
        }
        foreach ([1, 2] as $index) {
            stream_set_blocking($pipes[$index], true);
            if ($index === 1) self::appendProcessOutput($pipes[$index], $stdout);
            else self::appendProcessOutput($pipes[$index], $stderr);
            fclose($pipes[$index]);
        }
        $code = proc_close($process);
        if ($code === -1 && isset($status['exitcode']) && (int)$status['exitcode'] >= 0) {
            $code = (int)$status['exitcode'];
        }
        $output = self::sanitizeProcessOutput(trim($stdout . ($stderr !== '' ? "\n" . $stderr : '')));
        if ($timedOut) return ['success' => false, 'output' => '自动安装 miniprogram-ci 超时。' . ($output !== '' ? "\n" . $output : '')];
        if ($code !== 0 || !is_dir($workRoot . DIRECTORY_SEPARATOR . 'node_modules' . DIRECTORY_SEPARATOR . 'miniprogram-ci')) {
            return ['success' => false, 'output' => '自动安装 miniprogram-ci 失败。' . ($output !== '' ? "\n" . $output : '')];
        }
        return ['success' => true, 'output' => $output];
    }

    private static function sanitizeProcessOutput(string $output): string
    {
        $output = preg_replace('/-----BEGIN [^-]+-----.*?-----END [^-]+-----/s', '[REDACTED_KEY]', $output) ?: $output;
        return preg_replace('/(access[_-]?token|token|secret|private[_-]?key|api[_-]?key|password|authorization|cookie)\s*[:=]\s*[^\s,]+/i', '$1: [REDACTED]', $output) ?: $output;
    }

    private static function findNodeBinary(): ?string
    {
        foreach (self::nodeBinaryCandidates() as $candidate) {
            if (is_file($candidate) && is_executable($candidate)) return $candidate;
        }
        return null;
    }

    /** Return ordered Node candidates for PATH, containers, version managers and explicit overrides. */
    private static function nodeBinaryCandidates(): array
    {
        $candidates = [];
        $explicit = [config('wechat_ci.node_binary', ''), getenv('WECHAT_UPLOAD_NODE'), getenv('NODE_BINARY'), getenv('NODE_BIN')];
        foreach ($explicit as $value) {
            if (!is_string($value) || trim($value) === '') continue;
            $value = rtrim(trim($value), DIRECTORY_SEPARATOR);
            $candidates[] = is_dir($value) ? $value . DIRECTORY_SEPARATOR . 'node' : $value;
        }
        foreach (explode(PATH_SEPARATOR, (string)getenv('PATH')) as $directory) {
            if ($directory !== '') $candidates[] = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'node';
        }
        $patterns = [
            '/usr/local/bin/node', '/usr/bin/node', '/bin/node', '/www/server/nodejs/bin/node',
            '/www/server/nodejs/*/bin/node', '/opt/node*/bin/node', '/opt/*/bin/node',
            '/usr/local/node*/bin/node', '/usr/local/*/bin/node', '/usr/local/opt/node/bin/node',
            '/opt/homebrew/bin/node', '/opt/homebrew/opt/node/bin/node',
            '/root/.nvm/versions/node/*/bin/node', '/root/.volta/bin/node',
            '/root/.local/share/fnm/node-versions/*/installation/bin/node',
            '/root/.asdf/installs/nodejs/*/bin/node', '/root/.asdf/shims/node',
        ];
        $home = rtrim((string)getenv('HOME'), DIRECTORY_SEPARATOR);
        if ($home !== '') {
            $patterns = array_merge($patterns, [
                $home . '/.nvm/versions/node/*/bin/node', $home . '/.volta/bin/node',
                $home . '/.local/share/fnm/node-versions/*/installation/bin/node',
                $home . '/.asdf/installs/nodejs/*/bin/node', $home . '/.asdf/shims/node',
            ]);
        }
        $patterns = array_merge($patterns, [
            '/home/*/.nvm/versions/node/*/bin/node', '/home/*/.volta/bin/node',
            '/home/*/.local/share/fnm/node-versions/*/installation/bin/node',
            '/home/*/.asdf/installs/nodejs/*/bin/node', '/home/*/.asdf/shims/node',
        ]);
        foreach ($patterns as $pattern) {
            if (str_contains($pattern, '*')) foreach (glob($pattern) ?: [] as $candidate) $candidates[] = $candidate;
            else $candidates[] = $pattern;
        }
        return array_values(array_unique(array_filter($candidates, static fn($path) => is_string($path) && trim($path) !== '')));
    }

    private static function procOpenAvailable(): bool
    {
        if (!function_exists('proc_open')) return false;
        $disabled = array_map('trim', explode(',', (string)ini_get('disable_functions')));
        return !in_array('proc_open', $disabled, true);
    }

    private static function findPackageManagerBinary(?string $node = null, string $preferred = ''): ?array
    {
        $names = in_array($preferred, ['npm', 'pnpm', 'yarn'], true) ? [$preferred] : ['npm', 'pnpm', 'yarn'];
        $candidates = [];
        $explicit = trim((string)(getenv('WECHAT_UPLOAD_PACKAGE_MANAGER') ?: ''));
        if ($explicit !== '') {
            if (in_array($explicit, ['npm', 'pnpm', 'yarn'], true)) $names = [$explicit];
            else {
                $explicit = rtrim($explicit, DIRECTORY_SEPARATOR);
                $explicitName = strtolower(basename($explicit));
                $explicitName = in_array($explicitName, ['npm', 'pnpm', 'yarn'], true) ? $explicitName : $names[0];
                $candidates[$explicitName][] = is_dir($explicit) ? $explicit . DIRECTORY_SEPARATOR . $explicitName : $explicit;
                $names = [$explicitName];
            }
        }
        $nodeBin = $node ? dirname($node) : '';
        foreach ($names as $name) {
            if ($nodeBin !== '') $candidates[$name][] = $nodeBin . DIRECTORY_SEPARATOR . $name;
            foreach (explode(PATH_SEPARATOR, (string)getenv('PATH')) as $directory) {
                if ($directory !== '') $candidates[$name][] = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $name;
            }
            $patterns = [
                "/usr/local/bin/{$name}", "/usr/bin/{$name}", "/bin/{$name}", "/www/server/nodejs/bin/{$name}",
                "/www/server/nodejs/*/bin/{$name}", "/opt/node*/bin/{$name}", "/opt/*/bin/{$name}",
                "/usr/local/node*/bin/{$name}", "/usr/local/opt/node/bin/{$name}", "/opt/homebrew/bin/{$name}", "/opt/homebrew/opt/node/bin/{$name}", "/root/.nvm/versions/node/*/bin/{$name}", "/root/.volta/bin/{$name}",
                "/root/.local/share/fnm/node-versions/*/installation/bin/{$name}", "/root/.asdf/installs/nodejs/*/bin/{$name}",
            ];
            $home = rtrim((string)getenv('HOME'), DIRECTORY_SEPARATOR);
            if ($home !== '') $patterns = array_merge($patterns, [$home . "/.nvm/versions/node/*/bin/{$name}", $home . "/.volta/bin/{$name}", $home . "/.local/share/fnm/node-versions/*/installation/bin/{$name}", $home . "/.asdf/installs/nodejs/*/bin/{$name}", $home . "/.asdf/shims/{$name}"]);
            $patterns = array_merge($patterns, ["/home/*/.nvm/versions/node/*/bin/{$name}", "/home/*/.volta/bin/{$name}", "/home/*/.local/share/fnm/node-versions/*/installation/bin/{$name}", "/home/*/.asdf/installs/nodejs/*/bin/{$name}", "/home/*/.asdf/shims/{$name}"]);
            foreach ($patterns as $pattern) {
                if (str_contains($pattern, '*')) foreach (glob($pattern) ?: [] as $candidate) $candidates[$name][] = $candidate;
                else $candidates[$name][] = $pattern;
            }
        }
        foreach ($names as $name) {
            foreach (array_values(array_unique($candidates[$name] ?? [])) as $candidate) {
                if (!is_file($candidate) || !is_executable($candidate)) continue;
                // Prefer a manager next to the selected Node binary so npm cannot escape the PHP runtime.
                if ($node !== null && dirname($candidate) === dirname($node)) return ['name' => $name, 'path' => $candidate];
            }
        }
        foreach ($names as $name) foreach (array_values(array_unique($candidates[$name] ?? [])) as $candidate) if (is_file($candidate) && is_executable($candidate)) return ['name' => $name, 'path' => $candidate];
        return null;
    }

    private static function binaryVersion(string $binary): string
    {
        if (!self::procOpenAvailable()) return '无法读取版本';
        $pipes = [];
        $env = getenv();
        if (!is_array($env)) $env = [];
        $env['PATH'] = dirname($binary) . PATH_SEPARATOR . (string)(getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin');
        $process = @proc_open([$binary, '--version'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env, ['bypass_shell' => true]);
        if (!is_resource($process)) return '版本未知';
        $output = trim((string)stream_get_contents($pipes[1]));
        if (isset($pipes[1]) && is_resource($pipes[1])) fclose($pipes[1]);
        if (isset($pipes[2]) && is_resource($pipes[2])) fclose($pipes[2]);
        proc_close($process);
        return $output !== '' ? mb_substr($output, 0, 80) : '版本未知';
    }

    private static function findNodeModulePaths(?string $node = null, ?array $package = null): array
    {
        $paths = [];
        foreach (['WECHAT_UPLOAD_NODE_PATH', 'NODE_PATH', 'MINIPROGRAM_CI_PATH'] as $name) {
            foreach (explode(PATH_SEPARATOR, (string)getenv($name)) as $path) {
                $path = rtrim(trim($path), DIRECTORY_SEPARATOR);
                if ($path === '') continue;
                $paths[] = basename($path) === 'miniprogram-ci' ? dirname($path) : $path;
            }
        }
        $home = rtrim((string)getenv('HOME'), DIRECTORY_SEPARATOR);
        foreach ([$node, $package['path'] ?? null] as $binary) if (is_string($binary) && $binary !== '') {
            $prefix = dirname(dirname($binary));
            $paths[] = $prefix . '/lib/node_modules';
            $paths[] = $prefix . '/node_modules';
        }
        $fixed = [root_path() . 'node_modules', root_path() . 'server/node_modules', '/usr/local/lib/node_modules', '/usr/lib/node_modules', '/www/server/nodejs/node_modules', '/opt/node_modules', $home !== '' ? $home . '/.npm-global/lib/node_modules' : '', $home !== '' ? $home . '/.local/lib/node_modules' : ''];
        foreach ($fixed as $path) if ($path !== '' && is_dir($path)) $paths[] = $path;
        $patterns = ['/www/server/nodejs/*/lib/node_modules', '/opt/node*/lib/node_modules', '/opt/*/lib/node_modules', '/root/.nvm/versions/node/*/lib/node_modules', '/root/.volta/tools/image/node/*/lib/node_modules', '/root/.asdf/installs/nodejs/*/lib/node_modules', '/root/.local/share/pnpm/global/*/node_modules', '/root/.config/yarn/global/node_modules', '/home/*/.nvm/versions/node/*/lib/node_modules', '/home/*/.volta/tools/image/node/*/lib/node_modules', '/home/*/.asdf/installs/nodejs/*/lib/node_modules', '/home/*/.local/share/pnpm/global/*/node_modules', '/home/*/.config/yarn/global/node_modules'];
        if ($home !== '') $patterns = array_merge($patterns, [$home . '/.nvm/versions/node/*/lib/node_modules', $home . '/.volta/tools/image/node/*/lib/node_modules', $home . '/.asdf/installs/nodejs/*/lib/node_modules', $home . '/.local/share/pnpm/global/*/node_modules', $home . '/.config/yarn/global/node_modules']);
        foreach ($patterns as $pattern) foreach (glob($pattern) ?: [] as $path) if (is_dir($path)) $paths[] = $path;
        $paths = array_values(array_unique($paths));
        foreach ($paths as $path) if (is_dir($path . '/miniprogram-ci')) return $paths;
        return [];
    }

    private static function manualInstallHint(string $packageManager): string
    {
        return match ($packageManager) {
            'pnpm' => 'pnpm add -g miniprogram-ci',
            'yarn' => 'yarn global add miniprogram-ci',
            default => 'npm install -g miniprogram-ci',
        };
    }

    private static function manualUploadScript(string $workRoot, string $projectPath, string $keyPath, string $appId, string $version, string $description): string
    {
        $parameters = 'const workRoot = ' . json_encode($workRoot) . ";\n"
            . 'const projectPath = ' . json_encode($projectPath) . ";\n"
            . 'const privateKeyPath = ' . json_encode($keyPath) . ";\n"
            . 'const appid = ' . json_encode($appId) . ";\n"
            . 'const version = ' . json_encode($version) . ";\n"
            . 'const desc = ' . json_encode($description, JSON_UNESCAPED_UNICODE) . ";\n";
        return $parameters . <<<'JS'
import fs from 'node:fs';
import path from 'node:path';
import { createRequire } from 'node:module';
let cleaned = false;
let exitCode = 1;
const cleanup = () => {
  if (cleaned) return;
  cleaned = true;
  try { fs.rmSync(workRoot, { recursive: true, force: true }); }
  catch (error) { console.error('临时目录清理失败'); }
};
const errorText = value => String(value ?? '').slice(0, 1000);
const reportUploadError = error => console.error('WECHAT_UPLOAD_ERROR:' + JSON.stringify({
  name: errorText(error?.name), code: errorText(error?.code),
  errCode: errorText(error?.errCode), errMsg: errorText(error?.errMsg),
  message: errorText(error?.message || error)
}));
process.on('SIGINT', () => { cleanup(); process.exit(130); });
process.on('SIGTERM', () => { cleanup(); process.exit(143); });
try {
  const require = createRequire(import.meta.url);
  let ci, ciEntry;
  const loadCi = (id, options) => { ciEntry = require.resolve(id, options); ci = require(ciEntry); };
  try { loadCi('miniprogram-ci'); } catch {}
  if (!ci) {
    for (const moduleRoot of (process.env.NODE_PATH || '').split(path.delimiter).filter(Boolean)) {
      try { loadCi(path.join(moduleRoot, 'miniprogram-ci')); break; } catch {}
      try { loadCi('miniprogram-ci', { paths: [path.dirname(moduleRoot)] }); break; } catch {}
    }
  }
  if (!ci) throw new Error('未找到 miniprogram-ci，请先安装后重试');
  // The signed manifest verifies the shared artifact; it is not runtime code.
  // CI includes dotfiles, so uploading this growing JSON can overflow the main package.
  const project = new ci.Project({ appid, type: 'miniProgram', projectPath, privateKeyPath, ignores: ['node_modules', 'node_modules/**/*', '.artifact.meta.json'] });
  // The SDK otherwise logs authentication errors, returns default attributes,
  // and proceeds to spawn expensive compiler workers with invalid credentials.
  const { DefaultProjectAttr } = require(path.join(path.dirname(ciEntry), 'config/config.js'));
  let authError = '';
  const originalError = console.error;
  console.error = (...args) => { authError = args.map(String).join(' '); originalError(...args); };
  let attributes;
  try { attributes = await project.attr(); } finally { console.error = originalError; }
  if (!attributes || attributes === DefaultProjectAttr) {
    throw Object.assign(new Error(authError || '微信 CI 认证失败，请核对草稿小程序 AppID、上传密钥和上传 IP 白名单'), { code: 'CI_AUTH_FAILED' });
  }
  // UniApp already minimizes WXSS; a second CI pass expands its CSS and consumes main-package headroom.
  await ci.upload({ project, version, desc, threads: 1, setting: { useProjectConfig: true, es6: true, es7: true, minify: true, minifyWXSS: false } });
  console.log('微信小程序代码上传成功');
  exitCode = 0;
} catch (error) {
  console.error('微信小程序代码上传失败：' + (error?.message || error));
  reportUploadError(error);
} finally {
  cleanup();
}
// SDK failures can leave handles alive. Flush diagnostics and exit explicitly.
await new Promise(resolve => process.stdout.write('', resolve));
await new Promise(resolve => process.stderr.write('', resolve));
process.exit(exitCode);
JS;
    }

    private static function removeTree(string $path): void
    {
        if (!is_dir($path)) { if (is_file($path)) @unlink($path); return; }
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $item) $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        @rmdir($path);
    }

    private static function copyTree(string $source, string $target): void
    {
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($iterator as $item) {
            $relative = ltrim(str_replace($source, '', $item->getPathname()), DIRECTORY_SEPARATOR);
            if ($relative === '.artifact.meta.json') continue;
            $destination = $target . DIRECTORY_SEPARATOR . $relative;
            if ($item->isDir()) {
                if (!is_dir($destination) && !mkdir($destination, 0700, true) && !is_dir($destination)) throw new \RuntimeException('无法复制小程序产物目录');
            } elseif (!copy($item->getPathname(), $destination)) {
                throw new \RuntimeException('无法复制小程序产物文件');
            }
        }
    }

    private static function replaceProjectAppId(string $projectPath, string $appId): void
    {
        $path = $projectPath . DIRECTORY_SEPARATOR . 'project.config.json';
        $config = is_file($path) ? json_decode((string)file_get_contents($path), true) : null;
        if (!is_array($config)) throw new \RuntimeException('小程序产物 project.config.json 无效');
        $config['appid'] = $appId;
        if (file_put_contents($path, json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n", LOCK_EX) === false) {
            throw new \RuntimeException('无法写入草稿小程序 AppID');
        }
    }

    private static function cleanupStaleManualUploadDirs(): void
    {
        self::cleanupStaleUploadDirs('likeadmin-wechat-upload');
    }

    private static function cleanupStaleDraftUploadDirs(): void
    {
        self::cleanupStaleUploadDirs('likeadmin-wechat-draft-upload');
    }

    private static function cleanupStaleUploadDirs(string $directory): void
    {
        $root = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $directory;
        if (!is_dir($root)) return;
        foreach (scandir($root) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') continue;
            $path = $root . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($path) && (int)@filemtime($path) < time() - 3600) self::removeTree($path);
        }
    }

    /** Resolve the tenant's configured host for the package runtime. */
    private static function tenantRuntimeConfig(int $tenantId, bool $requireConfiguredDomain = false): array
    {
        // settings_json contains a historical display snapshot and may still
        // name the platform host after the tenant has changed its binding.
        // Both manual upload and template commit must resolve the live binding.
        $tenantHost = MiniProgramDomainService::host($tenantId);
        if ($tenantHost === '') throw new \RuntimeException('当前租户未配置有效的小程序接口域名');
        $domain = 'https://' . $tenantHost . '/';
        $parts = parse_url($domain);
        $host = strtolower((string)($parts['host'] ?? ''));
        if (!is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'https'
            || !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || !str_contains($host, '.') || str_ends_with($host, '.localhost')
            || filter_var(trim($host, '[]'), FILTER_VALIDATE_IP)
            || ($parts['path'] ?? '/') !== '/'
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new \RuntimeException('小程序接口域名无效：请配置可公网访问的 HTTPS 域名，不可使用 HTTP、IP、本地地址或包含路径的地址，并在微信后台配置 request 合法域名');
        }
        $config = [
            'apiBaseUrl' => $domain,
            'tenantId' => (string)$tenantId,
            'tenant_id' => $tenantId,
            'configVersion' => (string)time(),
        ];
        return $config;
    }

    private static function replaceTenantRuntimeMarkers(string $projectPath, array $config): void
    {
        $path = $projectPath . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'runtime.js';
        if (!is_file($path)) {
            throw new \RuntimeException('小程序产物缺少 config/runtime.js，无法注入租户配置');
        }
        $contents = (string)file_get_contents($path);
        if (!str_contains($contents, '__TENANT_API_BASE_URL__')) {
            throw new \RuntimeException('小程序产物未包含租户配置占位标记，请重新构建后再上传');
        }
        $replacements = [
            '__TENANT_API_BASE_URL__' => (string)$config['apiBaseUrl'],
            '__TENANT_ID__' => (string)$config['tenantId'],
            '__TENANT_CONFIG_VERSION__' => (string)$config['configVersion'],
        ];
        $updated = str_replace(array_keys($replacements), array_values($replacements), $contents);
        foreach (array_keys($replacements) as $marker) {
            if (str_contains($updated, $marker)) {
                throw new \RuntimeException('小程序租户配置注入失败');
            }
        }
        if (file_put_contents($path, $updated, LOCK_EX) === false) {
            throw new \RuntimeException('无法保存租户运行时配置');
        }
    }

    private static function credentialView(array $row): array
    {
        foreach (array_merge(self::SECRET_FIELDS, ['api_key']) as $key) if (isset($row[$key])) $row[$key] = WechatCredentialService::mask(self::credentialValue($row[$key]));
        foreach (['settings_json', 'filing_json'] as $key) $row[$key] = json_decode((string)($row[$key] ?? ''), true) ?: [];
        unset($row['id']);
        return $row;
    }

    /** Effective tenant mode for the mini-program management page. */
    public static function tenantMiniprogramStatus(int $tenantId): array
    {
        $authorized = WechatAuthorizer::withoutGlobalScope()->where(['tenant_id' => $tenantId, 'authorizer_type' => 'miniprogram', 'authorization_status' => 1])->order('id desc')->findOrEmpty();
        $appId = trim((string)ConfigService::get('mnp_setting', 'app_id', ''));
        $appSecret = trim((string)ConfigService::get('mnp_setting', 'app_secret', ''));
        $credentials = WechatCredential::withoutGlobalScope()->where('tenant_id', $tenantId)->findOrEmpty()->toArray();
        $hasKey = false;
        foreach (['upload_private_key', 'upload_private_pem'] as $key) if (!empty($credentials[$key]) && self::credentialValue($credentials[$key]) !== '') $hasKey = true;
        $hasManual = $appId !== '' && $appSecret !== '';
        $account = $authorized->isEmpty() ? null : $authorized->toArray();
        if ($account !== null) {
            $account = array_intersect_key($account, array_flip(['id', 'authorizer_appid', 'authorizer_type', 'authorizer_name', 'principal_name', 'head_img', 'authorization_status']));
        }
        return [
            'mode' => $authorized->isEmpty() ? ($hasManual ? 'manual' : 'unconfigured') : 'authorized',
            'authorized' => $account,
            'manual_configured' => $hasManual,
            'upload_key_configured' => $hasKey,
            'upload_mode' => $authorized->isEmpty() ? 'key' : 'template',
            'message' => $authorized->isEmpty() ? ($hasManual ? '当前使用手动配置，小程序代码需使用上传密钥在开发者工具上传。' : '请先完成小程序配置或授权绑定。') : '当前使用开放平台授权，版本提交使用平台模板，无需单独填写小程序密钥。',
        ];
    }

    /**
     * Check the local upload runtime before starting a manual upload.
     * The check is intentionally read-only; the upload request may install
     * miniprogram-ci into its isolated temporary workspace when possible.
     */
    public static function manualUploadEnvironment(int $tenantId): array
    {
        try {
            return self::buildManualUploadEnvironment($tenantId);
        } catch (\Throwable $error) {
            return self::manualUploadEnvironmentFailure($error);
        }
    }

    private static function buildManualUploadEnvironment(int $tenantId): array
    {
        $state = self::tenantMiniprogramStatus($tenantId);
        $node = self::findNodeBinary();
        $package = self::findPackageManagerBinary($node);
        $modules = self::findNodeModulePaths($node, $package);
        $processAvailable = self::procOpenAvailable();
        $credentials = WechatCredential::withoutGlobalScope()->where('tenant_id', $tenantId)->findOrEmpty()->toArray();
        $hasKey = false;
        foreach (['upload_private_key', 'upload_private_pem'] as $key) {
            if (!empty($credentials[$key]) && self::credentialValue($credentials[$key]) !== '') {
                $hasKey = true;
                break;
            }
        }
        $artifact = self::latestManualArtifact();
        $runtimeConfig = null;
        $runtimeConfigError = '';
        try { $runtimeConfig = self::tenantRuntimeConfig($tenantId); } catch (\Throwable $e) { $runtimeConfigError = $e->getMessage(); }
        $autoInstall = $processAvailable && $node !== null && $package !== null && $modules === [];
        $guidance = [];
        if (!$processAvailable) $guidance[] = '在 PHP 配置的禁用函数列表中移除 proc_open，然后重启 PHP 服务。';
        if ($node === null) $guidance[] = '先安装 Node.js 16.1 或更高版本，并确认网站运行用户可以执行 node 和 npm。';
        if ($node !== null && $package === null) $guidance[] = '修复 Node.js 安装后附带的 npm，或安装 pnpm、yarn 中任一包管理器。';
        if ($node !== null && $package !== null && $modules === []) $guidance[] = '环境已具备，点击一键上传时系统会在临时目录自动安装 miniprogram-ci。';
        if ($artifact === null) $guidance[] = '在发布机执行 npm run build:mp-weixin，再执行 npm run release:mp-weixin -- --version x.y.z。';
        if ($runtimeConfig === null) $guidance[] = $runtimeConfigError ?: '请先完善租户小程序业务域名。';
        if ($state['manual_configured'] !== true) $guidance[] = '在基本配置中保存小程序 AppID 和 AppSecret。';
        if (!$hasKey) $guidance[] = '在基本配置中上传微信开发者工具生成的代码上传密钥。';
        $checks = [
            ['key' => 'process', 'label' => '进程权限', 'ok' => $processAvailable, 'detail' => $processAvailable ? '已允许服务端执行上传进程' : 'PHP 已禁用 proc_open，需在服务器 PHP 配置中启用'],
            ['key' => 'node', 'label' => 'Node.js', 'ok' => $node !== null, 'detail' => $node ? self::binaryVersion($node) . ' · ' . $node : '未找到 Node.js，请先安装 Node.js 16.1 或更高版本'],
            ['key' => 'package_manager', 'label' => '包管理器', 'ok' => $package !== null, 'detail' => $package ? $package['name'] . ' ' . self::binaryVersion($package['path']) . ' · ' . $package['path'] : '未找到 npm、pnpm 或 yarn'],
            ['key' => 'miniprogram_ci', 'label' => 'miniprogram-ci', 'ok' => $modules !== [] || $autoInstall, 'detail' => $modules !== [] ? '已安装 · ' . $modules[0] : ($autoInstall ? '上传时自动安装到临时目录' : '无法自动安装，请先准备 Node.js 和包管理器')],
            ['key' => 'artifact', 'label' => '小程序产物', 'ok' => $artifact !== null, 'detail' => $artifact ? $artifact['dir'] . '（' . $artifact['version'] . '）' : '未找到支持租户配置的产物，请重新构建'],
            ['key' => 'tenant_domain', 'label' => '租户域名', 'ok' => $runtimeConfig !== null, 'detail' => $runtimeConfig['apiBaseUrl'] ?? ($runtimeConfigError ?: '当前租户域名无效')],
            ['key' => 'appid', 'label' => '小程序 AppID', 'ok' => $state['manual_configured'] === true, 'detail' => $state['manual_configured'] ? '已配置' : '请先完成小程序基本配置'],
            ['key' => 'upload_key', 'label' => '代码上传密钥', 'ok' => $hasKey, 'detail' => $hasKey ? '已配置' : '请先上传微信开发者工具生成的私钥'],
        ];
        $ready = $processAvailable && $state['mode'] === 'manual' && $artifact !== null && $runtimeConfig !== null && $state['manual_configured'] === true && $hasKey && $node !== null && $package !== null;
        return [
            'ready' => $ready,
            'runtime' => [
                'type' => is_file('/.dockerenv') ? 'docker' : 'host',
                'label' => is_file('/.dockerenv') ? '当前 PHP/Docker 容器' : '当前 PHP 服务器',
                'node_scope' => '上传进程必须在此运行环境内可执行，宿主机 Node 不会自动共享给容器',
                'node_path' => $node,
                'package_manager_path' => $package['path'] ?? null,
                'module_paths' => $modules,
                'search_scope' => 'PATH、显式环境变量、宝塔 Node、/usr、/opt、nvm、Volta、fnm、asdf 及常见全局模块目录',
            ],
            'checks' => $checks,
            'artifact' => $artifact,
            'runtime_config' => $runtimeConfig,
            'install_command' => $node === null ? '安装 Node.js 16.1+ 后执行：npm install -g miniprogram-ci' : self::manualInstallHint($package['name'] ?? 'npm'),
            'upload_command' => 'node upload.mjs',
            'guidance' => $guidance,
            'diagnostics' => [],
            'message' => $ready ? '环境已就绪，点击上传即可由服务端自动执行。' : '请根据检测结果补齐环境后再上传。',
        ];
    }

    /**
     * Keep environment-check failures actionable without returning an HTTP 500
     * to the tenant console. Diagnostic values are deliberately sanitized.
     */
    private static function manualUploadEnvironmentFailure(\Throwable $error): array
    {
        $reportId = 'wechat-env-' . date('YmdHis') . '-' . substr(hash('sha256', uniqid('', true)), 0, 8);
        $detail = self::sanitizeProcessOutput(trim((string)$error->getMessage()));
        if ($detail === '') $detail = '检测过程未返回具体错误信息。';
        $detail = mb_substr($detail, 0, 1200);
        $class = get_class($error);
        $class = substr($class, (int)strrpos('\\' . $class, '\\') + 1);
        $location = basename($error->getFile()) . ':' . $error->getLine();

        try {
            \think\facade\Log::error('微信小程序上传环境检测异常', [
                'report_id' => $reportId,
                'exception' => $class,
                'message' => $detail,
                'location' => $location,
            ]);
        } catch (\Throwable $ignored) {
            // A diagnostics response must not depend on the logger being available.
        }

        return [
            'ready' => false,
            'artifact' => null,
            'checks' => [[
                'key' => 'environment_check',
                'label' => '环境检测服务',
                'ok' => false,
                'detail' => '检测执行异常，请展开下方检测错误查看详情。',
            ]],
            'runtime' => null,
            'runtime_config' => null,
            'install_command' => 'npm install -g miniprogram-ci',
            'upload_command' => 'node upload.mjs',
            'guidance' => ['根据检测错误修复环境后，点击重新检测。', '如需人工排查，请提供检测编号。'],
            'diagnostics' => [
                ['key' => 'report_id', 'label' => '检测编号', 'value' => $reportId],
                ['key' => 'stage', 'label' => '执行阶段', 'value' => '环境检测'],
                ['key' => 'error', 'label' => '错误信息', 'value' => $detail],
                ['key' => 'exception', 'label' => '错误类型', 'value' => $class],
                ['key' => 'location', 'label' => '错误位置', 'value' => $location],
            ],
            'message' => '环境检测执行异常，请查看检测错误后重新检测。',
        ];
    }

    /**
     * Convert an already inspected artifact into a tenant-upload candidate.
     *
     * New artifacts live only in the public versioned directory and the
     * promoted public directory. runtime/wechat-artifacts is intentionally
     * excluded here: it is read compatibility for legacy database rows, not a
     * source for new tenant code uploads.
     */
    private static function manualUploadArtifactCandidate(array $artifact): ?array
    {
        $version = (string)($artifact['version'] ?? '');
        $artifactDir = trim((string)($artifact['artifact_dir'] ?? ''), '/');
        if ((int)($artifact['verify_status'] ?? 0) !== 1
            || !preg_match('/^\d+\.\d+\.\d+$/', $version)
            || ($artifactDir !== 'mp-weixin' && $artifactDir !== 'mp-weixin.pre-release-' . $version)) {
            return null;
        }

        $directory = self::artifactPath($artifactDir, $version);
        $runtimePath = $directory . '/config/runtime.js';
        $runtimeSource = is_file($runtimePath) ? (string)file_get_contents($runtimePath) : '';
        if (!is_file($directory . '/app.json')
            || !is_file($directory . '/project.config.json')
            || !str_contains($runtimeSource, '__TENANT_API_BASE_URL__')
            || !str_contains($runtimeSource, '__TENANT_ID__')) {
            return null;
        }

        return ['id' => (int)($artifact['id'] ?? 0), 'version' => $version, 'dir' => $artifactDir];
    }

    private static function latestManualArtifact(): ?array
    {
        $pending = [];
        foreach (self::artifacts() as $artifact) {
            $candidate = self::manualUploadArtifactCandidate($artifact);
            if ($candidate === null) continue;

            // A formal promotion is the active release. Its registry row may
            // be absent after deployment, but artifacts() validates and
            // discovers the signed formal directory independently.
            if ($candidate['dir'] === 'mp-weixin') return $candidate;
            $pending[] = $candidate;
        }

        usort($pending, static fn(array $left, array $right): int => version_compare($right['version'], $left['version']));
        return $pending[0] ?? null;
    }

    public static function bindAuthorizer(int $tenantId, string $appid, string $type, array $profile = []): array
    {
        if ($type === 'miniprogram') (new \app\common\service\license\MiniprogramAccessService())->assertEnabled();
        if ($appid === '' || !in_array($type, ['official', 'miniprogram'], true)) throw new \InvalidArgumentException('授权账号参数错误'); $existing = WechatAuthorizer::withoutGlobalScope()->where('authorizer_appid', $appid)->findOrEmpty(); if (!$existing->isEmpty() && (int)$existing['tenant_id'] !== $tenantId) throw new \RuntimeException('该账号已绑定其他租户');
        $active = WechatAuthorizer::withoutGlobalScope()->where(['tenant_id' => $tenantId, 'authorizer_type' => $type, 'authorization_status' => 1])->select(); foreach ($active as $item) if ((int)$item['id'] !== (int)($existing['id'] ?? 0)) $item->save(['authorization_status' => 0, 'unbind_time' => time(), 'update_time' => time()]);
        $payload = ['tenant_id' => $tenantId, 'authorizer_appid' => $appid, 'authorizer_type' => $type, 'authorization_status' => 1, 'last_sync_time' => time(), 'update_time' => time()];
        $payload = array_merge($payload, self::authorizerProfilePayload($profile));
        if (array_key_exists('func_info', $profile)) $payload['func_info'] = json_encode($profile['func_info'], JSON_UNESCAPED_UNICODE);
        if (!empty($profile['refresh_token'])) $payload['authorizer_refresh_token_ciphertext'] = WechatCredentialService::encrypt((string)$profile['refresh_token']);
        if ($existing->isEmpty()) { $payload['create_time'] = time(); $existing = WechatAuthorizer::create($payload); } else $existing->save($payload); return $existing->toArray();
    }

    /** Persist the non-secret account profile returned by api_get_authorizer_info. */
    private static function authorizerProfilePayload(array $profile): array
    {
        $payload = [];
        foreach (['nick_name' => 'authorizer_name', 'principal_name' => 'principal_name', 'head_img' => 'head_img', 'user_name' => 'original_id', 'qrcode_url' => 'qrcode_url', 'alias' => 'alias'] as $source => $target) {
            if (array_key_exists($source, $profile) && $profile[$source] !== null && (string)$profile[$source] !== '') $payload[$target] = (string)$profile[$source];
        }
        foreach (['service_type_info' => 'service_type', 'verify_type_info' => 'verify_type'] as $source => $target) {
            if (isset($profile[$source]) && is_array($profile[$source]) && array_key_exists('id', $profile[$source])) $payload[$target] = (int)$profile[$source]['id'];
        }
        foreach (['business_info', 'MiniProgramInfo' => 'mini_program_info'] as $source => $target) {
            if (isset($profile[$source]) && is_array($profile[$source])) $payload[$target] = json_encode($profile[$source], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $safeProfile = array_intersect_key($profile, array_flip(['nick_name', 'head_img', 'service_type_info', 'verify_type_info', 'user_name', 'principal_name', 'business_info', 'alias', 'qrcode_url', 'MiniProgramInfo', 'signature']));
        if ($safeProfile) $payload['profile_json'] = json_encode($safeProfile, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $payload;
    }
    public static function unbindAuthorizer(int $tenantId, int $id): bool
    {
        $row = WechatAuthorizer::withoutGlobalScope()->where(['id' => $id, 'tenant_id' => $tenantId, 'authorization_status' => 1])->findOrEmpty();
        if ($row->isEmpty()) throw new \RuntimeException('当前授权账号不存在或已解绑');
        $row->save([
            'authorization_status' => 0,
            'access_token_ciphertext' => '',
            'access_token_expire_time' => 0,
            'authorizer_refresh_token_ciphertext' => '',
            'unbind_time' => time(),
            'update_time' => time(),
        ]);
        return true;
    }
    public static function createVersion(int $tenantId, array $data): array
    {
        foreach (['authorizer_id', 'template_id'] as $key) if (empty($data[$key])) throw new \InvalidArgumentException('缺少' . $key);
        $authorizer = self::effectiveMiniprogramAuthorizer($tenantId);
        if ((int)$data['authorizer_id'] !== (int)$authorizer['id']) throw new \RuntimeException('请选择当前授权的小程序');
        $template = WechatTemplate::withoutGlobalScope()->where(['id' => (int)$data['template_id'], 'upload_status' => 'success'])->findOrEmpty();
        if ($template->isEmpty() || (string)$template['template_id'] === '') throw new \RuntimeException('模板不存在或未上传成功');
        $version = trim((string)$template['template_version']);
        if (!preg_match('/^\d+\.\d+\.\d+$/', $version)) throw new \RuntimeException('所选代码模板的版本号格式无效');
        // The version selects a shared template only. Its tenant-specific
        // ext_json is generated immediately before wxa/commit.
        return self::formatVersion(WechatMnpVersion::create(['tenant_id' => $tenantId, 'authorizer_id' => (int)$data['authorizer_id'], 'template_id' => (int)$data['template_id'], 'version' => $version, 'description' => trim((string)($data['description'] ?? $template['template_desc'] ?? '')), 'ext_json' => '{}', 'upload_mode' => 'template', 'upload_status' => 'success', 'runtime_config_hash' => '', 'api_base_url' => '', 'runtime_config_version' => '', 'experience_status' => 'pending', 'audit_status' => 'none', 'release_status' => 'none', 'create_time' => time(), 'update_time' => time()])->toArray());
    }
    private static function templateExtJson(array $runtimeConfig, WechatAuthorizer $authorizer): array
    {
        return [
            'extEnable' => true,
            'extAppid' => (string)$authorizer['authorizer_appid'],
            'ext' => ['runtime_config' => $runtimeConfig],
        ];
    }
    public static function versions(int $tenantId): array
    {
        $query = WechatMnpVersion::withoutGlobalScope()->where('tenant_id', $tenantId);
        if ($tenantId > 0) {
            $authorized = WechatAuthorizer::withoutGlobalScope()->where(['tenant_id' => $tenantId, 'authorizer_type' => 'miniprogram', 'authorization_status' => 1])->order('id desc')->findOrEmpty();
            if ($authorized->isEmpty()) $query->where('upload_mode', 'key');
            else $query->where(['upload_mode' => 'template', 'authorizer_id' => (int)$authorized['id']]);
        }
        return array_map(static fn(array $row) => self::formatVersion($row), $query->order('id desc')->select()->toArray());
    }
    public static function reviews(int $tenantId): array
    {
        $query = WechatMnpVersion::withoutGlobalScope()->where('tenant_id', $tenantId);
        if ($tenantId > 0) {
            $authorized = WechatAuthorizer::withoutGlobalScope()->where(['tenant_id' => $tenantId, 'authorizer_type' => 'miniprogram', 'authorization_status' => 1])->order('id desc')->findOrEmpty();
            if ($authorized->isEmpty()) $query->where('upload_mode', 'key');
            else $query->where(['upload_mode' => 'template', 'authorizer_id' => (int)$authorized['id']]);
        }
        $versions = $query->field('id,version')->select()->toArray();
        if (!$versions) return [];
        $versionMap = array_column($versions, 'version', 'id');
        return array_map(static function (array $row) use ($versionMap): array { $row['version'] = $versionMap[(int)$row['version_id']] ?? ''; return $row; }, WechatMnpReview::withoutGlobalScope()->whereIn('version_id', array_keys($versionMap))->order('id desc')->select()->toArray());
    }
    public static function transitionVersion(int $tenantId, int $id, string $action, array $extra = []): array { $row = WechatMnpVersion::withoutGlobalScope()->where(['id' => $id, 'tenant_id' => $tenantId])->findOrEmpty(); if ($row->isEmpty()) throw new \RuntimeException('版本不存在'); $maps = ['experience' => ['field' => 'experience_status', 'states' => ['pending' => 'running', 'running' => 'success', 'success' => 'success']], 'audit' => ['field' => 'audit_status', 'states' => ['none' => 'pending', 'pending' => 'approved', 'approved' => 'approved']], 'release' => ['field' => 'release_status', 'states' => ['none' => 'running', 'running' => 'released', 'released' => 'released']], 'rollback' => ['field' => 'release_status', 'states' => ['released' => 'rollbacking', 'rollbacking' => 'rolled_back']]]; if (!isset($maps[$action])) throw new \InvalidArgumentException('不支持的操作'); $field = $maps[$action]['field']; $next = $maps[$action]['states'][(string)$row[$field]] ?? null; if ($next === null) throw new \RuntimeException('当前状态不允许此操作'); $row->save(array_merge([$field => $next, 'update_time' => time()], $extra)); if ($action === 'audit') self::saveMnpReview(['version_id' => $id, 'audit_status' => $next, 'reason' => '', 'response_summary' => '', 'submit_time' => time(), 'create_time' => time()]); return $row->toArray(); }
    public static function apiLogs(): array { return WechatApiLog::withoutGlobalScope()->order('id desc')->limit(200)->select()->toArray(); }
    public static function promote(int $id): bool
    {
        $lock = SubmitLockService::acquire('wechat.artifact.promote.' . $id, 0, 0);
        try {
            $artifact = WechatArtifact::withoutGlobalScope()->findOrEmpty($id);
            if ($artifact->isEmpty() || (int)$artifact['verify_status'] !== 1) throw new \RuntimeException('产物未通过校验');
            $source = self::artifactPath((string)$artifact['artifact_dir'], (string)$artifact['version']); $target = root_path() . 'public/mp-weixin';
            if (!is_dir($source)) throw new \RuntimeException('产物目录无效');
            $expected = json_decode((string)$artifact['sha256_manifest'], true);
            if (!is_array($expected) || self::fileManifest($source) !== $expected) throw new \RuntimeException('产物校验失败');
            if (realpath($source) === realpath($target)) return true;
            $pending = root_path() . 'public/mp-weixin.pre-release-' . (string)$artifact['version'];
            if (realpath($source) !== realpath($pending)) throw new \RuntimeException('仅可提升当前版本的预发布产物');
            self::replaceFormalArtifact($source, $target, $expected);
            WechatArtifact::withoutGlobalScope()->where('id', '>', 0)->update(['promoted' => 0, 'update_time' => time()]);
            $artifact->save(['artifact_dir' => 'mp-weixin', 'promoted' => 1, 'update_time' => time()]); return true;
        } finally { SubmitLockService::release($lock); }
    }
    private static function replaceFormalArtifact(string $source, string $target, array $expected): void
    {
        $parent = dirname($target);
        $backup = $parent . '/.mp-weixin.backup-' . bin2hex(random_bytes(8));
        try {
            if (is_dir($target) && !rename($target, $backup)) throw new \RuntimeException('无法备份当前正式产物');
            if (!rename($source, $target)) {
                if (is_dir($backup)) @rename($backup, $target);
                throw new \RuntimeException('无法切换正式产物');
            }
            if (self::fileManifest($target) !== $expected) {
                @rename($target, $source);
                if (is_dir($backup)) @rename($backup, $target);
                throw new \RuntimeException('正式产物校验失败');
            }
            if (is_dir($backup)) self::removeTree($backup);
        } catch (\Throwable $e) {
            if (is_dir($backup) && !is_dir($target)) @rename($backup, $target);
            throw $e;
        }
    }
}
