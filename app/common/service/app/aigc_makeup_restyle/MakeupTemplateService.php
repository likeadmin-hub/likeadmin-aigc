<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_makeup_restyle;

use app\common\service\app\TenantImageTemplateCatalog;
use app\common\service\FileService;
use app\common\service\storage\Driver;
use app\common\service\storage\StorageConfigService;
use InvalidArgumentException;
use RuntimeException;
use think\facade\Cache;

final class MakeupTemplateService extends TenantImageTemplateCatalog
{
    protected const TYPE = 'aigc_makeup_restyle_template';
    public const BUILTIN_ID = 'terracotta';
    private const BUILTIN_DIR = 'resource/image/apps/aigc_makeup_restyle/';
    private const BUILTIN_STYLES = [
        'wet-look' => [
            'name' => '深夜湿发',
            'description' => '碎束湿发、暖棕眼妆和微亮砖棕唇。',
            'prompt' => '迁移上眼睑的薄暖棕色与眼下轻微暖红晕染，保留鼻梁和颧骨的细窄亮面及砖棕唇的微润光泽。头发呈自然松散的湿发束，额前留几缕碎发，搭配深色开领上衣。',
            'sort' => 110,
        ],
        'smoky-sculpt' => [
            'name' => '冷灰锋线',
            'description' => '冷灰烟熏、雾面裸棕唇和利落黑立领。',
            'prompt' => '迁移贴近睫毛根部的深灰色与上眼睑外侧的冷灰烟熏渐变，保留干净深眉、低饱和雾面裸棕唇和轻度冷棕修容。头发做蓬松碎层短发，搭配有扣饰的硬挺黑色立领。修容贴合原有脸部结构。',
            'sort' => 100,
        ],
        'sheer-bow' => [
            'name' => '柔雾纱结',
            'description' => '雾粉眼妆、豆沙润唇和浅粉纱结。',
            'prompt' => '迁移沿上眼睑与下眼睑外缘的低饱和雾粉渐变、细眼线、薄粉腮红和带柔光的豆沙唇。保留自然肌理及细窄鼻梁高光，搭配随意微卷的锁骨短发、浅色细肩带和肩侧半透明粉纱蝴蝶结。',
            'sort' => 90,
        ],
        'golden-bloom' => [
            'name' => '暖金花簪',
            'description' => '暖橘颊彩、珊瑚润唇和金色小花低盘发。',
            'prompt' => '迁移铜棕眼影、暖橘腮红和珊瑚橘润唇。腮红由脸颊向颧骨自然晕开，颧骨和鼻梁保留暖亮高光。头发做侧分低盘发，耳侧点缀金色小花，搭配橄榄金色的斜肩缎面衣料。',
            'sort' => 80,
        ],
        'mint-liner' => [
            'name' => '薄荷描线',
            'description' => '薄荷绿眼线、浅桃腮红和清爽短发。',
            'prompt' => '保留参考图清晰的薄荷绿色细眼线，眼头提亮、眼尾轻轻上挑。迁移淡桃色腮红、自然雀斑般的细点和柔和珊瑚裸唇。头发做轻盈有层次的棕色短发，搭配淡薄荷绿上衣。',
            'sort' => 70,
        ],
        'blue-stickers' => [
            'name' => '蓝紫星点',
            'description' => '蓝紫眼妆、眼下蓝色星点和粉色水光唇。',
            'prompt' => '迁移蓝紫色眼影、双侧眼下外缘的蓝色细小妆饰和高位粉色腮红，保留眼下点缀的大小及分布。唇部呈透亮的玫粉水光质感。搭配松弛侧辫、两枚蓝色小发夹和浅蓝针织上衣。',
            'sort' => 60,
        ],
        'platinum-crystal' => [
            'name' => '铂银碎钻',
            'description' => '冷灰眼妆、眼尾碎钻和铂金色短波波。',
            'prompt' => '迁移冷灰色眼影、向外延伸的深灰眼线与沿眼尾排列的小颗银亮妆钻，保留低饱和灰粉雾唇和细腻清冷妆面。搭配侧分铂银色下颌短波波、银色耳饰和浅色斜肩衣服。冷调来自彩妆与发色，保留原人物肤色。',
            'sort' => 50,
        ],
        'velvet-dinner' => [
            'name' => '丝绒晚宴',
            'description' => '暖棕烟熏、酒红唇和复古低盘发。',
            'prompt' => '迁移外眼角加深的暖棕烟熏、细密眼线和颧骨处的暖棕玫瑰腮红。唇色用浓郁酒红，保留清晰唇缘和丝缎质感。搭配侧分波浪低盘发、金色小耳饰和深酒红丝绒上衣。',
            'sort' => 40,
        ],
        'winter-rose' => [
            'name' => '雪夜莓雾',
            'description' => '冷粉晕染、浆果柔雾唇和灰色针织兜帽。',
            'prompt' => '迁移眼睑淡灰粉色、眼下和面颊的冷粉晕染，以及唇中心较浓、边缘柔焦的浆果色。保留柔雾底妆的细腻肌理，搭配脸侧自然黑色短发与包裹颈肩的浅灰针织兜帽。',
            'sort' => 30,
        ],
        'lace-vintage' => [
            'name' => '蕾丝红唇',
            'description' => '玫棕眼妆、复古深红唇和米色蕾丝领。',
            'prompt' => '迁移玫棕色眼影、上眼尾的深棕细眼线、根根分明的睫毛、柔和的砖粉腮红及边缘清晰的深红唇。搭配三七分黑色短指波卷和有米白蕾丝领的深色上衣。',
            'sort' => 20,
        ],
        self::BUILTIN_ID => [
            'name' => '陶土红唇',
            'description' => '暖调红唇、低盘发和缎面衬衫。',
            'prompt' => '按妆造图迁移陶土色眼妆、红唇、低盘发、耳饰与缎面上衣，贴合人物原有肤色与光线。',
            'sort' => 10,
        ],
    ];

