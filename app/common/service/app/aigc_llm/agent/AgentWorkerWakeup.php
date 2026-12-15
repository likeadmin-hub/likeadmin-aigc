<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_llm\agent;

/** A local wake-up hint, never a queue. Keep the original database scan
 * interval on other hosts, on lost notifications and for scheduled polls. */
final class AgentWorkerWakeup
{
    private static function path(?string $directory): string
    {
        return ($directory??runtime_path().'home-agent-workers').'/wakeup';
    }

    public static function notify(?string $directory=null): void
    {
        try {
            $path=self::path($directory);
            if (is_dir(dirname($path))) @file_put_contents($path,bin2hex(random_bytes(8)));
        } catch (\Throwable) {
            // Local storage problems cannot change a committed admission.
        }
    }

    public static function marker(?string $directory=null): string
    {
        try {
            $path=self::path($directory);
            clearstatcache(true,$path);
            return is_file($path) ? (string)@file_get_contents($path,false,null,0,16) : '';
        } catch (\Throwable) {
            return '';
        }
    }

    public static function wait(string $before,bool &$running,?string $directory=null): void
    {
        $until=hrtime(true)+1000000000;
        while ($running && hrtime(true)<$until && self::marker($directory)===$before) {
            usleep(50000);
        }
    }
}
