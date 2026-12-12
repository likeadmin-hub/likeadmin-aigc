<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

use app\common\service\app\AppAccessService;
use DOMDocument;
use DOMElement;
use InvalidArgumentException;
use think\facade\Cache;

final class PptCommunity
{
    private const ENDPOINT = 'https://api.presenton.ai/api/v3/community/presentations';
    private const MAX_BYTES = 6000000;
    private const MAX_CONTEXT = 90000;
    private const PAGE_SIZE = 8;
    private const UNAVAILABLE = '社区设计暂时无法读取，可重试或继续无参考创作';

    private static function requireAccess(int $tenant, int $user): void
    {
        if (!PptPolicy::communityEnabled() || !in_array('smart', PptPolicy::detail($tenant)['modes'], true)
            || $user < 1 || AppAccessService::assertTenantCanUse($tenant, PptStudio::CODE, $user)) {
            throw new InvalidArgumentException('当前未开放社区设计参考');
        }
    }

    private static function get(string $suffix): array
    {
        $body = '';
        $request = curl_init(self::ENDPOINT.$suffix);
        curl_setopt_array($request, [
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 10, CURLOPT_ENCODING => '',
            CURLOPT_USERAGENT => 'Presenton-Open-Source/1.0', CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_WRITEFUNCTION => static function ($request, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > self::MAX_BYTES) return 0;
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        try {
            $ok = curl_exec($request);
            $status = curl_getinfo($request, CURLINFO_RESPONSE_CODE);
        } finally {
            curl_close($request);
        }
        if ($status === 404) throw new InvalidArgumentException('该社区设计已下架，请重新选择');
        $data = $ok && $status === 200 ? json_decode($body, true) : null;
        if (!is_array($data)) throw new InvalidArgumentException(self::UNAVAILABLE);
        return $data;
    }

    public static function gallery(int $tenant, int $user, int $page, string $sort, array $filters = []): array
    {
        self::requireAccess($tenant, $user);
        if ($page < 1 || $page > 5000 || !in_array($sort, ['priority','created_at','views','likes'], true)) {
            throw new InvalidArgumentException('无效的社区设计筛选条件');
        }
        $query = ['page'=>$page, 'page_size'=>self::PAGE_SIZE, 'order_by'=>$sort, 'order'=>($filters['order'] ?? '') === 'asc' ? 'asc' : 'desc'];
        foreach (['views','views_gt','views_lt','likes','likes_gt','likes_lt'] as $key) {
            if (!isset($filters[$key]) || $filters[$key] === '') continue;
            if (!is_scalar($filters[$key]) || !preg_match('/^[0-9]{1,9}$/D', (string)$filters[$key])) throw new InvalidArgumentException('无效的社区设计筛选条件');
            $query[$key] = (int)$filters[$key];
        }
        foreach (['created_at_gt','created_at_lt'] as $key) {
            if (empty($filters[$key])) continue;
            $value = $filters[$key];
            if (!is_string($value) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
                throw new InvalidArgumentException('无效的社区设计筛选条件');
            }
            $query[$key] = $value;
        }
        $key = 'ppt:community:list:v2:'.hash('sha256', http_build_query($query));
        $cached = Cache::get($key);
        if (is_array($cached)) return $cached;
        $data = self::get('?'.http_build_query($query));
        if (!is_array($data['results'] ?? null)) throw new InvalidArgumentException(self::UNAVAILABLE);
        $rows = [];
        foreach (array_slice($data['results'], 0, self::PAGE_SIZE) as $item) {
            if (!is_array($item) || (int)($item['id'] ?? 0) < 1) continue;
            $cover = self::design($item['slides'][0] ?? null, true);
            $rows[] = ['id'=>(int)$item['id'], 'title'=>mb_substr((string)($item['title'] ?? ''), 0, 160),
                'author'=>mb_substr((string)($item['created_by'] ?? ''), 0, 100), 'cover'=>$cover,
                'prompt'=>mb_substr((string)($item['prompt'] ?? ''), 0, 30000)];
        }
        $result = ['items'=>$rows, 'pages'=>max(1, min(5000, (int)($data['total_pages'] ?? 1)))];
        Cache::set($key, $result, 300);
        return $result;
    }

    public static function select(int $tenant, int $user, int $id, bool $preview = false): array
    {
        self::requireAccess($tenant, $user);
        if ($id < 1) throw new InvalidArgumentException('无效的社区设计');
        $data = self::get('/'.$id);
        if ((int)($data['id'] ?? 0) !== $id) throw new InvalidArgumentException(self::UNAVAILABLE);
        $snapshot = self::snapshot($data);
        $token = bin2hex(random_bytes(16));
        Cache::set("ppt:community:selection:$tenant:$user:$token", $snapshot, 86400);
        $selection = ['token'=>$token, 'title'=>$snapshot['title'], 'id'=>$id];
        if ($preview) {
            $pages = [];
            $length = 0;
            foreach (array_slice($data['slides'], 0, PptDeck::MAX_PAGES) as $raw) {
                $page = self::design($raw, true);
                if ($page === '') continue;
                $length += strlen($page);
                if ($length > 900000) break;
                $pages[] = $page;
            }
            $selection['pages'] = $pages;
        }
        return $selection;
    }

    public static function selected(int $tenant, int $user, mixed $token): array
    {
        self::requireAccess($tenant, $user);
        $snapshot = is_string($token) && preg_match('/^[a-f0-9]{32}$/D', $token)
            ? Cache::get("ppt:community:selection:$tenant:$user:$token") : null;
        if (!is_array($snapshot)) throw new InvalidArgumentException('设计参考已过期，请重新选择或移除参考');
        return $snapshot;
    }

    public static function snapshot(array $data): array
    {
        $slides = [];
        $length = 0;
        foreach (array_slice(is_array($data['slides'] ?? null) ? $data['slides'] : [], 0, 6) as $raw) {
            $html = self::design($raw, false);
            if ($html === '' || $length + strlen($html) > self::MAX_CONTEXT) continue;
            $slides[] = $html;
            $length += strlen($html);
        }
        if (!$slides) throw new InvalidArgumentException('该社区设计没有可用的参考页');
        return ['id'=>(int)$data['id'], 'title'=>mb_substr((string)($data['title'] ?? ''), 0, 160), 'slides'=>$slides];
    }

    // Rebuild a passive subset. Model references retain geometry and type treatments only.
    private static function design(mixed $raw, bool $preview): string
    {
        if (!is_string($raw) || $raw === '' || strlen($raw) > 350000) return '';
        $dom = new DOMDocument();
        $dom->loadHTML('<meta charset="utf-8">'.$raw, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $section = $dom->getElementsByTagName('section')->item(0);
        if (!$section) return '';
        $result = new DOMDocument('1.0', 'UTF-8');
        $root = self::copyElement($section, $result, $preview);
        $html = $result->saveHTML($root);
        return strlen($html) <= self::MAX_CONTEXT ? $html : '';
    }

    private static function copyElement(DOMElement $node, DOMDocument $result, bool $preview): DOMElement
    {
        $copy = $result->createElement($node->tagName);
        $classes = preg_split('/\s+/', $node->getAttribute('class'), -1, PREG_SPLIT_NO_EMPTY);
        $classes = array_filter($classes, static fn($c) => strlen($c) < 100 && preg_match('/^[a-zA-Z0-9_#.%\[\]\/,:-]+$/D', $c));
        if ($classes) $copy->setAttribute('class', implode(' ', $classes));
        $styles = [];
        foreach (explode(';', $node->getAttribute('style')) as $rule) {
            if (preg_match('~^\s*((?:color|background(?:-color)?|font(?:-[a-z]+)?|line-height|letter-spacing|text-[a-z]+|display|position|inset|top|left|right|bottom|width|height|min-[a-z]+|max-[a-z]+|padding(?:-[a-z]+)?|margin(?:-[a-z]+)?|border(?:-[a-z-]+)?|gap|flex(?:-[a-z]+)?|grid-[a-z-]+|align-items|justify-content|opacity))\s*:\s*([\w .,#%\x27"()-]{1,128})\s*$~iD', $rule, $m)
                && !preg_match('~url\s*\(|expression\s*\(~i', $m[2])) $styles[] = $m[1].':'.$m[2];
        }
        if ($styles) $copy->setAttribute('style', implode(';', $styles));
        $allowed = ['section','article','header','footer','main','aside','div','p','span','h1','h2','h3','h4','h5','h6','strong','b','em','i','small','ul','ol','li','table','thead','tbody','tr','th','td','br','hr','figure','figcaption'];
        foreach ($node->childNodes as $child) {
            if ($child->nodeType === XML_TEXT_NODE && trim($child->nodeValue) !== '') {
                $copy->appendChild($result->createTextNode($preview ? mb_substr($child->nodeValue, 0, 300) : 'Aa'));
            } elseif ($child instanceof DOMElement && in_array($child->tagName, $allowed, true)) {
                $copy->appendChild(self::copyElement($child, $result, $preview));
            }
        }
        return $copy;
    }
}
