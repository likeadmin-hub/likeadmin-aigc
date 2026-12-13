<?php

declare(strict_types=1);

namespace app\api\controller\app\aigc_ppt;

use app\api\controller\BaseApiController;
use app\common\service\app\aigc_ppt\{PptStudio, PptTemplateCatalog};

final class TemplateCatalogController extends BaseApiController
{
    public array $notNeedLogin = ['asset'];

    public function lists()
    {
        return $this->catalogue(static fn(): array => PptTemplateCatalog::lists());
    }

    public function detail()
    {
        return $this->catalogue(fn(): array => PptTemplateCatalog::detail(
            $this->request->get('key/s', ''), false, $this->request->get('include_components/d', 0) === 1
        ));
    }

    public function layout()
    {
        return $this->catalogue(fn(): array => PptTemplateCatalog::layout(
            $this->request->get('key/s', ''), $this->request->get('layout/s', '')
        ));
    }

    public function asset()
    {
        $asset = PptTemplateCatalog::asset(
            $this->request->get('key/s', ''), $this->request->get('file/s', ''), $this->request->get('version/s', '')
        );
        if (!$asset) return response('', 404);

        return response((string)file_get_contents($asset['path']), 200, [
            'Content-Type'=>$asset['mime'],
            'Access-Control-Allow-Origin'=>'*',
            'Cache-Control'=>'public, max-age=31536000, immutable',
            'X-Content-Type-Options'=>'nosniff',
            'Content-Security-Policy'=>"sandbox; default-src 'none'; img-src data:; style-src 'unsafe-inline'",
        ]);
    }

    private function catalogue(callable $action)
    {
        try {
            return $this->success('获取成功', $action());
        } catch (\Throwable $error) {
            return $this->fail(PptStudio::publicError($error));
        }
    }
}
