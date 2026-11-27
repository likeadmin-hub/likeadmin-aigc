<?php
declare(strict_types=1);

namespace app\api\controller\app\aigc_product_detail;

use app\common\service\app\aigc_product_detail\{DetailError, Projects};
use think\Response;

final class LayoutController extends DetailController
{
    public function save(): Response
    {
        return $this->execute(function (Projects $projects): array {
            $patch = $this->request->post('patch', []);
            if (!is_array($patch)) {
                throw new DetailError('INPUT_INVALID', '排版编辑格式无效');
            }
            return $projects->edit($this->projectId(), (int)$this->request->post('section_id', 0), $this->revision(), $patch);
        });
    }
}
