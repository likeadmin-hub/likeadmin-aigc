<?php
declare(strict_types=1);

namespace app\common\service\agent\tools;

use app\common\service\agent\contract\AgentToolProviderInterface;
use InvalidArgumentException;

/**
 * Unified registry for all Home/Workspace Agent tools.
 *
 * Built-in and third-party/app-center tools register via config/agent_tools.php
 * (or programmatically via register()). Core Agent orchestration consumes this
 * registry instead of hardcoding per-tool switch/if chains.
 */
final class AgentToolRegistry
{
    /** @var array<string, AgentToolProviderInterface>|null */
    private static ?array $providers = null;

    /** @var array<string, AgentToolProviderInterface> */
    private static array $custom = [];

    private const REQUIRED_DESCRIPTOR_KEYS = [
        'code',
        'name',
        'description',
        'category',
        'execution_mode',
        'billing_mode',
        'output_kind',
        'version',
    ];

    /**
     * Register a tool provider at runtime (useful for plugins or isolated tests).
     */
    public static function register(AgentToolProviderInterface $provider): void
    {
        $descriptor = self::validateDescriptor($provider->descriptor());
        self::$custom[$descriptor['code']] = $provider;
        if (self::$providers !== null) {
            self::$providers[$descriptor['code']] = $provider;
        }
    }

    /**
     * Reset cached registry state (intended for tests).
     */
    public static function reset(): void
    {
        self::$providers = null;
        self::$custom = [];
    }

    /**
     * Return all registered tool providers keyed by tool code.
     *
     * @return array<string, AgentToolProviderInterface>
     */
    public static function all(): array
    {
        if (self::$providers !== null) {
            return self::$providers;
        }
        $loaded = [];
        $classes = (array)config('agent_tools.providers', []);
        if ($classes === []) {
            $classes = self::defaultProviderClasses();
        }
        foreach ($classes as $entry) {
            $provider = is_object($entry)
                ? $entry
                : (is_string($entry) && class_exists($entry) ? new $entry() : null);
            if (!$provider instanceof AgentToolProviderInterface) {
                continue;
            }
            $descriptor = self::validateDescriptor($provider->descriptor());
            $loaded[$descriptor['code']] = $provider;
        }
        foreach (self::$custom as $code => $provider) {
            $loaded[$code] = $provider;
        }
        self::$providers = $loaded;
        return self::$providers;
    }

    public static function has(string $code): bool
    {
        return isset(self::all()[$code]);
    }

    public static function get(string $code): ?AgentToolProviderInterface
    {
        return self::all()[$code] ?? null;
    }

    public static function require(string $code): AgentToolProviderInterface
    {
        $provider = self::get($code);
        if (!$provider) {
            throw new InvalidArgumentException('首页 Agent 不支持此工具；工作室应用不在可调用范围内');
        }
        return $provider;
    }

    /**
     * Return model preference bucket mapping (tool_code => model_type) for all registered tools.
     *
     * @return array<string, string>
     */
    public static function modelTypes(): array
    {
        $types = [];
        foreach (self::all() as $code => $provider) {
            $type = (string)($provider->descriptor()['model_type'] ?? '');
            if ($type !== '') {
                $types[$code] = $type;
            }
        }
        return $types;
    }

    /**
     * Return all tools available for the given tenant and user, formatted for Agent discovery and /config.
     *
     * @param array<string, mixed> $context
     * @return array<string, array<string, mixed>>
     */
    public static function available(int $tenantId, int $userId, array $context = []): array
    {
        $out = [];
        foreach (self::all() as $code => $provider) {
            try {
                if (!$provider->isAvailable($tenantId, $userId, $context)) {
                    continue;
                }
            } catch (InvalidArgumentException) {
                continue;
            }
            $desc = $provider->descriptor();
            $item = [
                'code' => $code,
                'name' => (string)$desc['name'],
                'description' => (string)$desc['description'],
                'category' => (string)$desc['category'],
                'execution_mode' => (string)$desc['execution_mode'],
                'billing_mode' => (string)$desc['billing_mode'],
                'output_kind' => (string)$desc['output_kind'],
                'input_types' => (array)($desc['input_types'] ?? ['text']),
                'supports_cancel' => (bool)($desc['supports_cancel'] ?? false),
                'schema' => $provider->schema(),
                'version' => (string)$desc['version'],
            ];
            $options = $provider->modelOptions($tenantId);
            if ($options !== []) {
                $item['model_options'] = $options;
            }
            $out[$code] = $item;
        }
        return $out;
    }

    /**
     * Lightweight descriptor map for frontend rendering (replaces hardcoded toolLabel tables).
     *
     * @return array<string, array<string, mixed>>
     */
    public static function clientDescriptors(int $tenantId, int $userId): array
    {
        $out = [];
        foreach (self::available($tenantId, $userId) as $code => $item) {
            $out[$code] = [
                'code' => $code,
                'name' => $item['name'],
                'description' => $item['description'],
                'category' => $item['category'],
                'execution_mode' => $item['execution_mode'],
                'billing_mode' => $item['billing_mode'],
                'output_kind' => $item['output_kind'],
                'supports_cancel' => $item['supports_cancel'],
                'version' => $item['version'],
            ];
        }
        return $out;
    }

    /**
     * Assemble concise prompt hints only for tools that are actually enabled.
     *
     * @param string[] $codes Optional allowlist of tool codes
     */
    public static function promptHints(int $tenantId, int $userId, array $codes = []): string
    {
        $hints = [];
        foreach (self::all() as $code => $provider) {
            if ($codes !== [] && !in_array($code, $codes, true)) {
                continue;
            }
            try {
                if (!$provider->isAvailable($tenantId, $userId)) {
                    continue;
                }
            } catch (InvalidArgumentException) {
                continue;
            }
            $hint = trim((string)($provider->descriptor()['prompt_hint'] ?? ''));
            if ($hint !== '') {
                $hints[] = '- ' . $provider->descriptor()['name'] . '(' . $code . ')：' . $hint;
            }
        }
        return implode("\n", $hints);
    }

    /**
     * Validate a tool provider's descriptor shape.
     *
     * @param array<string, mixed> $descriptor
     * @return array<string, mixed>
     */
    public static function validateDescriptor(array $descriptor): array
    {
        foreach (self::REQUIRED_DESCRIPTOR_KEYS as $key) {
            if (!isset($descriptor[$key]) || !is_string($descriptor[$key]) || trim($descriptor[$key]) === '') {
                throw new InvalidArgumentException("Agent tool descriptor missing required key: {$key}");
            }
        }
        if (!preg_match('/^[a-z][a-z0-9_]{1,63}$/', $descriptor['code'])) {
            throw new InvalidArgumentException('Agent tool code must match ^[a-z][a-z0-9_]{1,63}$');
        }
        if (!in_array($descriptor['execution_mode'], ['sync', 'async_job'], true)) {
            throw new InvalidArgumentException("Invalid Agent tool execution_mode for {$descriptor['code']}");
        }
        return $descriptor;
    }

    /** @return string[] */
    private static function defaultProviderClasses(): array
    {
        return [
            providers\ImageCreationToolProvider::class,
            providers\VideoCreationToolProvider::class,
            providers\MusicCreationToolProvider::class,
            providers\FittingToolProvider::class,
            providers\SpeechSynthesisToolProvider::class,
            providers\AudioTranscriptionToolProvider::class,
        ];
    }
}
