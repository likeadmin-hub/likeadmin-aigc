<?php
namespace app\common\service;

/** Tenant-scoped presentation only; authentication configuration is independent. */
class PcLoginPresentationService
{
    public const SLIDE_TEXT_LIMITS = ['category' => 20, 'label' => 20, 'description' => 120];

    public static function normalizeSlides($value, ?callable $resolve = null): array
    {
        if (!is_array($value)) return [];
        $slides = [];
        foreach (array_slice($value, 0, 8) as $slide) {
            if (!is_array($slide)) continue;
            $image = self::mediaPath($slide['image'] ?? null);
            $video = self::mediaPath($slide['video'] ?? null);
            if ($image === '' && $video === '') continue;
            $item = [
                'image' => $resolve && $image !== '' ? $resolve($image) : $image,
                'title' => mb_substr(trim(is_string($slide['title'] ?? null) ? $slide['title'] : ''), 0, 60),
                'background' => self::color($slide['background'] ?? '', '#efebf7'),
                'background_dark' => self::color($slide['background_dark'] ?? '', '#24202e'),
            ];
            if ($video !== '') {
                $item['video'] = $resolve ? $resolve($video) : $video;
            }
            foreach (self::SLIDE_TEXT_LIMITS as $key => $limit) {
                $text = is_string($slide[$key] ?? null) ? trim($slide[$key]) : '';
                if ($text !== '') $item[$key] = mb_substr($text, 0, $limit);
            }
            $slides[] = $item;
        }
        return $slides;
    }

    private static function mediaPath($value): string
    {
        $path = is_string($value) ? trim($value) : '';
        return strlen($path) <= 1000 && !preg_match('/^(?:data|javascript):/i', $path) ? $path : '';
    }

    private static function color($value, string $fallback): string
    {
        return is_string($value) && preg_match('/^#[0-9a-f]{6}$/i', $value) ? $value : $fallback;
    }

    public static function get(): array
    {
        return [
            'pc_login_slides' => self::normalizeSlides(ConfigService::get('website', 'pc_login_slides', []), [FileService::class, 'getFileUrl']),
            'pc_login_title' => (string)ConfigService::get('website', 'pc_login_title', ''),
            'pc_login_caption' => (string)ConfigService::get('website', 'pc_login_caption', ''),
            'pc_login_notice' => (string)ConfigService::get('website', 'pc_login_notice', ''),
            'pc_login_default_method' => ConfigService::get('website', 'pc_login_default_method', 'auto'),
        ];
    }

    public static function website(): array
    {
        $pcLoginBg = ConfigService::get('website', 'pc_login_bg', ConfigService::get('tenant', 'login_image', ''));
        $pcLoginBgPoster = ConfigService::get('website', 'pc_login_bg_poster', '');
        return self::get() + [
            'pc_logo' => FileService::getFileUrl(ConfigService::get('website', 'pc_logo')),
            'pc_title' => ConfigService::get('website', 'pc_title'),
            'pc_login_bg_type' => ConfigService::get('website', 'pc_login_bg_type', 'image'),
            'pc_login_bg' => $pcLoginBg,
            'pc_login_bg_url' => $pcLoginBg ? FileService::getFileUrl($pcLoginBg) : '',
            'pc_login_bg_poster' => $pcLoginBgPoster,
            'pc_login_bg_poster_url' => $pcLoginBgPoster ? FileService::getFileUrl($pcLoginBgPoster) : '',
        ];
    }

    public static function save(array $params): void
    {
        // Older clients omit these keys: do not erase existing carousel settings.
        if (array_key_exists('pc_login_slides', $params)) {
            ConfigService::set('website', 'pc_login_slides', self::normalizeSlides($params['pc_login_slides'], [FileService::class, 'setFileUrl']));
        }
        if (array_key_exists('pc_login_notice', $params)) {
            ConfigService::set('website', 'pc_login_notice', mb_substr(trim((string)$params['pc_login_notice']), 0, 100));
        }
        if (isset($params['pc_login_default_method']) && in_array($params['pc_login_default_method'], ['auto', 'wechat', 'mobile', 'account'], true)) {
            ConfigService::set('website', 'pc_login_default_method', $params['pc_login_default_method']);
        }
        foreach (['pc_login_title', 'pc_login_caption'] as $key) {
            if (array_key_exists($key, $params)) {
                ConfigService::set('website', $key, mb_substr(trim((string)$params[$key]), 0, 60));
            }
        }
    }
}
