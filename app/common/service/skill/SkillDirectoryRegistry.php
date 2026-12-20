<?php
declare(strict_types=1);

namespace app\common\service\skill;

/**
 * Discovers built-in SKILL.md files from standardized platform and app directories:
 * - Global shared skills: server/skills/<skill_code>/SKILL.md
 * - App-bundled skills:   server/app/apps/<app_code>/skills/<skill_code>/SKILL.md
 */
final class SkillDirectoryRegistry
{
    private string $serverRoot;

    public function __construct(?string $serverRoot = null)
    {
        $this->serverRoot = rtrim($serverRoot ?? dirname(__DIR__, 4), DIRECTORY_SEPARATOR);
    }

    /**
     * Scan all built-in skills (global shared + all installed app directories).
     *
     * @param string|null $filterAppCode When set and not '*', returns only that app's skills plus global '*' skills.
     * @return array<int, array<string, mixed>>
     */
    public function scanAll(?string $filterAppCode = null): array
    {
        $results = [];

        // 1. Global shared skills: server/skills/<code>/SKILL.md
        $globalRoot = $this->serverRoot . DIRECTORY_SEPARATOR . 'skills';
        foreach ($this->scanSkillRoot($globalRoot, '*') as $skill) {
            $results[] = $skill;
        }

        // 2. App-bundled skills: server/app/apps/<app_code>/skills/<code>/SKILL.md
        $appsRoot = $this->serverRoot . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'apps';
        if (is_dir($appsRoot)) {
            $appEntries = @scandir($appsRoot) ?: [];
            foreach ($appEntries as $appCode) {
                if ($appCode === '.' || $appCode === '..') {
                    continue;
                }
                if (!SkillMarkdownParser::isValidAppCode($appCode)) {
                    continue;
                }
                if ($filterAppCode !== null && $filterAppCode !== '*' && $filterAppCode !== $appCode) {
                    continue;
                }
                $appSkillRoot = $appsRoot . DIRECTORY_SEPARATOR . $appCode . DIRECTORY_SEPARATOR . 'skills';
                if (!is_dir($appSkillRoot)) {
                    continue;
                }
                foreach ($this->scanSkillRoot($appSkillRoot, $appCode) as $skill) {
                    $results[] = $skill;
                }
            }
        }

        return $results;
    }

    /**
     * Resolve a single built-in SKILL.md by app scope and code safely.
     * Checks app-bundled directory first, then global shared directory.
     *
     * @return array<string, mixed>|null
     */
    public function find(string $code, string $appCode = '*'): ?array
    {
        if (!SkillMarkdownParser::isValidCode($code) || !SkillMarkdownParser::isValidAppCode($appCode)) {
            return null;
        }

        if ($appCode !== '*') {
            $appRoot = $this->serverRoot . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'apps'
                . DIRECTORY_SEPARATOR . $appCode . DIRECTORY_SEPARATOR . 'skills';
            $found = $this->loadSkillFile($appRoot, $appCode, $code);
            if ($found !== null) {
                return $found;
            }
        }

        $globalRoot = $this->serverRoot . DIRECTORY_SEPARATOR . 'skills';
        return $this->loadSkillFile($globalRoot, '*', $code);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function scanSkillRoot(string $root, string $defaultAppCode): array
    {
        if (!is_dir($root)) {
            return [];
        }
        $entries = @scandir($root) ?: [];
        $skills = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if (!SkillMarkdownParser::isValidCode($entry)) {
                continue;
            }
            $item = $this->loadSkillFile($root, $defaultAppCode, $entry);
            if ($item !== null) {
                $skills[] = $item;
            }
        }
        return $skills;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function loadSkillFile(string $root, string $defaultAppCode, string $dirCode): ?array
    {
        $realRoot = realpath($root);
        if ($realRoot === false || !is_dir($realRoot)) {
            return null;
        }
        $filePath = $realRoot . DIRECTORY_SEPARATOR . $dirCode . DIRECTORY_SEPARATOR . 'SKILL.md';
        $realFile = realpath($filePath);
        if ($realFile === false || !is_file($realFile)) {
            return null;
        }
        // Strict boundary check against symlink escape / path traversal
        if (!str_starts_with($realFile, $realRoot . DIRECTORY_SEPARATOR)) {
            return null;
        }
        $size = @filesize($realFile);
        if ($size === false || $size > SkillMarkdownParser::MAX_CONTENT_BYTES) {
            return null;
        }
        $raw = @file_get_contents($realFile);
        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }

        $parsed = SkillMarkdownParser::parse($raw);
        $meta = $parsed['meta'];
        $code = isset($meta['code']) && SkillMarkdownParser::isValidCode((string)$meta['code'])
            ? (string)$meta['code']
            : $dirCode;
        $appCode = isset($meta['app_code']) && SkillMarkdownParser::isValidAppCode((string)$meta['app_code'])
            ? (string)$meta['app_code']
            : $defaultAppCode;
        // Directory placement is authoritative when scanning an app-bundled skill without explicit app_code
        if ($defaultAppCode !== '*' && (!isset($meta['app_code']) || $meta['app_code'] === '*')) {
            $appCode = $defaultAppCode;
        }

        $risk = SkillMarkdownParser::scanContentRisks($parsed['body']);
        $relativePath = ltrim(str_replace($this->serverRoot, '', $realFile), DIRECTORY_SEPARATOR);

        return [
            'id' => 0,
            'tenant_id' => 0,
            'app_code' => $appCode,
            'code' => $code,
            'name' => trim((string)($meta['name'] ?? $code)),
            'category' => trim((string)($meta['category'] ?? '通用')),
            'summary' => mb_substr(trim((string)($meta['summary'] ?? '')), 0, 500, 'UTF-8'),
            'content_md' => $parsed['body'],
            'source' => 'builtin',
            'source_path' => str_replace('\\', '/', $relativePath),
            'parent_id' => 0,
            'version' => trim((string)($meta['version'] ?? '1.0.0')),
            'is_public' => 1,
            'status' => 1,
            'risk_status' => $risk['risk_status'],
            'sort' => (int)($meta['sort'] ?? 0),
            'meta_json' => [
                'author' => (string)($meta['author'] ?? 'platform'),
                'license' => (string)($meta['license'] ?? 'Apache-2.0'),
                'tags' => is_array($meta['tags'] ?? null) ? array_values($meta['tags']) : [],
                'warnings' => $risk['warnings'],
            ],
        ];
    }
}
