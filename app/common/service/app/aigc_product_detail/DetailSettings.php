<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_product_detail;

final class DetailSettings
{
    public const LANGUAGES = ['zh-CN', 'en'];
    public const MAX_SECTIONS = 10;
    public const MAX_IMAGES = 5;
    public const EXPORT_FORMATS = ['png', 'zip', 'amazon', 'screens'];

    public static function options(): array
    {
        return [
            'template' => DetailPlan::TEMPLATE,
            'output_profile_code' => DetailPlan::OUTPUT,
            'languages' => self::LANGUAGES,
            'max_sections' => self::MAX_SECTIONS,
            'max_images' => self::MAX_IMAGES,
            'export_formats' => self::EXPORT_FORMATS,
            'creation_form' => DetailCreationForm::schema(),
        ];
    }
}
