<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_product_detail;

use GdImage;
use RuntimeException;

final class PhpDetailRenderer
{
    private readonly RenderRaster $raster;

    public function __construct(private readonly string $root, string $work, private readonly string $fonts = '')
    {
        $this->raster = new RenderRaster($work);
    }

    public function render(array $document, string $assetsDirectory): string
    {
        $layout = RenderLayout::normalize($document);
        $ratio = $layout['aspect_ratio'] ?? '4:5';
        [$width, $height] = DetailCreationForm::dimensions($ratio);
        $generated = $layout['generated'] ?? [];
        $logos = $generated ? [] : ($layout['logos'] ?? []);
        $photos = $generated ? array_values($generated) : array_values(array_unique(array_column(array_column($layout['sections'], 'photo'), 'file')));
        if (!$generated && count($photos) > 5) {
            throw new RuntimeException('每套最多使用 5 张商品图');
        }
        $assets = [];
        foreach ([...$photos, ...$logos, ...array_values(array_intersect_key($layout, ['background' => true]))] as $name) {
            $assets[$name] = RenderRaster::source($assetsDirectory, $name);
        }
        $text = $generated ? null : new RenderText($this->raster->work, $layout['language'] ?? 'zh', $this->fonts);
        $composer = $text === null ? null : new RenderComposition($this->raster, $text);
        $identity = [
            'layout' => $layout, 'assets' => array_map(static fn(array $asset): string => $asset['sha256'], $assets),
            'fonts' => $text?->identity(), 'gd' => gd_info(),
            'imagemagick' => trim(RenderRaster::command([
                RenderRaster::binary('AIGC_PRODUCT_DETAIL_IMAGEMAGICK', ['magick', 'convert']), '-version',
            ], 5)),
            'renderer' => self::implementationHash(),
        ];
        $hash = hash('sha256', self::json($identity));
        $result = $this->root . '/' . $hash;
        if (is_dir($result) && !is_link($result)) {
            return $result;
        }

        $stage = self::temporaryDirectory($this->root);
        try {
            $long = RenderRaster::canvas($width, $height * count($layout['sections']));
            $manifest = [
                'render_hash' => $hash, 'profile' => RenderLayout::PROFILE, 'template' => $layout['template'],
                'aspect_ratio' => $ratio, 'sections' => [],
            ];
            $background = $assets[$layout['background'] ?? ''] ?? null;
            $brand = array_map(static fn(string $name) => $assets[$name], $logos);
            foreach ($layout['sections'] as $index => $section) {
                $key = $section['key'];
                $photo = null;
                try {
                    if ($generated) {
                        [$source] = $this->raster->decode($assets[$generated[$key]], true);
                        $image = RenderRaster::cover($source, $width, $height);
                        unset($source);
                    } elseif ($layout['template'] === DetailComposition::TEMPLATE) {
                        $scene = $key === ($layout['background_section'] ?? null) ? $background : null;
                        [$image, $photo] = $composer->modular($section, $width, $height, $assets, $brand, $scene);
                    } else {
                        [$image, $photo] = $composer->legacy($section, $index + 1, $assets, $brand, $background);
                        $image = self::fitSection($image, $width, $height, $photo);
                    }
                } catch (RuntimeException $error) {
                    throw new RuntimeException("$key: " . $error->getMessage(), 0, $error);
                }
                $name = sprintf('%02d-%s.png', $index + 1, $key);
                RenderRaster::save($image, $stage . '/' . $name);
                imagecopy($long, $image, 0, $index * $height, 0, 0, $width, $height);
                unset($image);
                $record = self::record($stage, $name, $width, $height) + ['key' => $key, 'photo' => $photo];
                if ($layout['schema_version'] > 1) {
                    $modules = array_column($section['blocks'], 'module');
                    $record['modules'] = $modules;
                    $record['composition'] = $section['composition'];
                    $record['scene_source'] = in_array($key, $layout['reference_panels'] ?? [], true) ? 'original'
                        : ($generated || $key === ($layout['background_section'] ?? null) ? 'market'
                        : (in_array('scene', $modules, true) ? 'original' : null));
                }
                if ($generated) {
                    $record['generated_sha256'] = $assets[$generated[$key]]['sha256'];
                }
                $manifest['sections'][] = $record;
            }
            return $this->publish($stage, $result, $long, $layout, $manifest);
        } finally {
            self::removeTemporaryDirectory($stage);
        }
    }

    public function withoutSection(string $source, string $key): string
    {
        if (!preg_match('/\A[a-f0-9]{64}\z/D', $source) || !preg_match('/\A[a-z][a-z0-9_-]{0,31}\z/D', $key)) {
            throw new RuntimeException('无效的分屏版本或编号');
        }
        $directory = $this->root . '/' . $source;
        $manifest = self::readDocument($directory . '/manifest.json');
        $sections = array_values(array_filter($manifest['sections'], static fn(array $panel) => $panel['key'] !== $key));
        if ($sections === [] || count($sections) !== count($manifest['sections']) - 1) {
            throw new RuntimeException('无法删除指定分屏');
        }
        $hash = hash('sha256', self::json(['omit-section-v1', $source, $key]));
        $result = $this->root . '/' . $hash;
        if (is_dir($result) && !is_link($result)) {
            return $result;
        }

        $layout = self::readDocument($directory . '/copy.json');
        $layout['sections'] = array_values(array_filter($layout['sections'], static fn(array $panel) => $panel['key'] !== $key));
        unset($layout['generated'][$key]);
        if (isset($layout['reference_panels'])) {
            $layout['reference_panels'] = array_values(array_filter(
                $layout['reference_panels'], static fn(string $panel) => $panel !== $key
            ));
        }

        $width = $sections[0]['width'];
        $height = $sections[0]['height'];
        $long = RenderRaster::canvas($width, $height * count($sections));
        $stage = self::temporaryDirectory($this->root);
        try {
            foreach ($sections as $index => &$panel) {
                $input = RenderRuntime::currentSection($this->root, $source, $manifest, $panel['key']);
                $raster = RenderRaster::png($input);
                $panel['file'] = sprintf('%02d-%s.png', $index + 1, $panel['key']);
                if (!copy($input, $stage . '/' . $panel['file'])) {
                    throw new RuntimeException('无法复制已生成分屏');
                }
                imagecopy($long, $raster, 0, $height * $index, 0, 0, $width, $height);
            }
            unset($panel);
            $manifest['render_hash'] = $hash;
            $manifest['sections'] = $sections;
            return $this->publish($stage, $result, $long, $layout, $manifest);
        } finally {
            self::removeTemporaryDirectory($stage);
        }
    }

