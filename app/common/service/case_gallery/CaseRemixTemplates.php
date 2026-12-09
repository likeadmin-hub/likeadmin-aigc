<?php
declare(strict_types=1);

namespace app\common\service\case_gallery;

use app\common\service\app\TenantImageTemplateCatalog;
use app\common\service\app\AppAccessService;
use app\common\service\app\StudioBuiltinCatalog;
use app\common\service\FileService;
use app\common\service\app\aigc_image\AigcImageChannelService;
use app\common\service\power\IdeogramCharacterGeneration;
use app\common\service\power\MarketImageModelRuntimeService;
use app\common\service\WorkspaceMediaPickerService;
use app\common\service\home\HomeCoverThumbnail;
use app\common\enum\FileEnum;
use think\facade\Db;
use InvalidArgumentException;

final class CaseRemixTemplates extends TenantImageTemplateCatalog
{
    protected const TYPE = 'case_gallery_remix';
    private const BUILTIN = 'osmanthus-gift';
    private const LONDON = 'london-time-freeze';
    private const NYC_FASHION = 'nyc-crosswalk-fashion';
    private const SNEAKER = 'low-angle-sneaker';
    private const LYCHEE = 'sea-salt-lychee-sparkling';
    private const SECOND_WORLD = 'torn-paper-second-world';
    private const BRAND_IDENTITY = 'brand-identity-six-panel';
    private const PARTY_GRID = 'direct-flash-party-grid';
    private const FIGURE_BOX = 'collectible-figure-box';
    private const TROUSERS_POSTER = 'wide-leg-trousers-poster';
    private const SPATIAL_POSTER = 'spatial-editorial-portrait';
    private const PINEAPPLE_PRODUCT_AD = 'tropical-pineapple-product-ad';
    private const STEAM_ARCHIVE = 'steam-window-private-archive';
    private const STAIRCASE_PORTRAIT = 'staircase-blossom-street-portrait';
    private const BRIDAL_PORTRAIT = 'paper-bridal-portrait';
    private const SHARED_PREFIX = 'uploads/builtin/case-gallery-shared/';
    private const RETIRED_TEMPLATES = ['topdown-outfit-change' => true];
    private const SHARED_DEFINITIONS = [
        self::BUILTIN, self::SNEAKER, 'coconut-sparkling-ad', 'candy-block-drink', 'high-angle-floating-product',
        self::LYCHEE, 'noio-speaker-ugc-review', 'truck-bridge-product-freeze', 'phone-case-ugc-review',
        CookieStackPosterRecipe::ID, BlackFridayHelicopterRecipe::ID, PalaceDramaRecipe::ID, TwoCatsRecipe::ID, FrostedProductPhotoRecipe::ID, self::FIGURE_BOX, HandheldFashionPosterRecipe::ID, self::SPATIAL_POSTER, self::BRIDAL_PORTRAIT,
        ...ProductModelTrialRecipe::IDS, QuiltShowcaseRecipe::ID, SnackBagRecipe::ID, SummerCanRecipe::ID, HomeTravelRecipe::ID, CatSnackCallRecipe::ID, TakeawayPosterRecipe::ID, RunningShoeRecipe::ID, PalaceSkincareRecipe::ID, self::LONDON, self::NYC_FASHION, SodaCloseupRecipe::ID, self::PARTY_GRID, self::BRAND_IDENTITY, self::SECOND_WORLD, HandheldPerfumeRecipe::ID, self::PINEAPPLE_PRODUCT_AD, self::TROUSERS_POSTER, 'kraft-package-inside-poster', 'blue-sky-action-poster', 'emerald-suit-chair-poster', 'lookback-fashion-magazine', 'morning-commute-product-photo', 'invisible-seated-outfit-poster', self::STEAM_ARCHIVE, 'black-satin-jewelry-editorial', 'low-angle-summer-product-poster', 'japanese-bakery-miniature-poster', self::STAIRCASE_PORTRAIT, 'kiwi-torn-paper-drink-poster', BillboardPosterRecipe::ID, LipstickFilmRecipe::ID,
    ];
    private const POSTER_VISUAL_FIELDS = ['model_appearance','shoe_style','brand_mark'];
    private const SLOT = '/\{\{([a-z][a-z0-9_]{0,39})\}\}/';

    public static function defaults(): array
    {
        static $rows;
        if ($rows === null) {
            $rows = [];
            foreach (self::SHARED_DEFINITIONS as $name) {
                $row = json_decode(file_get_contents(__DIR__.'/templates/'.$name.'.json'), true, 512, JSON_THROW_ON_ERROR);
                $row['story'] ??= $row['source']['prompt'];
                if (isset($row['shared_media'])) $row['shared_media'] = array_map([StudioBuiltinCatalog::class,'publicAsset'], $row['shared_media']);
                $rows[$row['id']] = $row;
            }
        }
        return $rows;
    }

    public static function rows(int $tenant, bool $public): array
    {
        return self::listing($tenant, $public)['lists'];
    }

    public static function catalog(int $tenant, array $defaults): array
    {
        // A saved tenant copy can otherwise restore a removed built-in template.
        return array_diff_key(parent::catalog($tenant, $defaults), self::RETIRED_TEMPLATES);
    }

    public static function listing(int $tenant, bool $public, ?string $id = null): array
    {
        $defaults = self::defaults();
        $rows = static::catalog($tenant, $defaults);
        $categories = CaseRemixCategories::assign($tenant, $rows);
        if ($public) $rows = array_filter($rows, static fn(array $row): bool => $row['status'] === 1);
        if ($id !== null) $rows = array_intersect_key($rows, [$id => true]);
        $ids = array_merge(array_column($rows, 'reference_file_id'), array_column($rows, 'model_reference_file_id'), array_column($rows, 'second_model_reference_file_id'), array_column($rows, 'preview_file_id'));
        foreach ($rows as $row) {
            array_push($ids, ...CaseRemixReferences::fileIds($row['default_reference_keys'] ?? []));
        }
        $files = CaseRemixReferences::files($tenant, array_values(array_unique(array_filter($ids))));
        foreach ($rows as &$row) {
            $row = self::currentRecipe($row, $defaults);
            $row['category'] = $categories[$row['category_id']];
            $row['builtin'] = isset($defaults[$row['id']]);
            $media = ['reference'=>'product', 'model_reference'=>'model', 'preview'=>'preview'];
            if (($row['reference_profile'] ?? '') === TwoCatsRecipe::PROFILE) $media['second_model_reference'] = 'second_model';
            if (($row['reference_profile'] ?? '') === ProductDetailReferences::PROFILE) $media['model_reference'] = 'detail';
            foreach ($media as $field => $role) {
                $id = $row[$field.'_file_id'] ?? 0;
                $asset = $files[$id] ?? null;
                if (!$id) {
                    $asset = self::builtinMedia($defaults, $row['id'], $role);
                    if ($role === 'detail' && !empty($row['reference_file_id'])) $asset = null;
                    if ($role === 'preview' && (empty($row['use_builtin_preview']) || ($asset['type'] ?? '') !== $row['preview_kind'])) $asset = null;
                }
                $row[$field.'_url'] = $asset ? self::fileUrl($tenant, $asset) : '';
            }
            if (!empty($row['use_builtin_preview']) && !$row['preview_file_id'] && $row['preview_kind'] === 'video'
                && ($poster = self::builtinMedia($defaults, $row['id'], 'poster'))) {
                $row['preview_poster_url'] = self::fileUrl($tenant, $poster);
            }
            $builtinMedia = $defaults[$row['id']]['shared_media'] ?? [];
            $row['default_references'] = CaseRemixReferences::resolve($tenant, $row, $builtinMedia, $files);
            $fixedSource = self::fixedImageSource($row, $builtinMedia);
            if ($fixedSource !== null) $row['fixed_reference_url'] = self::fileUrl($tenant, $fixedSource);
            unset($row['default_reference_keys'], $row['default_reference_roles'], $row['shared_media'], $row['source'], $row['sample_product_facts'], $row['sample_reference_facts'], $row['preferred_existing_category']);
            $fixedEditSource = self::builtinMedia($defaults, $row['id'], 'edit_source');
            if ($fixedEditSource !== null || $row['id'] === self::BRIDAL_PORTRAIT) {
                $row['has_builtin_edit_source'] = true;
            }
            if ($row['id'] === SummerCanRecipe::ID) $row['featured_can_reference'] = true;
            if ($row['id'] === SodaCloseupRecipe::ID) {
                $row['analyze_replacement_product'] = (bool)array_intersect(array_keys(SodaCloseupRecipe::VISION_FIELDS), array_column($row['variables'], 'key'));
            }
            if ($fixedEditSource === null
                && (CaseRemixReferenceRecipe::primaryRole($row) !== null || in_array($row['id'], [SummerCanRecipe::ID, HandheldFashionPosterRecipe::ID], true))) {
                $row['allow_supplemental_references'] = true;
            }
            if (($row['reference_profile'] ?? '') === CaseRemixReferenceRecipe::PRODUCT_PHOTO_PROFILE) $row['single_product_reference'] = true;
            if (CaseRemixReferenceRecipe::flexibleProductVideo($row)) {
                $row['single_product_reference'] = true;
                $row['flexible_video_format'] = true;
            }
            if ($public) {
                if (self::usesProductRecipe($row, $defaults)) {
                    $row['product_adaptation'] = [
                        'fallbacks' => OsmanthusProductRecipe::FALLBACKS,
                        'sample_reference' => !$row['reference_file_id'],
                    ];
                }
                $row['variables'] = self::briefVariables($row);
                // Existing PC clients expect a string here. The authored story stays on the server.
                $row['story'] = '';
            }
        }
        $result = ['lists'=>array_values($rows)];
        if ($public) {
            $result['media_categories'] = array_intersect_key($categories, CaseRemixCategories::MEDIA);
        } else {
            $result['categories'] = [];
            foreach ($categories as $id => $name) $result['categories'][] = ['id'=>$id, 'name'=>$name];
        }
        return $result;
    }

