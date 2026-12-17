<?php

namespace app\common\command;

use app\common\service\ai\AiTaskJobService;
use app\common\service\app\aigc_ppt\WorkerSource;
use app\common\service\app\aigc_short_drama\ShortDramaCanvasPosterJobService;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

class AiTaskWorker extends Command
{
    protected function configure(): void
    {
        $this->setName('ai:task-worker')
            ->setDescription('处理 AI 异步结果、转存和结算任务')
            ->addOption('app', null, Option::VALUE_OPTIONAL, '只处理指定应用的结果任务', '')
            ->addOption('ppt-live', null, Option::VALUE_NONE, '只领取 PPT 执行中追问')
            ->addOption('once', null, Option::VALUE_NONE, 'Process one result batch')
            ->addOption('consumption', null, Option::VALUE_REQUIRED, 'Restrict to one owned consumption', 0)
            ->addOption('tenant', null, Option::VALUE_REQUIRED, 'Owner tenant for a scoped consumption', 0)
            ->addOption('user', null, Option::VALUE_REQUIRED, 'Owner user for a scoped consumption', 0)
            ->addOption('worker', null, Option::VALUE_OPTIONAL, 'Worker 类型', 'result')
            ->addOption('sleep', null, Option::VALUE_OPTIONAL, '空队列休眠秒数', 1)
            ->addOption('lease', null, Option::VALUE_OPTIONAL, '任务租约秒数', 90)
            ->addOption('batch', null, Option::VALUE_OPTIONAL, '单轮领取数量', 20);
    }

