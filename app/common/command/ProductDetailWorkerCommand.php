<?php
declare(strict_types=1);

namespace app\common\command;

use app\common\service\app\AppRegistryService;
use app\common\service\app\aigc_product_detail\{Projects, ProjectWorker};
use think\console\{Command, Input, Output};
use think\console\input\Option;

final class ProductDetailWorkerCommand extends Command
{
    protected function configure()
    {
        $this->setName('product-detail:worker')
            ->addOption('once', null, Option::VALUE_NONE, 'Process one queued job')
            ->setDescription('Render and export confirmed A+ detail projects');
    }

    protected function execute(Input $input, Output $output)
    {
        $directory = (string)getenv('AIGC_PRODUCT_DETAIL_LOG_DIR');
        if ($directory !== '' && is_dir($directory)) {
            $log = $this->app->config->get('log');
            $log['channels']['file']['path'] = $directory;
            $this->app->config->set($log, 'log');
        }
        $running = true;
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            $stop = static function () use (&$running): void {
                $running = false;
            };
            pcntl_signal(SIGTERM, $stop);
            pcntl_signal(SIGINT, $stop);
        }
        do {
            if (function_exists('aigc_runtime_generation_changed') && aigc_runtime_generation_changed()) {
                break;
            }
            $worked = AppRegistryService::isInstalled(Projects::APP) && ProjectWorker::tick();
            if ($input->getOption('once')) {
                $output->writeln('processed=' . (int)$worked);
                break;
            }
            if (!$worked && $running) {
                sleep(3);
            }
        } while ($running);
        return 0;
    }
}
