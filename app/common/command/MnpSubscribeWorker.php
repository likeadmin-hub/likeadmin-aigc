<?php

namespace app\common\command;

use app\common\service\wechat\MnpSubscribeService;
use think\console\Command;
use think\console\Input;
use think\console\Output;
use think\console\input\Option;

/**
 * Dispatches pending WeChat mini-program subscribe messages and scans expiring memberships.
 */
final class MnpSubscribeWorker extends Command
{
    protected function configure(): void
    {
        $this->setName('mnp-subscribe:dispatch')
            ->setDescription('派发微信小程序订阅消息队列并扫描即将到期会员提醒')
            ->addOption('limit', null, Option::VALUE_OPTIONAL, '单次最大处理条数', '50')
            ->addOption('scan-member', null, Option::VALUE_NONE, '同时扫描即将到期的会员提醒');
    }

    protected function execute(Input $input, Output $output): int
    {
        $limit = max(1, min(200, (int)$input->getOption('limit')));
        if ($input->getOption('scan-member')) {
            $enqueued = MnpSubscribeService::scanMemberExpiring();
            $output->writeln('Enqueued member_expire reminders: ' . $enqueued);
        }
        $stats = MnpSubscribeService::dispatchPending($limit);
        $output->writeln(sprintf(
            'Processed=%d Sent=%d Retrying=%d Failed=%d',
            $stats['processed'],
            $stats['sent'],
            $stats['retrying'],
            $stats['failed']
        ));
        return 0;
    }
}