    public static function defaults(): array
    {
        $templates = self::BUILTIN_STYLES;
        foreach ($templates as $id => &$template) {
            $template += [
                'id' => $id, 'version' => 1, 'ratio' => '3:4', 'quality' => '2k', 'copy_enabled' => true,
                'status' => 1, 'reference_file_id' => 0, 'cover_file_id' => 0,
            ];
        }
        return $templates;
    }

    public static function media(int $tenant, array $rows): array
    {
        $ids = array_unique(array_filter(array_merge(array_column($rows, 'reference_file_id'), array_column($rows, 'cover_file_id'))));
        $files = $ids ? self::files($tenant)->whereIn('id', $ids)->column('uri,storage_scope,storage_engine,storage_domain', 'id') : [];
        $url = static function (?array $file) use ($tenant): string {
            return $file ? FileService::getFileUrlByStorage($file['uri'], $file['storage_scope'], $file['storage_engine'], $file['storage_domain'], $tenant) : '';
        };
        foreach ($rows as &$row) {
            $file = $files[$row['reference_file_id']] ?? null;
            $builtinUri = self::BUILTIN_DIR.$row['id'].'.webp';
            $uri = $row['reference_file_id'] ? ($file['uri'] ?? '')
                : (isset(self::BUILTIN_STYLES[$row['id']]) && is_file(public_path().$builtinUri) ? $builtinUri : '');
            $row['reference_uri'] = $uri;
            $row['reference_url'] = $file ? $url($file) : ($uri ? '/'.$uri : '');
            $row['cover_url'] = $row['cover_file_id'] ? $url($files[$row['cover_file_id']] ?? null) : $row['reference_url'];
        }
        return $rows;
    }

    /** Resolve after quote confirmation. The model must receive an original at a reachable URL. */
    public static function providerReference(int $tenant, array $template): string
    {
        $row = self::media($tenant, [$template])[0];
        if (!$row['reference_url']) throw new InvalidArgumentException('妆造参考图已失效，请重新选择');
        if ($row['reference_file_id']) return $row['reference_url'];

        $uri = $row['reference_uri'];

        $storage = StorageConfigService::getEffectiveConfig($tenant);
        $engine = $storage['default'];
        if ($engine === 'local') return FileService::getFileUrlByStorage($uri, 'platform', 'local', '', $tenant);

        $path = public_path().$uri;
        $checksum = hash_file('sha256', $path);
        $name = $checksum.'.webp';
        $dir = 'uploads/builtin/aigc_makeup_restyle';
        $domain = StorageConfigService::getStorageDomain($storage);
        $cacheKey = 'makeup-restyle-art:'.hash('sha256', serialize([$tenant, $checksum, $storage]));
        if (!Cache::get($cacheKey)) {
            $driver = new Driver($storage);
            $driver->setUploadFileByReal($path, $name);
            if (!$driver->uploadManaged($dir, $checksum, filesize($path))) throw new RuntimeException('内置妆造参考图暂时无法同步至存储');
            Cache::set($cacheKey, true, 86400);
        }
        return FileService::getFileUrlByStorage($dir.'/'.$name, $storage['scope'], $engine, $domain, $tenant);
    }

    public static function save(int $tenant, array $params, array $defaults, array $outputOptions): string
    {
        $name = self::text($params, 'name', 60);
        $prompt = self::text($params, 'prompt', 4000);
        if ($name === '' || $prompt === '') throw new InvalidArgumentException('请填写模板名称和提示词');
        $ratio = self::text($params, 'ratio', 12);
        $quality = self::text($params, 'quality', 32);
        $status = self::integer($params, 'status', 0, 1);
        if (!preg_match('/^[1-9]\d?:[1-9]\d?$/D', $ratio) || $quality === ''
            || ($status === 1 && !in_array($quality, $outputOptions[$ratio] ?? [], true))) {
            throw new InvalidArgumentException('请选择可用的尺寸和分辨率');
        }
        $referenceId = self::integer($params, 'reference_file_id', 0, PHP_INT_MAX);
        $fileId = self::integer($params, 'cover_file_id', 0, PHP_INT_MAX);
        $fields = [
            'name' => $name, 'description' => self::text($params, 'description', 250), 'prompt' => $prompt,
            'ratio' => $ratio, 'quality' => $quality, 'reference_file_id' => $referenceId, 'cover_file_id' => $fileId, 'status' => $status,
            'copy_enabled' => (bool)self::integer($params, 'copy_enabled', 0, 1),
            'sort' => self::integer($params, 'sort', 0, 999999),
        ];
        $id = self::text($params, 'id', 60);
        $builtin = isset($defaults[$id]);
        return self::write($tenant, $id, $params, $defaults, static function () use ($tenant, $builtin, $fileId, $referenceId, $fields): array {
            if ((!$referenceId && !$builtin) || ($referenceId && !self::files($tenant)->where('id', $referenceId)->find())) {
                throw new InvalidArgumentException('请选择本租户素材库中的妆造参考图');
            }
            if ($fileId && !self::files($tenant)->where('id', $fileId)->find()) {
                throw new InvalidArgumentException('请选择本租户素材库中的图片封面');
            }
            return $fields;
        });
    }
}
