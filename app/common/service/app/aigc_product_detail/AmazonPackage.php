<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_product_detail;

use ZipArchive;

final class AmazonPackage
{
    public const PROFILE = 'amazon_a_plus_basic_us_v1';
    private const WIDTH = 970;
    private const HEIGHT = 300;
    private const IMAGE = 'modules/01-hero.jpg';

    public static function altText(mixed $value): string
    {
        if (!is_string($value) || !mb_check_encoding($value) || trim($value) === ''
            || mb_strlen(trim($value)) > 100 || preg_match('/[<>]|\p{C}/u', $value)) {
            throw new DetailError('INPUT_INVALID', '请填写 1 至 100 字的商品图替代文本');
        }
        return trim($value);
    }

    public static function addTo(ZipArchive $zip, array $project, string $directory, string $alt): void
    {
        $render = DetailPlan::decode($project['render_json']);
        $layout = DetailPlan::decode((string)file_get_contents($directory . '/copy.json'));
        $profile = DetailPlan::decode($project['profile_json']);
        $sections = $layout['sections'];
        $photos = array_values(array_filter($render['sections'], static fn(array $section): bool => !empty($section['photo']['output_box_px'])));
        if (!$photos && ($render['template'] ?? '') !== DetailPanelMarket::TEMPLATE) {
            throw new DetailError('EXPORT_FAILED', '请保留至少一张含商品原图的分屏再导出 Amazon A+ 素材包');
        }
        $hero = $photos[0] ?? $render['sections'][0];
        $image = self::banner($directory . '/' . $hero['file'],
            $hero['photo']['output_box_px'] ?? [0, 0, $hero['width'], $hero['height']]);
        $modules = [[
            'position' => 1, 'module_type' => 'STANDARD_IMAGE_TEXT_OVERLAY', 'source_sections' => [$hero['key']],
            'overlay_color' => 'LIGHT', 'image' => self::IMAGE, 'alt_text' => $alt,
        ]];
        // Basic A+ allows five modules. Start a fourth text module at most, and
        // include the remaining approved copy in that module in its original order.
        $groupedTail = array_slice($sections, 3);
        $groups = array_map(static fn(array $section): array => [$section], array_slice($sections, 0, 3));
        if (!empty($groupedTail)) {
            $groups[] = $groupedTail;
        }
        $copy = '';
        foreach ($groups as $group) {
            $title = $group[0]['title'];
            $paragraphs = [];
            foreach ($group as $index => $section) {
                $paragraphs[] = ($index === 0 ? '' : $section['title'] . "\n") . $section['body'];
            }
            $body = implode("\n\n", $paragraphs);
            $position = count($modules) + 1;
            $modules[] = [
                'position' => $position, 'module_type' => 'STANDARD_TEXT',
                'source_sections' => array_column($group, 'key'), 'headline' => $title, 'body' => $body,
            ];
            $copy .= "$position. $title\n$body\n\n";
        }
        $manifest = [
            'schema_version' => 1, 'project_id' => (int)$project['id'], 'render_hash' => $project['render_hash'],
            'language' => $profile['language'], 'profile_code' => self::PROFILE, 'profile_version' => 1,
            'files' => [[
                'position' => 1, 'role' => 'hero', 'path' => self::IMAGE, 'width' => self::WIDTH,
                'height' => self::HEIGHT, 'mime' => 'image/jpeg', 'sha256' => hash('sha256', $image),
            ]],
            'modules' => $modules,
        ];
        if (!$zip->addFromString(self::IMAGE, $image)
            || !$zip->addFromString('manifest.json', DetailPlan::encode($manifest))
            || !$zip->addFromString('copy.txt', "1. Image alt text\n$alt\n\n" . $copy)
            || !$zip->addFromString('README.txt', "US Basic A+ Content\n1. Add a Standard Image & Dark Text Overlay module. Upload the banner and paste the alt text. Leave overlay text blank.\n2. Add the Standard Text modules in the order in manifest.json. Paste the headline and body from copy.txt.\n3. Preview on desktop and mobile in Seller Central before submitting for review.\n")) {
            throw new DetailError('EXPORT_FAILED', '无法写入 A+ 素材包');
        }
    }

    private static function banner(string $file, array $box): string
    {
        $source = imagecreatefrompng($file);
        if (!$source) {
            throw new DetailError('EXPORT_FAILED', '无法读取已通过检查的商品图');
        }
        [$left, $top, $right, $bottom] = $box;
        $width = $right - $left;
        $height = $bottom - $top;
        if ($left < 0 || $top < 0 || $width < 1 || $height < 1 || $right > imagesx($source) || $bottom > imagesy($source)) {
            throw new DetailError('EXPORT_FAILED', '图像槽位范围无效');
        }
        $scale = min(1, (self::WIDTH - 48) / $width, (self::HEIGHT - 48) / $height);
        $targetWidth = max(1, (int)round($width * $scale));
        $targetHeight = max(1, (int)round($height * $scale));
        $banner = imagecreatetruecolor(self::WIDTH, self::HEIGHT);
        imagefill($banner, 0, 0, imagecolorat($source, 0, 0));
        imageresolution($banner, 72, 72);
        imagecopyresampled(
            $banner, $source, intdiv(self::WIDTH - $targetWidth, 2), intdiv(self::HEIGHT - $targetHeight, 2),
            $left, $top, $targetWidth, $targetHeight, $width, $height,
        );
        $stream = fopen('php://temp', 'w+b');
        try {
            if (!imagejpeg($banner, $stream, 94) || !rewind($stream)) {
                throw new DetailError('EXPORT_FAILED', '无法编码 A+ 图像');
            }
            $image = stream_get_contents($stream, 2_000_000);
            $info = is_string($image) ? getimagesizefromstring($image) : false;
            if (!$info || $info[0] !== self::WIDTH || $info[1] !== self::HEIGHT || $info[2] !== IMAGETYPE_JPEG
                || $info['channels'] !== 3 || strlen($image) >= 2_000_000) {
                throw new DetailError('EXPORT_FAILED', 'A+ 图像超出规格');
            }
            return $image;
        } finally {
            fclose($stream);
        }
    }
}
