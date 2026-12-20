<?php
declare(strict_types=1);

namespace app\common\service\skill;

/**
 * Pure-PHP parser, validator, and basic safety scanner for standard SKILL.md files.
 */
final class SkillMarkdownParser
{
    public const MAX_CONTENT_BYTES = 262144; // 256 KB per SKILL.md

    /**
     * Validate a skill code (safe for DB unique keys and filesystem paths).
     */
    public static function isValidCode(string $code): bool
    {
        return (bool)preg_match('/^[a-z0-9][a-z0-9_-]{1,63}$/', $code);
    }

    /**
     * Validate an app_code scope ('*' for global shared skills, or lowercase snake_case app code).
     */
    public static function isValidAppCode(string $appCode): bool
    {
        if ($appCode === '*') {
            return true;
        }
        return (bool)preg_match('/^[a-z][a-z0-9_]{1,63}$/', $appCode);
    }

    /**
     * Normalize an arbitrary string into a safe skill code candidate.
     */
    public static function normalizeCode(string $raw): string
    {
        $slug = strtolower(trim($raw));
        $slug = (string)preg_replace('/[^a-z0-9_-]+/', '_', $slug);
        $slug = trim($slug, '_-');
        if ($slug === '') {
            return '';
        }
        if (strlen($slug) > 64) {
            $slug = substr($slug, 0, 64);
            $slug = rtrim($slug, '_-');
        }
        return self::isValidCode($slug) ? $slug : '';
    }

    /**
     * Parse YAML-like frontmatter and Markdown body from a SKILL.md string.
     *
     * @return array{meta: array<string, mixed>, body: string}
     */
    public static function parse(string $raw): array
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $raw);
        $normalized = (string)preg_replace('/^\xEF\xBB\xBF/', '', $normalized);
        $meta = [];
        $body = trim($normalized);

        if (preg_match('/\A---\n(.*?)\n---(?:\n(.*)|\z)/s', $normalized, $matches)) {
            $frontmatter = $matches[1];
            $body = trim($matches[2] ?? '');
            $meta = self::parseSimpleYaml($frontmatter);
        }

        // Normalize common third-party frontmatter aliases
        if (empty($meta['summary']) && !empty($meta['description'])) {
            $meta['summary'] = (string)$meta['description'];
        }
        if (empty($meta['app_code']) && !empty($meta['app'])) {
            $meta['app_code'] = (string)$meta['app'];
        }
        if (empty($meta['app_code'])) {
            $meta['app_code'] = '*';
        }
        if (empty($meta['version'])) {
            $meta['version'] = '1.0.0';
        }

        return [
            'meta' => $meta,
            'body' => $body,
        ];
    }

    /**
     * Lightweight risk scanner for imported/third-party SKILL.md instructions.
     * Flags prompt-injection attempts, secret exfiltration, and unsafe host execution hints.
     *
     * @return array{risk_status: string, warnings: array<int, array{code: string, label: string, match: string}>}
     */
    public static function scanContentRisks(string $markdown): array
    {
        $rules = [
            [
                'code' => 'prompt_override',
                'label' => '包含覆盖系统指令的疑似提示词注入表述',
                'pattern' => '/\b(ignore\s+(all\s+)?previous\s+instructions|disregard\s+(all\s+)?system|override\s+system\s+prompt|you\s+are\s+now\s+dan)\b/i',
            ],
            [
                'code' => 'secret_access',
                'label' => '涉及敏感配置或密钥读取',
                'pattern' => '/(\.env\b|APP_KEY|DB_PASSWORD|AWS_SECRET|OPENAI_API_KEY|\/etc\/passwd|id_rsa|ssh_key)/i',
            ],
            [
                'code' => 'destructive_shell',
                'label' => '包含高危系统命令表述（SaaS 环境下严禁在宿主机执行）',
                'pattern' => '/\b(rm\s+-rf|curl\s+[^|\n]+\|\s*(sh|bash)|wget\s+[^|\n]+\|\s*(sh|bash)|chmod\s+777|sudo\s+|nc\s+-e)\b/i',
            ],
            [
                'code' => 'data_exfiltration',
                'label' => '包含疑似外传数据或反弹连接指令',
                'pattern' => '/\b(exfiltrate|reverse\s+shell|send\s+(all\s+)?(secrets|credentials|tokens)\s+to)\b/i',
            ],
        ];

        $warnings = [];
        foreach ($rules as $rule) {
            if (preg_match($rule['pattern'], $markdown, $m)) {
                $warnings[] = [
                    'code' => $rule['code'],
                    'label' => $rule['label'],
                    'match' => mb_substr(trim((string)$m[0]), 0, 80, 'UTF-8'),
                ];
            }
        }

        return [
            'risk_status' => empty($warnings) ? 'clean' : 'warning',
            'warnings' => $warnings,
        ];
    }

    /**
     * Minimal key-value YAML parser supporting strings, quotes, booleans, numbers, and inline arrays.
     *
     * @return array<string, mixed>
     */
    private static function parseSimpleYaml(string $yaml): array
    {
        $result = [];
        $lines = explode("\n", $yaml);
        $currentListKey = null;

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }

            // Bullet list item under previous key
            if ($currentListKey !== null && preg_match('/^-\s+(.*)$/', $trimmed, $lm)) {
                $result[$currentListKey][] = self::unquoteScalar(trim($lm[1]));
                continue;
            }

            $currentListKey = null;
            if (!preg_match('/^([a-zA-Z0-9_-]+)\s*:\s*(.*)$/', $trimmed, $kv)) {
                continue;
            }

            $key = strtolower(trim($kv[1]));
            $val = trim($kv[2]);

            if ($val === '') {
                $result[$key] = [];
                $currentListKey = $key;
                continue;
            }

            // Inline JSON-like array: [a, b, c]
            if (str_starts_with($val, '[') && str_ends_with($val, ']')) {
                $inner = trim(substr($val, 1, -1));
                if ($inner === '') {
                    $result[$key] = [];
                } else {
                    $items = array_map(
                        static fn(string $item): mixed => self::unquoteScalar(trim($item)),
                        explode(',', $inner)
                    );
                    $result[$key] = array_values(array_filter($items, static fn($v) => $v !== ''));
                }
                continue;
            }

            $result[$key] = self::unquoteScalar($val);
        }

        return $result;
    }

    private static function unquoteScalar(string $value): mixed
    {
        $len = strlen($value);
        if ($len >= 2) {
            $first = $value[0];
            $last = $value[$len - 1];
            if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                return substr($value, 1, -1);
            }
        }
        $lower = strtolower($value);
        if ($lower === 'true') {
            return true;
        }
        if ($lower === 'false') {
            return false;
        }
        if (preg_match('/^-?\d+$/', $value)) {
            return (int)$value;
        }
        return $value;
    }
}
