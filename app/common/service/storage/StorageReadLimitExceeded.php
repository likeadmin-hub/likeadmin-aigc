<?php
declare(strict_types=1);

namespace app\common\service\storage;

final class StorageReadLimitExceeded extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('素材大小超出读取限制');
    }
}