    public static function mobileDetail(int $tenant, string $id): array
    {
        $row = $tenant > 0 ? (self::listing($tenant, true, $id)['lists'][0] ?? null) : null;
        if (!$row || !AppAccessService::tenantCanUse($tenant, 'aigc_' . $row['kind'], false)) {
            throw new InvalidArgumentException('模板已停用或当前站点不可用');
        }
        $row['thumbnail_url'] = self::mobileCover($row, $tenant);
        return $row;
    }

    public static function mobileCards(int $tenant, array $filters = []): array
    {
        if ($tenant <= 0) return ['lists' => [], 'count' => 0, 'categories' => []];
        $apps = array_fill_keys(AppAccessService::enabledTenantAppCodes($tenant), true);
        $kind = (string)($filters['kind'] ?? '');
        $keyword = trim((string)($filters['keyword'] ?? ''));
        $category = (string)($filters['category_id'] ?? '');
        $visible = array_filter(self::listing($tenant, true)['lists'], static fn(array $row): bool =>
            isset($apps['aigc_' . $row['kind']])
            && ($kind === '' || $row['kind'] === $kind)
        );
        $categories = [];
        foreach ($visible as $row) {
            $id = $row['category_id'];
            $categories[$id] ??= ['id' => $id, 'name' => $row['category']];
        }
        $rows = array_values(array_filter($visible, static fn(array $row): bool =>
            ($category === '' || $row['category_id'] === $category)
            && ($keyword === '' || mb_stripos($row['name'] . ' ' . $row['category'], $keyword) !== false)
        ));
        $limit = max(1, min(50, (int)($filters['limit'] ?? 12)));
        $page = max(1, min(10000, (int)($filters['page'] ?? 1)));
        $cards = [];
        foreach (array_slice($rows, ($page - 1) * $limit, $limit) as $row) {
            $cards[] = [
                'id' => $row['id'],
                'title' => $row['name'],
                'category' => $row['category'],
                'category_id' => $row['category_id'],
                'app_code' => 'aigc_' . $row['kind'],
                'kind' => $row['kind'],
                'preview_kind' => $row['preview_kind'],
                'image' => self::mobileCover($row, $tenant),
                'link' => [
                    'path' => '/apps/aigc_' . $row['kind'] . '/pages/index/index',
                    'query' => ['remix_kind' => $row['kind'], 'remix_id' => $row['id'], 'tenant_id' => $tenant],
                ],
            ];
        }
        return ['lists' => $cards, 'count' => count($rows), 'categories' => array_values($categories)];
    }

    private static function mobileCover(array $row, int $tenant): string
    {
        $source = HomeCoverThumbnail::source($row, 'remix');
        if (strcasecmp((string)parse_url($source, PHP_URL_PATH), '/api/builtinMedia/file') === 0) {
            return $source;
        }
        $url = HomeCoverThumbnail::url($row, 'remix', $tenant);
        return str_starts_with($url, '/') ? rtrim(request()->domain(), '/') . $url : $url;
    }

    public static function find(int $tenant, string $id, array $defaults): ?array
    {
        if (isset(self::RETIRED_TEMPLATES[$id])) return null;
        $row = parent::find($tenant, $id, $defaults);
        return $row === null ? null : self::currentRecipe($row, $defaults);
    }

    public static function visionTemplate(int $tenant, array $input): array
    {
        $defaults = self::defaults();
        $row = self::find($tenant, self::text($input, 'id', 60), $defaults);
        if (!$row || $row['status'] !== 1 || $row['version'] !== self::integer($input, 'version', 1, PHP_INT_MAX)) {
            throw new InvalidArgumentException('模板已更新或停用，请刷新后重试');
        }
        $roleBased = self::usesRoleBasedReferences($row);
        if ($row['kind'] !== 'image' && !$roleBased && !self::usesProductRecipe($row, $defaults)) {
            throw new InvalidArgumentException('当前模板不支持商品图识别');
        }
        $variables = self::briefVariables($row);
        if ($roleBased) {
            $variables = $row['variables'];
        } elseif ($row['id'] === self::SNEAKER) {
            $keys = array_merge(array_column($variables, 'key'), self::POSTER_VISUAL_FIELDS);
            $variables = array_filter($row['variables'], static fn(array $var): bool => in_array($var['key'], $keys, true));
        }
        return ['kind'=>$row['kind'], 'variables'=>array_values($variables), 'id'=>$row['id'],
            'version'=>$row['version'], 'poster_layout'=>$row['id'] === self::SNEAKER, 'reference_file_id'=>$row['reference_file_id'],
            'adapt_builtin_product'=>!empty($row['adapt_builtin_product']), 'role_based_references'=>$roleBased, 'reference_profile'=>$row['reference_profile'] ?? '',
            'model_reference_file_id'=>$row['model_reference_file_id'] ?? 0,
            'second_model_reference_file_id'=>$row['second_model_reference_file_id'] ?? 0,
            'product_replacement_fallbacks'=>$row['product_replacement_fallbacks'] ?? []]
            + array_intersect_key($row, ['allow_prompt_enhancement'=>true])
            + ($row['id'] === HomeTravelRecipe::ID ? ['story'=>$row['story']] : [])
            + ($row['id'] === SummerCanRecipe::ID ? ['brief'=>$row['brief']] : []);
    }

    private static function usesRoleBasedReferences(array $row): bool
    {
        return !empty($row['role_based_references']) && ($row['kind'] === 'image'
            || in_array($row['reference_profile'] ?? '', CaseRemixReferenceRecipe::CONFIGURABLE_PROFILES, true));
    }

    private static function fileUrl(int $tenant, array $file): string
    {
        return FileService::getFileUrlByStorage($file['uri'], $file['storage_scope'], $file['storage_engine'], $file['storage_domain'], $tenant);
    }

    private static function builtinMedia(array $defaults, string $id, string $role): ?array
    {
        return $defaults[$id]['shared_media'][$role] ?? null;
    }

    public static function sharedMediaUrl(string $uri, string $engine, string $domain): ?string
    {
        $uri = ltrim($uri, '/');
        $domain = rtrim($domain, '/');
        if (!str_starts_with($uri, self::SHARED_PREFIX)) return null;
        foreach (self::defaults() as $row) {
            foreach ($row['shared_media'] ?? [] as $media) {
                if ($media['uri'] === $uri && $media['storage_engine'] === $engine && $media['storage_domain'] === $domain) {
                    return $domain.'/'.$uri;
                }
            }
        }
        return null;
    }

    public static function visionReference(int $tenant, array $template, string $role = 'product'): array
    {
        if (!isset(CaseRemixReferenceRecipe::FILE_FIELDS[$role])) throw new InvalidArgumentException('请核对参考素材');
        $id = $template[CaseRemixReferenceRecipe::FILE_FIELDS[$role]] ?? 0;
        if ($id) {
            $file = self::files($tenant)->where('id', $id)->find();
            if ($file) return $file + ['url'=>self::fileUrl($tenant, $file)];
        } elseif (($role !== 'detail' || empty($template['reference_file_id'])) && ($file = self::builtinMedia(self::defaults(), $template['id'], $role === 'character' ? 'product' : $role))) {
            return $file + ['url'=>self::fileUrl($tenant, $file)];
        }
        throw new InvalidArgumentException('模板商品参考图已失效，请替换图片');
    }

