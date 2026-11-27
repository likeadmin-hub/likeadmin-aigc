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
        do {
            if (function_exists('aigc_runtime_generation_changed') && aigc_runtime_generation_changed()) {
                break;
            }
            $worked = AppRegistryService::isInstalled(Projects::APP) && ProjectWorker::tick();
            if ($input->getOption('once')) {
                $output->writeln('processed=' . (int)$worked);
                break;
            }
            if (!$worked) {
                sleep(3);
            }
        } while (true);
        return 0;
    }
}