    protected function execute(Input $input, Output $output): int
    {
        if ((string)$input->getOption('worker') !== 'result') {
            $output->writeln('Only result worker is supported.');
            return 1;
        }
        $appCode = trim((string)$input->getOption('app'));
        if ($appCode !== '' && !preg_match('/^[a-z][a-z0-9_]*$/D', $appCode)) { $output->writeln('Invalid app code.'); return 1; }
        $pptLive=(bool)$input->getOption('ppt-live');
        if ($pptLive) {
            if (!in_array($appCode,['','aigc_ppt'],true)) throw new \InvalidArgumentException('Invalid PPT worker scope');
            $appCode='aigc_ppt';
        }
        $scope=[];
        foreach(['consumption','tenant','user'] as $key){
            $value=filter_var($input->getOption($key),FILTER_VALIDATE_INT);
            if($value===false || $value<0)throw new \InvalidArgumentException('Invalid result worker scope');
            $scope[$key]=$value;
        }
        $consumptionId=$scope['consumption'];
        if ($pptLive && $consumptionId) throw new \InvalidArgumentException('PPT questions do not claim consumption jobs');
        if($consumptionId || $scope['tenant'] || $scope['user']){
            if(!$consumptionId || !$scope['tenant'] || !$scope['user'])throw new \InvalidArgumentException('Scoped consumption requires tenant and user');
            $consumption=\app\common\model\ai\AiConsumptionLog::where(['id'=>$consumptionId,'tenant_id'=>$scope['tenant'],'user_id'=>$scope['user']])->findOrEmpty();
            if($consumption->isEmpty() || ($appCode!=='' && $appCode!==(string)$consumption['app_code']))throw new \InvalidArgumentException('Consumption does not belong to requested scope');
            // Transfer jobs bind an asset rather than app_task_id; the consumption owns both.
            $appCode='';
        }
        $sleep = max(1, (int)$input->getOption('sleep'));
        $lease = max(10, (int)$input->getOption('lease'));
        $batch = max(1, min(100, (int)$input->getOption('batch')));
        $worker = gethostname() . ':' . getmypid();
        $pptSource = !$consumptionId && !$input->getOption('once') && in_array($appCode, ['', 'aigc_ppt'], true)
            ? WorkerSource::watch(false) : null;
        $running = true;
        $clipSweepAt = 0;
        $stop = static function () use (&$running): void { $running = false; };
        if (function_exists('pcntl_signal')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGTERM, $stop);
            pcntl_signal(SIGINT, $stop);
        }
        $output->writeln('AI result worker started: ' . $worker);
        try {
            while ($running) {
                if (function_exists('aigc_runtime_generation_changed') && \aigc_runtime_generation_changed()) {
                    $output->writeln('Runtime generation changed; worker drained and stopped.');
                    break;
                }
                // Inspect only between complete batches, never while holding a claim.
                if ($pptSource?->changed(time())) return WorkerSource::RELOAD;
                if (!$consumptionId && ($appCode === '' || $appCode === 'smart_clip') && time() >= $clipSweepAt) { \app\common\service\app\smart_clip\SmartClipTaskRuntime::sweep($batch); $clipSweepAt = time() + 30; }
                if (!$consumptionId && ($appCode === '' || $appCode === 'aigc_short_drama')) \app\common\service\app\aigc_short_drama\ShortDramaCanvasService::reconcilePendingRuns();
                if (!$consumptionId && $appCode === '') ShortDramaCanvasPosterJobService::recoverExpired();
                $jobs = AiTaskJobService::claim($worker, $lease, $batch, $appCode, $consumptionId, $pptLive);
                if ($jobs === []) {
                    if ($input->getOption('once')) break;
                    if ($consumptionId || $appCode !== '') { sleep($sleep); continue; }
                    $posterJobs = ShortDramaCanvasPosterJobService::claim($worker, max(180, $lease), 1);
                    foreach ($posterJobs as $posterJob) {
                        try {
                            ShortDramaCanvasPosterJobService::run($posterJob);
                            $output->writeln(sprintf('[poster:%d] success', (int)$posterJob['id']));
                        } catch (\Throwable $e) {
                            ShortDramaCanvasPosterJobService::retry($posterJob, $e);
                            $output->writeln(sprintf('[poster:%d] %s', (int)$posterJob['id'], $e->getMessage()));
                        }
                    }
                    if ($posterJobs !== []) {
                        continue;
                    }
                    sleep($sleep);
                    continue;
                }
                $output->writeln(sprintf('[worker] claimed %d job(s)', count($jobs)));
                foreach ($jobs as $job) {
                    $output->writeln(sprintf(
                        '[job:%d] start type=%s consumption=%d asset=%d attempts=%d',
                        (int)$job['id'],
                        (string)$job['job_type'],
                        (int)$job['consumption_id'],
                        (int)$job['result_asset_id'],
                        (int)$job['attempts']
                    ));
                    try {
                        $finished = AiTaskJobService::run($job);
                        if ($finished) {
                            AiTaskJobService::succeed($job);
                            $output->writeln(sprintf('[job:%d] success', (int)$job['id']));
                        } else {
                            $delay = AiTaskJobService::reschedule($job, 5);
                            $output->writeln(sprintf('[job:%d] waiting next_run_in=%ds', (int)$job['id'], $delay));
                        }
                    } catch (\Throwable $e) {
                        AiTaskJobService::retry($job, $e);
                        $output->writeln(sprintf('[job:%d] %s', (int)$job['id'], $e->getMessage()));
                    }
                }
                if (function_exists('aigc_runtime_generation_changed') && \aigc_runtime_generation_changed()) {
                    $output->writeln('Runtime generation changed; claimed task batch completed.');
                    break;
                }
                if ($input->getOption('once')) break;
                // Do not starve lightweight canvas previews while a tenant has
                // a sustained stream of provider-result jobs.
                foreach (!$consumptionId && $appCode === '' ? ShortDramaCanvasPosterJobService::claim($worker, max(180, $lease), 1) : [] as $posterJob) {
                    try {
                        ShortDramaCanvasPosterJobService::run($posterJob);
                        $output->writeln(sprintf('[poster:%d] success', (int)$posterJob['id']));
                    } catch (\Throwable $e) {
                        ShortDramaCanvasPosterJobService::retry($posterJob, $e);
                        $output->writeln(sprintf('[poster:%d] %s', (int)$posterJob['id'], $e->getMessage()));
                    }
                }
            }
        } finally {
            $pidFile = trim((string)getenv('AI_TASK_WORKER_PID_FILE'));
            if ($pidFile !== '' && is_file($pidFile) && trim((string)@file_get_contents($pidFile)) === (string)getmypid()) {
                @unlink($pidFile);
            }
        }
        $output->writeln('AI result worker stopped: ' . $worker);
        return 0;
    }
}
