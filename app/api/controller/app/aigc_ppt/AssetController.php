<?php
declare(strict_types=1);
namespace app\api\controller\app\aigc_ppt;

use app\common\service\app\aigc_ppt\Assets;

final class AssetController extends StudioEndpoint
{
    public function upload()
    {
        return $this->handle('POST',fn($t,$u,$p,$id)=>Assets::upload($t,$u,$this->request->file("file"),(string)($p["kind"]??"document")));
    }

    public function image()
    {
        return $this->handle('GET',fn($t,$u,$p,$id)=>Assets::image($t,$u,(int)($p["id"]??0)));
    }

    public function references()
    {
        return $this->handle('GET',fn($t,$u,$p,$id)=>Assets::references($t,$u));
    }
}
