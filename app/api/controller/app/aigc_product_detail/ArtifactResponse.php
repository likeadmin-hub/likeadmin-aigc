<?php
declare(strict_types=1);

namespace app\api\controller\app\aigc_product_detail;

use app\common\service\app\aigc_product_detail\DetailError;
use think\Response;

final class ArtifactResponse extends Response
{
    /** @var resource */
    private $file;

    public function __construct(string $path, string $mime, ?string $name = null)
    {
        $file = fopen($path, 'rb');
        if (!$file) {
            throw new DetailError('EXPORT_EXPIRED', '产物不可用，请重新导出');
        }
        $this->file = $file;
        $this->init('', 200);
        $headers = [
            'Content-Type' => $mime,
            'Content-Length' => (string)fstat($file)['size'],
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ];
        if ($name !== null) {
            $headers['Content-Disposition'] = 'attachment; filename="' . $name . '"';
        }
        $this->allowCache(false)->header($headers);
    }

    protected function sendData(string $data): void
    {
        try {
            fpassthru($this->file);
        } finally {
            fclose($this->file);
        }
    }
}
