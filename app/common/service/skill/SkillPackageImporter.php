<?php
declare(strict_types=1);

namespace app\common\service\skill;

use ZipArchive;

/**
 * Safe importer for third-party SKILL.md / Motion.md / DESIGN.md files and .zip skill packs.
 * Executable scripts (.sh/.py/.php/.js/.exe/etc.) are NEVER extracted or executed on the host.
 */
final class SkillPackageImporter
{
    public const MAX_ZIP_ENTRIES = 100;
    public const MAX_ZIP_TOTAL_BYTES = 5242880; // 5 MB uncompressed total

    private const BLOCKED_EXTENSIONS = [
        'sh', 'bash', 'zsh', 'fish', 'py', 'pyc', 'php', 'phtml', 'phar',
        'rb', 'pl', 'exe', 'dll', 'so', 'dylib', 'bin', 'bat', 'cmd', 'ps1',
        'vbs', 'js', 'mjs', 'cjs', 'ts', 'tsx', 'jsx', 'jar', 'class',
    ];

    private const ALLOWED_STATIC_EXTENSIONS = [
        'md', 'txt', 'json', 'yaml', 'yml', 'html', 'css', 'svg',
        'png', 'jpg', 'jpeg', 'webp', 'gif',
    ];

    /**
     * Parse and validate a raw Markdown skill document for import.
     *
     * @param array<string, mixed> $overrides Optional explicit overrides (app_code, code, name, category, summary)
     * @return array<string, mixed>
     */
    public static function fromMarkdown(string $rawMarkdown, array $overrides = []): array
    {
        if (strlen($rawMarkdown) > SkillMarkdownParser::MAX_CONTENT_BYTES) {
            throw new \InvalidArgumentException('SKILL.md 文件过大，单文件不能超过 256 KB。');
        }
        if (trim($rawMarkdown) === '') {
            throw new \InvalidArgumentException('Skill 内容不能为空。');
        }

        $parsed = SkillMarkdownParser::parse($rawMarkdown);
        $meta = $parsed['meta'];
        $body = $parsed['body'];
        if ($body === '') {
            throw new \InvalidArgumentException('Skill 正文不能为空。');
        }

        $rawAppCode = trim((string)($overrides['app_code'] ?? $meta['app_code'] ?? '*'));
        $appCode = SkillMarkdownParser::isValidAppCode($rawAppCode) ? $rawAppCode : '*';

        $rawCode = (string)($overrides['code'] ?? $meta['code'] ?? $meta['name'] ?? '');
        $code = SkillMarkdownParser::normalizeCode($rawCode);
        if ($code === '') {
            $code = 'skill_' . substr(md5($body), 0, 8);
        }

        $name = trim((string)($overrides['name'] ?? $meta['name'] ?? $code));
        $category = trim((string)($overrides['category'] ?? $meta['category'] ?? '导入'));
        $summary = mb_substr(trim((string)($overrides['summary'] ?? $meta['summary'] ?? '')), 0, 500, 'UTF-8');
        $version = trim((string)($overrides['version'] ?? $meta['version'] ?? '1.0.0'));

        $risk = SkillMarkdownParser::scanContentRisks($body);
        $hasWarnings = $risk['risk_status'] !== 'clean';

        return [
            'app_code' => $appCode,
            'code' => $code,
            'name' => mb_substr($name, 0, 128, 'UTF-8'),
            'category' => mb_substr($category, 0, 64, 'UTF-8'),
            'summary' => $summary,
            'content_md' => $body,
            'source' => 'import',
            'source_path' => (string)($overrides['source_url'] ?? 'markdown_import'),
            'version' => mb_substr($version, 0, 32, 'UTF-8'),
            // Default imported skills with warnings to disabled (pending review)
            'status' => $hasWarnings ? 0 : (int)($overrides['status'] ?? 0),
            'risk_status' => $risk['risk_status'],
            'meta_json' => [
                'author' => (string)($meta['author'] ?? $overrides['author'] ?? ''),
                'license' => (string)($meta['license'] ?? $overrides['license'] ?? ''),
                'source_url' => (string)($overrides['source_url'] ?? $meta['source_url'] ?? ''),
                'tags' => is_array($meta['tags'] ?? null) ? array_values($meta['tags']) : [],
                'warnings' => $risk['warnings'],
                'blocked_files' => [],
                'static_files' => [],
            ],
        ];
    }

