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
        'pearl-satin' => [
            'art' => '27f1de2bdaedc9a13b2161ae0f11799101637389c341de6c06c26d7aaf91e0c7.webp',
            'name' => '珠光缎巾',
            'description' => '银灰缎面头巾、细翘眼线和玫棕唇。',
            'prompt' => '用灰棕眼影贴睫毛根部薄铺，外眼尾画一条细而微翘的线，颧骨与鼻梁带柔和珍珠光。唇面做低饱和玫棕缎光。黑发向后收起，银灰缎巾交叠于头顶，搭配珍珠耳钉和墨绿色缎面领口。',
            'sort' => 290,
        ],
        'blonde-freckles' => [
            'art' => 'f8d3ea0a0a1a2fed394ff1da667b4cb01d531e8107803a1dd6d2a1de0e426b8a.webp',
            'name' => '浅金雀斑',
            'description' => '浅金短卷发、淡紫粉眼妆和自然雀斑。',
            'prompt' => '上眼睑薄扫灰粉紫，睫毛清淡，鼻梁与两颊散布细小、疏密不一的浅棕雀斑。腮红浅粉，双唇柔雾玫瑰色。搭配偏分的浅金色短卷发和淡粉条纹上衣。',
            'sort' => 280,
        ],
        'copper-bob' => [
            'art' => 'b56656e6fc1e6fda05a9f98fb7a870112309515da0f3feaa2e2ec1a0b23d9628.webp',
            'name' => '赤铜秋棕',
            'description' => '赤铜短发、暖陶色眼颊和红棕亮唇。',
            'prompt' => '眼窝与外眼尾晕开红铜棕眼影，在上睫毛根部加细深棕眼线。苹果肌往颧骨扫暖陶色，嘴唇涂微亮的焦糖红棕色。搭配侧分、发尾略翘的赤铜色层次短发和橄榄绿立领。',
            'sort' => 270,
        ],
        'glasses' => [
            'art' => '3a8ab2ca36c528a2e402473921aa896311534b1aa7fcaed738269023f9caaa00.webp',
            'name' => '金框蜜桃',
            'description' => '金属细框眼镜、蜜桃腮红和珊瑚水光唇。',
            'prompt' => '眉毛梳出自然毛流，在睫毛根部用浅棕色轻描，眼角与颧骨做轻薄亮面。双颊扫蜜桃色，唇面叠珊瑚粉透明唇蜜。搭配细金框眼镜、侧分深色长发和白色翻领衬衫。',
            'sort' => 260,
        ],
        'cat-updo' => [
            'art' => '82f9553bdec5a5aad29595b9aa21068ba8c7703b5ad6882e4d4098c9ea0f2ac9.webp',
            'name' => '丝带猫眼',
            'description' => '酒红丝带双髻、细长猫眼线和莓粉唇。',
            'prompt' => '眼皮铺薄玫粉，贴上睫毛画清晰黑色猫眼线，眼尾细锐上扬。双颊保留淡冷粉，唇部用低饱和莓粉色。头发中分，在耳后两侧盘成低髻，系酒红长丝带，搭配深酒红色方领上衣。',
            'sort' => 250,
        ],
        'fuzzy-pearl' => [
            'art' => 'bd62f062c76d05e3ac7d778007ae9a337db46c0c969abe10f41b26dba22ee062.webp',
            'name' => '玫瑰贝雷',
            'description' => '干玫瑰贝雷帽、柔粉颊彩和裸玫瑰唇。',
            'prompt' => '用柔和的玫棕描出眼窝和外眼角，保留纤细睫毛。苹果肌轻扫玫粉，唇色为带柔光的裸玫瑰色。搭配贴颌短发、斜戴的干玫瑰色贝雷帽、细小垂珠耳饰和同色绒领。',
            'sort' => 240,
        ],
        'gold-candle' => [
            'art' => '155985773c7ff7b45c93f08c2dd2df4b0a7da2ec52927f5d02f369a1220b71c0.webp',
            'name' => '烛影石榴',
            'description' => '古铜金眼妆、石榴红唇和枝叶金发饰。',
            'prompt' => '用古铜色晕开眼窝，在上眼睑中央和内眼角点细金光，睫毛根部深棕色，颊侧扫暖砖色。双唇用浓郁石榴红，边界清晰、质地柔雾。深色头发松松低盘，侧别金色枝叶发饰，搭配棕色蕾丝领口。',
            'sort' => 230,
        ],
        'stage-men' => [
            'art' => 'f8c2d76341ec5f0a00f00389777dc34a44962668fd8033165d6e6acb336c95a0.webp',
            'name' => '炭影战妆',
            'description' => '横向炭黑烟熏、颊侧斜刷色块和军绿翻领。',
            'prompt' => '炭黑和灰褐色覆盖上眼睑，从眼尾向太阳穴横向宽幅晕开，下睫毛根部收深。在一侧眉梢上方和颧骨下方分别保留斜向的橄榄褐色短刷痕。唇面为自然哑光棕粉，搭配凌乱短碎发和军绿色翻领夹克。',
            'sort' => 220,
        ],
        'ombre-gem' => [
            'art' => 'd0076b1715485e5e448edde79296c83bd2c4eeec8cfce6abfa568ed2081ede6e.webp',
            'name' => '海蓝星钻',
            'description' => '孔雀蓝渐变眼影、眼尾碎钻和裸粉亮唇。',
            'prompt' => '从眼头的青绿色过渡到眼尾的浓钴蓝与深靛色，沿上睫毛根部加深，外眼角点少量细小银钻。颊侧轻扫暖铜粉，双唇呈裸粉亮泽。深色头发后梳、露出双耳，搭配深蓝色斜肩缎面衣料。',
            'sort' => 210,
        ],
        'cobalt' => [
            'art' => '4cc19996ec665e7945cc5ab8f290ccc0f3640b4f639ee39e5c62f4ce05287d69.webp',
            'name' => '晴夏西柚',
            'description' => '西柚色亮唇、蜜桃颊彩和黑色短波波。',
            'prompt' => '眼睑薄扫蜜桃粉，上睫毛根部画细线，眼下打亮，苹果肌留清透暖粉晕色。双唇中央叠西柚红唇蜜，保留水亮反光。搭配中分的黑色齐颌波波头和明黄色无袖针织上衣。',
            'sort' => 200,
        ],
        'knit-touch' => [
            'art' => '67e66bd2528c5abf582ab4ed0f40c54c3894d802e2f719fd44ba0809bbba78c9.webp',
            'name' => '燕麦奶杏',
            'description' => '奶杏色淡妆、柔亮裸粉唇和松侧辫。',
            'prompt' => '眼窝薄扫浅米棕，睫毛自然分束，内眼角点少量细珠光。两颊为轻淡杏粉，嘴唇用带柔光的裸桃粉色。深色头发编成松软侧辫，鬓角留碎发，搭配燕麦米色针织衣。',
            'sort' => 190,
        ],
        'ice-peach' => [
            'art' => 'bc93a27e4e70f6659de9899c3803a38ef96b012ed02147f4a6747e535869ab3b.webp',
            'name' => '冰桃绒光',
            'description' => '桃粉眼颊、珊瑚色润唇和冰蓝绒领。',
            'prompt' => '眼睑与下眼尾连成轻透桃粉渐层，苹果肌扫暖粉，颧骨、鼻尖各留细小亮点。双唇呈柔润珊瑚色。搭配蓬松侧分的栗棕短发、微翘发尾，以及冰蓝色露肩绒领。',
            'sort' => 180,
        ],
        'silver-smoke' => [
            'art' => 'a0b728a2feaa2b7c892b45ac37912ef49a471bc473df8b2e8034dab78a441324.webp',
            'name' => '银夜烟熏',
            'description' => '银灰烟熏、深色外眼线和利落高髻。',
            'prompt' => '用银灰铺满上眼睑，外眼角用炭黑晕出向外延伸的尖翼，下眼线带深灰烟熏。颧骨轻扫冷棕，嘴唇用低饱和玫瑰色。搭配贴头侧分的光洁高髻、细银项链和深紫色丝绒上衣。',
            'sort' => 170,
        ],
        'silver-leaf' => [
            'art' => '547b8172f877efd60172fbf942199ad388ad6bb8f8759baacd2ff8468d6ae44d.webp',
            'name' => '银叶薄雾',
            'description' => '银白眼妆、眼尾细闪和鼠尾草绿纱衣。',
            'prompt' => '用透薄银灰沿上眼睑晕开，眼头提亮，在外眼尾稀疏点上银白细闪。面颊轻扫冷粉色，双唇用透明灰粉唇蜜。深色头发松松后收，耳侧用银叶形发夹固定，搭配浅鼠尾草绿斜肩薄纱。',
            'sort' => 160,
        ],
        'curlers' => [
            'art' => 'a995afee1694f173f4711ee86a2083fd0f575aa1bf21cfaba2bb769f3fb3c880.webp',
            'name' => '蔷薇发卷',
            'description' => '粉色发卷、玫瑰腮红和粉亮唇。',
            'prompt' => '上眼皮薄铺粉色，睫毛根部画细黑线并轻轻上翘，苹果肌集中扫明亮玫瑰粉。唇部叠透明粉色唇蜜。栗棕卷发在额顶和两鬓保留可见的粉色发卷，搭配浅绿色开衫。',
            'sort' => 150,
        ],
        'pink-crystal' => [
            'art' => '05ff5914629422110ecb5305a1a39d1e066f9ad945989df1bd9051d89daa0ec5.webp',
            'name' => '粉缎旧梦',
            'description' => '深莓唇、复古侧分波浪和粉色缎面。',
            'prompt' => '眼窝用玫棕色逐层晕开，上眼线收成纤细尖尾，颧骨留柔和玫瑰色。用深莓红描出清晰唇缘，保留半哑光质感。搭配深栗色侧分大波浪和有结构感的粉色缎面单肩礼服。',
            'sort' => 140,
        ],
        'candy-freckles' => [
            'art' => '1a3747cee27b87bf9c3065e8af811acc3c818b61c05798b3d4e4aecc81439eb1.webp',
            'name' => '薄荷蜜糖',
            'description' => '薄荷绿与珊瑚粉双色短发、雀斑和彩糖亮唇。',
            'prompt' => '上眼皮铺浅桃色，外眼尾加细短眼线，两颊和鼻梁扫明亮粉橘并散布清晰的棕色雀斑。双唇用透亮的珊瑚红。短波波外层为浅薄荷绿，额侧与发尾露出珊瑚粉内层，搭配珊瑚色针织上衣。',
            'sort' => 130,
        ],
        'blue-knit' => [
            'art' => 'b2b95c330317a6e8d448d4be65543120a71cb15c29d334188f1c1c0892fd59d6.webp',
            'name' => '雾蓝冷调',
            'description' => '灰蓝眼妆、柔雾藕粉唇和雾蓝高领。',
            'prompt' => '沿上眼睑与下眼缘薄扫低饱和灰蓝，使眼尾自然加深，保留细淡眉眼和皮肤纹理。脸颊留轻薄冷粉，双唇呈柔雾藕粉色。深色头发中分后低束，搭配雾蓝色罗纹针织高领。',
            'sort' => 120,
        ],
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