    public function panel(string $source, string $ratio, ?array $copy = null, bool $trusted = false): string
    {
        if (!preg_match('/\A[a-f0-9]{64}\z/D', $source)) {
            throw new RuntimeException('分屏来源无效');
        }
        [$width, $height] = DetailCreationForm::dimensions($ratio);
        $asset = RenderRaster::source($this->root, "background-$source.img");
        if (!hash_equals($source, $asset['sha256'])) {
            throw new RuntimeException('分屏来源校验失败');
        }
        [$image] = $this->raster->decode($asset, $copy === null);
        $prepared = $copy === null ? RenderRaster::cover($image, $width, $height)
            : (new RenderPanel($this->raster, $this->fonts))->prepare($image, $width, $height, $copy, $trusted);
        if ($prepared === null) {
            return 'reference';
        }
        $stage = $this->raster->work . '/panel.png';
        RenderRaster::save($prepared, $stage);
        $hash = hash_file('sha256', $stage);
        $name = $copy === null ? 'preview-' . $source . '-' . str_replace(':', 'x', $ratio) . '.png' : "background-$hash.img";
        $path = $this->root . '/' . $name;
        if (!@link($stage, $path) && (is_link($path) || !is_file($path) || !hash_equals($hash, (string)hash_file('sha256', $path)))) {
            throw new RuntimeException('无法保存详情页分屏');
        }
        return $copy === null ? $path : $hash;
    }

    public static function temporaryDirectory(string $root): string
    {
        $directory = $root . '/.detail-render-' . bin2hex(random_bytes(12));
        if (!mkdir($directory, 0700)) {
            throw new RuntimeException('详情页任务目录不可写');
        }
        return $directory;
    }

    public static function removeTemporaryDirectory(string $directory): void
    {
        if (is_dir($directory)) {
            foreach (new \FilesystemIterator($directory) as $child) {
                if ($child->isFile() || $child->isLink()) {
                    unlink($child->getPathname());
                }
            }
            rmdir($directory);
        }
    }

    public static function readDocument(string $file): array
    {
        if (is_link($file) || !is_file($file) || filesize($file) > 128 * 1024) {
            throw new RuntimeException('详情页布局清单不可用');
        }
        $data = json_decode((string)file_get_contents($file), true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($data)) {
            throw new RuntimeException('详情页布局清单无效');
        }
        return $data;
    }

    private function publish(string $stage, string $result, GdImage $long, array $layout, array $manifest): string
    {
        RenderRaster::save($long, $stage . '/long-image.png');
        $manifest['long_image'] = self::record($stage, 'long-image.png', imagesx($long), imagesy($long));
        foreach (['copy.json' => $layout, 'manifest.json' => $manifest] as $name => $document) {
            $payload = self::json($document);
            if (file_put_contents("$stage/$name", $payload) !== strlen($payload)) {
                throw new RuntimeException('无法保存详情页布局清单');
            }
        }
        if (!@rename($stage, $result) && (is_link($result) || !is_dir($result))) {
            throw new RuntimeException('无法发布详情页产物');
        }
        return $result;
    }

    private static function record(string $directory, string $name, int $width, int $height): array
    {
        return ['file' => $name, 'sha256' => hash_file('sha256', "$directory/$name"), 'width' => $width, 'height' => $height];
    }

    private static function fitSection(GdImage $image, int $width, int $height, ?array &$photo): GdImage
    {
        if (imagesx($image) === $width && imagesy($image) === $height) {
            return $image;
        }
        $background = sprintf('#%06x', imagecolorat($image, 0, 25));
        $canvas = RenderRaster::canvas($width, $height, $background);
        [$left, $top, $right, $bottom] = RenderRaster::place($canvas, $image, [0, 0, $width, $height]);
        if ($photo !== null) {
            $photo['output_box_px'] = array_map(static fn(int $position, int $origin, int $size, int $base): int =>
                $origin + (int)round($position * $size / $base), $photo['output_box_px'],
                [$left, $top, $left, $top], [$right - $left, $bottom - $top, $right - $left, $bottom - $top],
                [imagesx($image), imagesy($image), imagesx($image), imagesy($image)]);
        }
        return $canvas;
    }

    private static function implementationHash(): string
    {
        $hash = hash_init('sha256');
        foreach ([self::class, RenderComposition::class, RenderLayout::class, RenderPanel::class, RenderRaster::class, RenderText::class] as $class) {
            hash_update_file($hash, (new \ReflectionClass($class))->getFileName());
        }
        hash_update_file($hash, RenderRaster::colorProfile());
        return hash_final($hash);
    }

    private static function json(array $value): string
    {
        return json_encode(self::ordered($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private static function ordered(array $value): array
    {
        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }
        foreach ($value as &$entry) {
            if (is_array($entry)) {
                $entry = self::ordered($entry);
            }
        }
        return $value;
    }
}
