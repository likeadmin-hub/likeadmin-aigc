<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_product_detail;

/** Builds previews from submitted copy and media, keeping each selected module in the plan. */
final class DetailComposition
{
    public const TEMPLATE = 'aplus_modular_v2';
    private const MODULES = ['brand', 'hero', 'details', 'scene', 'specification'];
    private const LABELS = [
        'zh' => ['品牌介绍', '核心卖点', '细节展示', '使用场景', '规格参数'],
        'zh-Hant' => ['品牌介紹', '核心賣點', '細節展示', '使用情境', '規格參數'],
        'en' => ['Brand', 'Highlights', 'Details', 'In use', 'Specifications'],
        'ja' => ['ブランド', '特長', 'ディテール', '使用シーン', '仕様'],
        'ko' => ['브랜드', '주요 특징', '제품 상세', '사용 장면', '제품 사양'],
        'es' => ['Marca', 'Ventajas', 'Detalles', 'En uso', 'Especificaciones'],
        'fr' => ['Marque', 'Points forts', 'Détails', 'En situation', 'Caractéristiques'],
        'de' => ['Marke', 'Vorteile', 'Details', 'Im Einsatz', 'Technische Daten'],
        'pt' => ['Marca', 'Destaques', 'Detalhes', 'Em uso', 'Especificações'],
        'it' => ['Marca', 'Punti di forza', 'Dettagli', 'In uso', 'Specifiche'],
        'ru' => ['Бренд', 'Преимущества', 'Детали', 'Применение', 'Характеристики'],
        'ar' => ['العلامة التجارية', 'المزايا', 'التفاصيل', 'الاستخدام', 'المواصفات'],
        'hi' => ['ब्रांड', 'मुख्य विशेषताएँ', 'विवरण', 'उपयोग', 'विनिर्देश'],
        'th' => ['แบรนด์', 'จุดเด่น', 'รายละเอียด', 'การใช้งาน', 'ข้อมูลจำเพาะ'],
        'vi' => ['Thương hiệu', 'Điểm nổi bật', 'Chi tiết', 'Sử dụng', 'Thông số'],
        'id' => ['Merek', 'Keunggulan', 'Detail', 'Penggunaan', 'Spesifikasi'],
        'ms' => ['Jenama', 'Kelebihan', 'Butiran', 'Penggunaan', 'Spesifikasi'],
        'tr' => ['Marka', 'Öne çıkanlar', 'Ayrıntılar', 'Kullanım', 'Teknik özellikler'],
    ];

    public static function moduleLabels(string $language): array
    {
        return array_combine(self::MODULES, self::LABELS[$language]);
    }

    public static function plan(array $profile): array
    {
        $creation = $profile['creation'];
        $labels = self::moduleLabels($creation['language']);
        $modules = array_values(array_intersect(self::MODULES, $creation['modules']));
        $count = $creation['section_count'];
        [$claims, $specifications] = self::sourceCopy($creation['selling_points']);
        $groups = array_fill(0, $count, []);
        foreach ($modules as $index => $module) {
            $groups[$index % $count][] = $module;
        }
        $additional = array_values(array_diff($modules, ['brand', 'scene'])) ?: $modules;
        for ($index = count($modules); $index < $count; $index++) {
            $groups[$index][] = $additional[($index - count($modules)) % count($additional)];
        }

        $sections = [];
        $occurrences = [];
        $assetSlots = ProjectAssets::orderedSlots($profile['assets']);
        foreach ($groups as $index => $group) {
            $blocks = [];
            foreach ($group as $module) {
                $occurrence = $occurrences[$module] ?? 0;
                $occurrences[$module] = $occurrence + 1;
                $entries = match ($module) {
                    'hero' => count($claims) <= 3 ? $claims : array_slice($claims, $occurrence * 3 % count($claims), 3),
                    'specification' => array_slice($specifications, $occurrence * 4 % max(1, count($specifications)), 4),
                    default => [],
                };
                $blocks[] = ['module' => $module, 'label' => $labels[$module], 'copy' => $entries];
            }
            $main = $group[0];
            $slot = $assetSlots[$index % count($assetSlots)];
            $key = sprintf('s%02d', $index + 1);
            $sections[] = [
                'key' => $key,
                'composition' => $index === 0 ? 'cover' : $main,
                'kind' => 'photo',
                'label' => $labels[$main],
                'title' => $index === 0 ? mb_substr($creation['product_name'], 0, 100) : $labels[$main],
                'body' => self::body($blocks, $creation['product_name']),
                'blocks' => $blocks,
                'photo' => [
                    'file' => ProjectAssets::filename($slot),
                    'crop' => $index > 0 && $main === 'details' && count($assetSlots) === 1 ? [100, 40, 900, 610] : [0, 0, 1000, 1000],
                ],
            ];
        }
        return $sections;
    }

    private static function sourceCopy(string $text): array
    {
        $claims = [];
        $specifications = [];
        $lines = preg_split('/[\r\n。！？；;]+/u', $text) ?: [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (preg_match('/^[^：:]{1,24}[：:]\s*\S/u', $line)) {
                $specifications[] = $line;
                continue;
            }
            foreach (preg_split('/[、，,](?!\d)/u', $line) ?: [$line] as $item) {
                if (trim($item) !== '') {
                    $claims[] = trim($item);
                }
            }
        }
        return [array_values(array_unique($claims ?: $specifications)), array_values(array_unique($specifications))];
    }

    public static function requireSpecs(array $creation): void
    {
        if (in_array('specification', $creation['modules'], true) && !self::sourceCopy($creation['selling_points'])[1]) {
            throw new DetailError('INPUT_INVALID', '选择规格参数时，请在商品卖点与规格中填写至少一项，例如「重量：250 g」');
        }
    }

    private static function body(array $blocks, string $product): string
    {
        $copy = [];
        foreach ($blocks as $block) {
            array_push($copy, ...$block['copy']);
        }
        return $copy ? implode("\n", $copy) : $product;
    }
}
