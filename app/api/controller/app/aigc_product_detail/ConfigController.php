<?php
declare(strict_types=1);

namespace app\api\controller\app\aigc_product_detail;

use app\common\service\app\aigc_product_detail\DetailPlan;
use think\Response;

final class ConfigController extends DetailController
{
    public function detail(): Response
    {
        return $this->execute(static fn(): array => [
            'template' => DetailPlan::TEMPLATE, 'output_profile_code' => DetailPlan::OUTPUT,
            'languages' => ['zh-CN', 'en'], 'max_sections' => 10,
            'max_images' => 5, 'export_formats' => ['png', 'zip', 'amazon'],
        ]);
    }
}
