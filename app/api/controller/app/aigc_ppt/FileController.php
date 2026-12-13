<?php
declare(strict_types=1);
namespace app\api\controller\app\aigc_ppt;

use app\common\service\app\aigc_ppt\Projects;

final class FileController extends StudioEndpoint
{
    public function export()
    {
        return $this->handle('POST',fn($t,$u,$p,$id)=>Projects::export($t,$u,$p));
    }
}