    /**
     * Safely inspect and import a .zip Skill package in memory.
     * Never writes executables to disk; rejects path traversal and zip bombs.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    public static function fromZip(string $zipPath, array $overrides = []): array
    {
        if (!class_exists(ZipArchive::class)) {
            throw new \RuntimeException('服务器未启用 PHP zip 扩展，暂不支持导入压缩包。');
        }
        if (!is_file($zipPath) || !is_readable($zipPath)) {
            throw new \InvalidArgumentException('压缩包文件不存在或不可读。');
        }

        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new \InvalidArgumentException('无法打开 ZIP 压缩包，请确认文件未损坏。');
        }

        try {
            $count = $zip->numFiles;
            if ($count <= 0) {
                throw new \InvalidArgumentException('压缩包为空。');
            }
            if ($count > self::MAX_ZIP_ENTRIES) {
                throw new \InvalidArgumentException('压缩包内文件过多（最多 ' . self::MAX_ZIP_ENTRIES . ' 个）。');
            }

            $totalBytes = 0;
            $skillMdContent = null;
            $skillMdPath = '';
            $blockedFiles = [];
            $staticFiles = [];

            for ($i = 0; $i < $count; $i++) {
                $stat = $zip->statIndex($i);
                if (!is_array($stat)) {
                    continue;
                }
                $entryName = str_replace('\\', '/', (string)$stat['name']);
                if ($entryName === '' || str_ends_with($entryName, '/')) {
                    continue;
                }
                // Guard against zip-slip traversal and hidden OS metadata
                if (str_contains($entryName, '..') || str_starts_with($entryName, '/') || str_contains($entryName, '__MACOSX/')) {
                    $blockedFiles[] = $entryName;
                    continue;
                }

                $size = (int)($stat['size'] ?? 0);
                $totalBytes += $size;
                if ($totalBytes > self::MAX_ZIP_TOTAL_BYTES) {
                    throw new \InvalidArgumentException('压缩包解压后体积超过 5 MB 上限。');
                }

                $ext = strtolower((string)pathinfo($entryName, PATHINFO_EXTENSION));
                if (in_array($ext, self::BLOCKED_EXTENSIONS, true)) {
                    $blockedFiles[] = $entryName;
                    continue;
                }
                if (!in_array($ext, self::ALLOWED_STATIC_EXTENSIONS, true)) {
                    $blockedFiles[] = $entryName;
                    continue;
                }

                $baseName = strtolower((string)basename($entryName));
                if ($skillMdContent === null && in_array($baseName, ['skill.md', 'motion.md', 'design.md'], true)) {
                    $content = $zip->getFromIndex($i);
                    if (is_string($content) && trim($content) !== '') {
                        $skillMdContent = $content;
                        $skillMdPath = $entryName;
                    }
                } else {
                    $staticFiles[] = $entryName;
                }
            }

            if ($skillMdContent === null) {
                throw new \InvalidArgumentException('压缩包内未找到 SKILL.md、Motion.md 或 DESIGN.md 主规范文件。');
            }

            $payload = self::fromMarkdown($skillMdContent, $overrides);
            $metaJson = is_array($payload['meta_json'] ?? null) ? $payload['meta_json'] : [];
            $metaJson['blocked_files'] = array_values($blockedFiles);
            $metaJson['static_files'] = array_values($staticFiles);
            $metaJson['entry_file'] = $skillMdPath;

            if (!empty($blockedFiles)) {
                $warnings = is_array($metaJson['warnings'] ?? null) ? $metaJson['warnings'] : [];
                $warnings[] = [
                    'code' => 'blocked_zip_entries',
                    'label' => '压缩包内包含可执行脚本或不支持的文件，已安全拦截未导入执行',
                    'match' => implode(', ', array_slice($blockedFiles, 0, 5)),
                ];
                $metaJson['warnings'] = $warnings;
                $payload['risk_status'] = 'warning';
                $payload['status'] = 0; // Require manual review before enabling
            }

            $payload['source_path'] = $skillMdPath;
            $payload['meta_json'] = $metaJson;
            return $payload;
        } finally {
            $zip->close();
        }
    }
}