    private static function currentRecipe(array $row, array $defaults): array
    {
        if (!empty($defaults[$row['id']]['product_image_only'])) {
            $row['product_image_only'] = true;
            $row['allow_prompt_enhancement'] = false;
        }
        // Refresh bundled wording on tenant copies saved with local settings or media.
        if ($row['id'] === self::PINEAPPLE_PRODUCT_AD && in_array(hash('sha256', trim($row['story'])), [
            '8201d34558565f53ae459de2895a3a3a56f8251d16fabed77f08340d0dc3b38d',
            '81b1fe356bd99c15948491a7c1bf3881f12e1e258d6954d19a453e5640641387',
        ], true)) {
            $latest = $defaults[self::PINEAPPLE_PRODUCT_AD];
            $row['story'] = $latest['story'];
            if ($row['name'] === '菠萝香氛广告') $row['name'] = $latest['name'];
            $row['brief'] = $row['brief'] === '用商品参考图制作热带菠萝广告。商品居中，搭配新鲜菠萝、绿叶与白色鸡蛋花，置于米色大理石上，以暖金色侧光拍摄。'
                ? $latest['brief'] : $row['brief']."\n陪衬道具：{{scene_props}}。\n配色：{{scene_palette}}。";
            $row['variables'] = $latest['variables'];
            $row['version']++;
        }
        if (CaseRemixReferenceRecipe::directProductModel($row['reference_profile'] ?? '')) {
            $row['allow_prompt_enhancement'] = false;
        }
        if ($row['id'] === self::SECOND_WORLD) {
            $row['uses_original_photo'] = true;
            $row['allow_prompt_enhancement'] = false;
        }
        if ($row['id'] === self::BRAND_IDENTITY) {
            $row['uses_brand_logo'] = true;
            $row['allow_prompt_enhancement'] = false;
        }
        if (($row['reference_profile'] ?? '') === HandheldFashionPosterRecipe::PROFILE) {
            $row['allow_prompt_enhancement'] = false;
            $row['product_replacement_fallbacks'] = HandheldFashionPosterRecipe::FALLBACKS;
        }
        if ($row['id'] === self::BRIDAL_PORTRAIT) {
            // Remove only a bundled edit preamble. Keep a tenant's following storyboard byte for byte.
            [$instruction, $story] = array_pad(explode("\n\n", $row['story'], 2), 2, null);
            if (in_array(hash('sha256', $instruction), [
                '015c20a5f1509c6f221b0b334b7e2194a4d00b31ecc5e60aa56cf22e2ba7a52c',
                '3075543b96208bc142fcdfb7b6fca1555f7bf662fb38d209c3a40d4f7b7f6055',
                'ceaf84d0249a74767fc839691e7c5901a634be99561fd7bdc0d146aa8675d780',
            ], true)) {
                $row['story'] = $story ?? $defaults[$row['id']]['story'];
                $row['version']++;
            }
        }
        if ($row['id'] === FrostedProductPhotoRecipe::ID) $row = FrostedProductPhotoRecipe::upgrade($row, $defaults[$row['id']]);
        // Promoted product photos still need the same visual adaptation as their tenant overrides.
        if (!empty($defaults[$row['id']]['adapt_builtin_product'])) $row['adapt_builtin_product'] = true;
        if ($row['id'] === HomeTravelRecipe::ID) {
            $row = HomeTravelRecipe::upgrade($row, $defaults[$row['id']]);
            unset($row['story_durations']);
        }
        if ($row['id'] === RunningShoeRecipe::ID && $row['kind'] === 'video') {
            $row = RunningShoeRecipe::inlineLegacyShots($row, $defaults[$row['id']]);
        }
        if ($row['id'] === PalaceSkincareRecipe::ID && $row['kind'] === 'video') {
            $row = PalaceSkincareRecipe::inlineLegacyShots($row);
        }
        if (in_array($row['reference_profile'] ?? '', [TwoCatsRecipe::PROFILE, LipstickFilmRecipe::PROFILE], true) && $row['kind'] === 'video') $row['story_durations'] = [(int)$row['duration']];
        // Match only the bundled short cut when upgrading previously saved site copies.
        if ($row['id'] === KitchenUnpackingRecipe::ID && $row['kind'] === 'video'
            && in_array((int)$row['duration'], [10, 22], true)
            && hash('sha256', $row['story']) === '09c509033de0ccfe12a3e8b422a7ad23fc842c7b7c5570d0d3e7fe4321da0913') {
            $latest = $defaults[$row['id']];
            $row['story'] = $latest['story'];
            $row['duration'] = $latest['duration'];
            $row['brief'] = preg_replace('/^按上传商品图制作10秒(?:、3:4)?的生活分享开袋视频。/u',
                '按上传商品图制作22秒的生活分享开袋视频。', $row['brief']);
            if (($row['preferred_model_code'] ?? '') === 'minimax-h3') $row['preferred_model_code'] = $latest['preferred_model_code'];
            if (strtolower($row['quality'] ?? '') === '768p') $row['quality'] = $latest['quality'];
            $row['version']++;
        }
        if ($row['id'] === self::NYC_FASHION) {
            // A tenant may have saved a stock storyboard just to change its category or preview.
            $shippedVersion = [
                '6cebaf68a313ec99ab9c113e7cf8f754aaf743dfde0fa29c9ee463bc2c01f14a' => 1,
                '8dc2febdb11b0dfa44bbbe6f923030e40dd8d67f3f617c257998bc7c9572746e' => 2,
            ][hash('sha256', $row['story'])] ?? null;
            if ($shippedVersion !== null) {
                $latest = $defaults[self::NYC_FASHION];
                $row['story'] = $latest['story'];
                $row['version'] += $latest['version'] - $shippedVersion;
            }
        }
        if (in_array($row['id'], [ProductModelTrialRecipe::SELFIE, ProductModelTrialRecipe::HOVER, ProductModelTrialRecipe::TUMBLER, GarmentTryOnRecipe::ID, CatSnackCallRecipe::ID, KitchenUnpackingRecipe::ID, RunningShoeRecipe::ID, PalaceSkincareRecipe::ID, SummerCanRecipe::ID, self::LONDON, self::NYC_FASHION], true)
            && RemixCanvasFormat::omit($row['story']) === $defaults[$row['id']]['story']) {
            $row['story_durations'] = $defaults[$row['id']]['story_durations'];
        }
        if (in_array($row['id'], [GarmentTryOnRecipe::UNBOXING_ID, DrinkTastingRecipe::ID], true)) {
            $row['story_durations'] = $defaults[$row['id']]['story_durations'];
            $row['allow_prompt_enhancement'] = false;
        }
        // A site may have saved a bundled recipe while editing the category or media.
        $sourceRevisions = [
            self::LYCHEE => ['41305b7e2f91448724d85b91c50556132357398fb25f1009095a4b6d5b0bc714'],
            self::SNEAKER => [
                '91e4e89cb6e60009d32e2bc8761f67f5c01cb6413be99aa0d26be6032878e412',
                'b21e3447d25c2549c5ef9a164471c59e73a7a8dcb0566f841c9ef2a1e9d65fe4',
            ],
            'custom_0c2d2e30ade21396e40baf3a' => [
                '3be1257bcd6108394abd413b5a2ad39bc150acb64521ff224d4859ab04e33e1b',
                '9a41a9999915e1792fa23c2de46f751e4deeb62a39969a1a6115667eafae0d51',
            ],
            'custom_0ef0915e1b3c1329361ecbc6' => [
                '533bcd42a1d54ad27c754a9864447fd5260db38b932e3abc6606f294c9659e96',
                'cf70029fa80d308673bb97de72dda1024e131360f6dcc94205b6124d6c02001d',
            ],
            'custom_3c7d8cf3674a0413fffa7287' => [
                '5175e39d0be2ab45497cbb22488f53b69ae8666b7944639fe8ecd9930720faee',
                '2698df860fd6e940da7daa028d3ecf5f5933ef7337bf2f100633cab7b99328c3',
            ],
            'noio-speaker-ugc-review' => [
                'f29d3ccbcc9d654c99ed2fa19f3a5b3cc4b0880be7fe84a528c69b5701039f15',
                '2261aebbdb975e4803b15d989128a6a20fdc003ed7d6a12abba9af65321d4cb0',
            ],
        ];
        if ($row['id'] === PalaceDramaRecipe::ID && $row['kind'] === 'video') {
            // Upgrade the shipped 10s cut, including copies saved to change media or category.
            if (hash('sha256', $row['story']) === 'ac6e3aa79e28627174385a7351f42d80bbc19581774068a116926a99a2c54ffd'
                && in_array((int)$row['duration'], [10, 15, 25, 30], true)) {
                $latest = $defaults[$row['id']];
                $row['story'] = $latest['story'];
                foreach (['duration'=>10, 'ratio'=>'3:4', 'quality'=>'768p', 'preferred_model_code'=>'minimax-h3'] as $key => $old) {
                    if (($row[$key] ?? null) === $old) $row[$key] = $latest[$key];
                }
                $row['brief'] = preg_replace('/^按上传商品图制作10秒宫廷反差剧情广告。/u',
                    '按上传商品图制作'.$row['duration'].'秒宫廷反差剧情广告。', $row['brief']);
                $row['version']++;
            }
            $row['story_durations'] = PalaceDramaRecipe::durations($row);
        }
        $revision = $sourceRevisions[$row['id']] ?? null;
        if ($revision && hash('sha256', $row['story'] ?? '') === $revision[0]
            && (!isset($revision[1]) || hash('sha256', json_encode($row['variables'], JSON_UNESCAPED_UNICODE)) === $revision[1])) {
            $row['version']++;
            $row['story'] = $defaults[$row['id']]['story'];
            if (isset($revision[1])) $row['variables'] = $defaults[$row['id']]['variables'];
        }
        if ($row['id'] === BlackFridayHelicopterRecipe::ID && (
            $row['story'] === $defaults[$row['id']]['source']['prompt']
            || hash('sha256', $row['story']) === '5b484d12958401f754d92706c0f9efb09c1310f8b74cd4059db568af128692e3'
        )) {
            $latest = $defaults[$row['id']];
            $variables = array_column($row['variables'], null, 'key');
            $newVariables = array_column($latest['variables'], null, 'key');
            if (($variables['product_details']['default'] ?? '') === '黑色头戴式耳机，圆形软耳罩与金色饰件') {
                $variables['product_details']['default'] = $newVariables['product_details']['default'];
            }
            if ($row['brief'] === '参考商品图制作10秒黑五直升机快递盒街头特效广告。'."\n商品外观：{{product_details}}。\n箱体活动文案：{{campaign_text}}。") {
                $row['brief'] = $latest['brief'];
            }
            $row['version']++;
            $row['story'] = $latest['story'];
            $row['variables'] = array_values($variables + $newVariables);
        }
        if ($row['id'] === self::SNEAKER && empty($row['role_based_references']) && isset($row['brief'], $row['story'], $row['variables'])) {
            $recipeHash = hash('sha256', json_encode([$row['brief'], $row['story'], $row['variables']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            if (in_array($recipeHash, [
                '4af5e9a4cb56bb14339276c876bbdf972fa03c69af6d3886350687b490abca31',
                '2fe9fede2701ce547564c0b475088e33c722428e04f748145cf7fc3b7b558a96',
            ], true)) {
                $row['version']++;
                $row = array_replace($row, array_intersect_key($defaults[self::SNEAKER], array_flip(['brief', 'story', 'variables', 'role_based_references'])));
            }
        }
        // The first editor also saved the unmodified recipe when tenants only changed preview media.
        // Upgrade that exact bundled recipe, preserving tenant-authored text, variables and settings.
        $knownRecipes = [
            '1c0636c61f4ed6d63be955dfb08a459dba0efa6fad3021c3fc79bcc1912ee45a' => 'e577b616310b6746df0f3686aa7d7dbd427dd0c015c37feaed20b5bbb08aa945',
            'a8413293a8d5a9ca4e591d74b7ee80c9bfac0a0d229e918c8320063b6708c362' => '720e54b2753778b1167a949def445e5effb130a11f14e95921bc6b70d5c21e7b',
            '89f54de893f8e582c757b92485ffb28f8dfa49cb21c5f2e02db93d75c7388591' => '874a3a1e75da98c95b98013c4c1513b241df63fbb8af7d7cece54efb4b8722b6',
            '1baa02c3169dc0d116b69f7c5f8bd9dc81c459120604f827f0b0e4e94203a36a' => '874a3a1e75da98c95b98013c4c1513b241df63fbb8af7d7cece54efb4b8722b6',
        ];
        if ($row['id'] === self::BUILTIN && isset($row['story'], $row['variables'])
            && ($knownRecipes[hash('sha256', $row['story'])] ?? null) === hash('sha256', json_encode($row['variables'], JSON_UNESCAPED_UNICODE))) {
            // Invalidate drafts opened with the former sample, including tenant copies saved only to change preview media.
            $row['version']++;
            if ($row['name'] === '桂花软糖礼盒 · 花窗糖坊') $row['name'] = $defaults[self::BUILTIN]['name'];
            $row['story'] = $defaults[self::BUILTIN]['story'];
            $row['variables'] = $defaults[self::BUILTIN]['variables'];
        }
        // Apply after legacy recipe fingerprint checks, including tenant-saved copies.
        $row['brief'] = RemixCanvasFormat::omit($row['brief']);
        $row['story'] = RemixCanvasFormat::omit($row['story']);
        return $row;
    }

    private static function usesProductRecipe(array $row, array $defaults): bool
    {
        $builtin = $defaults[self::BUILTIN];
        return $row['id'] === self::BUILTIN && $row['story'] === $builtin['story'] && $row['variables'] === $builtin['variables'];
    }

    private static function mediaFiles(int $tenant)
    {
        return Db::name('tenant_file')->where(['tenant_id'=>$tenant, 'source'=>FileEnum::SOURCE_ADMIN])
            ->whereIn('type', [FileEnum::IMAGE_TYPE, FileEnum::VIDEO_TYPE])->whereRaw('(delete_time IS NULL OR delete_time = 0)');
    }

    public static function save(int $tenant, array $params): string
    {
        $id = self::text($params, 'id', 60);
        $fields = [];
        foreach (['name'=>90, 'category'=>30, 'brief'=>2000, 'story'=>10000, 'kind'=>8, 'ratio'=>12] as $key=>$limit) {
            $fields[$key] = self::text($params, $key, $limit);
        }
        $fields['story'] = RemixCanvasFormat::omit($fields['story']);
        $fields['brief'] = RemixCanvasFormat::omit($fields['brief']);
        if (!$fields['name'] || $fields['category'] === '' || !$fields['brief'] || !$fields['story']) throw new InvalidArgumentException('请填写模板名称、分类、短文案和完整分镜');
        if (!in_array($fields['kind'], ['image','video'], true) || !preg_match('/^[1-9]\d?:[1-9]\d?$/D', $fields['ratio'])) throw new InvalidArgumentException('请选择作品类型和画面比例');
        $fields['duration'] = $fields['kind'] === 'video' ? self::integer($params, 'duration', 1, 120) : 0;
        $fields['sort'] = self::integer($params, 'sort', 0, 999999);
        $fields['status'] = self::integer($params, 'status', 0, 1);
        $fields['reference_file_id'] = self::integer($params, 'reference_file_id', 0, PHP_INT_MAX);
        $fields['preview_file_id'] = self::integer($params, 'preview_file_id', 0, PHP_INT_MAX);
        $fields['preview_kind'] = self::text($params, 'preview_kind', 8);
        if (!in_array($fields['preview_kind'], ['image','video'], true)) throw new InvalidArgumentException('请选择预览素材类型');
        $defaults = self::defaults();
        return self::write($tenant, $id, $params, $defaults, static function (?array $current) use ($tenant, $id, $fields, $params, $defaults) {
            if (in_array($id, [HomeTravelRecipe::ID, SummerCanRecipe::ID, SnackBagRecipe::ID, QuiltShowcaseRecipe::ID], true) && $fields['kind'] !== 'video') {
                throw new InvalidArgumentException('此模板用于视频创作');
            }
            if ($id === GarmentTryOnRecipe::UNBOXING_ID && ($fields['kind'] !== 'video' || $fields['duration'] !== $defaults[$id]['duration'])) {
                throw new InvalidArgumentException('开箱换装模板使用10秒视频分镜');
            }
            if ($id === DrinkTastingRecipe::ID && ($fields['kind'] !== 'video' || $fields['duration'] !== $defaults[$id]['duration'])) {
                throw new InvalidArgumentException('饮品试喝模板使用10秒视频分镜');
            }
            if ($id === PalaceDramaRecipe::ID && $fields['kind'] === 'video'
                && !in_array($fields['duration'], PalaceDramaRecipe::durations($fields), true)) {
                throw new InvalidArgumentException('请选择分镜支持的时长');
            }
            if (in_array($id, [KitchenUnpackingRecipe::ID, ProductModelTrialRecipe::TUMBLER, GarmentTryOnRecipe::ID, RunningShoeRecipe::ID, PalaceSkincareRecipe::ID, SummerCanRecipe::ID, self::LONDON, self::NYC_FASHION], true) && $fields['kind'] === 'video'
                && $fields['story'] === $defaults[$id]['story'] && $fields['duration'] !== $defaults[$id]['duration']) {
                throw new InvalidArgumentException('请选择分镜支持的时长');
            }
            $referenceFactFields = $current['reference_fact_fields'] ?? [];
            $fields['variables'] = self::variables($params['variables'] ?? [], $fields['brief']."\n".$fields['story'], $referenceFactFields);
            if ($referenceFactFields) $fields['reference_fact_fields'] = $referenceFactFields;
            $ref = $fields['reference_file_id'];
            $configuredReferences = $params['default_reference_keys'] ?? $current['default_reference_keys'] ?? null;
            if ($configuredReferences !== null) {
                $fields['default_reference_keys'] = CaseRemixReferences::save($tenant, $configuredReferences, $defaults[$id]['shared_media'] ?? [], $fields['kind']);
                $previousRoles = array_intersect_key($current['default_reference_roles'] ?? [], array_flip($fields['default_reference_keys']));
                $fields['default_reference_roles'] = CaseRemixReferences::savedPurposes($params['default_reference_roles'] ?? $previousRoles, $fields['default_reference_keys']);
            } elseif ($ref ? !self::files($tenant)->where('id', $ref)->find() : !self::builtinMedia($defaults, $id, 'product')) {
                throw new InvalidArgumentException('请选择本站素材库中的商品参考图');
            }
            $fields['model_reference_file_id'] = self::integer($params + ($current ?? []), 'model_reference_file_id', 0, PHP_INT_MAX);
            if (($current['reference_profile'] ?? '') === ProductDetailReferences::PROFILE && $ref !== $current['reference_file_id']
                && $fields['model_reference_file_id'] === $current['model_reference_file_id']) $fields['model_reference_file_id'] = 0;
            if ($fields['model_reference_file_id'] && !self::files($tenant)->where('id', $fields['model_reference_file_id'])->find()) {
                throw new InvalidArgumentException('请选择本站素材库中的模特参考图');
            }
            if (isset($current['quality'])) $fields['quality'] = $current['quality'];
            if (isset($current['product_replacement_fallbacks'])) {
                $fields['product_replacement_fallbacks'] = array_intersect_key(
                    $current['product_replacement_fallbacks'],
                    array_column(self::briefVariables($fields), 'key', 'key')
                );
            }
            $profile = !empty($current['role_based_references']) ? ($current['reference_profile'] ?? '') : ($params['reference_profile'] ?? '');
            if ($profile !== '' && !in_array($profile, CaseRemixReferenceRecipe::CONFIGURABLE_PROFILES, true)) {
                throw new InvalidArgumentException('请选择有效的参考图识别方式');
            }
            if ($profile === HandheldFashionPosterRecipe::PROFILE && ($id !== HandheldFashionPosterRecipe::ID || $fields['kind'] !== 'image')) {
                throw new InvalidArgumentException('手持产品遮眼海报使用图片生成');
            }
            if (CaseRemixReferenceRecipe::directProductModel($profile)
                && (($defaults[$id]['reference_profile'] ?? '') !== $profile || $fields['kind'] !== 'image')) {
                throw new InvalidArgumentException('请选择有效的参考图识别方式');
            }
            if ($profile === CaseRemixReferenceRecipe::CHARACTER_PROFILE) {
                $editableCopy = in_array($id, [self::SPATIAL_POSTER, self::STEAM_ARCHIVE, self::STAIRCASE_PORTRAIT], true);
                $expectedKind = $editableCopy || in_array($id, [self::FIGURE_BOX, self::BRIDAL_PORTRAIT, self::PARTY_GRID], true) ? 'image' : 'video';
                if ($fields['kind'] !== $expectedKind || (!$editableCopy && $fields['variables']) || $fields['model_reference_file_id']) {
                    throw new InvalidArgumentException('请保留模板生成类型，并使用主角参考图');
                }
            }
            if ($profile === CaseRemixReferenceRecipe::PRODUCT_PHOTO_PROFILE && ($fields['kind'] !== 'image' || $fields['model_reference_file_id'])) {
                throw new InvalidArgumentException('商品摄影模板使用图片生成和商品参考图');
            }
            if ($profile === LipstickFilmRecipe::PROFILE && ($id !== LipstickFilmRecipe::ID || $fields['kind'] !== 'video'
                || $fields['duration'] !== 20 || $fields['variables'] || $fields['model_reference_file_id'])) {
                throw new InvalidArgumentException('此模板使用口红商品图和20秒分镜');
            }
            if ($profile === BillboardPosterRecipe::PROFILE) {
                if ($id !== BillboardPosterRecipe::ID || $fields['kind'] !== 'image' || $fields['variables']) {
                    throw new InvalidArgumentException('此图片模板使用商品图和人物图');
                }
            }
            if ($profile === TwoCatsRecipe::PROFILE) {
                $fields['second_model_reference_file_id'] = self::integer($params + ($current ?? []), 'second_model_reference_file_id', 0, PHP_INT_MAX);
                $secondId = $fields['second_model_reference_file_id'];
                if ($secondId && !self::files($tenant)->where('id', $secondId)->find()) throw new InvalidArgumentException('请选择本站素材库中的猫参考图');
            }
            if ($profile !== '') {
                if ($profile === CaseRemixReferenceRecipe::PRODUCT_PROFILE && $fields['model_reference_file_id']) {
                    throw new InvalidArgumentException('此识别方式只使用商品参考图');
                }
                $fields['reference_profile'] = $profile;
                if ($fields['kind'] !== ($current['kind'] ?? null) || !isset($fields['quality'])) {
                    $fields['quality'] = $fields['kind'] === 'image' ? '1k' : '480p';
                }
                if ($fields['kind'] === 'video') {
                    $quality = self::text($params, 'quality', 12);
                    if ($quality !== '' && !preg_match('/^[1-9]\d{0,3}[pk]$/Di', $quality)) {
                        throw new InvalidArgumentException('请选择有效的视频分辨率');
                    }
                    if ($quality !== '') $fields['quality'] = strtolower($quality);
                    $modelCode = self::text($params + ($current ?? []), 'preferred_model_code', 80);
                    if ($modelCode !== '') $fields['preferred_model_code'] = $modelCode;
                } elseif (($current['kind'] ?? '') === 'image' && isset($current['preferred_model_code'])) {
                    $fields['preferred_model_code'] = $current['preferred_model_code'];
                }
            }
            if ($profile !== '' || !empty($current['role_based_references'])) $fields['role_based_references'] = true;
            $fields['use_builtin_preview'] = self::builtinMedia($defaults, $id, 'preview')
                ? self::integer($params + ($current ?? []), 'use_builtin_preview', 0, 1) : 0;
            $preview = $fields['preview_file_id'];
            $type = $fields['preview_kind'] === 'video' ? FileEnum::VIDEO_TYPE : FileEnum::IMAGE_TYPE;
            if ($preview && !self::mediaFiles($tenant)->where(['id'=>$preview, 'type'=>$type])->find()) throw new InvalidArgumentException('请选择本站素材库中对应类型的预览素材');
            return CaseRemixCategories::selectForTemplate($tenant, $params['category_id'] ?? '', $fields['category'], $id) + $fields;
        });
    }

    private static function variables($rows, string $source, array $referenceFactFields): array
    {
        if (!is_array($rows) || count($rows) > 30) throw new InvalidArgumentException('模板最多支持 30 个变量');
        $variables = [];
        foreach ($rows as $row) {
            if (!is_array($row)) throw new InvalidArgumentException('变量格式无效');
            $key = self::text($row, 'key', 40);
            $label = self::text($row, 'label', 40);
            $default = self::text($row, 'default', 500);
            if (!preg_match('/^[a-z][a-z0-9_]*$/D', $key) || isset($variables[$key]) || $default === '' || $label === '') throw new InvalidArgumentException('请填写唯一的英文变量名、显示名称和默认值');
            $variables[$key] = compact('key','label','default');
        }
        preg_match_all(self::SLOT, $source, $matches);
        $literal = preg_replace(self::SLOT, '', $source);
        if (str_contains($literal, '{{') || str_contains($literal, '}}') || array_diff($matches[1], array_keys($variables))
            || array_diff(array_keys($variables), $matches[1], $referenceFactFields)) {
            throw new InvalidArgumentException('请核对短文案和分镜中的变量与变量定义');
        }
        return array_values($variables);
    }

    private static function briefVariables(array $row): array
    {
        preg_match_all(self::SLOT, $row['brief'], $matches);
        return array_values(array_filter($row['variables'], static fn(array $v): bool => in_array($v['key'], $matches[1], true)));
    }

    private static function substitute(string $text, array $values): string
    {
        return preg_replace_callback(self::SLOT, static fn($match) => $values[$match[1]], trim($text));
    }

    public static function render(array $row, array $input, ?string $editedBrief = null, bool $productImage = false, bool $resolvedFields = false, ?array $observations = null, ?string &$editorBrief = null, string $direction = '', int $referenceCount = 1): string
    {
        $public = array_column(self::briefVariables($row), 'default', 'key');
        $defaults = array_column($row['variables'], 'default', 'key');
        $values = $defaults;
        foreach ($public as $key => $default) {
            $value = self::text($input, $key, 500);
            if ($value !== '' || ($row['id'] === self::BRAND_IDENTITY && array_key_exists($key, $input))) $values[$key] = $value;
        }
        if ($row['id'] === GarmentTryOnRecipe::ID && $editedBrief !== null && self::text($input, 'approved_feature', 500) === '') {
            $values['approved_feature'] = '不添加';
        }
        if ($observations !== null && BlackFridayHelicopterRecipe::applies($row)) {
            $values = BlackFridayHelicopterRecipe::resolvedFields($observations) + $values;
        }
        if (CaseRemixReferenceRecipe::directProductModel($row['reference_profile'] ?? '')) {
            if ($productImage && $row['id'] === self::TROUSERS_POSTER) {
                $values['detail_view'] = 'a distinctive seam, closure or fabric texture on the same garment worn in the main image';
                $values['garment_options'] = 'Leave the area below the card uncluttered. Omit swatches and size buttons.';
            }
            $editorBrief = self::substitute($row['brief'], $values);
            return self::substitute($row['story'], $values);
        }
        if (!empty($row['product_image_only'])) {
            $editorBrief = self::substitute($row['brief'], $values);
            $story = self::substitute($row['story'], $values);
            return $referenceCount > 1 && $direction !== '' ? $story."\n\n".$direction : $story;
        }
        $brief = $editedBrief ?? self::substitute($row['brief'], $values);
        $editorBrief = $brief;
        if (in_array($row['id'], [self::BRAND_IDENTITY, self::SECOND_WORLD], true)) {
            $story = self::substitute($row['story'], $values);
            if ($row['id'] === self::SECOND_WORLD && $referenceCount > 1) {
                $story .= "\n\nThe first image is the original photograph. Use additional images only to clarify details of that same scene.";
            }
            return $brief === self::substitute($row['brief'], $values) ? $story : $story."\n\n".$brief;
        }
        if ($row['id'] === HandheldPerfumeRecipe::ID) {
            $stock = array_column(self::defaults()[$row['id']]['variables'], 'default', 'key');
            $values = HandheldPerfumeRecipe::adapt($values, $stock, $productImage, $brief);
        }
        if ($row['id'] === HomeTravelRecipe::ID) $brief = HomeTravelRecipe::generationBrief($row['brief'], $brief, self::text($values, 'cta', 500));
        $catalogDefaults = self::defaults();
        if ($row['id'] === FrostedProductPhotoRecipe::ID && $row['story'] === $catalogDefaults[$row['id']]['story']) {
            $note = $brief === $catalogDefaults[$row['id']]['brief'] ? '' : $brief;
            return FrostedProductPhotoRecipe::render($row['story'], $note, $referenceCount);
        }
        $productRecipe = self::usesProductRecipe($row, $catalogDefaults);
        if ($productRecipe) {
            [$brief, $values] = OsmanthusProductRecipe::adapt($row, $values, $brief, $brief !== self::substitute($row['brief'], $values), $productImage, $resolvedFields, $observations);
        }
        if ($observations !== null && ($row['id'] === self::SNEAKER || !empty($row['role_based_references']))) {
            $privateFields = !empty($row['role_based_references'])
                ? CaseRemixReferenceRecipe::privateFields($row) : self::POSTER_VISUAL_FIELDS;
            foreach ($privateFields as $key) {
                if (isset($defaults[$key], $observations[$key]) && !isset($public[$key])) $values[$key] = $observations[$key];
            }
        }
        $story = match ($row['kind'] === 'video' ? $row['id'] : null) {
            GarmentTryOnRecipe::ID => GarmentTryOnRecipe::dialogue(self::substitute($row['story'], $values), $values['approved_feature'] ?? ''),
            RunningShoeRecipe::ID => RunningShoeRecipe::renderStory($row, $values),
            PalaceSkincareRecipe::ID => PalaceSkincareRecipe::renderStory($row, $values),
            default => self::substitute($row['story'], $values),
        };
        if ($productRecipe) $story = OsmanthusProductRecipe::voiceover($story, $values['selling_points'], $brief);
        if ($row['id'] === TakeawayPosterRecipe::ID && $row['story'] === $catalogDefaults[$row['id']]['story']) {
            $story = TakeawayPosterRecipe::story($story, $values, $catalogDefaults[$row['id']], $productImage);
        }
        if ($row['id'] === SodaCloseupRecipe::ID && $row['story'] === $catalogDefaults[$row['id']]['story']) {
            $stock = array_column($catalogDefaults[$row['id']]['variables'], 'default', 'key');
            $productFields = array_intersect_key($stock, SodaCloseupRecipe::VISION_FIELDS);
            if ($productImage || array_diff_assoc($productFields, $values) || $brief !== self::substitute($row['brief'], $values)) {
                $story = SodaCloseupRecipe::ADAPTED_STORY;
            }
        }
        if ($row['id'] === CookieStackPosterRecipe::ID) {
            $sample = array_column($catalogDefaults[CookieStackPosterRecipe::ID]['variables'], 'default', 'key');
            [$brief, $story] = CookieStackPosterRecipe::adapt($brief, $story, $values, $sample, $productImage);
            $editorBrief = $brief;
        }
        if (!empty($row['reference_fact_fields'])) {
            // Imported story text remains intact. The generation request supplies the current inputs separately.
            $referenceFacts = array_intersect_key($values, array_flip($row['reference_fact_fields']));
            $labels = array_column($row['variables'], 'label', 'key');
            $story .= "\n\n本次设置与参考素材\n画幅、时长和商品人物细节以本次请求为准。口播按本次商品和画面调整，使用经历和性能只采用用户明确确认的信息。";
            foreach ($referenceFacts as $key => $value) {
                $story .= "\n".$labels[$key].'：'.$value;
            }
        }
        return $brief.($direction === '' ? '' : "\n".$direction)."\n\n".$story;
    }

    /** Strings are user-authored text. Only untouched chips may use a recognized value. */
    public static function resolveBrief(array $row, array $parts, array $values, array $facts, bool $appendMissingFacts = true): array
    {
        $fields = array_column(self::briefVariables($row), 'label', 'key');
        $text = '';
        foreach ($parts as $part) {
            if (is_string($part)) {
                $text .= $part;
                continue;
            }
            $key = is_array($part) ? ($part['field'] ?? null) : null;
            if (!is_string($key) || !isset($fields[$key]) || !array_key_exists($key, $values)) {
                throw new InvalidArgumentException('请核对模板变量');
            }
            $values[$key] = $facts[$key] ?? self::text($values, $key, 500);
            $text .= $values[$key];
        }
        // Freeform editing may remove a chip entirely. Keep recognized product facts in the private recipe.
        if ($appendMissingFacts) {
            foreach ($fields as $key => $label) {
                if (!array_key_exists($key, $values) && isset($facts[$key])) {
                    $values[$key] = $facts[$key];
                    $text .= "\n".$label.'：'.$facts[$key];
                }
            }
        }
        return [$text, $values];
    }

    public static function checkDisplayedPrice(array $input, array $quote): void
    {
        if (!is_numeric($input['expected_points'] ?? null) || (float)$input['expected_points'] !== (float)$quote['user_charge_points']
            || !isset($input['expected_sku']) || (int)$input['expected_sku'] !== (int)($quote['market_sku_id'] ?? $quote['sku_id'] ?? $input['expected_sku'])) {
            throw new InvalidArgumentException('生成报价已更新，请确认后重新提交');
        }
    }

    /** Old bundled tasks stored just the compiled prompt. Match the authored scene and narration before splitting. */
    public static function legacyDisplayBrief(string $prompt): ?string
    {
        $offset = strrpos($prompt, "\n\nTimestamped prompts\n0-2s：斜上方近景。");
        if ($offset === false) return null;
        $story = substr($prompt, $offset);
        foreach (["\n\nUI / Graphic layout\n", "\n\nColor / Lighting\n", "\n\nMusic / SFX\n", "\n\nDialogue / voice-over\n0-2s [旁白] 轻声：「靠近一点。」"] as $section) {
            if (!str_contains($story, $section)) return null;
        }
        return substr($prompt, 0, $offset);
    }

    /** Expand only on the ordinary image/video endpoints, before their validation, quote and history snapshot. */
    private static function fixedImageSource(array $row, array $builtinMedia): ?array
    {
        if ($row['kind'] !== 'image') return null;
        return $builtinMedia['edit_source'] ?? ($row['id'] === self::BRIDAL_PORTRAIT ? ($builtinMedia['preview'] ?? null) : null);
    }

    private static function generationWithEditableReferences(int $tenant, int $user, array $row, array $builtin, array $params, array $input, ?string &$displayBrief): array
    {
        $assets = CaseRemixReferences::bind($tenant, $row, $builtin, $params['reference_assets'] ?? [], $input['default_reference_keys']);
        $roles = $input['reference_roles'] ?? array_fill(0, count($assets), '');
        if (!is_array($roles) || !array_is_list($roles) || count($roles) !== count($assets)
            || array_filter($roles, static fn($role) => !CaseRemixReferences::validPurpose($role))) {
            throw new InvalidArgumentException('请核对素材用途');
        }
        if (!is_array($input['values'] ?? null)) throw new InvalidArgumentException('请核对模板变量');
        $brief = self::text($input, 'brief_text', 10000);
        $displayBrief = self::text($input, 'display_brief', 10000);
        $image = $row['kind'] === 'image';
        $fixed = self::fixedImageSource($row, $builtin);
        unset($params['case_remix'], $params['reference_images'], $params['video_urls'], $params['audio_urls']);
        if ($image) {
            $ids = $input['asset_ids'] ?? [];
            if (!is_array($ids) || !array_is_list($ids) || count($ids) !== count($assets)) {
                throw new InvalidArgumentException('请核对参考素材');
            }
            foreach ($assets as $index => &$asset) {
                if ($asset['type'] !== 'image') throw new InvalidArgumentException('请使用图片素材');
                if ($input['default_reference_keys'][$index] !== '') continue;
                if (!is_string($ids[$index]) || $ids[$index] === '') throw new InvalidArgumentException('请选择已上传的参考图');
                $file = WorkspaceMediaPickerService::resolve($tenant, $user, $ids[$index]);
                if (!in_array($file['type'] ?? null, ['image', FileEnum::IMAGE_TYPE], true)) throw new InvalidArgumentException('请使用图片素材');
                $asset['url'] = $asset['uri'] = $file['url'];
            }
            unset($asset);
            if (!empty($row['uses_original_photo'])) {
                $sources = array_keys($roles, 'source', true);
                if (count($sources) !== 1) throw new InvalidArgumentException('请选择一张原图');
                $index = $sources[0];
                array_unshift($assets, ...array_splice($assets, $index, 1));
                array_unshift($roles, ...array_splice($roles, $index, 1));
            }
            $images = array_column($assets, 'url');
            if ($fixed !== null) array_unshift($images, self::fileUrl($tenant, $fixed));
            $params['reference_images'] = $images;
            unset($params['reference_assets']);
            if ($row['id'] === self::BRIDAL_PORTRAIT && count($images) === 2) {
                $selection = CaseRemixModelQuoteException::forCandidate(static fn(): array => AigcImageChannelService::resolveSelection($tenant, $params));
                if (($selection['channel']['model_code'] ?? '') === 'ideogram-character') {
                    $params['reference_assets'] = [
                        ['type'=>'image', 'field'=>IdeogramCharacterGeneration::SOURCE, 'url'=>$images[0]],
                        ['type'=>'image', 'field'=>IdeogramCharacterGeneration::CHARACTER, 'url'=>$images[1]],
                    ];
                }
            }
        } else {
            $params['reference_assets'] = $assets;
        }
        $hasImage = in_array('image', array_column($assets, 'type'), true);
        $prompt = trim(self::render($row, $input['values'], $brief, $hasImage, true, referenceCount: count($assets)));
        if ($image && $brief !== '' && !str_contains($prompt, $brief)) $prompt = $brief."\n\n".$prompt;
        $params['prompt'] = $prompt.CaseRemixReferences::purposeGuidance($roles, $assets, (int)($fixed !== null));
        $params['ratio'] ??= $row['ratio'];
        return $params;
    }

    public static function generation(int $tenant, string $kind, array $params, bool $submit = false, ?string &$displayBrief = null, int $user = 0, bool $bindUploads = false): array
    {
        $displayBrief = null;
        if (!isset($params['case_remix'])) return $params;
        $input = $params['case_remix'];
        if (!is_array($input)) throw new InvalidArgumentException('同款模板无效');
        $defaults = self::defaults();
        $row = self::find($tenant, self::text($input, 'id', 60), $defaults);
        if (!$row || $row['kind'] !== $kind || $row['status'] !== 1 || $row['version'] !== self::integer($input, 'version', 1, PHP_INT_MAX)) {
            throw new InvalidArgumentException('模板已更新或停用，请刷新后重试');
        }
        if (array_key_exists('default_reference_keys', $input)) {
            return self::generationWithEditableReferences($tenant, $user, $row, $defaults[$row['id']]['shared_media'] ?? [], $params, $input, $displayBrief);
        }
        $analyze = array_key_exists('asset_ids', $input);
        $roleBased = self::usesRoleBasedReferences($row);
        $characterOnly = ($row['reference_profile'] ?? '') === CaseRemixReferenceRecipe::CHARACTER_PROFILE;
        $billboard = ($row['reference_profile'] ?? '') === BillboardPosterRecipe::PROFILE;
        $lipstick = ($row['reference_profile'] ?? '') === LipstickFilmRecipe::PROFILE;
        $travel = $row['id'] === HomeTravelRecipe::ID && $kind === 'video';
        $snackBag = $row['id'] === SnackBagRecipe::ID;
        $flexibleProduct = CaseRemixReferenceRecipe::flexibleProductVideo($row);
        $singleProduct = $lipstick || $flexibleProduct;
        $handheld = ($row['reference_profile'] ?? '') === HandheldFashionPosterRecipe::PROFILE;
        $directProductModel = CaseRemixReferenceRecipe::directProductModel($row['reference_profile'] ?? '');
        $characterVideo = $characterOnly && $kind === 'video';
        $characterPhoto = $characterOnly && $kind === 'image';
        $productPhoto = ($row['reference_profile'] ?? '') === CaseRemixReferenceRecipe::PRODUCT_PHOTO_PROFILE;
        $productImageOnly = !empty($row['product_image_only']);
        $fixedEditSource = self::builtinMedia($defaults, $row['id'], 'edit_source');
        $blackFriday = BlackFridayHelicopterRecipe::applies($row);
        $productModelTrial = $roleBased && in_array($row['id'], ProductModelTrialRecipe::IDS, true);
        $productDetail = $roleBased && ($row['reference_profile'] ?? '') === ProductDetailReferences::PROFILE;
        $catCall = $roleBased && ($row['reference_profile'] ?? '') === CatSnackCallRecipe::PROFILE;
        $cats = $roleBased && ($row['reference_profile'] ?? '') === TwoCatsRecipe::PROFILE;
        $palace = $roleBased && $row['id'] === PalaceDramaRecipe::ID
            && !array_diff(['spoken_name', 'product_details'], array_column($row['variables'], 'key'));
        if (isset($row['story_durations']) && !in_array(self::integer($params + $row, 'duration', 1, 120), $row['story_durations'], true)) {
            throw new InvalidArgumentException('请选择分镜支持的时长');
        }
        if ($kind === 'image' && !$analyze) throw new InvalidArgumentException('图片模板识别回填后即完成');
        if ($roleBased && (!$analyze || ($kind === 'video' && !isset($input['asset_roles'])))) {
            throw new InvalidArgumentException('请核对参考素材角色');
        }
        if (!is_array($input['values'] ?? null)) throw new InvalidArgumentException('请核对模板变量');
        $brief = array_key_exists('brief_text', $input) ? self::text($input, 'brief_text', 10000) : null;
        if ($brief === '') throw new InvalidArgumentException('请填写创作描述');
        $templateReference = isset($input['template_reference_index']) || !empty($input['template_reference']);
        $referenceCount = max(
            is_array($params['reference_images'] ?? null) ? count($params['reference_images']) : 0,
            is_array($params['reference_assets'] ?? null) ? count($params['reference_assets']) : 0
        );
        if (($characterPhoto || $productPhoto || $handheld || $directProductModel) && (!is_array($params['reference_images'] ?? null) || !array_is_list($params['reference_images'])
            || count($params['reference_images']) !== $referenceCount || !empty($params['reference_assets']))) {
            throw new InvalidArgumentException($characterPhoto ? '请核对主角参考图' : '请核对商品参考图');
        }
        if ($fixedEditSource !== null && $referenceCount !== 1) {
            throw new InvalidArgumentException($characterOnly ? '请选择一张主角参考图' : '请选择一张商品参考图');
        }
        $summer = $row['id'] === SummerCanRecipe::ID;
        $subjectWithExtras = ($singleProduct || $characterVideo) && $referenceCount > 1;
        $productImage = $referenceCount > (int)$templateReference || ($templateReference && (!empty($row['reference_file_id']) || !empty($row['adapt_builtin_product'])));
        $values = $input['values'];
        $facts = is_array($input['visual_facts'] ?? null) ? $input['visual_facts'] : null; // Previous PC clients.
        $displayBrief = array_key_exists('display_brief', $input) ? self::text($input, 'display_brief', 10000) : $brief;
        $direction = '';
        if ($row['id'] === self::SNEAKER || $roleBased) $facts = null;
        if ($analyze) {
            // The request filter trims every string in nested arrays. JSON preserves spaces adjacent to editable chips.
            $parts = json_decode(self::text($input, 'brief_parts', 100000), true);
            if (!is_array($parts) || !array_is_list($parts) || count($parts) > 10000 || !is_array($input['asset_ids'])
                || count($input['asset_ids']) !== $referenceCount) throw new InvalidArgumentException('提交内容已更改，请重新提交');
            $roles = $roleBased ? CaseRemixReferenceRecipe::referenceRoles($input['asset_ids'], $input['asset_roles'] ?? null, $row) : null;
            if ($subjectWithExtras || $summer) {
                $assets = $params['reference_assets'] ?? [];
                if (!is_array($assets) || !array_is_list($assets) || count($assets) !== $referenceCount
                    || array_filter($assets, static fn($asset) => !is_array($asset) || ($asset['type'] ?? '') !== 'image' || ($asset['role'] ?? 'reference_image') !== 'reference_image')) {
                    throw new InvalidArgumentException('请核对参考素材格式');
                }
            }
            if ($characterVideo && (!in_array($params['generation_method'] ?? '', ['omni_reference','image_reference'], true)
                || ($params['reference_assets'][0]['role'] ?? 'reference_image') !== 'reference_image')) {
                throw new InvalidArgumentException('请选择支持人物参考图的视频模型');
            }
            if (($singleProduct || $summer) && (!in_array($params['generation_method'] ?? '', ['omni_reference','image_reference'], true)
                || ($params['reference_assets'][0]['role'] ?? 'reference_image') !== 'reference_image')) {
                throw new InvalidArgumentException('请选择支持商品参考图的视频模型');
            }
            if (($productModelTrial || $catCall) && array_diff(['product', 'model'], $roles ?? [])) {
                throw new InvalidArgumentException($catCall ? '请补齐商品图和小猫参考图' : '请补齐商品图和模特图');
            }
            if ($cats && array_diff(array_keys(TwoCatsRecipe::ROLE_LABELS), $roles)) {
                throw new InvalidArgumentException('请补齐商品图和两张猫参考图');
            }
            if (($blackFriday || $palace || $row['id'] === TakeawayPosterRecipe::ID) && !in_array('product', $roles, true)) {
                throw new InvalidArgumentException('请上传或选择商品参考图');
            }
            // Validate the editable slots and their text before any billable analysis.
            [$original] = self::resolveBrief($row, $parts, $values, []);
            if (trim($original) !== $displayBrief) throw new InvalidArgumentException('提交内容已更改，请重新提交');
            if ($blackFriday && ($details = self::text($values, 'product_details', 500)) !== '') {
                // The editor serializes manually edited chips as text. This slot still follows the photo.
                $parts = array_map(static fn($part) => $part === $details ? ['field'=>'product_details'] : $part, $parts);
            }
            $analysisBrief = ($billboard || $lipstick) ? $row['brief'] : $displayBrief;
            $replacement = $row['product_replacement_fallbacks'] ?? [];
            $replacingProduct = !empty($row['adapt_builtin_product']) || !empty($row['reference_file_id']) || !in_array('template', $input['asset_ids'], true);
            if (in_array($row['id'], [SodaCloseupRecipe::ID, HandheldPerfumeRecipe::ID], true)) {
                $sampleName = array_column($defaults[$row['id']]['variables'], 'default', 'key')['product_name'];
                $name = self::text($values, 'product_name', 500);
                $replacingProduct = $replacingProduct || ($name !== '' && $name !== $sampleName);
            }
            if ($directProductModel || in_array($row['id'], [CookieStackPosterRecipe::ID, TakeawayPosterRecipe::ID, SodaCloseupRecipe::ID, HandheldPerfumeRecipe::ID], true)) $productImage = $replacingProduct;
            if ($replacement && $replacingProduct) {
                [$safeBrief, $values] = self::resolveBrief($row, $parts, $values, $replacement, false);
                foreach ($replacement as $key => $fallback) {
                    if (self::text($values, $key, 500) === '' && (!$handheld || !array_key_exists($key, $values))) $values[$key] = $fallback;
                }
                $brief = trim($safeBrief);
                $analysisBrief = $brief;
            }
            if ($submit && !$characterOnly && !$handheld && !$productImageOnly && !$directProductModel) {
                if ($travel) $analysisBrief = HomeTravelRecipe::generationBrief($row['brief'], $analysisBrief, self::text($values, 'cta', 500));
                $facts = CaseProductVision::recognize($tenant, $user, [
                    'id'=>$row['id'], 'version'=>$row['version'], 'asset_ids'=>$input['asset_ids'], 'brief_text'=>$analysisBrief,
                    'asset_roles'=>$roles,
                    'enhance_brief'=>($input['enhance_brief'] ?? false) === true,
                ])['fields'];
                $direction = $facts['_remix_direction'] ?? '';
                unset($facts['_remix_direction']);
                if ($blackFriday && empty($row['reference_file_id']) && in_array('template', $input['asset_ids'], true)) {
                    // The immutable sample's facts belong to its own image, never to an uploaded replacement.
                    $uri = $defaults[$row['id']]['shared_media']['product']['uri'];
                    $facts += $defaults[$row['id']]['sample_product_facts'][$uri] ?? [];
                }
                if ($roleBased && empty($row['reference_profile'])) $facts = CaseRemixReferenceRecipe::withBriefFacts($facts);
                [$resolved, $values] = self::resolveBrief($row, $parts, $values, $facts, !$roleBased);
                $brief = trim($resolved) ?: $brief;
            }
            if ($roleBased) $direction = trim(CaseRemixReferenceRecipe::referenceGuide($roles, $row)."\n".$direction);
            if ($summer) {
                [$schema] = SummerCanRecipe::visionPlan($row, $input['asset_ids'], $roles, false, $analysisBrief);
                $row = SummerCanRecipe::prepare($row, $schema, $facts ?? [], $submit);
            }
            if ($row['id'] === QuiltShowcaseRecipe::ID && $replacingProduct) {
                $facts = ($facts ?? []) + QuiltShowcaseRecipe::FALLBACKS;
            }
            if ($flexibleProduct) {
                $duration = self::integer($params + $row, 'duration', 1, 120);
                $row['story'] = HomeTravelRecipe::formatStory($row['story'], $duration);
            }
            if ($snackBag) {
                $values = SnackBagRecipe::contents($row, $values, $parts, $facts ?? [], $replacingProduct, $submit);
                [$brief] = self::resolveBrief($row, $parts, $values, [], false);
                $displayBrief = trim($brief);
            }
            if ($travel) {
                $row = HomeTravelRecipe::prepare($row, $values, $facts ?? [], $replacingProduct || $subjectWithExtras, $submit);
            }
            if ($catCall) {
                [$row, $brief, $values] = CatSnackCallRecipe::prepare($row, $parts, $values, $facts ?? [], $input['asset_ids'], $submit);
            }
            if ($productModelTrial) {
                $row = ProductModelTrialRecipe::prepare($row, $input['asset_ids'], $facts ?? [], $submit);
            }
            if ($row['id'] === KitchenUnpackingRecipe::ID) {
                [$brief, $values] = KitchenUnpackingRecipe::brief($row, $parts, $values, $facts ?? [], $replacingProduct, $submit);
                $displayBrief = $brief;
            }
            if ($productDetail && $row['id'] === PalaceSkincareRecipe::ID) {
                [$row, $brief, $values] = PalaceSkincareRecipe::prepare($row, $parts, $values, $facts ?? [], $replacingProduct,
                    $input['asset_ids'], $submit);
                $displayBrief = $brief;
            }
            if ($productDetail && $row['id'] === RunningShoeRecipe::ID) {
                [$row, $brief, $values] = RunningShoeRecipe::prepare($row, $parts, $values, $facts ?? [], $replacingProduct, $submit);
                $displayBrief = $brief;
            }
            if ($cats) {
                $changed = [];
                foreach ($roles as $i=>$role) {
                    if (isset(TwoCatsRecipe::ROLE_LABELS[$role]) && ($input['asset_ids'][$i] !== CaseRemixReferenceRecipe::TEMPLATE_IDS[$role]
                        || !empty($row[CaseRemixReferenceRecipe::FILE_FIELDS[$role]]))) $changed[] = $role;
                }
                [$row, $brief, $values] = TwoCatsRecipe::prepare($row, $parts, $values, $facts ?? [], $changed, $submit);
            }
            if ($palace) {
                [$row, $brief, $values] = PalaceDramaRecipe::prepare($row, $parts, $values, $facts ?? [],
                    $replacingProduct, $submit, (int)($params['duration'] ?? $row['duration']));
            }
        }
        if ($lipstick) {
            $params['prompt'] = $row['story']."\n\n".LipstickFilmRecipe::directions($row, $defaults[$row['id']], $input['asset_ids'], $facts ?? [], $submit);
            $displayBrief = $row['brief'];
        } elseif ($billboard) {
            $params['prompt'] = $row['story']."\n\n".BillboardPosterRecipe::directions($row, $defaults[$row['id']], $input['asset_ids'], $facts ?? [], $submit);
            $displayBrief = $row['brief'];
        } elseif ($handheld) {
            $copy = [];
            foreach (self::briefVariables($row) as $field) {
                $key = $field['key'];
                if (array_key_exists($key, $values)) $copy[$key] = self::text($values, $key, 500);
            }
            $params['prompt'] = HandheldFashionPosterRecipe::render($row, $copy, $input['asset_ids'], (string)$brief);
        } elseif ($characterPhoto && $row['variables']) {
            $copy = array_column($row['variables'], 'default', 'key');
            foreach (self::briefVariables($row) as $field) {
                $copy[$field['key']] = self::text($values, $field['key'], 500);
            }
            $params['prompt'] = self::substitute($row['story'], $copy);
            if ($fixedEditSource === null && $brief !== null && $brief !== self::substitute($row['brief'], $copy)) {
                $params['prompt'] .= "\n\n".$brief;
            }
        } elseif ($characterOnly) {
            $params['prompt'] = $row['story'];
            if ($row['id'] === self::PARTY_GRID && ($params['ratio'] ?? $row['ratio']) !== '1:1') {
                $params['prompt'] = str_replace('Nine vertical portrait images arranged in a square grid.',
                    'Nine portrait images arranged in three rows of three equal panels filling the selected canvas.', $params['prompt']);
            }
            if ($row['id'] === self::NYC_FASHION && ($params['ratio'] ?? $row['ratio']) !== '9:16') {
                $params['prompt'] = str_replace('15-second vertical 9:16 photorealistic', '15-second photorealistic', $params['prompt']);
            }
            $displayBrief = $row['brief'];
        } else {
            $params['prompt'] = self::render($row, $values, $brief, $productImage,
                $analyze || ($input['product_fields_resolved'] ?? false) === true, $facts, $defaultBrief, $direction, $referenceCount);
        }
        if (in_array($row['id'], [CookieStackPosterRecipe::ID, TakeawayPosterRecipe::ID, SodaCloseupRecipe::ID], true) || $palace || $cats || $catCall || $productImageOnly || $directProductModel) $displayBrief = $defaultBrief;
        // The runway story already binds additional views to identity only and defines all seven outfits.
        if (($lipstick || $characterVideo) && $subjectWithExtras && $row['id'] !== self::NYC_FASHION) {
            $params['prompt'] .= "\n\n".$direction;
        }
        $displayBrief ??= $defaultBrief;
        $params['ratio'] ??= $row['ratio'];
        if ($kind === 'video') $params['duration'] ??= $row['duration'];
        // Slot identities follow the assets through removal and replacement in the editor.
        $positions = [];
        if ($analyze) {
            foreach ($input['asset_ids'] as $index => $assetId) {
                $builtinRole = is_string($assetId) ? CaseRemixReferenceRecipe::templateRole($assetId) : null;
                if ($bindUploads && $builtinRole === null) {
                    if (!is_string($assetId) || $assetId === '') throw new InvalidArgumentException('请选择已上传的参考图');
                    $positions[$index] = $roles[$index] ?? 'extra';
                    continue;
                }
                if ($builtinRole !== null && ($builtinRole !== 'second_model' || $cats)) $positions[$index] = $builtinRole;
                if ($submit && ($subjectWithExtras || $characterOnly || $summer || $productPhoto || $handheld || $directProductModel)) $positions[$index] = $roles[$index];
                if ($productDetail && $submit && isset(ProductDetailReferences::LABELS[$roles[$index]])) $positions[$index] = $roles[$index];
                if ($cats && $submit && isset(TwoCatsRecipe::ROLE_LABELS[$roles[$index]])) $positions[$index] = $roles[$index];
                if (($lipstick || $billboard || $productModelTrial || $catCall) && $submit && in_array($roles[$index], ['product', 'model'], true)) $positions[$index] = $roles[$index];
                if (($blackFriday || $palace || $singleProduct || $row['id'] === TakeawayPosterRecipe::ID) && $submit && $roles[$index] === 'product') $positions[$index] = 'product';
            }
        } else {
            if ($templateReference) $positions[self::integer($input, 'template_reference_index', 0, 99)] = 'product';
            if (isset($input['model_reference_index'])) $positions[self::integer($input, 'model_reference_index', 0, 99)] = 'model';
        }
        foreach ($positions as $index => $role) {
            $ref = $analyze && ($bindUploads || $handheld || $directProductModel || $productPhoto || $summer || $singleProduct || $billboard || $characterOnly || $blackFriday || $palace || $cats || $productModelTrial || $catCall || $productDetail) && CaseRemixReferenceRecipe::templateRole($input['asset_ids'][$index]) === null
                ? WorkspaceMediaPickerService::resolve($tenant, $user, $input['asset_ids'][$index])
                : self::visionReference($tenant, $row, $role);
            if ($characterOnly && !in_array($ref['type'] ?? null, ['image', FileEnum::IMAGE_TYPE], true)) throw new InvalidArgumentException('请选择一张主角参考图');
            if (($bindUploads || $handheld || $directProductModel || $productPhoto || $singleProduct || $billboard || $summer) && !in_array($ref['type'] ?? null, ['image', FileEnum::IMAGE_TYPE], true)) throw new InvalidArgumentException('请使用图片素材');
            $uri = $ref['url'];
            $images = $params['reference_images'] ?? [];
            if (!is_array($images) || !array_is_list($images) || ($index > 0 && !isset($images[$index]))) throw new InvalidArgumentException('请核对参考素材顺序');
            $images[$index] = $uri;
            $params['reference_images'] = $images;
            if ($kind === 'video') {
                $assets = $params['reference_assets'] ?? [];
                if (!is_array($assets) || !array_is_list($assets) || ($index > 0 && !isset($assets[$index]))) throw new InvalidArgumentException('请核对参考素材顺序');
                $asset = $assets[$index] ?? [];
                if (!is_array($asset)) throw new InvalidArgumentException('请核对参考素材格式');
                $assets[$index] = ['type'=>'image', 'uri'=>$uri, 'url'=>$uri] + array_intersect_key($asset, array_flip(['role','field','generation_method','reference_slot_id']));
                $params['reference_assets'] = $assets;
            }
        }
        if ($fixedEditSource !== null) {
            array_unshift($params['reference_images'], self::fileUrl($tenant, $fixedEditSource));
            $selection = CaseRemixModelQuoteException::forCandidate(static fn(): array => AigcImageChannelService::resolveSelection($tenant, $params));
            if (($selection['channel']['model_code'] ?? '') === 'ideogram-character'
                || count($params['reference_images']) > $selection['channel']['max_reference_images']) {
                throw new CaseRemixModelQuoteException($characterOnly
                    ? '当前模型无法同时接收原图和人物参考图' : '当前模型无法同时接收原图和商品参考图');
            }
        }
        if ($row['id'] === self::BRIDAL_PORTRAIT) {
            $master = $defaults[self::BRIDAL_PORTRAIT];
            // The first image is the original artwork, independently of the tenant's display cover.
            array_unshift($params['reference_images'], self::fileUrl($tenant, $master['shared_media']['preview']));
            if (empty($params['channel'])) {
                $model = MarketImageModelRuntimeService::selectionSnapshot($tenant, $params);
                $params['channel'] = 'market_image_model:'.$model['product_id'];
            }
            $selection = CaseRemixModelQuoteException::forCandidate(static fn(): array => AigcImageChannelService::resolveSelection($tenant, $params));
            if (count($params['reference_images']) > $selection['channel']['max_reference_images']) {
                throw new CaseRemixModelQuoteException('当前模型无法同时接收嫁衣原图和所选人物参考图');
            }
            if (($selection['channel']['model_code'] ?? '') === 'ideogram-character') {
                // This provider defaults to character first. Bind its two native slots explicitly.
                $params['reference_assets'] = [
                    ['type'=>'image', 'field'=>IdeogramCharacterGeneration::SOURCE, 'url'=>$params['reference_images'][0]],
                    ['type'=>'image', 'field'=>IdeogramCharacterGeneration::CHARACTER, 'url'=>$params['reference_images'][1]],
                ];
            }
        }
        unset($params['case_remix']);
        return $params;
    }
}
