<?php

namespace app\common\service\wechat;

/**
 * HTTP client for WeChat Mini Program Subscribe Message APIs (wxaapi/newtmpl/* and subscribe/send).
 * Automatically handles both authorized and manual access_token retrieval and token-expiry retry.
 */
final class MnpSubscribeWechatClient
{
    private const API_BASE = 'https://api.weixin.qq.com/';

    /** @var callable|null */
    private static $transportHook = null;

    public static function setTransportHook(?callable $hook): void
    {
        self::$transportHook = $hook;
    }

    public static function hasTransportHook(): bool
    {
        return self::$transportHook !== null;
    }

    public static function getCategory(int $tenantId): array
    {
        $res = self::call($tenantId, 'wxaapi/newtmpl/getcategory', 'GET');
        return array_values((array)($res['data'] ?? []));
    }

    public static function getMyTemplates(int $tenantId): array
    {
        $res = self::call($tenantId, 'wxaapi/newtmpl/gettemplate', 'GET');
        return array_values((array)($res['data'] ?? []));
    }

    public static function getPubTemplateTitles(int $tenantId, array $categoryIds, int $start = 0, int $limit = 30): array
    {
        $ids = implode(',', array_values(array_filter(array_map('strval', $categoryIds), static fn($v) => $v !== '')));
        if ($ids === '') {
            return ['count' => 0, 'data' => []];
        }
        $res = self::call($tenantId, 'wxaapi/newtmpl/getpubtemplatetitles', 'GET', [
            'ids' => $ids,
            'start' => max(0, $start),
            'limit' => min(30, max(1, $limit)),
        ]);
        return [
            'count' => (int)($res['count'] ?? 0),
            'data' => array_values((array)($res['data'] ?? [])),
        ];
    }

    public static function getPubTemplateKeywords(int $tenantId, string $tid): array
    {
        $res = self::call($tenantId, 'wxaapi/newtmpl/getpubtemplatekeywords', 'GET', ['tid' => $tid]);
        return array_values((array)($res['data'] ?? []));
    }

    public static function addTemplate(int $tenantId, string $tid, array $kidList, string $sceneDesc = ''): string
    {
        $kids = array_values(array_unique(array_filter(array_map('intval', $kidList), static fn($v) => $v > 0)));
        if (count($kids) < 2 || count($kids) > 5) {
            throw new \InvalidArgumentException('微信要求每个模板选择 2~5 个关键词');
        }
        $payload = [
            'tid' => $tid,
            'kidList' => $kids,
        ];
        if (trim($sceneDesc) !== '') {
            $payload['sceneDesc'] = mb_substr(trim($sceneDesc), 0, 15, 'UTF-8');
        }
        $res = self::call($tenantId, 'wxaapi/newtmpl/addtemplate', 'POST', [], $payload);
        $priTmplId = trim((string)($res['priTmplId'] ?? ''));
        if ($priTmplId === '') {
            throw new \RuntimeException('微信未返回模板 ID（priTmplId）');
        }
        return $priTmplId;
    }

    public static function deleteTemplate(int $tenantId, string $priTmplId): void
    {
        if (trim($priTmplId) === '') {
            throw new \InvalidArgumentException('模板 ID 不能为空');
        }
        self::call($tenantId, 'wxaapi/newtmpl/deltemplate', 'POST', [], ['priTmplId' => trim($priTmplId)]);
    }

    /**
     * Sends a subscribe message. Returns raw decoded WeChat JSON so callers can inspect errcode (e.g. 43101).
     */
    public static function sendSubscribeMessage(int $tenantId, array $payload): array
    {
        return self::call($tenantId, 'cgi-bin/message/subscribe/send', 'POST', [], $payload, false);
    }

    private static function call(
        int $tenantId,
        string $path,
        string $method = 'GET',
        array $query = [],
        array $body = [],
        bool $throwOnWechatError = true
    ): array {
        $attempt = 0;
        while ($attempt < 2) {
            $attempt++;
            $tokenInfo = MnpSubscribeTokenService::accessToken($tenantId, $attempt > 1);
            $mode = (string)($tokenInfo['mode'] ?? '');
            $fullQuery = array_merge($query, ['access_token' => (string)$tokenInfo['access_token']]);
            $url = self::API_BASE . ltrim($path, '/') . '?' . http_build_query($fullQuery);

            $res = self::httpRequest($url, $method, $body, $path, $tenantId);
            $errcode = (int)($res['errcode'] ?? 0);
            if ($errcode === 0) {
                return $res;
            }
            // Retry once with forced fresh token on expired token errors
            if ($attempt === 1 && in_array($errcode, [40001, 42001], true)) {
                continue;
            }
            if (!$throwOnWechatError) {
                return $res;
            }
            throw new \RuntimeException(
                MnpSubscribeTokenService::translateWechatError($errcode, (string)($res['errmsg'] ?? ''), $mode),
                $errcode
            );
        }
        return [];
    }

    private static function httpRequest(string $url, string $method, array $body, string $path, int $tenantId): array
    {
        if (self::$transportHook !== null) {
            return (array)(self::$transportHook)($path, $method, $body, $url, $tenantId);
        }
        $ch = curl_init($url);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json; charset=utf-8'],
        ];
        if (strtoupper($method) === 'POST') {
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = json_encode($body ?: new \stdClass(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        $curlErr = curl_error($ch);
        curl_close($ch);
        if ($raw === false) {
            throw new \RuntimeException('请求微信订阅消息接口失败：' . ($curlErr ?: '网络异常'));
        }
        $decoded = json_decode((string)$raw, true);
        if (!is_array($decoded)) {
            throw new \RuntimeException('微信订阅消息接口响应非有效 JSON');
        }
        return $decoded;
    }
}
