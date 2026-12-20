<?php
declare(strict_types=1);

use app\common\service\agent\tools\providers\{
    AudioTranscriptionToolProvider,
    FittingToolProvider,
    ImageCreationToolProvider,
    MotionStudioToolProvider,
    MusicCreationToolProvider,
    SpeechSynthesisToolProvider,
    VideoCreationToolProvider,
};

/**
 * Standard Agent Tool Registry Configuration.
 *
 * To integrate a new tool into Home/Workspace Agent:
 * 1. Implement app\common\service\agent\contract\AgentToolProviderInterface
 *    (or extend AbstractAgentToolProvider).
 * 2. Append its class name to the 'providers' array below.
 *
 * See server/docs/agent-tool-integration-standard.md for the full contract.
 */
return [
    'providers' => [
        ImageCreationToolProvider::class,
        VideoCreationToolProvider::class,
        MusicCreationToolProvider::class,
        FittingToolProvider::class,
        SpeechSynthesisToolProvider::class,
        AudioTranscriptionToolProvider::class,
        MotionStudioToolProvider::class,
    ],
];
