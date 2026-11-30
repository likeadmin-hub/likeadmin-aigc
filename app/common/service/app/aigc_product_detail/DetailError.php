<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_product_detail;

use RuntimeException;

final class DetailError extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }
}
