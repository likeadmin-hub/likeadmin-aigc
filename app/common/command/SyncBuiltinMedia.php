<?php
declare(strict_types=1);
namespace app\common\command;

use think\console\{Command, Input, Output};

final class SyncBuiltinMedia extends Command
{
    protected function configure()
    {
        $this->setName('storage:sync-builtin')->setDescription('兼容旧任务，内置素材由站点本地提供');
    }

    protected function execute(Input $input, Output $output)
    {
        $output->writeln('内置素材由站点本地提供');
        return 0;
    }
}
