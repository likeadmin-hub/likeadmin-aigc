<?php
namespace app\common\command;

use app\common\service\app\AppRegistryService;
use app\common\service\app\aigc_depth_replication\{DepthJobs,DepthRuntime,DepthWorker};
use app\common\service\MediaBinaryService;
use think\console\{Command,Input,Output};
use think\console\input\Option;

final class DepthReplicationWorkerCommand extends Command
{
    protected function configure()
    {
        $this->setName('depth-replication:worker')
            ->addOption('once', null, Option::VALUE_NONE, 'Handle one queued job')
            ->addOption('check-installation', null, Option::VALUE_NONE, 'Check whether the site installed this application')
            ->addOption('check-media', null, Option::VALUE_NONE, 'Check the site media tool paths')
            ->setDescription('Analyze and relight owned videos');
    }

    protected function execute(Input $input, Output $output)
    {
        $once = $input->getOption('once');
        if ($input->getOption('check-installation')) {
            return AppRegistryService::isInstalled(DepthJobs::APP) ? 0 : 3;
        }
        if ($input->getOption('check-media')) {
            return MediaBinaryService::resolve('ffmpeg') && MediaBinaryService::resolve('ffprobe') ? 0 : 1;
        }
        $running = true;
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            $stop = static function () use (&$running): void { $running = false; };
            pcntl_signal(SIGTERM, $stop);
            pcntl_signal(SIGINT, $stop);
        }
        $verified = false;
        try {
            while ($running) {
                if (function_exists('aigc_runtime_generation_changed') && aigc_runtime_generation_changed()) break;
                $worked = false;
                $delay = 3;
                if (AppRegistryService::isInstalled(DepthJobs::APP)) {
                    try {
                        DepthRuntime::python();
                        if (!$verified) DepthWorker::verifyRuntime();
                        $verified = $once || DepthRuntime::startHeartbeat();
                    } catch (\Throwable $failure) {
                        DepthRuntime::stopHeartbeat();
                        $verified = false;
                        $output->writeln('Depth model runtime: ' . $failure->getMessage());
                    }
                    if ($verified && $running) $worked = DepthWorker::tick();
                    if (!$verified) $delay = 60;
                } else {
                    DepthRuntime::stopHeartbeat();
                    $verified = false;
                }
                if ($once) { $output->writeln('processed='.(int)$worked); break; }
                if (!$worked && $running) sleep($delay);
            }
        } finally {
            DepthRuntime::stopHeartbeat();
        }
        return 0;
    }
}
