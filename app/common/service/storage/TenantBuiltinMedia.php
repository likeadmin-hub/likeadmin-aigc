<?php
declare(strict_types=1);

namespace app\common\service\storage;

/** Legacy admin response and command compatibility for sites upgrading from 1.0.463. */
final class TenantBuiltinMedia
{
    public static function status(int $tenant): array
    {
        $total = 0;
        $ready = 0;
        foreach (BuiltinMediaCatalog::entries() as $asset) {
            $total++;
            if (BuiltinMediaSource::relative($asset) !== null) $ready++;
        }
        return ['state' => $ready === $total ? 'ready' : 'partial',
            'total' => $total, 'ready' => $ready, 'retry' => 0, 'missing' => $total - $ready];
    }

    public static function tick(int $limit = 16): int
    {
        return 0;
    }
}
