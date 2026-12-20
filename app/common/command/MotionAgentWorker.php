<?php
declare(strict_types=1);

namespace app\common\command;

use app\common\service\app\aigc_motion\MotionAgentRunService;
use app\common\service\app\aigc_motion\MotionRenderQueueService;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

/**
 * Dedicated background worker for aigc_motion Agent turns.
 * Runs outside PHP-FPM's 100s timeout and only claims aigc_motion_agent jobs.
 */
final class MotionAgentWorker extends Command
{
    protected function configure(): void
    {
        $this->setName('aigc-motion:agent-worker')
            ->setDescription('Consume background aigc_motion Agent runs from la_ai_task_job')
            ->addOption('once', null, Option::VALUE_NONE, 'Process at most one pending job and exit')
            ->addOption('sleep-ms', null, Option::VALUE_OPTIONAL, 'Idle sleep milliseconds', 400);
    }

    protected function execute(Input $input, Output $output): int
    {
        $once = (bool)$input->getOption('once');
        $sleepUs = max(100, (int)$input->getOption('sleep-ms')) * 1000;
        $workerName = 'motion-agent-' . getmypid();

        if ($once) {
            $ran = MotionAgentRunService::claimAndRunOne($workerName)
                || MotionRenderQueueService::claimAndRunOne($workerName);
            $output->writeln($ran ? 'processed: 1' : 'processed: 0');
            return 0;
        }

        $output->writeln("[{$workerName}] started");
        while (true) {
            try {
                $ranAgent = MotionAgentRunService::claimAndRunOne($workerName);
                $ranRender = MotionRenderQueueService::claimAndRunOne($workerName);
                if (!$ranAgent && !$ranRender) {
                    usleep($sleepUs);
                }
            } catch (\Throwable $e) {
                $output->writeln("[{$workerName}] error: " . $e->getMessage());
                sleep(1);
            }
        }
    }
}
