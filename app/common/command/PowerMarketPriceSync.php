<?php
declare(strict_types=1);

namespace app\common\command;

use app\common\service\power\PowerMarketPriceSyncService;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Db;

class PowerMarketPriceSync extends Command
{
    protected function configure(): void
    {
        $this->setName('power-market:price-sync')
            ->setDescription('每日定时同步算力市场上游模型与应用价格')
            ->addOption('force', 'f', Option::VALUE_NONE, '忽略 24 小时周期限制，立即同步上游价格')
            ->addOption(
                'interval',
                null,
                Option::VALUE_OPTIONAL,
                '自动同步周期（秒），默认 86400（24 小时）',
                (string)PowerMarketPriceSyncService::DEFAULT_INTERVAL_SECONDS
            );
    }

    protected function execute(Input $input, Output $output): int
    {
        if (function_exists('aigc_runtime_generation_changed') && \aigc_runtime_generation_changed()) {
            return 0;
        }

        $force = (bool)$input->getOption('force');
        $rawInterval = $input->getOption('interval');
        $interval = is_numeric($rawInterval)
            ? (int)$rawInterval
            : PowerMarketPriceSyncService::DEFAULT_INTERVAL_SECONDS;

        $db = (string)(Db::query('SELECT DATABASE() AS db')[0]['db'] ?? '');
        $lockKey = 'pm-price-sync:' . substr(hash('sha256', $db), 0, 40);
        if ((int)(Db::query('SELECT GET_LOCK(?, 0) AS n', [$lockKey])[0]['n'] ?? 0) !== 1) {
            $output->writeln(json_encode([
                'status' => 'locked',
                'synced' => false,
            ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            return 0;
        }

        try {
            $result = (new PowerMarketPriceSyncService())->run($force, $interval);
        } finally {
            Db::query('SELECT RELEASE_LOCK(?)', [$lockKey]);
        }

        $output->writeln(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        if ($force && ($result['status'] ?? '') === 'failed') {
            return 1;
        }
        return 0;
    }
}
