<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_makeup_restyle;

use app\common\service\app\TenantImageTemplateCatalog;
use app\common\service\FileService;
use InvalidArgumentException;

final class MakeupTemplateService extends TenantImageTemplateCatalog
{
    protected const TYPE = 'aigc_makeup_restyle_template';
    public const BUILTIN_ID = 'terracotta';
    private const REFERENCE_ORIGIN = 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/inspiration-shared/';
    private const BUILTIN_STYLES = [
        'wet-look' => [
            'art' => '1c6e296d5b826d29774156abe6b67290bb2365533c1505a63f0eb2e7ac82ea63.webp',
            'name' => '深夜湿发',
            'description' => '碎束湿发、暖棕眼妆和微亮砖棕唇。',
            'prompt' => '迁移上眼睑的薄暖棕色与眼下轻微暖红晕染，保留鼻梁和颧骨的细窄亮面及砖棕唇的微润光泽。头发呈自然松散的湿发束，额前留几缕碎发，搭配深色开领上衣。',
            'sort' => 110,
        ],
        'smoky-sculpt' => [
            'art' => '6ef9658fcc40a477218929465d5f7b2d6d4e2c284053a269e1b16293d8adebeb.webp',
            'name' => '冷灰锋线',
            'description' => '冷灰烟熏、雾面裸棕唇和利落黑立领。',
            'prompt' => '迁移贴近睫毛根部的深灰色与上眼睑外侧的冷灰烟熏渐变，保留干净深眉、低饱和雾面裸棕唇和轻度冷棕修容。头发做蓬松碎层短发，搭配有扣饰的硬挺黑色立领。修容贴合原有脸部结构。',
            'sort' => 100,
        ],
        'sheer-bow' => [
            'art' => '6c881f2f62b24e23395e97db19e428a8aab9636a6e410fea1816e6bcb335b305.webp',
            'name' => '柔雾纱结',
            'description' => '雾粉眼妆、豆沙润唇和浅粉纱结。',
            'prompt' => '迁移沿上眼睑与下眼睑外缘的低饱和雾粉渐变、细眼线、薄粉腮红和带柔光的豆沙唇。保留自然肌理及细窄鼻梁高光，搭配随意微卷的锁骨短发、浅色细肩带和肩侧半透明粉纱蝴蝶结。',
            'sort' => 90,
        ],
        'golden-bloom' => [
            'art' => 'c281ee0aaf87af4d264839a61d2fb7c8c88410c37fd66ba94513b2c4fee62626.webp',
            'name' => '暖金花簪',
            'description' => '暖橘颊彩、珊瑚润唇和金色小花低盘发。',
            'prompt' => '迁移铜棕眼影、暖橘腮红和珊瑚橘润唇。腮红由脸颊向颧骨自然晕开，颧骨和鼻梁保留暖亮高光。头发做侧分低盘发，耳侧点缀金色小花，搭配橄榄金色的斜肩缎面衣料。',
            'sort' => 80,
        ],
        'mint-liner' => [
            'art' => '9bee00a07c3640bc0572df9737392ccd2d9a7db529a9b385f8c422c837299526.webp',
            'name' => '薄荷描线',
            'description' => '薄荷绿眼线、浅桃腮红和清爽短发。',
            'prompt' => '保留参考图清晰的薄荷绿色细眼线，眼头提亮、眼尾轻轻上挑。迁移淡桃色腮红、自然雀斑般的细点和柔和珊瑚裸唇。头发做轻盈有层次的棕色短发，搭配淡薄荷绿上衣。',
            'sort' => 70,
        ],
        'blue-stickers' => [
            'art' => 'ed0d47336bc422d757fe36366a8df43ef3cb42587e4725dfb7f96c6465904ecb.webp',
            'name' => '蓝紫星点',
            'description' => '蓝紫眼妆、眼下蓝色星点和粉色水光唇。',
            'prompt' => '迁移蓝紫色眼影、双侧眼下外缘的蓝色细小妆饰和高位粉色腮红，保留眼下点缀的大小及分布。唇部呈透亮的玫粉水光质感。搭配松弛侧辫、两枚蓝色小发夹和浅蓝针织上衣。',
            'sort' => 60,
        ],
        'platinum-crystal' => [
            'art' => 'b4c953c14676511334508448905ba6ce7fd4f32b515b15300c3021d1daf58ad1.webp',
            'name' => '铂银碎钻',
            'description' => '冷灰眼妆、眼尾碎钻和铂金色短波波。',
            'prompt' => '迁移冷灰色眼影、向外延伸的深灰眼线与沿眼尾排列的小颗银亮妆钻，保留低饱和灰粉雾唇和细腻清冷妆面。搭配侧分铂银色下颌短波波、银色耳饰和浅色斜肩衣服。冷调来自彩妆与发色，保留原人物肤色。',
            'sort' => 50,
        ],
        'velvet-dinner' => [
            'art' => '94475efeb93df6fa05ec0e90196062e222e0c01ecaba8dca53f4441a1755d551.webp',
            'name' => '丝绒晚宴',
            'description' => '暖棕烟熏、酒红唇和复古低盘发。',
            'prompt' => '迁移外眼角加深的暖棕烟熏、细密眼线和颧骨处的暖棕玫瑰腮红。唇色用浓郁酒红，保留清晰唇缘和丝缎质感。搭配侧分波浪低盘发、金色小耳饰和深酒红丝绒上衣。',
            'sort' => 40,
        ],
        'winter-rose' => [
            'art' => '8b25b1acd1fc33b587feb7b2069121ada80667332a46f4e452a98a80f9a0aecb.webp',
            'name' => '雪夜莓雾',
            'description' => '冷粉晕染、浆果柔雾唇和灰色针织兜帽。',
            'prompt' => '迁移眼睑淡灰粉色、眼下和面颊的冷粉晕染，以及唇中心较浓、边缘柔焦的浆果色。保留柔雾底妆的细腻肌理，搭配脸侧自然黑色短发与包裹颈肩的浅灰针织兜帽。',
            'sort' => 30,
        ],
        'lace-vintage' => [
            'art' => 'a5dee1a88cf9820692995dfe89f79d7c32db8e2ef0813115119534159c73d4f5.webp',
            'name' => '蕾丝红唇',
            'description' => '玫棕眼妆、复古深红唇和米色蕾丝领。',
            'prompt' => '迁移玫棕色眼影、上眼尾的深棕细眼线、根根分明的睫毛、柔和的砖粉腮红及边缘清晰的深红唇。搭配三七分黑色短指波卷和有米白蕾丝领的深色上衣。',
            'sort' => 20,
        ],
        self::BUILTIN_ID => [
            'art' => 'acdae2f04863b8f4a0e9a0a3bcba35df8ea0c2caa270408cda86afcc0a18edc3.webp',
            'name' => '陶土红唇',
            'description' => '暖调红唇、低盘发和缎面衬衫。',
            'prompt' => '使用陶土色眼妆、暖调红唇、低盘发、耳饰与缎面上衣，贴合人物原有肤色与光线。',
            'sort' => 10,
        ],
    ];

    public static function defaults(): array
    {
        $templates = self::BUILTIN_STYLES;
        foreach ($templates as $id => &$template) {
            unset($template['art']);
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
            $art = self::BUILTIN_STYLES[$row['id']]['art'] ?? '';
            $uri = $row['reference_file_id'] ? ($file['uri'] ?? '') : ($art === '' ? '' : self::REFERENCE_ORIGIN.$art);
            $row['reference_uri'] = $uri;
            $row['reference_url'] = $file ? $url($file) : $uri;
            $row['cover_url'] = $row['cover_file_id'] ? $url($files[$row['cover_file_id']] ?? null) : $row['reference_url'];
        }
        return $rows;
    }

    /** Resolve after quote confirmation. The model must receive an original at a reachable URL. */
    public static function providerReference(int $tenant, array $template): string
    {
        $row = self::media($tenant, [$template])[0];
        if (!$row['reference_url']) throw new InvalidArgumentException('妆造参考图已失效，请重新选择');
        return $row['reference_url'];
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
