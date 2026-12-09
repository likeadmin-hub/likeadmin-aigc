<?php
declare(strict_types=1);
namespace app\common\command;

use app\common\service\storage\TenantBuiltinMedia;
use think\console\{Command, Input, Output};

final class SyncBuiltinMedia extends Command
{
    protected function configure()
    {
        $this->setName('storage:sync-builtin')->setDescription('按租户同步并校验内置素材');
    }

    protected function execute(Input $input, Output $output)
    {
        $output->writeln('Processed: '.TenantBuiltinMedia::tick());
        return 0;
    }
}
