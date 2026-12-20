<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_llm\agent;

use app\common\service\agent\tools\AgentToolRegistry;
use app\common\service\app\aigc_image\AigcImageService;
use app\common\service\app\aigc_video\AigcVideoService;
use app\common\service\power\MarketCatalogReadScope;

/**
 * Reviewed native tool catalog facade.
 *
 * Delegates capability discovery, schema, preparation, execution, query, and cancellation
 * to AgentToolRegistry so new tools only register one AgentToolProviderInterface adapter
 * in config/agent_tools.php without modifying core Agent orchestration.
 */
final class AgentCapabilityCatalog
{
    public const TYPES = [
        'aigc_image' => 'image',
        'aigc_video' => 'video',
        'aigc_music' => 'music',
        'aigc_fitting' => 'image',
        AgentSpeechTool::CODE => 'voice',
    ];

    /** Dynamic model preference buckets for all registered tools (including future extensions). */
    public static function modelTypes(): array
    {
        return AgentToolRegistry::modelTypes() + self::TYPES;
    }

    private static function creationConfig(int $tenant, string $code): array
    {
        $provider = AgentToolRegistry::get($code);
        if ($provider) {
            return ['option_config' => $provider->modelOptions($tenant)];
        }
        return MarketCatalogReadScope::remember(
            'agent-config:' . $tenant . ':' . $code,
            static fn(): array => $code === 'aigc_video'
                ? AigcVideoService::creationConfig($tenant)
                : AigcImageService::config($tenant)
        );
    }

    private static function speechModels(int $tenant): array
    {
        $provider = AgentToolRegistry::get(AgentSpeechTool::CODE);
        if ($provider) {
            return $provider->modelOptions($tenant);
        }
        return MarketCatalogReadScope::remember(
            'agent-speech:' . $tenant,
            static fn(): array => AgentSpeechTool::models($tenant)
        );
    }

    /** Read once while assembling this response; never cache authorization or admission across requests. */
    public static function configuration(int $tenant, int $user): array
    {
        return MarketCatalogReadScope::run(static function () use ($tenant, $user): array {
            $tools = self::all($tenant, $user);
            $displays = [];
            if (AgentWorkspaceScope::app() !== 'aigc_canvas') {
                foreach (array_unique(array_merge(['aigc_llm'], array_keys($tools))) as $code) {
                    $displays[$code] = \app\common\service\app\AppDisplayConfigService::skillPreview(
                        $tenant,
                        $code === 'speech_synthesis' ? 'aigc_llm' : $code
                    );
                }
            }
            $configuration = [
                'preferences' => AgentStore::preferences($tenant, $user),
                'models' => self::models($tenant),
                'tools' => array_values($tools),
                'tool_descriptors' => AgentToolRegistry::clientDescriptors($tenant, $user),
                'skill_displays' => $displays,
                'skill_configs' => AgentSkillConfigService::forTools($tenant, array_keys($tools), true),
            ];
            if (AgentWorkspaceScope::app() === 'aigc_llm' && !\app\common\service\app\aigc_word\Templates::allowed($tenant, $user)) {
                $configuration['skill_configs'] = array_values(array_filter(
                    $configuration['skill_configs'],
                    static fn($skill) => $skill['id'] !== 'document'
                ));
            }
            if ($skills = CreativeSkills::deskCatalogue($tenant, $configuration['skill_configs'])) {
                $configuration['creative_skills'] = $skills;
            }
            if (CreativeSkillBook::enabled($tenant)) {
                $configuration['creative_tools'] = CreativeToolRegistry::desk($tenant, $user, $tools);
                $configuration['project_versions'] = true;
                $configuration['task_budget'] = true;
            }
            if (($skills || CreativeSkillBook::enabled($tenant)) && CreativeProjects::enabled($tenant)) {
                $configuration['creative_projects'] = CreativeProjects::catalogue($tenant, $user);
            }
            return $configuration;
        });
    }

