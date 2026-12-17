<?php
declare(strict_types=1);

use app\common\service\app\aigc_llm\agent\AgentCapabilityCatalog;
use app\common\service\app\aigc_image\AigcImageChannelService;
use app\common\service\app\aigc_video\AigcVideoService;

/** Read available local catalogues without relying on or changing a user's saved preferences. */
final class HomeAgentFixture
{
    /**
     * Offline provider doubles only. Keep the installed price contract and
     * isolate both wallets on this CLI connection, before the test transaction.
     * No change is made to either account in the backing database.
     */
    public static function isolatedWallets(int $testUserId = 1): void
    {
        $db=config('database.connections.mysql');
        if (PHP_SAPI!=='cli'||$db['hostname']!=='127.0.0.1'
            ||!in_array($db['database'],['x_cn','z_cn'],true)
            ||!preg_match('/^[a-zA-Z0-9_]*$/D',$db['prefix'])) {
            throw new RuntimeException('Local rollback fixture only');
        }
        $connection=\think\facade\Db::connect();
        foreach (['tenant'=>'point_balance','user'=>'user_money'] as $name=>$field) {
            $table=$db['prefix'].$name;
            $copy=$connection->name($name)->where('id',1)->find();
            if (!$copy||!isset($copy[$field])||($name==='user'&&(int)$copy['tenant_id']!==1)) {
                throw new RuntimeException('Missing local test principal');
            }
            $schema='agent_wallet_'.bin2hex(random_bytes(6));
            $connection->execute("CREATE TEMPORARY TABLE `{$schema}` LIKE `{$table}`");
            $connection->execute("CREATE TEMPORARY TABLE `{$table}` LIKE `{$schema}`");
            $ddl=$connection->query("SHOW CREATE TABLE `{$table}`");
            if (!str_starts_with($ddl[0]['Create Table']??'','CREATE TEMPORARY TABLE')) {
                throw new RuntimeException('Expected connection-local test table');
            }
            // Some tests deliberately distinguish the user ID from the tenant ID.
            if ($name === 'user') {
                $copy['id'] = $testUserId;
            }
            $copy[$field]='1000.00';
            $connection->name($name)->insert($copy);
        }
    }

    public static function textSelection(int $tenant = 1): string
    {
        $models = AgentCapabilityCatalog::models($tenant)['text']['models'] ?? [];
        $selection = (string)($models[0]['code'] ?? '');
        if ($selection === '') throw new RuntimeException('Offline fixture requires an available compatible text model');
        return $selection;
    }

    public static function preferences(int $tenant = 1): array
    {
        $image = AigcImageChannelService::userConfig($tenant)['defaults']['channel'] ?? '';
        $video = AigcVideoService::creationConfig($tenant)['option_config']['defaults']['channel'] ?? '';
        if ($image === '' || $video === '') throw new RuntimeException('Offline fixture requires local image and video catalogue defaults');
        return ['mode'=>'ask', 'models'=>['text'=>self::textSelection($tenant), 'image'=>$image, 'video'=>$video]];
    }
}
