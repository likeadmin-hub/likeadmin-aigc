<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_ppt;

/** Direct installations can update the PPT contract without a generation switch.
 * Only the unified supervisor understands this graceful, single-consumer exit. */
final class WorkerSource
{
    public const RELOAD = 75;
    private int $nextCheck = 0;
    private array $original = [];

    public function __construct(array $paths)
    {
        foreach ($paths as $path) {
            $digest = self::digest($path);
            if ($digest !== null) $this->original[$path] = $digest;
        }
    }

    // Direct installs may briefly remove a file while replacing it. Never let a
    // missing or unreadable source interrupt the shared queue.
    private static function digest(string $path): ?string
    {
        clearstatcache(true, $path);
        return is_file($path) ? (@hash_file('sha256', $path) ?: null) : null;
    }

    public static function watch(bool $agent): ?self
    {
        if (getenv('AIGC_PPT_WATCH') !== '1' || empty($GLOBALS['AIGC_RUNTIME_SITE_ROOT'])
            || ($GLOBALS['AIGC_RUNTIME_GENERATION'] ?? null) !== $GLOBALS['AIGC_RUNTIME_SITE_ROOT']) return null;

        $files = [__DIR__.'/ModelPolicy.php', __DIR__.'/Projects.php', __DIR__.'/TaskModelPolicy.php'];
        if ($agent) {
            // The HTTP submitter and this long-lived consumer must agree on
            // decision schemas, source binding and receipts for all home tools.
            array_push($files,__FILE__,...(glob(dirname(__DIR__).'/aigc_llm/agent/*.php') ?: []),
                ...(glob(dirname(__DIR__,2).'/agent/*.php') ?: []));
        } else {
            $files[] = __DIR__.'/StudioWorker.php';
        }
        return new self($files);
    }

    public function changed(int $now): bool
    {
        if ($now < $this->nextCheck) return false;
        $this->nextCheck = $now + 3;
        foreach ($this->original as $path => $previous) {
            $digest = self::digest($path);
            if ($digest !== null && $digest !== $previous) return true;
        }
        return false;
    }
}