    /** Opt-in transport shape; retain full catalogues for server-side admission and older clients. */
    public static function presentationConfiguration(array $data): array
    {
        foreach ($data['tools'] ?? [] as $i => $tool) {
            unset($data['tools'][$i]['model_options']);
        }
        foreach (['image', 'video'] as $type) {
            if (empty($data['models'][$type]['channels'])) {
                continue;
            }
            unset($data['models'][$type]['models'], $data['models'][$type]['applications']);
        }
        return $data;
    }

    public static function schema(string $code): array
    {
        return AgentToolRegistry::require($code)->schema();
    }

    public static function assertSupported(string $code): void
    {
        AgentToolRegistry::require($code);
    }

    /** Single-entry counterpart to all(). Never enumerate other providers to authorize the selected skill. */
    public static function assertEntry(int $tenant, int $user, string $code, string $selection = ''): void
    {
        $provider = AgentToolRegistry::get($code);
        if (!$provider) {
            throw new \InvalidArgumentException('此工具暂不可用。');
        }
        $provider->assertEntry($tenant, $user, $selection);
    }

    public static function all(int $tenant, int $user): array
    {
        return AgentToolRegistry::available($tenant, $user);
    }

    public static function models(int $tenant): array
    {
        return MarketCatalogReadScope::run(static fn(): array => self::buildModels($tenant));
    }

    private static function buildModels(int $tenant): array
    {
        $text = AgentComposerSettings::textOptions($tenant);
        return ['text' => $text] + self::visualOptions($tenant) + [
            'music' => self::creationConfig($tenant, 'aigc_music')['option_config'] ?? [],
            'voice' => self::speechModels($tenant),
        ];
    }

    private static function visualOptions(int $tenant): array
    {
        return [
            'image' => self::creationConfig($tenant, 'aigc_image')['option_config'] ?? [],
            'video' => self::creationConfig($tenant, 'aigc_video')['option_config'] ?? [],
        ];
    }

    /** Snapshot only the defaults needed by a new run. Tool authorization and pricing stay live. */
    public static function withGenerationDefaults(int $tenant, array $preferences): array
    {
        if (($preferences['generation']['mode'] ?? '') === 'auto') {
            $visual = MarketCatalogReadScope::run(static fn() => self::visualOptions($tenant));
            foreach ($visual as $type => $options) {
                $preferences['models'][$type] = (string)($options['defaults']['channel'] ?? $options['defaults']['model'] ?? '');
            }
        }
        return self::withAudioDefaults($tenant, $preferences);
    }

    public static function withAudioDefaults(int $tenant, array $preferences): array
    {
        unset($preferences['models']['music'], $preferences['models']['voice']);
        $options = self::creationConfig($tenant, 'aigc_music')['option_config'] ?? [];
        $preferences['_audio_defaults'] = [
            'music' => (string)($options['defaults']['channel'] ?? ''),
            'speech' => AgentSpeechTool::defaultServices($tenant),
        ];
        return $preferences;
    }

    public static function describe(array $run, string $code): array
    {
        return AgentToolRegistry::require($code)->describe($run);
    }

    public static function prepare(array $run, string $code, array $params): array
    {
        return AgentToolRegistry::require($code)->prepare($run, $params);
    }

    public static function submit(array $prepared): array
    {
        $code = (string)($prepared['capability']['code'] ?? '');
        return AgentToolRegistry::require($code)->execute($prepared);
    }

    public static function query(array $run, string $code, int $taskId): array
    {
        $provider = AgentToolRegistry::get($code);
        if (!$provider) {
            throw new \InvalidArgumentException('未知任务类型');
        }
        return $provider->query($run, $taskId);
    }

    public static function cancel(array $run, string $code, int $taskId): bool
    {
        $provider = AgentToolRegistry::get($code);
        return $provider ? $provider->cancel($run, $taskId) : false;
    }
}
