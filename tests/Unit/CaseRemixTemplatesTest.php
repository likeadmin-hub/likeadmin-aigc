<?php
use app\common\service\case_gallery\CaseRemixTemplates as Templates;
use app\common\service\case_gallery\CaseRemixCategories as Categories;
use app\common\service\case_gallery\CaseProductVision;
use app\common\service\case_gallery\RunningShoeRecipe;
use app\common\service\case_gallery\ProductDetailReferences;
use app\common\service\case_gallery\PalaceSkincareRecipe;
use app\common\service\case_gallery\HomeTravelRecipe;
use app\common\service\case_gallery\SummerCanRecipe;
use app\common\service\case_gallery\SnackBagRecipe;
use app\common\service\case_gallery\QuiltShowcaseRecipe;
use app\common\service\case_gallery\KitchenUnpackingRecipe;
use app\common\service\case_gallery\DrinkTastingRecipe;
use app\common\service\case_gallery\GarmentTryOnRecipe;
use app\common\service\case_gallery\ProductModelTrialRecipe;
use app\common\service\case_gallery\CaseRemixReferenceRecipe;
use app\common\service\case_gallery\BlackFridayHelicopterRecipe;
use app\common\service\case_gallery\BillboardPosterRecipe;
use app\common\service\case_gallery\LipstickFilmRecipe;
use app\common\service\case_gallery\PalaceDramaRecipe;
use app\common\service\case_gallery\TwoCatsRecipe;
use app\common\service\app\SharedInspirationMedia;
use PHPUnit\Framework\TestCase;
use think\facade\Config;
use think\facade\Db;

final class CaseRemixTemplatesTest extends TestCase
{
    public function testRetiredOutfitTemplateStaysOffTheCatalogWithAnExistingTenantOverride(): void
    {
        $this->createCatalogDatabase('retired_outfit_template');
        $defaults = Templates::defaults();
        $id = 'topdown-outfit-change';
        $row = array_replace($defaults['osmanthus-gift'], ['id'=>$id, 'version'=>3, 'sort'=>999, 'status'=>1]);
        $stored = json_encode($row, JSON_THROW_ON_ERROR);
        Db::name('tenant_config')->insert(['tenant_id'=>1, 'type'=>'case_gallery_remix', 'name'=>$id, 'value'=>$stored]);

        self::assertArrayNotHasKey($id, $defaults);
        self::assertArrayNotHasKey($id, Templates::catalog(1, $defaults));
        self::assertNotContains($id, array_column(Templates::rows(1, true), 'id'));
        self::assertNotContains($id, array_column(Templates::rows(1, false), 'id'));
        self::assertNotContains($id, array_column(Templates::rows(2, true), 'id'));
        self::assertContains('osmanthus-gift', array_column(Templates::rows(1, true), 'id'));
        self::assertNull(Templates::find(1, $id, $defaults));
        self::assertSame($stored, Db::name('tenant_config')->where(['tenant_id'=>1, 'type'=>'case_gallery_remix', 'name'=>$id])->value('value'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('模板已更新或停用，请刷新后重试');
        Templates::generation(1, 'video', ['case_remix'=>['id'=>$id, 'version'=>3]]);
    }

    public function testVideoRemixUsesOnlyCurrentTypedMediaAndKeepsTheStory(): void
    {
        $this->createCatalogDatabase('flexible_video_remix');
        foreach ([21 => [1, 20, 'motion.mp4'], 22 => [1, 30, 'track.mp3'], 23 => [2, 10, 'other.png']] as $id => [$tenant, $type, $file]) {
            Db::name('tenant_file')->insert([
                'id' => $id, 'tenant_id' => $tenant, 'source' => 0, 'type' => $type, 'name' => $file,
                'uri' => 'uploads/'.$file, 'storage_scope' => 'tenant', 'storage_engine' => '',
                'storage_domain' => 'https://references.example.com', 'delete_time' => 0,
            ]);
        }
        $row = array_column(Templates::rows(1, false), null, 'id')['custom_3c7d8cf3674a0413fffa7287'];
        self::assertSame(['builtin:product', 'builtin:model'], array_column($row['default_references'], 'key'));
        try {
            Templates::save(1, ['default_reference_keys' => ['file:23']] + $row);
            self::fail('Other tenants cannot supply template media');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('本站素材库', $e->getMessage());
        }
        $id = Templates::save(1, ['default_reference_keys' => ['file:21', 'file:22']] + $row);
        $saved = array_column(Templates::rows(1, true), null, 'id')[$id];
        self::assertSame(['video', 'audio'], array_column($saved['default_references'], 'type'));
        self::assertSame('', $saved['story']);

        $input = ['id' => $id, 'version' => $saved['version'], 'default_reference_keys' => ['', 'file:22'],
            'brief_text' => '使用替换后的商品图', 'display_brief' => '使用替换后的商品图', 'values' => []];
        $request = ['case_remix' => $input, 'duration' => 11, 'generation_method' => 'omni_reference',
            'reference_images' => ['stale.png'], 'reference_assets' => [
                ['type' => 'image', 'uri' => 'current.png', 'role' => 'reference_image'],
                ['type' => 'audio', 'uri' => 'stale.mp3', 'role' => 'reference_audio'],
            ]];
        $result = Templates::generation(1, 'video', $request, false, $brief);
        self::assertSame('使用替换后的商品图', $brief);
        self::assertStringContainsString('使用替换后的商品图', $result['prompt']);
        self::assertStringContainsString('固定高机位', $result['prompt']);
        self::assertSame(['current.png', 'https://references.example.com/uploads/track.mp3'], array_column($result['reference_assets'], 'uri'));
        self::assertSame(11, $result['duration']);
        self::assertArrayNotHasKey('reference_images', $result);
        self::assertSame($result, Templates::generation(1, 'video', $request, true));

        $current = array_column(Templates::rows(1, false), null, 'id')[$id];
        Templates::save(1, ['default_reference_keys' => []] + $current);
        $withoutDefaults = array_column(Templates::rows(1, true), null, 'id')[$id];
        self::assertSame([], $withoutDefaults['default_references']);
    }

    public function testImageRemixUsesCurrentReferencesAndCarriesOptionalPurposes(): void
    {
        $this->createCatalogDatabase('editable_image_remix');
        $catalog = array_column(Templates::rows(1, false), null, 'id');
        $poster = $catalog['emerald-suit-chair-poster'];
        self::assertSame(['wardrobe', 'model'], array_column($poster['default_references'], 'role'));
        Db::name('tenant_file')->insert([
            'id' => 24, 'tenant_id' => 1, 'source' => 0, 'type' => 10, 'name' => 'fabric.png',
            'uri' => 'https://references.example.com/fabric.png', 'storage_scope' => 'tenant',
            'storage_engine' => '', 'storage_domain' => '', 'delete_time' => 0,
        ]);
        $id = Templates::save(1, ['default_reference_keys' => ['builtin:product', 'builtin:model', 'file:24'],
            'default_reference_roles' => ['file:24' => 'detail']] + $poster);
        $poster = array_column(Templates::rows(1, true), null, 'id')[$id];
        self::assertSame(['wardrobe', 'model', 'detail'], array_column($poster['default_references'], 'role'));

        $request = ['case_remix' => ['id' => $id, 'version' => $poster['version'], 'brief_text' => '改成银色椅背。',
            'display_brief' => '改成银色椅背。', 'values' => [], 'default_reference_keys' => ['builtin:model', 'file:24'],
            'asset_ids' => ['', ''], 'reference_roles' => ['model', 'detail']],
            'reference_assets' => [['type' => 'image', 'uri' => 'stale-person.png'], ['type' => 'image', 'uri' => 'stale-fabric.png']]];
        $result = Templates::generation(1, 'image', $request, false, $brief);
        self::assertSame('改成银色椅背。', $brief);
        self::assertSame(array_column(array_slice($poster['default_references'], 1), 'url'), $result['reference_images']);
        self::assertStringContainsString('图1：模特或人物外观', $result['prompt']);
        self::assertStringContainsString('图2：主体细节', $result['prompt']);
        self::assertStringContainsString('改成银色椅背。', $result['prompt']);
        self::assertSame($result, Templates::generation(1, 'image', $request, true));
        $request['reference_assets'] = [];
        foreach (['default_reference_keys', 'asset_ids', 'reference_roles'] as $key) $request['case_remix'][$key] = [];
        self::assertSame([], Templates::generation(1, 'image', $request)['reference_images']);

        $fixed = $catalog['steam-window-private-archive'];
        $request['case_remix']['id'] = $fixed['id'];
        $request['case_remix']['version'] = $fixed['version'];
        self::assertSame([$fixed['fixed_reference_url']], Templates::generation(1, 'image', $request)['reference_images']);

        $tornPaper = $catalog['torn-paper-second-world'];
        self::assertSame('source', $tornPaper['default_references'][0]['role']);
        $request['case_remix']['id'] = $tornPaper['id'];
        $request['case_remix']['version'] = $tornPaper['version'];
        $this->expectExceptionMessage('请选择一张原图');
        Templates::generation(1, 'image', $request);
    }

    public function testOriginalAndSubstitutedFactsReachTheRightShots(): void
    {
        $row = Templates::defaults()['osmanthus-gift'];
        $sample = Templates::render($row, []);
        self::assertSame(7, preg_match_all('/\{\{\w+\}\}/', $row['story']));
        foreach (['浅色木纹方盒','浅粉色外壳','放射状压纹','棕色内馅','「樱花形夹心点心礼盒。」'] as $fact) self::assertStringContainsString($fact, $sample);
        $values = ['product_name'=>'草莓夹心软糖', 'packaging'=>'粉色抽屉盒', 'selling_points'=>'草莓风味，红色草莓形，白色夹心'];
        $prompt = Templates::render($row, $values);
        self::assertStringContainsString('粉色抽屉盒，工匠沿抽屉方向缓缓拉开包装', $prompt);
        self::assertStringContainsString('沿「红色草莓形」的实际外轮廓', $prompt);
        self::assertStringContainsString('移焦到已说明的「白色夹心」', $prompt);
        self::assertStringEndsWith('「草莓夹心软糖。」', $prompt);
        self::assertStringNotContainsString('金桂', $prompt);
        self::assertStringNotContainsString('新鲜草莓', $prompt);
        self::assertStringContainsString('用细线弓轻轻分开一块软糖', $prompt);
        self::assertStringContainsString('9-11s [旁白] 轻声：「草莓风味。」', $prompt);
        $packagingOnly = Templates::render($row, ['packaging'=>'蓝色抽屉盒']);
        self::assertStringContainsString('沿抽屉方向缓缓拉开', $packagingOnly);
        self::assertStringContainsString('棕色内馅贴着粉色壳边', $packagingOnly);
        $labelled = Templates::render($row, [], '商品名称：青瓷茶杯。包装：素色纸套。卖点：釉色温润。');
        self::assertStringContainsString('画面对准素色纸套', $labelled);
        self::assertStringContainsString('「釉色温润。」', $labelled);
        self::assertStringEndsWith('「青瓷茶杯。」', $labelled);
        $values['selling_points'] = '草莓风味，夹心未知，只拍外包装';
        $prompt = Templates::render($row, $values, null, true);
        self::assertStringContainsString('沿外表面纹理移焦', $prompt);
        self::assertStringNotContainsString('拉开包装', $prompt);
        self::assertStringNotContainsString('移焦到已说明的', $prompt);

        $freeText = '银色保温杯。仅拍杯身，磨砂金属光泽。';
        $freePrompt = Templates::render($row, [], $freeText);
        self::assertStringStartsWith($freeText, $freePrompt);
        self::assertStringNotContainsString('桂花', $freePrompt);
        self::assertStringContainsString('「银色保温杯」', $freePrompt);
        self::assertStringEndsWith('「收工，刚刚好。」', $freePrompt);
        $picked = ['product_name'=>'樱花形夹心点心礼盒', 'packaging'=>'绿盒', 'selling_points'=>'抹茶风味'];
        self::assertStringEndsWith('「樱花形夹心点心礼盒。」', Templates::render($row, $picked, null, true, true));

        $row['story'] = '本站分镜：{{cross_section}}';
        self::assertStringEndsWith('本站分镜：'.array_column($row['variables'], 'default', 'key')['cross_section'], Templates::render($row, $values, null, true));
    }

    public function testDisplayBriefAndPrivateSlotsStaySeparate(): void
    {
        $row = Templates::defaults()['osmanthus-gift'];
        $parts = ['我填写的茶礼。包装：', ['field'=>'packaging'], '。'];
        $input = ['product_name'=>'我填写的茶礼','packaging'=>'实际包装'];
        $facts = ['product_name'=>'模型建议名称','packaging'=>'蓝色抽屉盒','selling_points'=>'清香'];
        [$display] = Templates::resolveBrief($row, $parts, $input, []);
        [$private, $values] = Templates::resolveBrief($row, $parts, $input, $facts);
        self::assertSame('我填写的茶礼。包装：实际包装。', $display);
        self::assertSame('我填写的茶礼', $values['product_name']);
        self::assertStringContainsString('蓝色抽屉盒', $private);
        self::assertStringContainsString('清香', $private);
        $compiled = Templates::render($row, $values, $private, true, true, $facts);
        self::assertSame($private, Templates::legacyDisplayBrief($compiled));
        $enhanced = Templates::render($row, $values, $private, true, true, $facts, $editor, '侧光照亮礼盒纹理。');
        self::assertSame($private, $editor);
        self::assertStringContainsString("侧光照亮礼盒纹理。\n\nTimestamped prompts", $enhanced);
        self::assertNull(Templates::legacyDisplayBrief("保留我的分镜\n\nTimestamped prompts\n自写内容"));

        Templates::checkDisplayedPrice(['expected_points'=>'12','expected_sku'=>3], ['user_charge_points'=>12,'sku_id'=>3]);
        $this->expectExceptionMessage('生成报价已更新');
        Templates::checkDisplayedPrice(['expected_points'=>10,'expected_sku'=>3], ['user_charge_points'=>12,'sku_id'=>3]);
    }

    public function testRecognitionOnlyFillsUnknownProductDetails(): void
    {
        $row = Templates::defaults()['osmanthus-gift'];
        $input = ['product_name'=>'软糖', 'packaging'=>'粉色抽屉盒', 'selling_points'=>'蓝色球状，无夹心'];
        $seen = ['candy_color'=>'红色', 'candy_shape'=>'草莓形', 'cross_section'=>'白色内馅', 'botanical'=>'薄荷'];
        $prompt = Templates::render($row, $input, null, true, true, $seen);
        self::assertStringContainsString('蓝色球状', $prompt);
        foreach (['白色内馅','草莓形','红色'] as $removed) self::assertStringNotContainsString($removed, $prompt);
        $input['selling_points'] = '随身携带';
        $prompt = Templates::render($row, $input, null, true, true, $seen);
        foreach ($seen as $fact) self::assertStringContainsString($fact, $prompt);
        $revised = Templates::render($row, $input, "软糖。\n商品颜色：墨绿", true, true, $seen);
        self::assertStringContainsString('「墨绿」所指部位', $revised);
        self::assertStringNotContainsString('「红色」', $revised);
        $exterior = Templates::render($row, $input, null, true, true, []);
        self::assertStringContainsString('保留外观特写', $exterior);
        self::assertStringNotContainsString('切开', $exterior);
    }

    public function testVisionResponseSeparatesUnknownsFromConfirmedFacts(): void
    {
        $class = \app\common\service\case_gallery\CaseProductVision::class;
        $facts = array_fill_keys(array_keys($class::FIELDS), null);
        $facts['packaging'] = '蓝色纸盒';
        $facts['cross_section'] = '无法确认';
        self::assertSame(['packaging'=>'蓝色纸盒'], $class::parse(json_encode($facts), $class::FIELDS));
        $this->expectException(RuntimeException::class);
        $class::parse('{"packaging":"不完整"}', $class::FIELDS);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testUnavailableModelsAndStalePricesStopBeforeVision(): void
    {
        $this->createCatalogDatabase('remix_preflight');
        $pricing = new class {
            public static bool $available = false;
            public static array $quoted = [];
            public static function estimate(int $tenant, array $params): array
            {
                self::$quoted = $params;
                if (!self::$available) throw new InvalidArgumentException('模型已下架');
                return ['user_charge_points'=>16, 'market_sku_id'=>12];
            }
        };
        $vision = new class {
            public static int $calls = 0;
            public static function recognize(int $tenant, int $user, array $input): array
            {
                self::$calls++;
                return ['fields'=>[]];
            }
        };
        class_alias(get_class($pricing), \app\common\service\app\aigc_image\AigcImageService::class);
        class_alias(get_class($vision), CaseProductVision::class);
        $row = Templates::defaults()['low-angle-sneaker'];
        $input = ['case_remix'=>['id'=>$row['id'], 'version'=>$row['version'], 'brief_text'=>'春季球鞋',
            'brief_parts'=>'["春季球鞋"]', 'values'=>[], 'asset_ids'=>['template','template:model'],
            'asset_roles'=>['product','model'], 'expected_points'=>3, 'expected_sku'=>12],
            'reference_images'=>['client-shoe','client-model']];
        $prepare = static function (array $request): array {
            return \app\common\service\case_gallery\CaseRemixGeneration::prepareSubmission(1, 'image', $request, 1, $brief);
        };
        try {
            $prepare($input);
            self::fail('A delisted model must reject submission');
        } catch (\app\common\service\case_gallery\CaseRemixModelQuoteException $e) {
            self::assertSame('模型已下架', $e->getMessage());
        }
        self::assertSame(0, $vision::$calls);
        self::assertStringContainsString('镜头与构图设计', $pricing::$quoted['prompt']);
        self::assertSame(Templates::visionReference(1, $row, 'product')['url'], $pricing::$quoted['reference_images'][0]);
        self::assertSame(Templates::visionReference(1, $row, 'model')['url'], $pricing::$quoted['reference_images'][1]);
        $pricing::$available = true;
        try {
            $prepare($input);
            self::fail('A changed price requires confirmation');
        } catch (InvalidArgumentException $e) {
            self::assertSame('生成报价已更新，请确认后重新提交', $e->getMessage());
        }
        self::assertSame(0, $vision::$calls);
        $input['case_remix']['expected_points'] = 16;
        $output = $prepare($input);
        self::assertSame(1, $vision::$calls);
        self::assertSame($output, $pricing::$quoted);
    }

    public function testAnUploadAloneDoesNotStartBillableAnalysis(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('请提交创作描述');
        \app\common\service\case_gallery\CaseProductVision::recognize(1, 1, ['asset_id'=>'upload:result:7']);
    }

    public function testVisionResponseAcceptsOneFencedObjectAfterAnIntroduction(): void
    {
        $schema = ['product_details'=>'商品外观', 'brand_mark'=>'商品标识', 'spoken_name'=>'口播名称'];
        $json = '{"product_details":"深色保护壳","brand_mark":"示例品牌","spoken_name":null}';
        $block = "```json\n".$json."\n```";
        self::assertSame(['product_details'=>'深色保护壳','brand_mark'=>'示例品牌'],
            CaseProductVision::parse("根据参考图提取如下：\n\n".$block, $schema));

        $this->expectExceptionMessage('UNSUPPORTED_MODEL_RESPONSE');
        CaseProductVision::parse("有两种结果：\n".$block."\n或\n".$block, $schema);
    }

    public function testLongVisionDescriptionDoesNotDiscardOtherFields(): void
    {
        $description = str_repeat('黑色易拉罐带白色标签。', 12);
        $schema = ['product_details'=>'包装外观','brand_mark'=>'商品标识','product_code'=>'编号'];
        $output = json_encode(['product_details'=>$description,'brand_mark'=>'BERRY POP','product_code'=>str_repeat('9',121)]);
        $facts = CaseProductVision::parse($output, $schema);
        self::assertSame(['product_details'=>mb_substr($description,0,120),'brand_mark'=>'BERRY POP'], $facts);
        self::assertSame(120,mb_strlen($facts['product_details']));
    }

    private function createCatalogDatabase(string $connection): void
    {
        (new \think\App())->initialize();
        Config::set(['default'=>$connection,'connections'=>[$connection=>[
            'type'=>'sqlite','database'=>':memory:','prefix'=>'la_','fields_cache'=>false,
        ]]], 'database');
        Db::execute('CREATE TABLE la_tenant (id INTEGER PRIMARY KEY)');
        Db::execute('CREATE TABLE la_tenant_config (id INTEGER PRIMARY KEY, tenant_id INTEGER, type TEXT, name TEXT, value TEXT, create_time INTEGER, update_time INTEGER)');
        Db::execute('CREATE TABLE la_tenant_file (id INTEGER PRIMARY KEY, tenant_id INTEGER, source INTEGER, type INTEGER, uri TEXT, name TEXT, storage_scope TEXT, storage_engine TEXT, storage_domain TEXT, delete_time INTEGER)');
        Db::name('tenant')->insertAll([['id'=>1],['id'=>2]]);
    }

    public function testCategoryManagementFollowsTenantAndPreservesTemplateMembership(): void
    {
        $this->createCatalogDatabase('remix_categories_test');
        $row = array_replace(Templates::defaults()['osmanthus-gift'], ['category'=>'商品展示']);
        Db::name('tenant_config')->insert(['tenant_id'=>1,'type'=>'case_gallery_remix','name'=>$row['id'],'value'=>json_encode($row)]);
        $row = Templates::rows(1, false)[0];
        $builtinCategory = $row['category_id'];
        // Existing site-authored templates shared a name before a category ID was stored.
        $legacy = array_replace($row, ['id'=>'legacy-template', 'status'=>0]);
        unset($legacy['category_id']);
        Db::name('tenant_config')->insert(['tenant_id'=>1, 'type'=>'case_gallery_remix', 'name'=>$legacy['id'], 'value'=>json_encode($legacy)]);
        $empty = Categories::save(1, ['name'=>'  春日上新  ']);
        $rename = ['id'=>$builtinCategory, 'previous_name'=>'商品展示', 'name'=>'礼盒精选'];
        Categories::save(1, $rename);
        $catalog = Templates::listing(1, false);
        self::assertSame('春日上新', array_column($catalog['categories'], 'name', 'id')[$empty]);
        self::assertSame(['礼盒精选','礼盒精选','电商广告','品牌广告','品牌广告','品牌广告','电商广告','电商广告','电商广告','电商广告','电商广告','电商广告','品牌广告','电商广告','电商广告','电商广告','电商广告','电商广告','电商广告','品牌广告','电商广告','电商广告','品牌广告','品牌广告','电商广告','电商广告','电商广告','电商广告','电商广告','电商广告','电商广告','品牌广告','品牌广告','品牌广告','品牌广告','品牌广告','品牌广告','品牌广告','品牌广告','品牌广告','品牌广告','品牌广告','品牌广告','品牌广告','品牌广告','品牌广告','品牌广告','品牌广告','品牌广告','品牌广告','品牌广告','品牌广告','品牌广告','品牌广告','品牌广告','电商广告','品牌广告','电商广告'], array_column($catalog['lists'], 'category'));
        self::assertSame(['礼盒精选','电商广告','品牌广告','品牌广告','品牌广告','电商广告','电商广告','电商广告','电商广告','电商广告','电商广告','品牌广告','电商广告','电商广告','电商广告','电商广告','电商广告','电商广告','品牌广告','电商广告','电商广告','品牌广告','品牌广告','电商广告','电商广告','电商广告','电商广告','电商广告','电商广告','电商广告','品牌广告','品牌广告','品牌广告','品牌广告','品牌广告','品牌广告','品牌广告','品牌广告','品牌广告','品牌广告','品牌广告','品牌广告','品牌广告','品牌广告','品牌广告','品牌广告','品牌广告','品牌广告','品牌广告','品牌广告','品牌广告','品牌广告','品牌广告','品牌广告','电商广告','品牌广告','电商广告'], array_column(Templates::rows(1, true), 'category'));
        self::assertSame(['图片','视频','品牌广告','电商广告'], array_column(Templates::listing(2, false)['categories'], 'name'));
        Categories::save(1, ['id'=>'image','previous_name'=>'图片','name'=>'摄影']);
        Categories::save(1, ['id'=>'video','previous_name'=>'视频','name'=>'影片']);
        self::assertSame(['image'=>'摄影','video'=>'影片'], Templates::listing(1, true)['media_categories']);
        self::assertSame(['image'=>'图片','video'=>'视频'], Templates::listing(2, true)['media_categories']);
        try {
            Templates::save(1, array_replace($row, ['category_id'=>'video', 'category'=>'影片']));
            self::fail('Legacy media feeds must retain their own replay behavior');
        } catch (InvalidArgumentException $error) {
            self::assertSame('请选择本站的模板分类', $error->getMessage());
        }

        foreach ([['name'=>' 礼盒精选 '], $rename, ['name'=>str_repeat('长',31)], ['name'=>' ']] as $invalid) {
            try {
                Categories::save(1, $invalid);
                self::fail('Duplicate, stale or invalid names must be rejected');
            } catch (InvalidArgumentException $error) {
                self::assertNotSame('', $error->getMessage());
            }
        }
        try {
            Templates::save(2, array_replace($row, ['category_id'=>$empty, 'category'=>'春日上新']));
            self::fail('Templates cannot use categories owned by another tenant');
        } catch (InvalidArgumentException $error) {
            self::assertSame('请选择本站的模板分类', $error->getMessage());
        }

        // A draft opened before the rename keeps its original category, even if its old name is reused.
        $reused = Categories::save(1, ['name'=>'商品展示']);
        self::assertNotSame($builtinCategory, $reused);
        Templates::save(1, $row);
        $updated = array_column(Templates::rows(1, false), null, 'id')[$row['id']];
        self::assertSame('礼盒精选', $updated['category']);
        Templates::save(1, array_replace($updated, ['category_id'=>$empty, 'category'=>'春日上新']));
        self::assertSame('春日上新', Templates::rows(1, true)[0]['category']);
        // Legacy template editors can still create categories inline by name.
        $edit = array_column(Templates::rows(1, false), null, 'id')[$row['id']];
        unset($edit['category_id']);
        Templates::save(1, array_replace($edit, ['category'=>'秋日精选']));
        self::assertSame('秋日精选', Templates::rows(1, true)[0]['category']);
        self::assertCount(8, Templates::listing(1, false)['categories']);
    }

    public function testDeletingCategoryMovesEnabledAndDisabledTemplatesOnlyForThisTenant(): void
    {
        $this->createCatalogDatabase('remix_category_delete');
        $original = array_column(Templates::rows(1, false), null, 'id');
        $sample = $original['low-angle-sneaker'];
        $source = $sample['category_id'];
        // A legacy tenant template without a category ID belongs to the same inferred group.
        $custom = array_replace(Templates::defaults()['low-angle-sneaker'], ['id'=>'custom_disabled', 'status'=>0]);
        Db::name('tenant_config')->insert(['tenant_id'=>1, 'type'=>'case_gallery_remix', 'name'=>$custom['id'],
            'value'=>json_encode($custom)]);
        $target = Categories::save(1, ['name'=>'广告归档']);
        $foreign = Categories::save(2, ['name'=>'另一站分类']);
        $members = array_filter(Templates::rows(1, false), static fn($row) => $row['category_id'] === $source);
        $request = ['id'=>$source, 'previous_name'=>$sample['category'], 'template_count'=>count($members), 'target_id'=>$target];
        foreach ([['id'=>'video'], ['id'=>'image'], ['target_id'=>'image'], ['target_id'=>$source], ['target_id'=>''],
            ['target_id'=>$foreign], ['previous_name'=>'旧名称'], ['template_count'=>0]] as $invalid) {
            try {
                Categories::remove(1, array_replace($request, $invalid));
                self::fail('Invalid category removal must fail before moving templates');
            } catch (InvalidArgumentException $error) {
                self::assertNotSame('', $error->getMessage());
            }
        }
        Categories::remove(1, $request);
        $admin = Templates::listing(1, false);
        self::assertArrayNotHasKey($source, array_column($admin['categories'], 'name', 'id'));
        $rows = array_column($admin['lists'], null, 'id');
        foreach ($members as $member) {
            self::assertSame(array_replace($member, ['category_id'=>$target, 'category'=>'广告归档']), $rows[$member['id']]);
        }
        self::assertCount(count($original) + 1, $rows);
        self::assertSame(1, Db::name('tenant_config')->where(['tenant_id'=>1, 'type'=>'case_gallery_remix'])->count());
        $public = array_column(Templates::rows(1, true), null, 'id');
        self::assertArrayNotHasKey($custom['id'], $public);
        self::assertSame($target, $public[$sample['id']]['category_id']);
        self::assertSame($source, array_column(Templates::rows(2, true), 'category_id', 'id')[$sample['id']]);

        $reused = Categories::save(1, ['name'=>$sample['category']]);
        self::assertNotSame($source, $reused);
        self::assertSame($target, array_column(Templates::rows(1, true), 'category_id', 'id')[$sample['id']]);
        Templates::save(1, array_replace($rows[$sample['id']], ['category_id'=>$reused, 'category'=>$sample['category']]));
        self::assertSame($reused, array_column(Templates::rows(1, true), 'category_id', 'id')[$sample['id']]);
        Categories::remove(1, ['id'=>$target, 'previous_name'=>'广告归档', 'template_count'=>count($members)-1, 'target_id'=>$reused]);
        self::assertArrayNotHasKey($target, array_column(Templates::listing(1, false)['categories'], 'name', 'id'));
        self::assertSame($reused, array_column(Templates::rows(1, false), 'category_id', 'id')[$custom['id']]);

        $empty = Categories::save(1, ['name'=>'空分类']);
        Categories::remove(1, ['id'=>$empty, 'previous_name'=>'空分类', 'template_count'=>0]);
        self::assertArrayNotHasKey($empty, array_column(Templates::listing(1, false)['categories'], 'name', 'id'));
    }

    public function testShoesAndModelKeepTheirOwnSlotsAcrossTenantsAndAfterRemoval(): void
    {
        $this->createCatalogDatabase('remix_sneaker_test');
        $id = 'low-angle-sneaker';
        $poster = array_column(Templates::rows(1, true), null, 'id')[$id];
        self::assertSame(['主体','商品外观','海报文案'], array_column($poster['variables'], 'label'));
        self::assertTrue($poster['role_based_references']);
        $recognized = Templates::render(Templates::defaults()[$id], [], null, true, true, ['shoe_style'=>'白色帆布鞋']);
        self::assertStringContainsString('鞋款：白色帆布鞋', $recognized);
        self::assertStringNotContainsString('{{', $recognized);
        self::assertSame('品牌广告', $poster['category']);
        self::assertSame('', $poster['story']);
        foreach (['reference_url'=>'product', 'model_reference_url'=>'model', 'preview_url'=>'preview'] as $field => $role) {
            $media = Templates::defaults()[$id]['shared_media'][$role];
            self::assertSame($media['storage_domain'].'/'.$media['uri'], $poster[$field]);
        }
        $input = ['id'=>$id, 'version'=>$poster['version'], 'values'=>[], 'brief_text'=>'春季球鞋', 'brief_parts'=>'["春季球鞋"]',
            'asset_ids'=>['template','template:model'], 'asset_roles'=>['product','model']];
        $args = ['case_remix'=>$input, 'reference_images'=>['client-shoe','client-model']];
        $result = Templates::generation(1, 'image', $args, false, $brief);
        self::assertSame('春季球鞋', $brief);
        self::assertStringContainsString('镜头与构图设计', $result['prompt']);
        self::assertSame([$poster['reference_url'], $poster['model_reference_url']], $result['reference_images']);
        self::assertSame(['fields'=>[], 'reused'=>false], CaseProductVision::recognize(1, 1, $input));
        $args['case_remix']['asset_ids'] = ['template:model', 'upload:result:7', 'upload:result:8'];
        $args['case_remix']['asset_roles'] = ['model', 'extra', 'product'];
        $args['reference_images'] = ['client-model', 'uploads/style.jpg', 'uploads/shoe.jpg'];
        $result = Templates::generation(1, 'image', $args);
        self::assertSame([$poster['model_reference_url'], 'uploads/style.jpg', 'uploads/shoe.jpg'], $result['reference_images']);
        self::assertStringContainsString('第1张参考图用于模特形象与穿搭，第2张参考图用于补充创作风格，第3张参考图用于球鞋商品外观', $result['prompt']);

        $row = Templates::defaults()[$id];
        Db::name('tenant_file')->insert(['id'=>4,'tenant_id'=>1,'source'=>0,'type'=>10,'uri'=>'uploads/model2.jpg','storage_scope'=>'tenant','storage_engine'=>'local','storage_domain'=>'','delete_time'=>0]);
        Templates::save(1, array_replace($row, ['model_reference_file_id'=>4, 'use_builtin_preview'=>0]));
        $edited = array_column(Templates::rows(1, true), null, 'id')[$id];
        self::assertSame('', $edited['preview_url']);
        self::assertStringEndsWith('/uploads/model2.jpg', $edited['model_reference_url']);
        $editedTemplate = Templates::visionTemplate(1, $edited);
        self::assertTrue($editedTemplate['role_based_references']);
        self::assertStringEndsWith('/model2.jpg', Templates::visionReference(1, $editedTemplate, 'model')['url']);
        [$schema, $selected] = CaseRemixReferenceRecipe::visionPlan($editedTemplate, ['template','template:model'], ['product','model'], false);
        self::assertSame(['model_appearance'], array_keys($schema));
        self::assertSame([1=>'model'], $selected);
        self::assertSame($poster, array_column(Templates::rows(2, true), null, 'id')[$id]);
        $this->expectException(InvalidArgumentException::class);
        Templates::save(2, array_replace($row, ['model_reference_file_id'=>4]));
    }

    public function testPosterVisionScopesFieldsAndKeepsUserCopyAndTemplateDesign(): void
    {
        $row = Templates::defaults()['low-angle-sneaker'];
        $ids = ['upload:result:8', 'template:model', 'upload:result:9'];
        $roles = CaseRemixReferenceRecipe::referenceRoles($ids, ['product','model','extra']);
        [$schema, $selected] = CaseRemixReferenceRecipe::visionPlan($row, $ids, $roles, false);
        self::assertSame(['shoe_style','product_details','brand_mark','product_code'], array_keys($schema));
        self::assertSame(['product'], $selected);
        [, $enhancedRefs] = CaseRemixReferenceRecipe::visionPlan($row, $ids, $roles, true);
        self::assertSame($roles, $enhancedRefs);
        [$modelSchema, $selected] = CaseRemixReferenceRecipe::visionPlan($row, ['template','upload:result:8'], ['product','model'], false);
        self::assertSame(['model_appearance'], array_keys($modelSchema));
        self::assertSame([1=>'model'], $selected);
        self::assertSame([[], []], CaseRemixReferenceRecipe::visionPlan($row, ['upload:result:9'], ['extra'], false));
        self::assertSame(['extra','model','extra'], CaseRemixReferenceRecipe::referenceRoles($ids, null));

        $facts = CaseProductVision::parse('{"shoe_style":"帆布鞋","product_details":"蓝色帆布鞋面","brand_mark":null,"product_code":null}', $schema);
        $facts = CaseRemixReferenceRecipe::withBriefFacts($facts);
        [$brief, $values] = Templates::resolveBrief($row, [
            '海报文案：周末去冒险。', ['field'=>'product_details'],
        ], ['ad_copy'=>'周末去冒险','product_details'=>'原鞋面'], $facts, false);
        self::assertSame('海报文案：周末去冒险。蓝色帆布鞋面', $brief);
        self::assertSame('周末去冒险', $values['ad_copy']);
        [$manual] = Templates::resolveBrief($row, ['主体：独自摆放的球鞋。商品外观：手写款。'], [
            'product_details'=>'手写款',
        ], $facts, false);
        self::assertSame('主体：独自摆放的球鞋。商品外观：手写款。', $manual);
        $prompt = Templates::render($row, $values, $brief, true, true, $facts);
        foreach (['广角机位', '红色窄体标题', '鞋款：帆布鞋', '无法确认时省略标志', '红色短下划线', '按本次模特参考图'] as $text) {
            self::assertStringContainsString($text, $prompt);
        }
        foreach (['AIR JORDAN', 'AJ4-2026', 'Jumpman', 'FLIGHT CODE 23'] as $oldCopy) {
            self::assertStringNotContainsString($oldCopy, $prompt);
        }
        $this->expectException(InvalidArgumentException::class);
        CaseRemixReferenceRecipe::referenceRoles(['template:model','upload:result:8'], ['product','model']);
    }

    public function testSingleProductReferenceRecognizesOnlyVisibleProductDetails(): void
    {
        $this->createCatalogDatabase('remix_single_product_test');
        Db::name('tenant_file')->insert(['id'=>11,'tenant_id'=>1,'source'=>0,'type'=>10,'uri'=>'uploads/drink.jpg',
            'storage_scope'=>'tenant','storage_engine'=>'local','storage_domain'=>'','delete_time'=>0]);
        $id = Templates::save(1, [
            'name'=>'饮品海报','category'=>'品牌广告','kind'=>'image','ratio'=>'3:4','status'=>1,'reference_file_id'=>11,
            'preview_kind'=>'image','reference_profile'=>'product','brief'=>'{{product_details}}。卖点：{{selling_points}}。',
            'story'=>'固定夏日构图。标识：{{brand_mark}}。','variables'=>[
                ['key'=>'product_details','label'=>'商品细节','default'=>'饮品外观以参考图为准'],
                ['key'=>'selling_points','label'=>'卖点','default'=>'清凉一夏'],
                ['key'=>'brand_mark','label'=>'商品标识','default'=>'无法确认时留白'],
            ],
        ]);
        $row = Templates::find(1,$id,Templates::defaults());
        self::assertTrue($row['role_based_references']);
        self::assertSame('1k',$row['quality']);
        $request = ['id'=>$id,'version'=>1,'asset_ids'=>['template'],'asset_roles'=>['product'],'brief_text'=>'为参考商品制作广告'];
        self::assertSame(['fields'=>[], 'reused'=>false], CaseProductVision::recognize(1, 1, $request));
        $template = Templates::visionTemplate(1,$request);
        self::assertSame('product',$template['reference_profile']);
        $ids = ['upload:result:8','upload:result:9'];
        $roles = CaseRemixReferenceRecipe::referenceRoles($ids,['product','extra'],$template);
        [$schema,$imageRoles] = CaseRemixReferenceRecipe::visionPlan($template,$ids,$roles,false);
        self::assertSame(['product_details','brand_mark'],array_keys($schema));
        self::assertSame(['product'],$imageRoles);
        $facts = ['product_details'=>'透亮的柠檬饮','brand_mark'=>'已确认的杯身字样'];
        [$brief,$values] = Templates::resolveBrief($row,[['field'=>'product_details'],'。卖点：',['field'=>'selling_points'],'。'],
            ['product_details'=>'饮品外观以参考图为准','selling_points'=>'清凉一夏'],$facts,false);
        self::assertSame('透亮的柠檬饮。卖点：清凉一夏。',$brief);
        self::assertStringContainsString('固定夏日构图。标识：已确认的杯身字样。',Templates::render($row,$values,$brief,true,true,$facts));
        Templates::save(1,array_replace($row,['name'=>'夏日饮品海报']));
        self::assertSame('product',Templates::find(1,$id,Templates::defaults())['reference_profile']);
        $this->expectException(InvalidArgumentException::class);
        CaseRemixReferenceRecipe::referenceRoles(['upload:result:8'],['model'],$template);
    }

    public function testProductVideoReusesRoleBasedRecognitionAndPreservesVideoSettings(): void
    {
        $this->createCatalogDatabase('remix_product_video_test');
        $asset = ['tenant_id'=>1,'source'=>0,'storage_scope'=>'tenant','storage_engine'=>'local','storage_domain'=>'','delete_time'=>0];
        Db::name('tenant_file')->insertAll([
            ['id'=>11,'type'=>10,'uri'=>'uploads/drink.jpg'] + $asset,
            ['id'=>12,'type'=>20,'uri'=>'uploads/clip.mp4'] + $asset,
        ]);
        $id = Templates::save(1, [
            'name'=>'积木视频广告','category'=>'品牌广告','kind'=>'video','ratio'=>'3:4','duration'=>15,'status'=>1,
            'reference_file_id'=>11,'preview_file_id'=>12,'preview_kind'=>'video','reference_profile'=>'product',
            'preferred_model_code'=>'bytedance-seedance-2','brief'=>'{{product_details}}。道具：{{toy_elements}}。卖点：{{selling_points}}。',
            'story'=>'标识：{{brand_mark}}。13–15 秒定格。', 'variables'=>[
                ['key'=>'product_details','label'=>'包装外观','default'=>'以参考图为准'],
                ['key'=>'toy_elements','label'=>'道具','default'=>'积木字母'],
                ['key'=>'selling_points','label'=>'卖点','default'=>'突出视觉反差'],
                ['key'=>'brand_mark','label'=>'品牌标识','default'=>'无法确认时留白'],
            ],
        ]);
        $row = Templates::find(1,$id,Templates::defaults());
        self::assertSame('480p',$row['quality']);
        self::assertSame('bytedance-seedance-2',$row['preferred_model_code']);
        $parts = [['field'=>'product_details'],'。道具：',['field'=>'toy_elements'],'。卖点：玻璃反光。'];
        $values = ['product_details'=>'以参考图为准','toy_elements'=>'积木字母','selling_points'=>'玻璃反光'];
        $request = ['id'=>$id,'version'=>1,'asset_ids'=>['template'],'asset_roles'=>['product'],
            'brief_text'=>'以参考图为准。道具：积木字母。卖点：玻璃反光。','brief_parts'=>json_encode($parts),'values'=>$values];
        $compiled = Templates::generation(1,'video',['case_remix'=>$request,'reference_images'=>['placeholder'],
            'reference_assets'=>[['type'=>'image','uri'=>'placeholder','role'=>'reference_image']]],true,$display,1);
        self::assertSame($request['brief_text'],$display);
        self::assertSame(['3:4',15],[$compiled['ratio'],$compiled['duration']]);
        self::assertStringEndsWith('uploads/drink.jpg',$compiled['reference_images'][0]);
        self::assertSame($compiled['reference_images'][0],$compiled['reference_assets'][0]['uri']);
        self::assertSame('reference_image',$compiled['reference_assets'][0]['role']);
        self::assertStringContainsString('第1张参考图用于商品外观及可辨认的标识',$compiled['prompt']);
        $template = Templates::visionTemplate(1,$request);
        [$schema,$selected] = CaseRemixReferenceRecipe::visionPlan($template,['upload:result:8'],['product'],false);
        self::assertSame(['product_details','brand_mark'],array_keys($schema));
        self::assertSame(['product'],$selected);
        $facts = ['product_details'=>'透明方瓶','brand_mark'=>'瓶身可辨字样'];
        [$brief,$updated] = Templates::resolveBrief($row,$parts,$values,$facts,false);
        self::assertSame('透明方瓶。道具：积木字母。卖点：玻璃反光。',$brief);
        self::assertStringEndsWith('标识：瓶身可辨字样。13–15 秒定格。',Templates::render($row,$updated,$brief,true,true,$facts));
        $this->expectExceptionMessage('请核对参考素材角色');
        unset($request['asset_roles']);
        Templates::generation(1,'video',['case_remix'=>$request,'reference_images'=>['placeholder']]);
    }

    public function testProductAndModelVideoAppliesOnlyChangedReferenceRoles(): void
    {
        $this->createCatalogDatabase('remix_product_model_video_test');
        $asset = ['tenant_id'=>1,'source'=>0,'type'=>10,'storage_scope'=>'tenant','storage_engine'=>'local','storage_domain'=>'','delete_time'=>0];
        Db::name('tenant_file')->insertAll([
            ['id'=>11,'uri'=>'uploads/drink.jpg'] + $asset,
            ['id'=>12,'uri'=>'uploads/model.jpg'] + $asset,
        ]);
        $brief = '用商品图和人物图制作一段街头广告。';
        $id = Templates::save(1, [
            'name'=>'悬浮商品','category'=>'品牌广告','kind'=>'video','ratio'=>'3:4','quality'=>'768P','duration'=>9,'status'=>1,
            'reference_file_id'=>11,'model_reference_file_id'=>12,'preview_kind'=>'video','reference_profile'=>'product_model',
            'preferred_model_code'=>'minimax-h3','brief'=>$brief,'story'=>'高机位俯拍。{{product_details}}。{{brand_mark}}。{{model_appearance}}。',
            'variables'=>[
                ['key'=>'product_details','label'=>'包装外观','default'=>'商品图中的包装'],
                ['key'=>'brand_mark','label'=>'商品标识','default'=>'可辨认时呈现'],
                ['key'=>'model_appearance','label'=>'人物外观','default'=>'按模特图保留脸与发型'],
            ],
        ]);
        $request = ['id'=>$id,'version'=>1,'brief_text'=>$brief,'brief_parts'=>json_encode([$brief]),'values'=>[],
            'asset_ids'=>['template','template:model'],'asset_roles'=>['product','model']];
        $row = Templates::find(1,$id,Templates::defaults());
        self::assertSame('768p',$row['quality']);
        self::assertSame([],CaseProductVision::recognize(1,1,$request)['fields']);
        $compiled = Templates::generation(1,'video',['case_remix'=>$request,'reference_images'=>['placeholder','placeholder'],
            'reference_assets'=>array_fill(0,2,['type'=>'image','uri'=>'placeholder','role'=>'reference_image'])],true,$display,1);
        self::assertSame(['3:4',9,$brief],[$compiled['ratio'],$compiled['duration'],$display]);
        self::assertStringEndsWith('uploads/drink.jpg',$compiled['reference_assets'][0]['uri']);
        self::assertStringEndsWith('uploads/model.jpg',$compiled['reference_assets'][1]['uri']);
        $template = Templates::visionTemplate(1,$request);
        foreach ([
            [['upload:result:8','template:model'],['product_details','brand_mark'],[0=>'product']],
            [['template','upload:result:9'],['model_appearance'],[1=>'model']],
            [['upload:result:8','upload:result:9'],['product_details','brand_mark','model_appearance'],['product','model']],
        ] as [$ids,$fields,$roles]) {
            [$schema,$selected] = CaseRemixReferenceRecipe::visionPlan($template,$ids,$request['asset_roles'],false);
            self::assertSame($fields,array_keys($schema));
            self::assertSame($roles,$selected);
        }
        $facts = ['product_details'=>'透明瓶','brand_mark'=>'瓶标字样','model_appearance'=>'黑色短发'];
        self::assertStringEndsWith('高机位俯拍。透明瓶。瓶标字样。黑色短发。',Templates::render($row,[],$brief,true,true,$facts));
    }

    public function testSharedGalleryTemplatesUseApprovedMediaAndKeepTenantOverrides(): void
    {
        $this->createCatalogDatabase('remix_shared_media_test');
        $defaults = Templates::defaults();
        foreach (['custom_0c2d2e30ade21396e40baf3a','custom_0ef0915e1b3c1329361ecbc6',
            'custom_3c7d8cf3674a0413fffa7287','sea-salt-lychee-sparkling','noio-speaker-ugc-review',
            'truck-bridge-product-freeze','phone-case-ugc-review','premium-perfume-ugc','selfie-dodge-product-trial','rainy-street-product-hover','kitten-snack-phone-call','everyday-mango-unpacking'] as $id) {
            $row = array_column(Templates::rows(2, true),null,'id')[$id];
            self::assertTrue($row['builtin']);
            self::assertArrayNotHasKey('shared_media',$row);
            foreach (['product'=>'reference','model'=>'model_reference','preview'=>'preview'] as $role=>$field) {
                $media = $defaults[$id]['shared_media'][$role] ?? null;
                self::assertSame(0,$row[$field.'_file_id']);
                if (!$media) continue;
                $url = $media['storage_domain'].'/'.$media['uri'];
                self::assertSame($url,$row[$field.'_url']);
                self::assertSame($url,SharedInspirationMedia::url($media['uri'],$media['storage_engine'],$media['storage_domain']));
                self::assertNull(Templates::sharedMediaUrl($media['uri'],$media['storage_engine'],'https://elsewhere.example'));
                if ($role !== 'preview') self::assertSame($url,Templates::visionReference(2,$row,$role)['url']);
            }
        }
        $id = 'custom_3c7d8cf3674a0413fffa7287';
        $row = $defaults[$id];
        $req = ['id'=>$id,'version'=>$row['version'],'asset_ids'=>['template','template:model'],'asset_roles'=>['product','model'],
            'values'=>[],'brief_text'=>$row['brief'],'brief_parts'=>json_encode([$row['brief']],JSON_THROW_ON_ERROR)];
        $compiled = Templates::generation(2,'video',['case_remix'=>$req,'reference_images'=>['placeholder','placeholder'],
            'reference_assets'=>array_fill(0,2,['type'=>'image','uri'=>'placeholder','role'=>'reference_image'])],true,$display,1);
        self::assertSame($row['brief'],$display);
        self::assertStringContainsString($row['shared_media']['product']['uri'],$compiled['reference_assets'][0]['uri']);
        self::assertStringContainsString($row['shared_media']['model']['uri'],$compiled['reference_assets'][1]['uri']);
        Db::name('tenant_file')->insert(['id'=>18,'tenant_id'=>1,'source'=>0,'type'=>10,'uri'=>'uploads/tenant-product.png',
            'storage_scope'=>'tenant','storage_engine'=>'local','storage_domain'=>'','delete_time'=>0]);
        Templates::save(1,array_replace($row,['reference_file_id'=>18,'use_builtin_preview'=>0]));
        $override = array_column(Templates::rows(1,true),null,'id')[$id];
        self::assertTrue($override['builtin']);
        self::assertStringEndsWith('uploads/tenant-product.png',$override['reference_url']);
        self::assertSame('',$override['preview_url']);
        self::assertNotSame($override['reference_url'],array_column(Templates::rows(2,true),null,'id')[$id]['reference_url']);
    }

    public function testLycheeTemplateSeparatesProductFactsFromApprovedClaims(): void
    {
        $this->createCatalogDatabase('remix_lychee_test');
        $id = 'sea-salt-lychee-sparkling';
        $row = Templates::defaults()[$id];
        $values = ['spoken_name'=>'海盐荔枝气泡水', 'approved_feature'=>'0糖0卡'];
        $parts = ['口播名称：', ['field'=>'spoken_name'], '。核准特点：', ['field'=>'approved_feature'], '。'];
        [$brief] = Templates::resolveBrief($row, $parts, $values, []);
        $request = ['id'=>$id, 'version'=>$row['version'], 'asset_ids'=>['template','template:model'],
            'asset_roles'=>['product','model'], 'values'=>$values, 'brief_text'=>$brief,
            'brief_parts'=>json_encode($parts, JSON_THROW_ON_ERROR)];
        $input = ['case_remix'=>$request, 'reference_images'=>['placeholder','placeholder'],
            'reference_assets'=>array_fill(0, 2, ['type'=>'image', 'uri'=>'placeholder'])];
        $original = Templates::generation(1, 'video', $input, true, $display, 1);
        self::assertSame('3:4', $original['ratio']);
        self::assertSame(15, $original['duration']);
        self::assertStringContainsString('0糖0卡', $original['prompt']);
        $voiceover = strstr($original['prompt'], "按时间点配口播\n");
        self::assertIsString($voiceover);
        preg_match_all('/^(\d+(?:\.\d+)?–\d+(?:\.\d+)?) 秒：/m', $voiceover, $timings);
        self::assertSame(['0–1.5','1.5–3.5','3.5–6.5','6.5–8.5','8.5–13.5','13.5–15'], $timings[1]);
        $input['case_remix']['asset_ids'][0] = 'upload:result:8';
        $input['reference_images'][0] = 'new-product.jpg';
        $replaced = Templates::generation(1, 'video', $input);
        self::assertStringNotContainsString('0糖0卡', $replaced['prompt']);
        self::assertStringNotContainsString('海盐荔枝气泡水', $replaced['prompt']);
        self::assertStringContainsString('待确认', $replaced['prompt']);
        $withoutProduct = ['case_remix'=>array_replace($request, [
            'asset_ids'=>['template:model'], 'asset_roles'=>['model'],
            'brief_text'=>'按模特图创作。', 'brief_parts'=>'["按模特图创作。"]', 'values'=>[],
        ]), 'reference_images'=>['placeholder']];
        $deleted = Templates::generation(1, 'video', $withoutProduct, true, $display, 1);
        self::assertStringNotContainsString('0糖0卡', $deleted['prompt']);
        self::assertStringNotContainsString('海盐荔枝气泡水', $deleted['prompt']);

        $template = Templates::visionTemplate(1, $request);
        $cases = [
            [['template','template:model'], []],
            [['upload:result:8','template:model'], ['product_details','brand_mark','spoken_name']],
            [['template','upload:result:9'], ['model_appearance','model_styling']],
        ];
        foreach ($cases as [$ids, $expected]) {
            [$schema] = CaseRemixReferenceRecipe::visionPlan($template, $ids, $request['asset_roles'], false);
            self::assertSame($expected, array_keys($schema));
        }
        $input['case_remix']['brief_text'] = '核准特点：柚子口味。';
        $input['case_remix']['brief_parts'] = '["核准特点：柚子口味。"]';
        $input['case_remix']['values'] = ['approved_feature'=>'柚子口味'];
        $manual = Templates::generation(1, 'video', $input);
        self::assertStringContainsString('核准特点：柚子口味。', $manual['prompt']);
        self::assertStringNotContainsString('海盐荔枝气泡水', $manual['prompt']);
    }

    public function testNoioReviewKeepsThePreviewSeparateFromGenerationAndAdaptsTheNarratedName(): void
    {
        $this->createCatalogDatabase('remix_noio_test');
        $row = Templates::defaults()['noio-speaker-ugc-review'];
        $roles = ['product','model'];
        $request = ['id'=>$row['id'], 'version'=>$row['version'], 'asset_ids'=>['template','template:model'],
            'asset_roles'=>$roles, 'values'=>[], 'brief_text'=>$row['brief'],
            'brief_parts'=>json_encode([$row['brief']], JSON_THROW_ON_ERROR)];
        $result = Templates::generation(1, 'video', ['case_remix'=>$request, 'reference_images'=>['product','model'],
            'reference_assets'=>array_fill(0, 2, ['type'=>'image','uri'=>'placeholder'])], true, $display, 1);
        self::assertSame('电商广告', $row['category']);
        self::assertSame('4:3', $result['ratio']);
        self::assertSame(10, $result['duration']);
        self::assertSame('768p', $row['quality']);
        self::assertSame('minimax-h3', $row['preferred_model_code']);
        self::assertSame($row['brief'], $display);
        self::assertStringNotContainsString($row['shared_media']['preview']['uri'], json_encode($result, JSON_UNESCAPED_SLASHES));

        $template = Templates::visionTemplate(1, $request);
        foreach ([
            [['template','template:model'], []],
            [['upload:result:8','template:model'], ['product_details','brand_mark','spoken_name']],
            [['template','upload:result:9'], ['model_appearance','model_styling']],
        ] as [$ids, $fields]) {
            [$schema] = CaseRemixReferenceRecipe::visionPlan($template, $ids, $roles, false);
            self::assertSame($fields, array_keys($schema));
        }
        $prompt = Templates::render($row, [], $display, true, true, [
            'product_details'=>'深蓝色织物网罩', 'brand_mark'=>'KITE', 'spoken_name'=>'KITE 桌面音箱',
            'model_styling'=>'浅灰色衬衫',
        ]);
        self::assertStringContainsString('口播商品名：KITE 桌面音箱', $prompt);
        self::assertStringContainsString('穿搭与配饰：浅灰色衬衫', $prompt);
        self::assertStringNotContainsString('NOIO', $prompt);
    }

    public function testReviewedTemplatesOnlyRecognizeFieldsForTheReplacedReference(): void
    {
        $this->createCatalogDatabase('remix_reviewed_recipes_test');
        $rows = Templates::defaults();
        $cases = [
            ['custom_0c2d2e30ade21396e40baf3a', 'product', ['product_details','brand_mark']],
            ['custom_0ef0915e1b3c1329361ecbc6', 'product', ['product_details','brand_mark','liquid_appearance']],
            ['custom_3c7d8cf3674a0413fffa7287', 'product', ['product_details','brand_mark']],
            ['custom_3c7d8cf3674a0413fffa7287', 'model', ['model_appearance','model_styling']],
            ['low-angle-sneaker', 'product', ['shoe_style','product_details','brand_mark','product_code']],
            ['low-angle-sneaker', 'model', ['model_appearance']],
        ];
        foreach ($cases as [$id, $role, $expected]) {
            $template = Templates::visionTemplate(1, $rows[$id]);
            $roles = $template['reference_profile'] === 'product' ? ['product'] : ['product','model'];
            $ids = $roles === ['product'] ? ['template'] : ['template','template:model'];
            $index = array_search($role, $roles, true);
            $ids[$index] = 'upload:result:8';
            [$schema, $selected] = CaseRemixReferenceRecipe::visionPlan($template, $ids, $roles, false);
            self::assertSame($expected, array_keys($schema), $id);
            self::assertSame([$index=>$role], $selected, $id);
        }
        $candy = Templates::render($rows['custom_0ef0915e1b3c1329361ecbc6'], [], null, true, true, [
            'liquid_appearance'=>'无色的透明液体', 'brand_mark'=>'新商品的标识',
        ]);
        self::assertStringContainsString('液体表现：无色的透明液体', $candy);
        self::assertStringContainsString('标识：新商品的标识', $candy);
        self::assertStringContainsString('7.2–8.8 秒：高速升空俯拍', $candy);
        $floating = Templates::render($rows['custom_3c7d8cf3674a0413fffa7287'], [], null, false, true, [
            'model_appearance'=>'短卷发', 'model_styling'=>'蓝色衬衫和白色球鞋',
        ]);
        self::assertStringContainsString('模特脸部与发型：短卷发', $floating);
        self::assertStringContainsString('服饰与配饰：蓝色衬衫和白色球鞋', $floating);
        self::assertStringNotContainsString('黑色太阳镜', $floating);
    }

    public function testTruckTemplateAdaptsBurstElementsToTheProductReference(): void
    {
        $this->createCatalogDatabase('remix_truck_product_test');
        $template = Templates::defaults()['truck-bridge-product-freeze'];
        $parts = ['爆开关联元素：', ['field'=>'burst_elements'], '。'];
        $values = ['burst_elements'=>'红草莓、粉白色冰淇淋'];
        [$brief] = Templates::resolveBrief($template, $parts, $values, []);
        $request = [
            'id'=>$template['id'], 'version'=>$template['version'], 'values'=>$values, 'brief_text'=>$brief,
            'brief_parts'=>json_encode($parts, JSON_THROW_ON_ERROR), 'asset_ids'=>['template'], 'asset_roles'=>['product'],
        ];
        $input = ['case_remix'=>$request, 'reference_images'=>['placeholder']];
        $original = Templates::generation(1, 'video', $input, true, $display, 1);
        self::assertSame(['3:4', 5], [$original['ratio'], $original['duration']]);
        self::assertStringContainsString('纸箱碎片和红草莓、粉白色冰淇淋', $original['prompt']);

        $input['case_remix']['asset_ids'] = ['upload:result:8'];
        $input['reference_images'] = ['new-product.jpg'];
        $replaced = Templates::generation(1, 'video', $input);
        self::assertStringContainsString('纸箱碎片和呼应本次商品配色的抽象粒子', $replaced['prompt']);
        self::assertStringNotContainsString('草莓', $replaced['prompt']);
        [$schema, $refs] = CaseRemixReferenceRecipe::visionPlan(Templates::visionTemplate(1, $request), ['upload:result:8'], ['product'], false);
        self::assertSame(['product_details','brand_mark','burst_elements'], array_keys($schema));
        self::assertSame(['product'], $refs);
        $facts = CaseProductVision::parse(json_encode([
            'product_details'=>'透明瓶与纸质标签', 'brand_mark'=>null,
            'burst_elements'=>['柠檬图案', ' ', '黄色纸片'],
        ], JSON_THROW_ON_ERROR), $schema);
        self::assertSame('柠檬图案、黄色纸片', $facts['burst_elements']);
        [$recognized, $filled] = Templates::resolveBrief($template, $parts, $values, $facts, false);
        self::assertStringContainsString('纸箱碎片和柠檬图案、黄色纸片', Templates::render($template, $filled, $recognized, true, true, $facts));

        $input['case_remix']['brief_text'] = '爆开关联元素：金色纸星星。';
        $input['case_remix']['brief_parts'] = '["爆开关联元素：金色纸星星。"]';
        $input['case_remix']['values'] = ['burst_elements'=>'金色纸星星'];
        $manual = Templates::generation(1, 'video', $input);
        self::assertStringContainsString('纸箱碎片和金色纸星星', $manual['prompt']);
        $this->expectExceptionMessage('UNSUPPORTED_MODEL_RESPONSE');
        CaseProductVision::parse('{"product_details":null,"brand_mark":null,"burst_elements":["纸片",{"unexpected":1}]}', $schema);
    }

    public function testImportedPhoneCasePromptKeepsSourceTextAndAddsFactsSeparately(): void
    {
        $this->createCatalogDatabase('remix_phone_case_import_test');
        $defaults = Templates::defaults();
        $id = 'phone-case-ugc-review';
        $source = $defaults[$id];
        self::assertSame('7acc435031190307967685ff07c7b86ce9a3444b0b69d0b60021c3c8629ac905', hash('sha256', $source['brief']));
        self::assertSame('28e4c1e00e43919d4d3c6278e4190d96f61683d9277b656b4a8b753526be60d6', hash('sha256', str_replace('15秒的UGC', '15秒的9:16竖屏UGC', $source['story'])));
        Templates::save(1, $source);
        $row = Templates::find(1, $id, $defaults);
        self::assertSame($source['story'], $row['story']);
        self::assertSame($source['reference_fact_fields'], $row['reference_fact_fields']);
        $template = Templates::visionTemplate(1, $row);
        foreach ([
            [['upload:result:8','template:model'], ['product_details','brand_mark','spoken_name']],
            [['template','upload:result:9'], ['model_appearance','model_styling']],
        ] as [$ids, $keys]) {
            [$schema] = CaseRemixReferenceRecipe::visionPlan($template, $ids, ['product','model'], false);
            self::assertSame($keys, array_keys($schema));
        }
        $prompt = Templates::render($row, [], null, true, true, [
            'product_details'=>'浅蓝透明保护壳', 'spoken_name'=>'浅蓝透明壳',
            'model_appearance'=>'黑色短发', 'model_styling'=>'蓝色衬衫',
        ]);
        self::assertStringContainsString($source['story']."\n\n本次设置与参考素材", $prompt);
        self::assertStringContainsString('商品外观：浅蓝透明保护壳', $prompt);
        self::assertStringContainsString('口播品名：浅蓝透明壳', $prompt);
        self::assertStringContainsString('模特穿搭：蓝色衬衫', $prompt);
    }

    public function testTakeawayPosterUsesTheWholeDesignAndKeepsSampleCopyWithItsProduct(): void
    {
        $this->createCatalogDatabase('takeaway_poster');
        $id = 'chocolate-takeaway-poster';
        $row = Templates::defaults()[$id];
        self::assertSame('1eb64307f151f0d180f3c4b3b8d0b1dd204374d325c51ed399b81b677ed23edf', hash('sha256', $row['source']['prompt']));
        $values = array_column($row['variables'], 'default', 'key');
        $parts = preg_split('/(\{\{[a-z_]+\}\})/', $row['brief'], -1, PREG_SPLIT_DELIM_CAPTURE);
        $parts = array_map(static fn($part) => str_starts_with($part, '{{') ? ['field'=>substr($part, 2, -2)] : $part, $parts);
        [$brief] = Templates::resolveBrief($row, $parts, $values, []);
        $request = ['case_remix'=>['id'=>$id, 'version'=>$row['version'], 'asset_ids'=>['template'], 'asset_roles'=>['product'],
            'brief_parts'=>json_encode($parts, JSON_THROW_ON_ERROR), 'brief_text'=>$brief, 'values'=>$values], 'reference_images'=>['sample'], 'quantity'=>1];
        foreach ([1,2] as $tenant) {
            $rows = array_column(Templates::rows($tenant, true), null, 'id');
            self::assertTrue($rows[$id]['builtin']);
            self::assertSame($rows['chocolate-cookie-stack-poster']['category_id'], $rows[$id]['category_id']);
            $out = Templates::generation($tenant, 'image', $request, true, $display, 1);
            self::assertSame($brief, $display);
            self::assertSame([$rows[$id]['reference_url']], $out['reference_images']);
            self::assertNotSame($rows[$id]['preview_url'], $out['reference_images'][0]);
            self::assertSame('3:4', $out['ratio']);
            self::assertStringEndsWith($row['story'], $out['prompt']);
            foreach (['镜头与拍摄设计','空间定位','排版与UI布局','循环丝带笔触','BEAR MILK','mheenimal','นมหมีปั่นโกโก้','รสโกโก้เข้มข้น','ผงโกโก้ แท้ 100% หอม มัน อร่อย','"MILK SHAKE" "MILK SHAKE" "MILK SHAKE"'] as $text) {
                self::assertStringContainsString($text, $out['prompt']);
            }
        }
        $request['case_remix']['asset_ids'] = ['upload:result:8'];
        $request['reference_images'] = ['uploads/new-product.jpg'];
        $estimate = Templates::generation(1, 'image', $request, false, $display);
        $facts = ['spoken_name'=>'头戴耳机','product_details'=>'银色头梁、黑色皮质耳罩'];
        [$edited, $resolved] = Templates::resolveBrief($row, $parts, $row['product_replacement_fallbacks'], $facts);
        $result = Templates::render($row, $resolved, $edited, true, true, $facts);
        foreach ([$display, $estimate['prompt'], $result] as $prompt) {
            foreach (['巧克力','冰沙','饮品','杯','BEAR','MILK','mheenimal','100%','泰文','{{'] as $old) self::assertStringNotContainsString($old, $prompt);
        }
        foreach (['银色头梁','头戴耳机','贴纸式拼贴','棋盘图案','椭圆徽章','镜头与拍摄设计','排版与UI布局'] as $text) self::assertStringContainsString($text, $result);
        self::assertSame(['uploads/new-product.jpg'], $estimate['reference_images']);
    }

    public function testFloatingPosterUsesCurrentProductPhotosAndKeepsItsPreviewSeparate(): void
    {
        $this->createCatalogDatabase('remix_floating_poster');
        $id = 'frosted-glass-floating-product';
        $card = array_column(Templates::rows(1, true), null, 'id')[$id];
        self::assertSame(['image','3:4',true,true,'',[]], [
            $card['kind'], $card['ratio'], $card['single_product_reference'],
            $card['allow_supplemental_references'], $card['story'], $card['variables'],
        ]);
        self::assertNotSame($card['preview_url'], $card['reference_url']);
        $default = Templates::defaults()[$id];
        $source = $default['source']['prompt'];
        self::assertSame('8739a126dfe0537ee76042c85691567c9c75507727295ca81ffd27899834b092', hash('sha256', $source));
        self::assertFalse($card['allow_prompt_enhancement']);
        $brief = $card['brief'];
        $input = ['id'=>$id, 'version'=>$card['version'], 'asset_ids'=>['template'], 'asset_roles'=>['product'],
            'values'=>[], 'brief_parts'=>json_encode([$brief]), 'brief_text'=>$brief];
        $params = Templates::generation(1, 'image', ['case_remix'=>$input, 'reference_images'=>['sample']], true, $display, 1);
        self::assertSame([$card['reference_url']], $params['reference_images']);
        self::assertSame($brief, $display);
        self::assertSame($source, $params['prompt']);
        $input['brief_text'] = '保温杯侧面标有“500 ml”';
        $input['brief_parts'] = json_encode([$input['brief_text']]);
        $input['enhance_brief'] = true;
        $edited = Templates::generation(1, 'image', ['case_remix'=>$input,'reference_images'=>['sample']], true, $display, 1);
        $original = json_decode($source, true, 512, JSON_THROW_ON_ERROR);
        $expected = $original;
        $expected['input']['product_identification_notes'] = $input['brief_text'];
        self::assertSame($expected, json_decode($edited['prompt'], true, 512, JSON_THROW_ON_ERROR));
        self::assertSame($input['brief_text'], $display);
        $ids = ['upload:result:11','upload:result:12'];
        $roles = ['product','extra'];
        $input['asset_ids'] = $ids;
        $input['asset_roles'] = $roles;
        $photos = ['uploads/bottle.png','uploads/cap.png'];
        $params = Templates::generation(1, 'image', ['case_remix'=>$input, 'reference_images'=>$photos], false, $display);
        self::assertSame($photos, $params['reference_images']);
        $expected['input']['product_detail_references'] = 'The first image identifies the product. Additional images show details of the same product.';
        self::assertSame($expected, json_decode($params['prompt'], true, 512, JSON_THROW_ON_ERROR));
        $tenantStory = '本站定制的摄影分镜';
        Templates::save(1, array_replace($default, ['story'=>$tenantStory]));
        $local = Templates::find(1, $id, Templates::defaults());
        self::assertSame($tenantStory, $local['story']);
        self::assertArrayNotHasKey('allow_prompt_enhancement', $local);
        self::assertStringNotContainsString('电脑', $params['prompt']);
        self::assertSame([[],[]], CaseRemixReferenceRecipe::visionPlan($card, $ids, $roles, false));
        self::assertSame([[],$roles], CaseRemixReferenceRecipe::visionPlan($card, $ids, $roles, true));
        $this->expectException(InvalidArgumentException::class);
        CaseRemixReferenceRecipe::referenceRoles([$ids[1]], ['extra'], $card);
    }

    public function testHandheldPosterKeepsTheOriginalAndReplacesEachRoleIndependently(): void
    {
        $this->createCatalogDatabase('remix_handheld_poster');
        $id = 'handheld-eye-fashion-poster';
        $row = array_column(Templates::rows(1, true), null, 'id')[$id];
        self::assertSame(['top_brand','bottom_title','bottom_tagline'], array_column($row['variables'], 'key'));
        self::assertCount(3, array_unique([$row['reference_url'],$row['model_reference_url'],$row['preview_url']]));
        $defaults = array_column($row['variables'], 'default', 'key');
        $request = function (array $ids, array $edits = [], bool $submit = false) use ($id, $row, $defaults) {
            $values = array_replace($defaults, $edits);
            $parts = preg_split('/(\{\{[a-z_]+\}\})/', $row['brief'], -1, PREG_SPLIT_DELIM_CAPTURE);
            foreach ($parts as &$part) {
                if (!str_starts_with($part, '{{')) continue;
                $key = substr($part, 2, -2);
                $part = array_key_exists($key, $edits) ? $edits[$key] : ['field'=>$key];
            }
            unset($part);
            $brief = implode('', array_map(static fn($p) => is_array($p) ? $values[$p['field']] : $p, $parts));
            return Templates::generation(1, 'image', ['ratio'=>'3:4', 'reference_images'=>['phone.png','person.png'], 'case_remix'=>[
                'id'=>$id, 'version'=>$row['version'], 'asset_ids'=>$ids, 'asset_roles'=>['product','model'], 'brief_parts'=>json_encode($parts),
                'values'=>$values, 'brief_text'=>$brief,
            ]], $submit, $display, 1);
        };
        $stock = $request(['template','template:model'], [], true);
        $source = Templates::defaults()[$id]['source']['prompt'];
        $source = str_replace(', portrait orientation 3:4', '', $source);
        self::assertSame($source, $stock['prompt']);
        self::assertSame([$row['reference_url'],$row['model_reference_url']], $stock['reference_images']);
        $face = $request(['template','upload:result:11'])['prompt'];
        self::assertStringContainsString('their left eye', $face);
        self::assertStringContainsString('person in reference image 2', $face);
        self::assertStringContainsString('Hasselblad quad-camera', $face);
        $product = $request(['upload:result:12','template:model'])['prompt'];
        self::assertStringContainsString('a young woman', $product);
        foreach (['OPPO','Find X9','Hasselblad','Moonlight','phone back','Shoot Sharper.'] as $old) self::assertStringNotContainsString($old, $product);
        $copy = ['top_brand'=>'WAVE','bottom_title'=>'风起','bottom_tagline'=>'带上音乐。'];
        $p = $request(['upload:result:12','upload:result:11'], $copy)['prompt'];
        self::assertStringContainsString('WAVE logo in clean white badge', $p);
        self::assertStringContainsString("bottom reads '风起 — 带上音乐。'", $p);
        self::assertStringContainsString('their left eye', $p);
        self::assertStringContainsString('deep teal oversized hoodie', $p);
        self::assertSame(str_replace("Find X9 Ultra — See Further. Shoot Sharper.", '风起 — 带上音乐。', $source),
            $request(['template','template:model'], array_slice($copy, 1))['prompt']);
        $blank = $request(['upload:result:12','template:model'], array_fill_keys(array_keys($copy), ''))['prompt'];
        self::assertStringContainsString('leave the bottom free of text', $blank);
        self::assertStringNotContainsString('top_brand', $blank);
        $this->expectException(InvalidArgumentException::class);
        $request(['template:model','template']);
    }

    public function testBridalPortraitExposesOnlyTheFaceAndPreservesTheEditingMaster(): void
    {
        $this->createCatalogDatabase('paper_bridal_portrait');
        $id = 'paper-bridal-portrait';
        $master = Templates::defaults()[$id];
        $row = array_column(Templates::rows(1, false), null, 'id')[$id];
        $row['use_builtin_preview'] = 0;
        Templates::save(1, $row);
        $public = array_column(Templates::rows(1, true), null, 'id')[$id];
        self::assertSame('single_character', $public['reference_profile']);
        self::assertSame([], $public['variables']);
        self::assertSame('', $public['story']);
        self::assertSame('', $public['preview_url']);
        self::assertTrue($public['has_builtin_edit_source']);
        self::assertSame('gpt-image-2-pro', $public['preferred_model_code']);
        self::assertTrue($public['allow_supplemental_references']);
        self::assertStringEndsWith('-preview-87973310e5005afd.png', $master['shared_media']['preview']['uri']);
        self::assertNotSame($master['shared_media']['mask']['uri'], $master['shared_media']['preview']['uri']);
        self::assertStringContainsString('相貌以第二张人物参考照为准', $row['story']);
        self::assertSame('a4092470100fe17189c04708820ccd029667c445016943855b523442f11abfc1', hash('sha256', $row['story']));
        self::assertStringNotContainsString('蒙版', $row['story']);
        $oldInstruction = '局部编辑指令：第一张图是固定原作，第二张图提供人物相貌，后续图片只补充同一人的面部细节。仅在蒙版内替换脸型与五官，使眉眼、鼻唇及面部辨识特征与人物参考照相符。沿用原作的头部角度、视线、神态、妆面和脸部受光，让下颌边缘与原颈部自然衔接。蒙版外沿用原图像素，包括盘发、凤冠和垂珠、嫁衣与刺绣、姿态、手脚、铅笔线稿和原有手写字、纸张、画板、桌面物件及投影。';
        $row['story'] = $oldInstruction."\n\n我的自定义分镜";
        $row['version'] = $public['version'];
        $row['ratio'] = '9:16';
        Templates::save(1, $row);
        $upgraded = Templates::find(1, $id, Templates::defaults());
        self::assertSame('我的自定义分镜', $upgraded['story']);
        self::assertSame('9:16', Templates::find(1, $id, Templates::defaults())['ratio']);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testMorningCommuteUsesTheFixedPhotoAndOnlyOneEditableProduct(): void
    {
        $this->createCatalogDatabase('morning_commute');
        $model = new class {
            public static string $code = 'gpt-image-2-fast';

            public static function resolveSelection(int $tenant, array $params): array
            {
                return ['channel'=>['model_code'=>self::$code, 'max_reference_images'=>2]];
            }
        };
        class_alias(get_class($model), \app\common\service\app\aigc_image\AigcImageChannelService::class);
        $id = 'morning-commute-product-photo';
        $row = array_column(Templates::rows(1, false), null, 'id')[$id];
        $baseImage = $row['preview_url'];
        self::assertTrue($row['has_builtin_edit_source']);
        self::assertFalse($row['allow_supplemental_references'] ?? false);
        self::assertSame([], $row['variables']);

        $row['use_builtin_preview'] = 0;
        Templates::save(1, $row);
        $card = array_column(Templates::rows(1, true), null, 'id')[$id];
        self::assertSame('', $card['preview_url']);
        $input = ['id'=>$id, 'version'=>$card['version'], 'values'=>[], 'brief_text'=>$card['brief'],
            'brief_parts'=>json_encode([$card['brief']]), 'asset_ids'=>['template'], 'asset_roles'=>['product']];
        $default = Templates::generation(1, 'image', ['case_remix'=>$input, 'reference_images'=>['client-stock']], true, $display, 1);
        self::assertSame([$baseImage, $card['reference_url']], $default['reference_images']);

        $input['asset_ids'] = ['upload:result:28'];
        $request = ['case_remix'=>$input, 'reference_images'=>['uploads/new-item.png'], 'ratio'=>'4:5'];
        $replacement = Templates::generation(1, 'image', $request);
        self::assertSame([$baseImage, 'uploads/new-item.png'], $replacement['reference_images']);
        self::assertSame('4:5', $replacement['ratio']);
        self::assertSame($default['prompt'], $replacement['prompt']);
        foreach (['reference image 1 as the fixed photograph', 'reference image 2', 'right hand', 'left hand holding the beige tote strap', 'original printed mark'] as $instruction) {
            self::assertStringContainsString(strtolower($instruction), strtolower($replacement['prompt']));
        }
        self::assertStringNotContainsString('water cup', $replacement['prompt']);

        $model::$code = 'ideogram-character';
        $this->expectExceptionMessage('当前模型无法同时接收原图和商品参考图');
        Templates::generation(1, 'image', $request);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testSteamArchiveBindsTheFixedLayoutThePortraitAndTheFiveCopyFields(): void
    {
        $this->createCatalogDatabase('steam_archive');
        $model = new class {
            public static string $code = 'gpt-image-2-fast';

            public static function resolveSelection(int $tenant, array $params): array
            {
                return ['channel'=>['model_code'=>self::$code, 'max_reference_images'=>2]];
            }
        };
        class_alias(get_class($model), \app\common\service\app\aigc_image\AigcImageChannelService::class);
        $id = 'steam-window-private-archive';
        $definition = Templates::defaults()[$id];
        $asset = $definition['shared_media']['edit_source'];
        $base = $asset['storage_domain'].'/'.$asset['uri'];
        $admin = array_column(Templates::rows(1, false), null, 'id')[$id];
        self::assertSame($admin['preview_url'], $base);
        Templates::save(1, array_replace($admin, ['use_builtin_preview'=>0]));
        $row = array_column(Templates::rows(1, true), null, 'id')[$id];
        self::assertTrue($row['has_builtin_edit_source']);
        self::assertFalse($row['allow_supplemental_references'] ?? false);
        self::assertSame('', $row['preview_url']);
        $defaults = array_column($row['variables'], 'default', 'key');
        self::assertSame(['cover_title','cover_subtitle','file_no','archive_date','archive_notes'], array_keys($defaults));

        $input = ['id'=>$id, 'version'=>$row['version'], 'values'=>$defaults, 'brief_text'=>'客户端自由改写无效',
            'brief_parts'=>'["客户端自由改写无效"]', 'asset_ids'=>['template:character'], 'asset_roles'=>['character']];
        $stock = Templates::generation(1, 'image', ['case_remix'=>$input, 'reference_images'=>['stock']], true, $display, 1);
        self::assertSame([$base, $row['reference_url']], $stock['reference_images']);
        self::assertSame('4:5', $stock['ratio']);
        self::assertStringNotContainsString($input['brief_text'], $stock['prompt']);

        $input['asset_ids'] = ['upload:result:23'];
        $input['values'] = ['cover_title'=>'静雾 / 残光','cover_subtitle'=>'STUDIO RECORD','file_no'=>'W-11','archive_date'=>'2026.12.06','archive_notes'=>'STUDIO / SERIES B'];
        $request = ['case_remix'=>$input, 'reference_images'=>['uploads/portrait.png']];
        $edited = Templates::generation(1, 'image', $request);
        self::assertSame([$base, 'uploads/portrait.png'], $edited['reference_images']);
        foreach ($input['values'] as $word) self::assertStringContainsString($word, $edited['prompt']);
        foreach (['侧身','少量上背','衣料完整遮盖胸口和躯干','上窄下宽','由发际延伸到下颌',
            '单眼','鼻梁','部分唇线','下颌边缘','另一只眼和远侧脸庞的雾面遮挡','雾面区域并与窄窗分开'] as $word) {
            self::assertStringContainsString($word, $edited['prompt']);
        }
        self::assertStringNotContainsString('27A-9X', $edited['prompt']);

        $model::$code = 'ideogram-character';
        $this->expectExceptionMessage('当前模型无法同时接收原图和人物参考图');
        Templates::generation(1, 'image', $request);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testJewelryPosterUsesTheSelectedPieceAndUpdatesUntouchedWatchCopy(): void
    {
        $this->createCatalogDatabase('jewelry_poster');
        $model = new class {
            public static function resolveSelection(int $tenant, array $params): array
            {
                return ['channel'=>['model_code'=>'gpt-image-2-fast', 'max_reference_images'=>2]];
            }
        };
        class_alias(get_class($model), \app\common\service\app\aigc_image\AigcImageChannelService::class);
        $id = 'black-satin-jewelry-editorial';
        $admin = array_column(Templates::rows(1, false), null, 'id')[$id];
        Templates::save(1, $admin);
        $card = array_column(Templates::rows(1, true), null, 'id')[$id];
        self::assertTrue($card['single_product_reference']);
        self::assertFalse($card['allow_supplemental_references'] ?? false);
        self::assertTrue($card['has_builtin_edit_source']);
        self::assertNotSame($card['preview_url'], $card['reference_url']);
        $defaults = array_column($card['variables'], 'default', 'key');
        $compile = static function (array $edits, bool $replace) use ($card, $defaults): array {
            $values = $edits + $defaults;
            $parts = preg_split('/(\{\{\w+\}\})/', $card['brief'], -1, PREG_SPLIT_DELIM_CAPTURE);
            $brief = '';
            foreach ($parts as &$part) {
                $key = substr($part, 2, -2);
                if (!str_starts_with($part, '{{') || !isset($values[$key])) {
                    $brief .= $part;
                    continue;
                }
                $brief .= $values[$key];
                $part = isset($edits[$key]) ? $values[$key] : ['field'=>$key];
            }
            unset($part);
            $input = ['id'=>$card['id'], 'version'=>$card['version'], 'values'=>$values, 'brief_text'=>$brief,
                'brief_parts'=>json_encode($parts), 'asset_ids'=>[$replace ? 'upload:result:28' : 'template'], 'asset_roles'=>['product']];
            return Templates::generation(1, 'image', ['case_remix'=>$input, 'reference_images'=>[$replace ? 'uploads/ring.png' : 'stock']]);
        };

        $stock = $compile([], false);
        self::assertSame([$card['preview_url'], $card['reference_url']], $stock['reference_images']);
        self::assertSame('4:5', $stock['ratio']);
        foreach (['CÔTE D’AZUR', 'FRENCH RIVIERA', 'LADIES QUARTZ COLLECTION'] as $text) {
            self::assertStringContainsString($text, $stock['prompt']);
        }
        $new = $compile([], true);
        self::assertSame([$card['preview_url'], 'uploads/ring.png'], $new['reference_images']);
        foreach (['CÔTE D’AZUR', 'FRENCH RIVIERA', 'LADIES QUARTZ COLLECTION', '{{'] as $text) {
            self::assertStringNotContainsString($text, $new['prompt']);
        }
        foreach (['Brand wordmark: "AUTO"', 'Small brand line: "OMIT"', 'Collection title: "FINE JEWELRY"',
            'single natural wearing position', 'every other part of the model and her clothing unadorned', 'no substitute ornament'] as $text) {
            self::assertStringContainsString($text, $new['prompt']);
        }
        $edited = $compile(['jewelry_type'=>'Ring', 'brand_wordmark'=>'NOCTURNE', 'brand_line'=>'STUDIO 04',
            'campaign_title'=>'AFTER DARK'], true);
        foreach (['Jewelry type selection: "Ring"', 'Brand wordmark: "NOCTURNE"', 'Small brand line: "STUDIO 04"',
            'Collection title: "AFTER DARK"'] as $text) {
            self::assertStringContainsString($text, $edited['prompt']);
        }
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testStaircasePortraitKeepsItsPoseAndCompilesBothWardrobeRules(): void
    {
        $this->createCatalogDatabase('staircase_portrait');
        $model = new class {
            public static function resolveSelection(int $tenant, array $params): array
            {
                return ['channel'=>['model_code'=>'gpt-image-2-fast', 'max_reference_images'=>2]];
            }
        };
        class_alias(get_class($model), \app\common\service\app\aigc_image\AigcImageChannelService::class);
        $id = 'staircase-blossom-street-portrait';
        $admin = array_column(Templates::rows(1, false), null, 'id')[$id];
        $base = $admin['preview_url'];
        Templates::save(1, array_replace($admin, ['use_builtin_preview'=>0]));
        $card = array_column(Templates::rows(1, true), null, 'id')[$id];
        self::assertTrue($card['has_builtin_edit_source']);
        self::assertFalse($card['allow_supplemental_references'] ?? false);
        self::assertSame('', $card['preview_url']);
        $values = array_column($card['variables'], 'default', 'key');
        self::assertSame(['headshot_outfit','street_light','corner_signature'], array_keys($values));
        $compile = static function (array $values, string $asset, string $url) use ($card): array {
            $brief = strtr($card['brief'], array_combine(
                array_map(static fn(string $key): string => '{{'.$key.'}}', array_keys($values)),
                array_values($values)
            ));
            $input = ['id'=>$card['id'], 'version'=>$card['version'], 'values'=>$values, 'brief_text'=>$brief,
                'brief_parts'=>json_encode([$brief]), 'asset_ids'=>[$asset], 'asset_roles'=>['character']];
            return Templates::generation(1, 'image', ['reference_images'=>[$url], 'case_remix'=>$input]);
        };
        $stock = $compile($values, 'template:character', 'stock');
        self::assertSame([$base,$card['reference_url']], $stock['reference_images']);
        self::assertSame('9:16', $stock['ratio']);
        self::assertStringContainsString('a pale blue long-sleeved blouse', $stock['prompt']);
        self::assertStringContainsString('Bottom-right signature: “OMIT”', $stock['prompt']);

        $edits = ['headshot_outfit'=>'a rust-red knit and a plum tote', 'street_light'=>'bright morning sunlight', 'corner_signature'=>'FIELD NOTES'];
        foreach (['uploads/head.png','uploads/full.png'] as $path) {
            $edited = $compile($edits, 'upload:result:25', $path);
            self::assertSame([$base,$path], $edited['reference_images']);
            foreach ($edits + [
                'source'=>'Reference image 2 is the sole source',
                'head'=>'head-only portrait',
                'body'=>'whole person or a clearly visible outfit',
                'priority'=>'headshot wardrobe is conditional and is skipped',
                'pose'=>'One hand steadies the lower section of a shoulder strap',
                'frame'=>'diagonal dark iron railing',
            ] as $text) self::assertStringContainsString($text, $edited['prompt']);
            self::assertStringNotContainsString('a pale blue long-sleeved blouse', $edited['prompt']);
            self::assertStringNotContainsString('{{', $edited['prompt']);
        }
    }

    public function testSpatialPosterBindsTheSelectedPortraitAndExactHeadline(): void
    {
        $this->createCatalogDatabase('spatial_poster');
        $id = 'spatial-editorial-portrait';
        $row = array_column(Templates::rows(1, false), null, 'id')[$id];
        Templates::save(1, $row);
        $public = array_column(Templates::rows(1, true), null, 'id')[$id];
        self::assertSame('single_character', $public['reference_profile']);
        self::assertSame(['poster_title'], array_column($public['variables'], 'key'));
        self::assertTrue($public['allow_supplemental_references']);
        self::assertSame('', $public['story']);
        self::assertNotSame($public['preview_url'], $public['reference_url']);
        self::assertSame('d0a1fabff9aa8b073e4b927147192578cf5f666748615ca3e32583d74e26e9e0', hash('sha256', Templates::defaults()[$id]['source']['prompt']));
        foreach (['ZORA', '夜行 No. 7', '夜行 9:16', ''] as $title) {
            $brief = str_replace('{{poster_title}}', $title, $public['brief']);
            $input = ['id'=>$id, 'version'=>$public['version'], 'values'=>['poster_title'=>$title],
                'brief_text'=>$brief, 'brief_parts'=>json_encode([$brief]), 'asset_ids'=>['template:character'], 'asset_roles'=>['character']];
            $out = Templates::generation(1, 'image', ['case_remix'=>$input, 'reference_images'=>['stock']], true, $display, 1);
            self::assertSame($brief, $display);
            self::assertSame('9:16', $out['ratio']);
            self::assertSame([$public['reference_url']], $out['reference_images']);
            self::assertSame(str_replace('{{poster_title}}', $title, $row['story']), $out['prompt']);
            self::assertStringContainsString("Collection Title: ".$title."\nVolume: Vol. 03", $out['prompt']);
            self::assertStringContainsString('the person in the first reference image', $out['prompt']);
            $input['asset_ids'] = ['upload:result:1','upload:result:2'];
            $input['asset_roles'] = ['character','extra'];
            $images = ['portrait.png','other-angle.png'];
            $swapped = Templates::generation(1, 'image', ['case_remix'=>$input, 'reference_images'=>$images]);
            self::assertSame($images, $swapped['reference_images']);
            self::assertSame($out['prompt'], $swapped['prompt']);
        }
        $resized = Templates::generation(1, 'image', ['case_remix'=>$input, 'reference_images'=>$images, 'ratio'=>'4:5']);
        self::assertSame('4:5', $resized['ratio']);
        self::assertSame($out['prompt'], $resized['prompt']);
    }

    public function testOutfitPosterBindsModelOutfitAndEditableCopyIndependently(): void
    {
        $this->createCatalogDatabase('outfit_poster');
        $id = 'wide-leg-trousers-poster';
        $row = array_column(Templates::rows(1, false), null, 'id')[$id];
        Templates::save(1, $row);
        $card = array_column(Templates::rows(1, true), null, 'id')[$id];
        $defaults = array_column($card['variables'], 'default', 'key');
        self::assertSame(['poster_title', 'poster_tagline', 'detail_title', 'detail_copy'], array_keys($defaults));
        self::assertSame('outfit_poster', $card['reference_profile']);
        self::assertNotSame($card['reference_url'], $card['model_reference_url']);
        self::assertNotSame($card['preview_url'], $card['reference_url']);
        $generate = static function (array $values, array $ids, array $refs, bool $submit = false) use ($id, $card, $defaults): array {
            $parts = preg_split('/(\{\{\w+\}\})/', $card['brief'], -1, PREG_SPLIT_DELIM_CAPTURE);
            $brief = '';
            foreach ($parts as &$part) {
                if (preg_match('/^\{\{(\w+)\}\}$/', $part, $match)) {
                    $key = $match[1];
                    $part = $values[$key] === $defaults[$key] ? ['field'=>$key] : $values[$key];
                    $brief .= $values[$key];
                } else {
                    $brief .= $part;
                }
            }
            unset($part);
            return Templates::generation(1, 'image', ['reference_images'=>$refs, 'case_remix'=>[
                'id'=>$id, 'version'=>$card['version'], 'values'=>$values, 'brief_text'=>$brief, 'brief_parts'=>json_encode($parts),
                'asset_ids'=>$ids, 'asset_roles'=>array_slice(['product','model'], 0, count($ids)),
            ]], $submit, $display, 1);
        };

        $stock = $generate($defaults, ['template', 'template:model'], ['stock-outfit', 'stock-model'], true);
        self::assertSame([$card['reference_url'], $card['model_reference_url']], $stock['reference_images']);
        self::assertSame('3:4', $stock['ratio']);
        foreach ($defaults as $text) self::assertStringContainsString($text, $stock['prompt']);

        $model = $generate($defaults, ['template','upload:result:11'], ['stock-outfit', 'uploads/model.jpg']);
        self::assertSame([$card['reference_url'], 'uploads/model.jpg'], $model['reference_images']);
        self::assertSame($stock['prompt'], $model['prompt']);
        $outfit = $generate($defaults, ['upload:result:12','template:model'], ['uploads/coat.jpg','stock-model']);
        self::assertSame(['uploads/coat.jpg', $card['model_reference_url']], $outfit['reference_images']);
        foreach (['STYLE EDIT', 'GARMENT DETAILS', 'same garment worn in the main image'] as $text) self::assertStringContainsString($text, $outfit['prompt']);
        foreach (['TROUSERS', 'HIGH WAIST', 'warm-brown', 'XS, S, M and L'] as $text) self::assertStringNotContainsString($text, $outfit['prompt']);

        $values = ['poster_title'=>'城市叠穿 No. 7', 'poster_tagline'=>'随性出门 · 从容入场', 'detail_title'=>'翻领细节', 'detail_copy'=>'利落剪裁，哑光面料'];
        $changed = $generate($values, ['upload:result:12','upload:result:11'], ['uploads/coat.jpg','uploads/model.jpg']);
        self::assertSame(['uploads/coat.jpg','uploads/model.jpg'], $changed['reference_images']);
        foreach ($values as $text) self::assertStringContainsString($text, $changed['prompt']);
        foreach ($defaults as $text) self::assertStringNotContainsString($text, $changed['prompt']);
        self::assertStringContainsString('person in reference image 2', $changed['prompt']);
        self::assertStringContainsString('Reference image 1 determines the featured garment', $changed['prompt']);
        self::assertStringNotContainsString('{{', $changed['prompt']);

        $this->expectExceptionMessage('请依次选择商品图和人物图');
        $generate($defaults, ['template'], ['stock-outfit']);
    }

    public function testSummerHandheldPosterSeparatesTheProductModelAndCopy(): void
    {
        $this->createCatalogDatabase('summer_handheld');
        $id = 'low-angle-summer-product-poster';
        $admin = array_column(Templates::rows(1, false), null, 'id')[$id];
        Templates::save(1, $admin);
        $card = array_column(Templates::rows(1, true), null, 'id')[$id];
        self::assertSame('direct_product_model', $card['reference_profile']);
        self::assertCount(3, array_unique([$card['reference_url'], $card['model_reference_url'], $card['preview_url']]));
        $defaults = array_column($card['variables'], 'default', 'key');
        $compile = static function (array $values, array $ids, array $refs, bool $submit = false) use ($card): array {
            $brief = strtr($card['brief'], [
                '{{corner_title}}'=>$values['corner_title'],
                '{{background_palette}}'=>$values['background_palette'],
                '{{wardrobe}}'=>$values['wardrobe'],
            ]);
            $input = ['id'=>$card['id'], 'version'=>$card['version'], 'values'=>$values,
                'brief_text'=>$brief, 'brief_parts'=>json_encode([$brief]), 'asset_ids'=>$ids, 'asset_roles'=>['product','model']];
            return Templates::generation(1, 'image', ['reference_images'=>$refs, 'case_remix'=>$input], $submit, $display, 1);
        };

        $stock = $compile($defaults, ['template','template:model'], ['stock-product','stock-model'], true);
        self::assertSame([$card['reference_url'], $card['model_reference_url']], $stock['reference_images']);
        self::assertSame('9:16', $stock['ratio']);
        $onlyProduct = $compile($defaults, ['upload:result:1','template:model'], ['uploads/speaker.png','stock-model']);
        self::assertSame(['uploads/speaker.png',$card['model_reference_url']], $onlyProduct['reference_images']);
        $onlyModel = $compile($defaults, ['template','upload:result:2'], ['stock-product','uploads/portrait.png']);
        self::assertSame([$card['reference_url'],'uploads/portrait.png'], $onlyModel['reference_images']);
        self::assertSame($stock['prompt'], $onlyProduct['prompt']);
        self::assertSame($stock['prompt'], $onlyModel['prompt']);

        $edits = ['corner_title'=>'DAYBREAK', 'background_palette'=>'lavender to warm peach',
            'wardrobe'=>'a moss-green short-sleeved T-shirt and charcoal trousers'];
        $both = $compile($edits, ['upload:result:1','upload:result:2'], ['uploads/speaker.png','uploads/portrait.png']);
        self::assertSame(['uploads/speaker.png','uploads/portrait.png'], $both['reference_images']);
        foreach ($edits + ['product-role'=>'Reference image 1 is the only product reference',
            'model-role'=>'Reference image 2 is the only model reference', 'corner'=>'small, clean white sans-serif type in the upper right'] as $text) {
            self::assertStringContainsString($text, $both['prompt']);
        }
        foreach (array_merge($defaults, ['watermelon','330mL','NO ADDED SUGAR','long, vibrant red hair','{{']) as $text) {
            self::assertStringNotContainsString($text, $both['prompt']);
        }
    }

    public function testBakeryPosterAdaptsFoodCopyAndRetainsUserEdits(): void
    {
        $this->createCatalogDatabase('japanese_bakery');
        $id = 'japanese-bakery-miniature-poster';
        $admin = array_column(Templates::rows(1, false), null, 'id')[$id];
        Templates::save(1, $admin);
        $card = array_column(Templates::rows(1, true), null, 'id')[$id];
        self::assertSame('product_photo', $card['reference_profile']);
        self::assertTrue($card['allow_supplemental_references']);
        self::assertNotSame($card['reference_url'], $card['preview_url']);
        $defaults = array_column($card['variables'], 'default', 'key');
        $compile = static function (array $edits, array $ids, array $refs, bool $submit = false) use ($defaults, $card): array {
            $values = $edits + $defaults;
            $parts = preg_split('/(\{\{\w+\}\})/', $card['brief'], -1, PREG_SPLIT_DELIM_CAPTURE);
            $brief = '';
            foreach ($parts as &$part) {
                if (preg_match('/^\{\{(\w+)\}\}$/', $part, $match)) {
                    $key = $match[1];
                    $brief .= $values[$key];
                    $part = array_key_exists($key, $edits) ? $values[$key] : ['field'=>$key];
                } else {
                    $brief .= $part;
                }
            }
            unset($part);
            $input = ['id'=>$card['id'], 'version'=>$card['version'], 'values'=>$values,
                'brief_text'=>$brief, 'brief_parts'=>json_encode($parts), 'asset_ids'=>$ids,
                'asset_roles'=>array_slice(['product','extra'], 0, count($ids))];
            return Templates::generation(1, 'image', ['reference_images'=>$refs, 'case_remix'=>$input], $submit, $display, 1);
        };
        $stock = $compile([], ['template'], ['stock'], true);
        self::assertSame('9:16', $stock['ratio']);
        self::assertSame([$card['reference_url']], $stock['reference_images']);
        foreach ($defaults as $value) self::assertStringContainsString($value, $stock['prompt']);

        $replacement = $compile([], ['upload:result:4'], ['uploads/cookies.png']);
        self::assertSame(['uploads/cookies.png'], $replacement['reference_images']);
        foreach ($card['product_replacement_fallbacks'] as $key=>$value) {
            self::assertStringNotContainsString($defaults[$key], $replacement['prompt']);
        }
        self::assertStringContainsString('Food selection: “AUTO”', $replacement['prompt']);
        self::assertStringContainsString($defaults['concept'], $replacement['prompt']);

        $edits = ['food_name'=>'chocolate chip cookies', 'brand_name'=>'COOKIE STUDIO',
            'concept'=>'Two cookies floating above a couple of tiny hikers.', 'headline'=>'曲奇漫游 / COOKIE DAYS',
            'tagline'=>'A LITTLE CRUNCH.', 'details'=>'CHOCOLATE CHIP COOKIES',
            'palette'=>'pale blue paper and navy ink', 'year_line'=>'2026'];
        $edited = $compile($edits, ['upload:result:4','upload:result:5'], ['uploads/cookies.png','uploads/detail.png']);
        self::assertSame(['uploads/cookies.png','uploads/detail.png'], $edited['reference_images']);
        foreach ($edits as $value) self::assertStringContainsString($value, $edited['prompt']);
        self::assertStringContainsString('The first food reference sets the hero product', $edited['prompt']);
        self::assertStringContainsString('two-dimensional pen-and-ink figures', $edited['prompt']);
        self::assertStringContainsString('All copy fields support any language and mixed scripts', $edited['prompt']);
        self::assertStringNotContainsString('{{', $edited['prompt']);
    }

    public function testTornPaperDrinkPosterUsesCurrentProductAndCopy(): void
    {
        $this->createCatalogDatabase('kiwi_torn_paper');
        $id = 'kiwi-torn-paper-drink-poster';
        $admin = array_column(Templates::rows(1, false), null, 'id')[$id];
        Templates::save(1, $admin);
        $card = array_column(Templates::rows(1, true), null, 'id')[$id];
        self::assertSame(['3:4','1k','product_photo'], [$card['ratio'],$card['quality'],$card['reference_profile']]);
        self::assertTrue($card['allow_supplemental_references']);
        self::assertNotSame($card['reference_url'], $card['preview_url']);
        $defaults = array_column($card['variables'], 'default', 'key');
        $compile = static function (array $edits, string $asset, string $url, bool $submit = false) use ($defaults, $card): array {
            $values = $edits + $defaults;
            $parts = preg_split('/(\{\{\w+\}\})/', $card['brief'], -1, PREG_SPLIT_DELIM_CAPTURE);
            $brief = '';
            foreach ($parts as &$part) {
                if (preg_match('/^\{\{(\w+)\}\}$/', $part, $match)) {
                    $key = $match[1];
                    $brief .= $values[$key];
                    $part = array_key_exists($key, $edits) ? $values[$key] : ['field'=>$key];
                } else {
                    $brief .= $part;
                }
            }
            unset($part);
            $input = ['id'=>$card['id'], 'version'=>$card['version'], 'values'=>$values, 'brief_text'=>$brief,
                'brief_parts'=>json_encode($parts), 'asset_ids'=>[$asset], 'asset_roles'=>['product']];
            return Templates::generation(1, 'image', ['reference_images'=>[$url], 'case_remix'=>$input], $submit, $display, 1);
        };
        $stock = $compile([], 'template', 'stock', true);
        self::assertSame([$card['reference_url']], $stock['reference_images']);
        foreach ($defaults as $value) self::assertStringContainsString($value, $stock['prompt']);

        $replacement = $compile([], 'upload:result:31', 'uploads/drink.png');
        self::assertSame(['uploads/drink.png'], $replacement['reference_images']);
        foreach (array_keys($card['product_replacement_fallbacks']) as $key) {
            self::assertStringNotContainsString($defaults[$key], $replacement['prompt']);
        }
        self::assertStringContainsString('横贯两侧的宽撕纸开口', $replacement['prompt']);
        self::assertStringContainsString('本次卖点为“OMIT”', $replacement['prompt']);

        $edits = ['product_name'=>'西瓜汁', 'reveal_contents'=>'新鲜西瓜切片', 'paper_palette'=>'珊瑚红纸底、米白字',
            'headline'=>'夏日上新', 'cta'=>'现在 / 选购', 'side_copy'=>'AUTO', 'selling_points'=>'清甜西瓜汁'];
        $edited = $compile($edits, 'upload:result:31', 'uploads/drink.png');
        foreach ($edits as $value) self::assertStringContainsString($value, $edited['prompt']);
        self::assertStringContainsString('仅在右下文字为 AUTO 时，使用当前卖点作为右下文案', $edited['prompt']);
        self::assertStringNotContainsString('{{', $edited['prompt']);
    }

    public function testKraftPosterReplacesTheReferencesAndPaperCopyIndependently(): void
    {
        $this->createCatalogDatabase('kraft_package_poster');
        $id = 'kraft-package-inside-poster';
        $row = array_column(Templates::rows(1, false), null, 'id')[$id];
        Templates::save(1, $row);
        $card = array_column(Templates::rows(1, true), null, 'id')[$id];
        $defaults = array_column($card['variables'], 'default', 'key');
        self::assertSame(['top_headline', 'bottom_headline', 'side_labels', 'scene'], array_keys($defaults));
        self::assertSame('direct_product_model', $card['reference_profile']);
        self::assertFalse($card['allow_prompt_enhancement']);
        self::assertCount(3, array_unique([$card['reference_url'], $card['model_reference_url'], $card['preview_url']]));

        $build = static function (array $values, array $ids, array $refs, bool $submit = false) use ($id, $card, $defaults): array {
            $parts = preg_split('/(\{\{\w+\}\})/', $card['brief'], -1, PREG_SPLIT_DELIM_CAPTURE);
            $brief = '';
            foreach ($parts as &$part) {
                if (preg_match('/^\{\{(\w+)\}\}$/', $part, $match)) {
                    $key = $match[1];
                    $part = $values[$key] === $defaults[$key] ? ['field'=>$key] : $values[$key];
                    $brief .= $values[$key];
                } else {
                    $brief .= $part;
                }
            }
            unset($part);
            return Templates::generation(1, 'image', ['reference_images'=>$refs, 'case_remix'=>[
                'id'=>$id, 'version'=>$card['version'], 'values'=>$values, 'brief_text'=>$brief, 'brief_parts'=>json_encode($parts),
                'asset_ids'=>$ids, 'asset_roles'=>['product','model'],
            ]], $submit, $display, 1);
        };
        $stock = $build($defaults, ['template','template:model'], ['product','model'], true);
        self::assertSame([$card['reference_url'], $card['model_reference_url']], $stock['reference_images']);
        self::assertSame('9:16', $stock['ratio']);
        self::assertStringContainsString('“DEEP” on the upper', $stock['prompt']);
        self::assertStringContainsString('“CUT” on the lower', $stock['prompt']);
        self::assertStringContainsString('SIDE A / LISTEN CLOSE / 01', $stock['prompt']);

        $portrait = $build($defaults, ['template','upload:result:21'], ['product','uploads/person.png']);
        self::assertSame([$card['reference_url'], 'uploads/person.png'], $portrait['reference_images']);
        self::assertSame($stock['prompt'], $portrait['prompt']);

        $product = $build($defaults, ['upload:result:22','template:model'], ['uploads/cup.png','model']);
        self::assertSame(['uploads/cup.png', $card['model_reference_url']], $product['reference_images']);
        self::assertStringContainsString('“IN” on the upper', $product['prompt']);
        self::assertStringContainsString('“FOCUS” on the lower', $product['prompt']);
        self::assertStringNotContainsString('LISTEN CLOSE', $product['prompt']);
        self::assertStringContainsString($defaults['scene'], $product['prompt']);

        $values = ['top_headline'=>'晨间', 'bottom_headline'=>'COFFEE', 'side_labels'=>'BREW / 07', 'scene'=>'模特从明亮的咖啡吧台探向开口，把咖啡杯递近镜头'];
        $edited = $build($values, ['upload:result:22','upload:result:21'], ['uploads/cup.png','uploads/person.png']);
        self::assertSame(['uploads/cup.png','uploads/person.png'], $edited['reference_images']);
        foreach ($values as $text) self::assertStringContainsString($text, $edited['prompt']);
        foreach (['physically INSIDE a kraft paper package', 'product in reference image 1', 'person in reference image 2', 'No floating typography'] as $text) {
            self::assertStringContainsString($text, $edited['prompt']);
        }
        self::assertStringNotContainsString('LISTEN CLOSE', $edited['prompt']);
        self::assertStringNotContainsString('{{', $edited['prompt']);
    }

    public function testCollectibleFigureBindsOnlyCharacterIdentityAndKeepsThePackagingCopy(): void
    {
        $this->createCatalogDatabase('remix_collectible_figure');
        $id = 'collectible-figure-box';
        $public = array_column(Templates::rows(1, true), null, 'id')[$id];
        self::assertSame(['image','4:5','single_character',true,'',[]], [
            $public['kind'], $public['ratio'], $public['reference_profile'], $public['allow_supplemental_references'], $public['story'], $public['variables'],
        ]);
        self::assertNotSame($public['preview_url'], $public['reference_url']);
        $default = Templates::defaults()[$id];
        $source = explode("\n\n", $default['source']['prompt']);
        $story = explode("\n\n", $default['story']);
        self::assertSame(str_replace(' 4:5 竖版', '', $source[0]), $story[0]);
        self::assertSame(array_slice($source, 3), array_slice($story, 3));
        self::assertStringContainsString('将真人转译', $story[1]);
        self::assertStringContainsString('同一版公仔造型', $story[1]);
        self::assertStringNotContainsString('高马尾', $story[1]);
        $brief = $public['brief'];
        $input = ['id'=>$id, 'version'=>$public['version'], 'asset_ids'=>['template:character'], 'asset_roles'=>['character'],
            'values'=>[], 'brief_parts'=>json_encode([$brief]), 'brief_text'=>$brief];
        $out = Templates::generation(1, 'image', ['case_remix'=>$input, 'reference_images'=>['stock']], true, $display, 1);
        self::assertSame([$public['reference_url']], $out['reference_images']);
        self::assertSame($default['story'], $out['prompt']);
        self::assertSame($brief, $display);
        $input['asset_ids'] = ['upload:result:11','upload:result:12'];
        $input['asset_roles'] = ['character','extra'];
        $input['enhance_brief'] = true;
        $photos = ['uploads/face.png','uploads/profile.png'];
        $out = Templates::generation(1, 'image', ['case_remix'=>$input, 'reference_images'=>$photos]);
        self::assertSame($photos, $out['reference_images']);
        self::assertSame($default['story'], $out['prompt']);
        $resized = Templates::generation(1, 'image', ['case_remix'=>$input, 'reference_images'=>$photos, 'ratio'=>'1:1']);
        self::assertSame('1:1', $resized['ratio']);
        self::assertSame($out['prompt'], $resized['prompt']);
    }

    public function testHandheldPerfumeKeepsTheStockPhotoDirectionsAndSeparatesProductFromStyle(): void
    {
        $this->createCatalogDatabase('handheld_perfume');
        $id = 'handheld-perfume-closeup';
        $row = Templates::defaults()[$id];
        $card = array_column(Templates::rows(1, true), null, 'id')[$id];
        $values = array_column($card['variables'], 'default', 'key');
        self::assertSame(['product_name', 'product_details', 'visual_style'], array_keys($values));
        self::assertNotSame($card['preview_url'], $card['reference_url']);
        $parts = ['请帮我生成一张手持', ['field'=>'product_name'], "特写产品图。\n商品细节：",
            ['field'=>'product_details'], "。\n风格：", ['field'=>'visual_style'], '。'];
        [$text] = Templates::resolveBrief($row, $parts, $values, []);
        $input = ['id'=>$id, 'version'=>1, 'values'=>$values, 'asset_ids'=>['template'], 'asset_roles'=>['product'],
            'brief_parts'=>json_encode($parts), 'brief_text'=>$text, 'display_brief'=>$text];
        $params = ['reference_images'=>['stock'], 'case_remix'=>$input];
        $compiled = Templates::generation(1, 'image', $params, true, $display, 1);
        $stockStory = str_replace(['{{', '}}', "\n时间 待确认"], '', $row['source']['prompt']);
        self::assertStringEndsWith($stockStory, $compiled['prompt']);
        self::assertSame([$card['reference_url']], $compiled['reference_images']);

        $input['asset_ids'][] = 'upload:result:12';
        $input['asset_roles'][] = 'extra';
        $more = Templates::generation(1, 'image', ['reference_images'=>['stock', 'uploads/detail.jpg'], 'case_remix'=>$input]);
        self::assertStringEndsWith($stockStory, $more['prompt']);
        self::assertSame([$card['reference_url'], 'uploads/detail.jpg'], $more['reference_images']);

        $input['asset_ids'][0] = 'upload:result:11';
        $request = ['reference_images'=>['uploads/earbuds.jpg', 'uploads/detail.jpg'], 'case_remix'=>$input, 'ratio'=>'1:1'];
        $changed = Templates::generation(1, 'image', $request);
        self::assertSame('1:1', $changed['ratio']);
        self::assertSame($request['reference_images'], $changed['reference_images']);
        foreach (['香水', '瓶盖', '瓶身', '玻璃', '琥珀', 'CORTILE', 'SANTAL', 'EAU DE PARFUM', '50 ml', '3:4', '{{', '待确认'] as $old) {
            self::assertStringNotContainsString($old, $changed['prompt']);
        }
        self::assertStringContainsString('棕色西装', $changed['prompt']);
        self::assertStringContainsString('顺着实物外形握持', $changed['prompt']);

        $restyled = Templates::render($row, ['visual_style'=>'浅灰背景、冷色漫射光']);
        self::assertStringContainsString('浅灰背景、冷色漫射光', $restyled);
        self::assertStringContainsString('SANTAL & AMBER', $restyled);
        foreach (['棕色西装', '棕色衣物', '长裤', '温暖方向性', '深阴影'] as $old) self::assertStringNotContainsString($old, $restyled);
        $custom = Templates::render($row, ['product_name'=>'无线耳机盒', 'product_details'=>'哑光白外壳、银色铰链'], null, true);
        foreach (['无线耳机盒', '哑光白外壳、银色铰链', '棕色西装'] as $fact) self::assertStringContainsString($fact, $custom);
        self::assertStringNotContainsString('CORTILE', $custom);
    }

    public function testPineappleAdAcceptsProductPhotosAndTwoIndependentSceneFields(): void
    {
        $this->createCatalogDatabase('pineapple_ad');
        $id = 'tropical-pineapple-product-ad';
        $row = Templates::defaults()[$id];
        $card = array_column(Templates::rows(1, true), null, 'id')[$id];
        self::assertTrue($card['product_image_only']);
        self::assertTrue($card['allow_supplemental_references']);
        self::assertFalse($card['allow_prompt_enhancement']);
        $defaults = array_column($card['variables'], 'default', 'key');
        self::assertSame(['scene_props', 'scene_palette'], array_keys($defaults));
        self::assertSame('2:3', $card['ratio']);
        self::assertNotSame($card['reference_url'], $card['preview_url']);

        $input = ['id'=>$id, 'version'=>$card['version'], 'values'=>$defaults, 'asset_ids'=>['template'], 'asset_roles'=>['product'],
            'brief_parts'=>'["按已选道具和配色拍摄。"]', 'brief_text'=>'按已选道具和配色拍摄。'];
        $compiled = Templates::generation(1, 'image', ['case_remix'=>$input, 'reference_images'=>['sample']], true, $display, 1);
        self::assertSame([$card['reference_url']], $compiled['reference_images']);
        self::assertStringContainsString($defaults['scene_props'], $compiled['prompt']);
        self::assertStringContainsString($defaults['scene_palette'], $compiled['prompt']);
        self::assertStringNotContainsString('按已选道具和配色拍摄', $compiled['prompt']);

        $input['asset_ids'] = ['upload:result:11'];
        $request = ['case_remix'=>$input, 'reference_images'=>['uploads/mineral-water.png'], 'ratio'=>'1:1'];
        $replacement = Templates::generation(1, 'image', $request);
        self::assertSame($compiled['prompt'], $replacement['prompt']);
        self::assertSame($request['reference_images'], $replacement['reference_images']);
        self::assertSame('1:1', $replacement['ratio']);
        $request['case_remix']['values']['scene_palette'] = '冰蓝和银白，冷白侧光';
        $paletteOnly = Templates::generation(1, 'image', $request)['prompt'];
        self::assertStringContainsString($defaults['scene_props'], $paletteOnly);
        self::assertStringNotContainsString('暖金色侧光', $paletteOnly);
        $request['case_remix']['values']['scene_props'] = '透明冰块和冷凝水珠';
        $custom = Templates::generation(1, 'image', $request, false, $display);
        foreach (['透明冰块和冷凝水珠', '冰蓝和银白，冷白侧光', 'natural marble stone platform', 'own colors from the reference image', 'Do not add people or hands'] as $detail) {
            self::assertStringContainsString($detail, $custom['prompt']);
        }
        foreach (['菠萝', '鸡蛋花', '绿叶', '暖金', '暖米色', 'tropical', 'fruit', 'perfume', '10ml', '{{'] as $detail) {
            self::assertStringNotContainsString($detail, $custom['prompt']);
        }
        self::assertStringContainsString('透明冰块和冷凝水珠', $display);
        $request['case_remix']['values'] = ['scene_props'=>'无陪衬道具，瓶身四周留白'] + $defaults;
        $open = Templates::generation(1, 'image', $request)['prompt'];
        self::assertStringContainsString('无陪衬道具，瓶身四周留白', $open);
        self::assertStringContainsString($defaults['scene_palette'], $open);
        self::assertStringNotContainsString('菠萝', $open);

        $admin = array_column(Templates::rows(1, false), null, 'id')[$id];
        Templates::save(1, array_replace($admin, ['name'=>'本店夏日海报']));
        $saved = Templates::find(1, $id, Templates::defaults());
        self::assertSame('本店夏日海报', $saved['name']);
        self::assertSame($row['variables'], $saved['variables']);
        $request['case_remix']['version'] = $saved['version'];

        $request['case_remix']['asset_ids'][] = 'upload:result:12';
        $request['case_remix']['asset_roles'][] = 'extra';
        $request['reference_images'][] = 'uploads/extra.png';
        $supplemented = Templates::generation(1, 'image', $request);
        self::assertSame($request['reference_images'], $supplemented['reference_images']);
        self::assertStringContainsString('第1张图确定唯一主商品，后续参考图仅补充同款商品的角度与可见细节', $supplemented['prompt']);
        self::assertStringContainsString('无陪衬道具，瓶身四周留白', $supplemented['prompt']);
        self::assertStringNotContainsString('菠萝', $supplemented['prompt']);

        $request['case_remix']['asset_ids'] = ['upload:result:12'];
        $request['case_remix']['asset_roles'] = ['extra'];
        $request['reference_images'] = ['uploads/extra.png'];
        $this->expectExceptionMessage('请选择一张商品参考图');
        Templates::generation(1, 'image', $request);
    }

    public function testSecondWorldUsesThePhotographAndKeepsTheOriginalInstructions(): void
    {
        $this->createCatalogDatabase('torn_paper_second_world');
        $id = 'torn-paper-second-world';
        $row = Templates::defaults()[$id];
        $card = array_column(Templates::rows(1, true), null, 'id')[$id];
        self::assertTrue($card['uses_original_photo']);
        self::assertTrue($card['allow_supplemental_references']);
        self::assertFalse($card['allow_prompt_enhancement']);
        self::assertSame([], $card['variables']);
        self::assertNotEmpty($card['reference_url']);
        self::assertNotSame($card['preview_url'], $card['reference_url']);
        $story = str_replace('Create a vertical 3:4 canvas', 'Create a canvas', $row['source']['prompt']);
        $input = ['id'=>$id, 'version'=>$row['version'], 'asset_ids'=>['template'], 'asset_roles'=>['product'],
            'brief_parts'=>json_encode([$card['brief']]), 'brief_text'=>$card['brief'], 'values'=>[]];
        $stock = Templates::generation(1, 'image', ['case_remix'=>$input, 'reference_images'=>['stock']], true, $display, 1);
        self::assertSame([$card['reference_url']], $stock['reference_images']);
        self::assertSame('3:4', $stock['ratio']);
        self::assertSame($story, $stock['prompt']);
        $input['asset_ids'] = ['upload:result:11', 'upload:result:12'];
        $input['asset_roles'] = ['product', 'extra'];
        $images = ['uploads/shore.jpg', 'uploads/water.jpg'];
        $extra = Templates::generation(1, 'image', ['case_remix'=>$input, 'reference_images'=>$images, 'ratio'=>'1:1']);
        self::assertSame($images, $extra['reference_images']);
        self::assertSame('1:1', $extra['ratio']);
        self::assertStringStartsWith($story."\n\nThe first image is the original photograph.", $extra['prompt']);
        self::assertSame($story."\n\n沿海岸线延伸。", Templates::render($row, [], '沿海岸线延伸。'));
        Templates::save(1, array_replace($card, ['story'=>$row['story']]));
        self::assertSame($story, array_column(Templates::rows(1, false), 'story', 'id')[$id]);
    }

    public function testBrandIdentityGridBindsTheLogoNameAndPaletteIndependently(): void
    {
        $this->createCatalogDatabase('brand_identity_grid');
        $id = 'brand-identity-six-panel';
        $row = Templates::defaults()[$id];
        $card = array_column(Templates::rows(1, true), null, 'id')[$id];
        self::assertTrue($card['uses_brand_logo']);
        self::assertFalse($card['allow_prompt_enhancement']);
        self::assertTrue($card['single_product_reference']);
        self::assertSame(['brand_name','brand_colors'], array_column($card['variables'], 'key'));
        self::assertNotSame($card['preview_url'], $card['reference_url']);
        $values = array_column($row['variables'], 'default', 'key');
        $parts = ['用我的 Logo 制作一张六格品牌视觉展示图。'.PHP_EOL.'品牌名称：',['field'=>'brand_name'],PHP_EOL.'品牌色：',['field'=>'brand_colors']];
        $case = ['id'=>$id, 'version'=>$row['version'], 'asset_ids'=>['template'], 'asset_roles'=>['product'],
            'brief_parts'=>json_encode($parts, JSON_THROW_ON_ERROR)];
        foreach ([$values, ['brand_name'=>'青屿 QIYU','brand_colors'=>'主色 #15483B，背景浅沙色，点缀赤陶色']] as $fields) {
            [$brief] = Templates::resolveBrief($row, $parts, $fields, []);
            $request = ['case_remix'=>$case+['values'=>$fields, 'brief_text'=>$brief], 'reference_images'=>['stock']];
            $out = Templates::generation(1, 'image', $request, true, $display, 1);
            self::assertSame([$card['reference_url']], $out['reference_images']);
            self::assertSame($brief, $display);
            self::assertStringContainsString($fields['brand_name'], $out['prompt']);
            self::assertStringContainsString($fields['brand_colors'], $out['prompt']);
            if ($fields !== $values) {
                foreach (['NIVARO', 'N-shaped', 'V-shaped', 'cobalt', 'ivory', 'electric-blue', '深钴蓝', '1:1 square'] as $old) self::assertStringNotContainsString($old, $out['prompt']);
            }
            $request['case_remix']['asset_ids'] = ['upload:result:31','upload:result:32'];
            $request['case_remix']['asset_roles'] = ['product','extra'];
            $request['reference_images'] = ['uploads/swirl.png','uploads/swirl-detail.png'];
            $changed = Templates::generation(1, 'image', $request + ['ratio'=>'4:5'], false, $display, 1);
            self::assertSame($request['reference_images'], $changed['reference_images']);
            self::assertSame($out['prompt'], $changed['prompt']);
            self::assertSame('4:5', $changed['ratio']);
            self::assertStringContainsString('2-column × 3-row', $out['prompt']);
        }
        $blank = Templates::render($row, ['brand_name'=>'', 'brand_colors'=>'']);
        self::assertStringNotContainsString('NIVARO', $blank);
        self::assertStringNotContainsString('深钴蓝', $blank);
        Templates::save(1, array_replace($card, ['story'=>$row['story']]));
        self::assertTrue(array_column(Templates::rows(1, true), null, 'id')[$id]['uses_brand_logo']);
    }

    public function testPartyGridUsesTheCharacterPhotoInEveryPanelAndRespectsTheCanvas(): void
    {
        $this->createCatalogDatabase('remix_party_grid');
        $id = 'direct-flash-party-grid';
        $row = Templates::defaults()[$id];
        $card = array_column(Templates::rows(1, true), null, 'id')[$id];
        self::assertSame(['1:1','single_character',true,'',[]], [
            $card['ratio'], $card['reference_profile'], $card['allow_supplemental_references'], $card['story'], $card['variables'],
        ]);
        self::assertNotSame($card['preview_url'], $card['reference_url']);
        $brief = $card['brief'];
        $input = ['id'=>$id, 'version'=>$row['version'], 'asset_ids'=>['template:character'], 'asset_roles'=>['character'],
            'brief_parts'=>json_encode([$brief]), 'brief_text'=>$brief, 'values'=>[]];
        $stock = Templates::generation(1, 'image', ['case_remix'=>$input, 'reference_images'=>['stock']], true, $display, 1);
        self::assertSame([$card['reference_url']], $stock['reference_images']);
        self::assertSame($brief, $display);
        self::assertSame($row['story'], $stock['prompt']);
        $story = json_decode($stock['prompt'], true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(9, $story['panel_pose_breakdown']);
        foreach (['Young Asian woman', 'long dark wavy hair', 'White floral camisole', 'Igari', 'hair cascading down', 'midjourney_string'] as $sample) {
            self::assertStringNotContainsString($sample, $stock['prompt']);
        }
        $input['asset_ids'] = ['upload:result:11','upload:result:12'];
        $input['asset_roles'] = ['character','extra'];
        $photos = ['uploads/portrait.jpg','uploads/outfit.jpg'];
        $custom = Templates::generation(1, 'image', ['case_remix'=>$input, 'reference_images'=>$photos, 'ratio'=>'4:5']);
        self::assertSame($photos, $custom['reference_images']);
        self::assertSame('4:5', $custom['ratio']);
        $customStory = json_decode($custom['prompt'], true, flags: JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('square grid', $customStory['composition']['layout']);
        $customStory['composition']['layout'] = $story['composition']['layout'];
        self::assertSame($story, $customStory);
        Templates::save(1, array_replace($card, ['story'=>$row['story']]));
        self::assertSame($row['story'], array_column(Templates::rows(1, false), 'story', 'id')[$id]);
    }

    public function testCookiePosterImportsTheOriginalRecipeAndAdaptsReplacementProducts(): void
    {
        $this->createCatalogDatabase('remix_cookie_stack');
        $id = 'chocolate-cookie-stack-poster';
        $row = Templates::defaults()[$id];
        self::assertSame('ccbbc70db5e4c65fdee7b2194d0dc2cf128ef0d07d6cbc8902aa12aa8ec40dbb', hash('sha256', $row['source']['prompt']));
        self::assertSame(str_replace(['{{','}}'], '', $row['source']['prompt']), $row['story']);
        $visible = array_column(Templates::rows(1, true), null, 'id');
        $public = $visible[$id];
        self::assertTrue($public['builtin']);
        self::assertSame($visible['low-angle-sneaker']['category_id'], $public['category_id']);
        self::assertSame(['品牌广告','image','3:4','1k','gpt-image-2.6'], [
            $public['category'], $public['kind'], $public['ratio'], $public['quality'], $public['preferred_model_code'],
        ]);
        self::assertSame(['product_details','selling_points','visual_style'], array_column($public['variables'], 'key'));
        self::assertArrayNotHasKey('source', $public);
        self::assertNotSame($public['reference_url'], $public['preview_url']);

        $values = array_column($row['variables'], 'default', 'key');
        $parts = preg_split('/(\{\{[a-z_]+\}\})/', $row['brief'], -1, PREG_SPLIT_DELIM_CAPTURE);
        $parts = array_map(static fn(string $part) => str_starts_with($part, '{{') ? ['field'=>substr($part, 2, -2)] : $part, $parts);
        [$brief] = Templates::resolveBrief($row, $parts, $values, []);
        $request = [
            'case_remix'=>[
                'id'=>$id, 'version'=>$row['version'], 'asset_ids'=>['template'], 'asset_roles'=>['product'],
                'values'=>$values, 'brief_text'=>$brief, 'brief_parts'=>json_encode($parts, JSON_THROW_ON_ERROR),
            ],
            'reference_images'=>['sample'], 'quantity'=>1,
        ];
        $source = Templates::generation(1, 'image', $request, false, $display, 1);
        self::assertTrue($public['adapt_builtin_product']);
        self::assertStringNotContainsString('Crispy Cookies', $source['prompt']);
        self::assertSame([$public['reference_url']], $source['reference_images']);
        self::assertSame(1, $source['quantity']);

        $request['case_remix']['asset_ids'][0] = 'upload:result:8';
        $request['reference_images'][0] = 'uploads/replacement.jpg';
        $compiled = Templates::generation(1, 'image', $request, false, $display);
        foreach (['25%', 'Crispy Cookies', 'SWEET MOMENTS', '巧克力', '曲奇', 'wikipedal', 'by eman'] as $sample) {
            self::assertStringNotContainsString($sample, $compiled['prompt']);
            self::assertStringNotContainsString($sample, $display);
        }
        self::assertStringContainsString('蓝白方格边框', $compiled['prompt']);
        self::assertSame(['uploads/replacement.jpg'], $compiled['reference_images']);
        $facts = ['product_details'=>'透明玻璃香氛瓶'];
        $manual = ['selling_points'=>'第二件半价', 'visual_style'=>'暖橙配色'] + $values;
        [$editedBrief, $editedValues] = Templates::resolveBrief($row, $parts, $manual, $facts);
        $adapted = Templates::render($row, $editedValues, $editedBrief, true, true, $facts);
        foreach (['透明玻璃香氛瓶', '第二件半价', '暖橙配色'] as $value) {
            self::assertStringContainsString($value, $adapted);
        }
        self::assertStringNotContainsString('蓝色', $adapted);

        Templates::save(1, array_replace($public, ['story'=>$row['story']]));
        $saved = array_column(Templates::rows(1, true), null, 'id')[$id];
        self::assertSame($public['preferred_model_code'], $saved['preferred_model_code']);
        self::assertSame($public['category_id'], $saved['category_id']);
    }

    public function testSodaCloseupRetainsTheStockRecipeAndReplacesOnlyCurrentProductFacts(): void
    {
        $this->createCatalogDatabase('remix_soda_closeup');
        $id = 'green-apple-soda-closeup';
        $row = Templates::defaults()[$id];
        $card = array_column(Templates::rows(1, true), null, 'id')[$id];
        $values = array_column($row['variables'], 'default', 'key');
        self::assertSame(['product_name', 'image_type', 'product_details', 'visual_style'], array_column($card['variables'], 'key'));
        self::assertSame(['3:4', '1k', 'gpt-image-2.6'], [$card['ratio'], $card['quality'], $card['preferred_model_code']]);
        self::assertNotSame($card['preview_url'], $card['reference_url']);
        self::assertSame('', $card['story']);
        self::assertTrue($card['analyze_replacement_product']);

        $parts = preg_split('/(\{\{[a-z_]+\}\})/', $row['brief'], -1, PREG_SPLIT_DELIM_CAPTURE);
        $parts = array_map(static fn($part) => str_starts_with($part, '{{') ? ['field'=>substr($part, 2, -2)] : $part, $parts);
        [$brief] = Templates::resolveBrief($row, $parts, $values, []);
        self::assertSame(str_replace(['{{', '}}'], '', $row['source']['brief']), $brief);
        $case = [
            'id'=>$id, 'version'=>$row['version'], 'asset_ids'=>['template'], 'asset_roles'=>['product'],
            'values'=>$values, 'brief_text'=>$brief, 'brief_parts'=>json_encode($parts, JSON_THROW_ON_ERROR),
        ];
        $result = Templates::generation(1, 'image', ['case_remix'=>$case, 'reference_images'=>['sample']], true, $display, 1);
        self::assertStringEndsWith(str_replace('{{品牌名称}}', 'Fanta', $row['source']['prompt']), $result['prompt']);
        self::assertSame([$card['reference_url']], $result['reference_images']);
        self::assertSame($brief, $display);
        self::assertSame([[], []], CaseRemixReferenceRecipe::visionPlan($row, ['template'], ['product'], false));

        $case['asset_ids'] = ['upload:result:10', 'upload:result:11'];
        $case['asset_roles'] = ['product', 'extra'];
        [$fields, $roles] = CaseRemixReferenceRecipe::visionPlan($row, $case['asset_ids'], $case['asset_roles'], false);
        self::assertSame(['product_name', 'product_details', 'visual_style'], array_keys($fields));
        self::assertSame($case['asset_roles'], $roles);
        $references = ['uploads/tea.jpg', 'uploads/tea-label.jpg'];
        $result = Templates::generation(1, 'image', ['case_remix'=>$case, 'reference_images'=>$references, 'ratio'=>'1:1'], false, $display, 1);
        self::assertSame($references, $result['reference_images']);
        self::assertSame('1:1', $result['ratio']);
        foreach (['Fanta', '青苹果', '苹果绿', '金绿色', '品牌铝罐'] as $sample) {
            self::assertStringNotContainsString($sample, $result['prompt']);
            self::assertStringNotContainsString($sample, $display);
        }

        $facts = ['product_name'=>'乌龙茶', 'product_details'=>'琥珀色玻璃瓶', 'visual_style'=>'茶色侧光'];
        $manual = '深蓝逆光，瓶前留白';
        $parts = array_map(static fn($part) => $part === ['field'=>'visual_style'] ? $manual : $part, $parts);
        [$edited, $resolved] = Templates::resolveBrief($row, $parts, ['visual_style'=>$manual] + $values, $facts, false);
        $prompt = Templates::render($row, $resolved, $edited, true, true, $facts);
        foreach (['乌龙茶', '琥珀色玻璃瓶', $manual, '浅景深'] as $expected) self::assertStringContainsString($expected, $prompt);
        foreach (['茶色侧光', 'Fanta', '青苹果'] as $discarded) self::assertStringNotContainsString($discarded, $prompt);
    }

    public function testNewBuiltinsReuseTheExistingTenantCategoryByName(): void
    {
        $this->createCatalogDatabase('remix_existing_tenant_category');
        $label = '品牌广告';
        $legacySiteId = 'legacy_bb0bf751caf79f65da609d4090d6397c';
        Db::name('tenant_config')->insert([
            'tenant_id'=>1, 'type'=>'case_gallery_remix_category', 'name'=>$legacySiteId, 'value'=>$label,
        ]);
        $sneaker = Templates::defaults()['low-angle-sneaker'];
        $sneaker['category_id'] = $legacySiteId;
        Db::name('tenant_config')->insert([
            'tenant_id'=>1, 'type'=>'case_gallery_remix', 'name'=>$sneaker['id'], 'value'=>json_encode($sneaker),
        ]);

        $admin = Templates::listing(1, false);
        $matchingTabs = array_values(array_filter($admin['categories'], static fn(array $category): bool => $category['name'] === $label));
        self::assertSame([['id'=>$legacySiteId,'name'=>$label]], $matchingTabs);
        foreach ([$admin['lists'], Templates::rows(1, true)] as $templates) {
            $rows = array_column($templates, null, 'id');
            self::assertSame($legacySiteId, $rows['chocolate-cookie-stack-poster']['category_id']);
            self::assertSame($legacySiteId, $rows['low-angle-sneaker']['category_id']);
        }
        $otherTenant = array_column(Templates::rows(2, true), null, 'id');
        self::assertNotSame($legacySiteId, $otherTenant['chocolate-cookie-stack-poster']['category_id']);
        self::assertSame(1, Db::name('tenant_config')->where('type', 'case_gallery_remix_category')->count());
    }

    public function testTwoCatsKeepThreeIndependentReferencesAndOnlyConfirmedProductFacts(): void
    {
        $this->createCatalogDatabase('remix_two_cats');
        $row = Templates::defaults()[TwoCatsRecipe::ID];
        self::assertSame('c938ab0badab4fc000d9991aff1aa8dad8d6b0e21652b6030f4e16e489336fd7', hash('sha256',$row['source']['prompt']));
        $cards = array_column(Templates::rows(1,true),null,'id');
        $card = $cards[$row['id']];
        self::assertSame($cards['phone-case-ugc-review']['category_id'], $card['category_id']);
        $values = array_column($card['variables'],'default','key');
        $parts = ['按上传商品图制作10秒、3:4的宠物拟人剧情带货视频。口播简称：',['field'=>'spoken_name'],'；真实特点：',['field'=>'approved_feature'],'。'];
        [$brief] = Templates::resolveBrief($row,$parts,$values,[]);
        $roles = ['product','model','second_model'];
        $ids = ['template','template:model','template:second_model'];
        $input = ['id'=>$row['id'],'version'=>$row['version'],'values'=>$values,'brief_text'=>$brief,'brief_parts'=>json_encode($parts),'asset_ids'=>$ids,'asset_roles'=>$roles];
        $params = ['case_remix'=>$input, 'reference_images'=>['p','a','b'], 'reference_assets'=>array_fill(0,3,['role'=>'reference_image'])];
        $out = Templates::generation(1,'video',$params,true,$display,1);
        self::assertSame([$card['reference_url'],$card['model_reference_url'],$card['second_model_reference_url']],array_column($out['reference_assets'],'url'));
        self::assertSame($out['reference_images'],array_column($out['reference_assets'],'url'));
        self::assertSame([10,'3:4'], [$out['duration'],$out['ratio']]);
        self::assertStringContainsString('这么好的宠物食品？',$out['prompt']);
        self::assertStringContainsString('活动囤的。',$out['prompt']);
        self::assertStringNotContainsString('{{',$out['prompt']);

        foreach (['model'=>'cat_a','second_model'=>'cat_b'] as $role=>$key) {
            $changed = $ids;
            $changed[array_search($role,$roles,true)] = 'upload:result:9';
            [$schema,$selected] = CaseRemixReferenceRecipe::visionPlan($row,$changed,$roles,false);
            self::assertSame([$key],array_keys($schema));
            self::assertSame([$role],array_values($selected));
            [$copy,$edited,$inputs] = TwoCatsRecipe::prepare($row,$parts,$values,[$key=>'纯黑短毛猫'],[$role],true);
            $prompt = Templates::render($copy,$inputs,$edited);
            self::assertStringContainsString('纯黑短毛猫',$prompt);
            self::assertStringNotContainsString($key === 'cat_a' ? '橘白' : '蓝眼布偶',$prompt);
            self::assertStringContainsString('这么好的宠物食品？',$prompt);
        }
        $values = ['spoken_name'=>'待识别商品名称','approved_feature'=>'不添加'];
        [$copy,$edited,$inputs] = TwoCatsRecipe::prepare($row,$parts,$values,['spoken_name'=>'冻干猫粮','product_details'=>'绿色圆罐，白色罐盖'],['product'],true);
        $prompt = Templates::render($copy,$inputs,$edited);
        foreach (['这么好的冻干猫粮？','结尾近景拍绿色圆罐','橘白短毛猫','蓝眼布偶猫'] as $present) self::assertStringContainsString($present,$prompt);
        foreach (['鸡肉','南瓜','主食配方','猫饭餐盒','PAW KITCHEN','不添加','待识别'] as $absent) self::assertStringNotContainsString($absent,$prompt);

        Db::name('tenant_file')->insert(['id'=>78,'tenant_id'=>1,'source'=>0,'type'=>10,'uri'=>'uploads/left-cat.jpg','storage_engine'=>'local','storage_domain'=>'','storage_scope'=>'tenant','delete_time'=>0]);
        Templates::save(1,array_replace($row,['second_model_reference_file_id'=>78]));
        $saved = array_column(Templates::rows(1,true),null,'id')[$row['id']];
        self::assertStringEndsWith('left-cat.jpg',$saved['second_model_reference_url']);
        self::assertSame($card['model_reference_url'],$saved['model_reference_url']);
        $vision = Templates::visionTemplate(1,['id'=>$row['id'],'version'=>$saved['version']]);
        [$schema] = CaseRemixReferenceRecipe::visionPlan($vision,$ids,$roles,false);
        self::assertSame(['cat_b'],array_keys($schema));
        $this->expectException(InvalidArgumentException::class);
        CaseRemixReferenceRecipe::referenceRoles($ids,['product','second_model','model'],$row);
    }

    public function testPalaceDialogueUsesSelectedProductClaimsAndOneTimeline(): void
    {
        $this->createCatalogDatabase('remix_palace');
        $row = Templates::defaults()[PalaceDramaRecipe::ID];
        self::assertSame('1cbd63c5abea85c6323d3302383cb54c44f9791c01e55dcd61f9a30c3587a26d', hash('sha256', $row['source']['prompt']));
        $cards = array_column(Templates::rows(1, true), null, 'id');
        $card = $cards[$row['id']];
        self::assertTrue($card['builtin']);
        self::assertSame($cards['phone-case-ugc-review']['category_id'], $card['category_id']);
        self::assertSame(['9:16',25,'720p','bytedance-seedance-2-5'], [$card['ratio'],$card['duration'],$card['quality'],$card['preferred_model_code']]);
        self::assertSame([15,25,30], $card['story_durations']);
        $values = array_column($card['variables'], 'default', 'key');
        $parts = ['按上传商品图制作25秒宫廷反差剧情广告。口播商品名称：', ['field'=>'spoken_name'],
            '；核准卖点1：', ['field'=>'approved_feature_one'], '；核准卖点2：', ['field'=>'approved_feature_two'], '。'];
        [$brief] = Templates::resolveBrief($row, $parts, $values, []);
        $request = ['case_remix'=>['id'=>$row['id'],'version'=>$row['version'],'values'=>$values,'asset_ids'=>['template'],
            'asset_roles'=>['product'],'brief_text'=>$brief,'brief_parts'=>json_encode($parts)], 'reference_images'=>['sample']];
        $sample = Templates::generation(1, 'video', $request, true, $display, 1);
        self::assertSame(25, $sample['duration']);
        self::assertSame('9:16', $sample['ratio']);
        preg_match_all('/镜[1-6]（[^）]+）/u', $sample['prompt'], $markers);
        self::assertSame(['镜1（0–4秒）','镜2（4–7秒）','镜3（7–12秒）','镜4（12–15秒）','镜5（15–22秒）','镜6（22–25秒）'], $markers[0]);
        self::assertMatchesRegularExpression('/镜5（15–22秒）[^\n]+接着说「湿水依然柔。」[^\n]+\n镜6/u', $sample['prompt']);
        foreach (['「就这，也敢呈到本宫面前？」','「姐姐，先瞧瞧这个。」','「这是云柔抽纸，四层加厚。」',
            'B从盒顶抽出一张面纸','「竟有这等好物？」','「好物在此，何必争？」','口型同步','两人的手不遮标签','留安全边距'] as $expected) self::assertStringContainsString($expected, $sample['prompt']);
        self::assertSame($card['reference_url'], $sample['reference_images'][0]);
        self::assertStringNotContainsString('25秒版', $sample['prompt']);

        $newValues = ['spoken_name'=>'青瓷茶杯','approved_feature_one'=>'不添加','approved_feature_two'=>'不添加'];
        $facts = ['spoken_name'=>'青瓷茶杯','product_details'=>'青绿色陶瓷杯，弧形单柄'];
        [$copy, $brief, $inputs] = PalaceDramaRecipe::prepare($row, $parts, $newValues, $facts, true, true, 15);
        $prompt = Templates::render($copy, $inputs, $brief, true, true, $facts);
        foreach (['青绿色陶瓷杯','「这是青瓷茶杯。」','镜6（12–15秒）','15秒宫廷反差'] as $expected) self::assertStringContainsString($expected, $prompt);
        foreach (['云柔','抽纸','四层','湿水','不添加','待确认','{{','核准卖点1：','画外说「」'] as $absent) self::assertStringNotContainsString($absent, $prompt);
        $literalParts = $parts;
        $literalParts[5] = '不添加';
        [, $literalBrief] = PalaceDramaRecipe::prepare($row, $literalParts, $newValues, $facts, true, true, 25);
        self::assertStringNotContainsString('不添加', $literalBrief);
        $newValues['approved_feature_one'] = '带杯盖';
        [$copy, $brief, $inputs] = PalaceDramaRecipe::prepare($row, $parts, $newValues, $facts, true, true, 25);
        self::assertStringContainsString('「这是青瓷茶杯，带杯盖。」', Templates::render($copy, $inputs, $brief, true, true, $facts));
        $long = Templates::generation(1, 'video', ['duration'=>30] + $request);
        self::assertStringContainsString('镜6（27–30秒）', $long['prompt']);
        self::assertStringNotContainsString('25秒宫廷反差', $long['prompt']);
        try {
            Templates::generation(1, 'video', ['duration'=>10] + $request);
            self::fail('An unsupported timeline must be rejected before reference analysis.');
        } catch (InvalidArgumentException $error) {
            self::assertSame('请选择分镜支持的时长', $error->getMessage());
        }
        $this->expectException(InvalidArgumentException::class);
        PalaceDramaRecipe::prepare($row, $parts, $newValues, [], true, true, 25);
    }

    public function testBlackFridayKeepsTheFullSourceAndPreparesConcreteProductShots(): void
    {
        $this->createCatalogDatabase('remix_black_friday');
        $id = 'black-friday-helicopter-fooh';
        $row = Templates::defaults()[$id];
        self::assertSame('9adb4dbc49f407c6ec1abc89a697f978fb7e30dc1b6f7be7a039e431b402b088', hash('sha256', $row['source']['prompt']));
        $templates = array_column(Templates::rows(1, true), null, 'id');
        $public = $templates[$id];
        self::assertTrue($public['builtin']);
        self::assertSame($templates['truck-bridge-product-freeze']['category_id'], $public['category_id']);
        self::assertSame(['电商广告','video','3:4','720p',10,'bytedance-seedance-2-5'], [
            $public['category'], $public['kind'], $public['ratio'], $public['quality'], $public['duration'], $public['preferred_model_code'],
        ]);
        self::assertStringEndsWith('270c9f1c42a4fb5ca17c2efda1d57f45a39a632cae656cf4da3dd985e5d11dfa.jpg', $public['reference_url']);
        self::assertStringEndsWith('c2b745a08aad32b89bb9b226f26c8a8900b0cba381c1648a90d24c2a6ce33428.mp4', $public['preview_url']);
        self::assertSame('', $public['model_reference_url']);
        self::assertSame(['product_details', 'campaign_text'], array_column($public['variables'], 'key'));
        self::assertArrayNotHasKey('sample_product_facts', $public);
        self::assertArrayNotHasKey('source', $public);

        $legacy = array_replace($row, ['version'=>1,'story'=>$row['source']['prompt'],'sort'=>42]);
        $legacy['variables'] = [
            ['key'=>'product_details','label'=>'商品外观','default'=>'黑色头戴式耳机，圆形软耳罩与金色饰件'],
            ['key'=>'campaign_text','label'=>'箱体活动文案','default'=>'MEMBER DAYS'],
        ];
        Db::name('tenant_config')->insert(['tenant_id'=>2,'type'=>'case_gallery_remix','name'=>$id,'value'=>json_encode($legacy)]);
        $updated = Templates::find(2, $id, Templates::defaults());
        self::assertSame([2,42,$row['story']], [$updated['version'],$updated['sort'],$updated['story']]);
        self::assertSame('MEMBER DAYS', array_column($updated['variables'], 'default', 'key')['campaign_text']);
        self::assertSame($row['variables'][0]['default'], $updated['variables'][0]['default']);

        $parts = ['商品外观：', ['field'=>'product_details'], '。箱体活动文案：', ['field'=>'campaign_text'], '。'];
        $values = array_column($public['variables'], 'default', 'key');
        [$brief] = Templates::resolveBrief($row, $parts, $values, []);
        $request = [
            'case_remix'=>[
                'id'=>$id, 'version'=>$row['version'], 'asset_ids'=>['template'], 'asset_roles'=>['product'],
                'values'=>$values, 'brief_text'=>$brief, 'brief_parts'=>json_encode($parts, JSON_THROW_ON_ERROR),
            ],
            'reference_images'=>['client-sample'],
            'reference_assets'=>[['type'=>'image','uri'=>'client-sample','role'=>'reference_image']],
        ];
        $prepared = Templates::generation(1, 'video', $request, true, $display, 1);
        self::assertStringContainsString('箱面为#1D1D20，边角与接缝为#C5A56A，正面清楚印着「BLACK FRIDAY」', $prepared['prompt']);
        self::assertStringContainsString('从箱底落下，商品外观为黑色头戴式耳机', $prepared['prompt']);
        self::assertSame([$public['reference_url']], $prepared['reference_images']);
        self::assertSame($public['reference_url'], $prepared['reference_assets'][0]['uri']);
        $edited = $request;
        $edited['case_remix']['values']['product_details'] = '原来的绿色杯子';
        $edited['case_remix']['brief_parts'] = json_encode(array_replace($parts, [1=>'原来的绿色杯子']), JSON_THROW_ON_ERROR);
        $edited['case_remix']['brief_text'] = str_replace($values['product_details'], '原来的绿色杯子', $brief);
        self::assertStringNotContainsString('原来的绿色杯子', Templates::generation(1, 'video', $edited, true, $display, 1)['prompt']);

        $ids = ['upload:result:8', 'upload:result:9'];
        $roles = ['extra', 'product'];
        $request['case_remix']['asset_ids'] = $ids;
        $request['case_remix']['asset_roles'] = $roles;
        $request['reference_images'] = ['uploads/style.jpg', 'uploads/new-product.jpg'];
        unset($request['reference_assets']);
        $estimate = Templates::generation(1, 'video', $request);
        self::assertStringContainsString('第2张参考图用于商品外观', $estimate['prompt']);
        $template = Templates::visionTemplate(1, $row);
        [$schema, $selected] = CaseRemixReferenceRecipe::visionPlan($template, $ids, $roles, false);
        self::assertSame(['product_details', 'box_primary_color', 'box_accent_color'], array_keys($schema));
        self::assertSame([1=>'product'], $selected);

        $facts = CaseProductVision::parse('{"product_details":"蓝色圆柱形保温杯，配白色旋盖","box_primary_color":"#215dc4","box_accent_color":"#f5f5f5"}', $schema);
        $values['campaign_text'] = 'MEMBER DAYS';
        [$brief, $values] = Templates::resolveBrief($row, $parts, $values, $facts);
        $replacement = Templates::render($row, $values, $brief, true, true, $facts);
        self::assertStringContainsString('箱面为#215DC4，边角与接缝为#F5F5F5，正面清楚印着「MEMBER DAYS」', $replacement);
        self::assertStringContainsString('从箱底落下，商品外观为蓝色圆柱形保温杯，配白色旋盖', $replacement);
        self::assertStringNotContainsString('耳机', $replacement);
        self::assertStringNotContainsString('#C5A56A', $replacement);
        foreach ([$prepared['prompt'], $replacement] as $prompt) {
            foreach (['0–3秒', '3–6秒', '6–10秒'] as $beat) self::assertStringContainsString($beat, $prompt);
            foreach (['{{', '雪山', '录屏', '暖黄', '黄色瓶', '取决于', '以当前商品参考图'] as $discarded) {
                self::assertStringNotContainsString($discarded, $prompt);
            }
        }
    }

    public function testBlackFridayResolvesSingleColorAndRejectsUnclearProductFacts(): void
    {
        $facts = BlackFridayHelicopterRecipe::resolvedFields([
            'product_details'=>'蓝色帆布包', 'box_primary_color'=>'#002880',
        ]);
        self::assertSame('#3D5C9E', $facts['box_accent_color']);
        $this->expectExceptionMessage('无法确认商品或主体颜色，请更换主体清晰的商品参考图');
        BlackFridayHelicopterRecipe::resolvedFields([
            'product_details'=>'以当前参考图为准', 'box_primary_color'=>'#002880',
        ]);
    }

    public function testPhoneCasePublicDefaultsUseApprovedProductAndDemoAcrossTenants(): void
    {
        $this->createCatalogDatabase('remix_phone_case_media');
        $id = 'phone-case-ugc-review';
        $row = Templates::defaults()[$id];
        $origin = 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/';
        $reference = $origin.'uploads/builtin/case-gallery-shared/a116a818edcb21e32cfec6c07c3e388116addded17a1d767ad282055e8af4b5d.jpg';
        $preview = $origin.'uploads/builtin/case-gallery-shared/a985c1049526bcbb78834516724678cccf8831db2f558b31303e3cbba0a317bb.mp4';

        foreach ([1, 2] as $tenant) {
            $public = array_column(Templates::rows($tenant, true), null, 'id')[$id];
            self::assertSame($reference, $public['reference_url']);
            self::assertSame($preview, $public['preview_url']);
            self::assertSame('minimax-h3', $public['preferred_model_code']);
            self::assertSame($reference, Templates::visionReference($tenant, $row)['url']);
        }
    }

    public function testPerfumeChangesOnlyTheReplacedRoleAndItsActions(): void
    {
        $row = Templates::defaults()['premium-perfume-ugc'];
        $original = ['template', 'template:model'];
        $compile = static function (array $ids, array $facts) use ($row): string {
            $prepared = \app\common\service\case_gallery\PerfumeUgcRecipe::prepare($row, $ids, $facts, true);
            return Templates::render($prepared, []);
        };
        $sample = $compile($original, []);
        self::assertStringContainsString('signature scent', $sample);
        self::assertStringContainsString('标签均留白', $sample);
        $changed = $compile(['upload:product', $original[1]], ['product_details'=>'蓝白保温杯', 'demo_action'=>'display']);
        foreach (['蓝白保温杯','深酒红色','Take a closer look'] as $expected) self::assertStringContainsString($expected, $changed);
        foreach (['香水','喷头','轻闻','signature scent','琥珀','{{'] as $old) self::assertStringNotContainsString($old, $changed);
        $model = $compile([$original[0], 'upload:model'], ['model_appearance'=>'银色短发','model_styling'=>'白衬衫']);
        foreach (['银色短发','白衬衫','signature scent','轻喷'] as $expected) self::assertStringContainsString($expected, $model);
        self::assertStringNotContainsString('深酒红色', $model);
        [$schema] = CaseRemixReferenceRecipe::visionPlan(array_replace($row, ['model_reference_file_id'=>7]), $original, ['product','model'], false);
        self::assertSame(['model_appearance','model_styling'], array_keys($schema));
        $this->expectException(\InvalidArgumentException::class);
        $compile(['upload:product', $original[1]], []);
    }

    public function testQuiltShowcaseUsesPrivateVisualFactsForTheCurrentProduct(): void
    {
        $row = Templates::defaults()[QuiltShowcaseRecipe::ID];
        self::assertSame([[], []], CaseRemixReferenceRecipe::visionPlan($row, ['template'], ['product'], false));
        foreach ([['template', 'close-up'], ['new-product', 'close-up']] as $ids) {
            [$schema, $references] = CaseRemixReferenceRecipe::visionPlan($row, $ids, ['product', 'extra'], false);
            self::assertSame(['product_details', 'touch_action', 'display_scene'], array_keys($schema));
            self::assertSame(['product', 'extra'], $references);
        }
        [$schema] = CaseRemixReferenceRecipe::visionPlan(array_replace($row, ['reference_file_id'=>17]), ['template'], ['product'], false);
        self::assertArrayHasKey('product_details', $schema);
        $public = array_column(Templates::rows(1, true), null, 'id')[QuiltShowcaseRecipe::ID];
        self::assertSame([], $public['variables']);
        self::assertSame('', $public['story']);
        $stock = Templates::render($row, []);
        self::assertSame(4, substr_count($stock, '无口播'));
        self::assertStringContainsString('米白色方格绗缝棉被', $stock);
        $facts = ['product_details'=>'深蓝色条纹薄毯', 'touch_action'=>'指尖沿流苏轻抚'] + QuiltShowcaseRecipe::FALLBACKS;
        $changed = Templates::render($row, [], '请展示边缘纹理', true, true, $facts);
        foreach (['深蓝色条纹薄毯','指尖沿流苏轻抚','请展示边缘纹理','12–15秒'] as $text) self::assertStringContainsString($text, $changed);
        foreach (['方格绗缝','回弹','舒适睡眠','9:16','{{'] as $text) self::assertStringNotContainsString($text, $changed);
    }

    public function testSnackBagResolvesTheSameContentsAcrossAllFiveShots(): void
    {
        $row = Templates::defaults()[SnackBagRecipe::ID];
        $field = 'burst_contents';
        $chip = [['field'=>$field]];
        self::assertSame([[], []], CaseRemixReferenceRecipe::visionPlan($row, ['template'], ['product'], false));
        [$schema, $refs] = CaseRemixReferenceRecipe::visionPlan($row, ['template', 'close-up'], ['product', 'extra'], false);
        self::assertArrayHasKey($field, $schema);
        self::assertSame(['product', 'extra'], $refs);
        $stock = SnackBagRecipe::contents($row, [], $chip, [], false, true);
        self::assertStringContainsString('海苔米饼', $stock[$field]);
        $facts = [$field=>'红色小熊软糖'];
        $values = SnackBagRecipe::contents($row, $stock, $chip, $facts, true, true);
        $compiled = Templates::render($row, $values);
        self::assertStringContainsString('红色小熊软糖', $compiled);
        self::assertStringNotContainsString('米饼', $compiled);
        self::assertSame(5, preg_match_all('/^\d+\. \d+–\d+秒/mu', $compiled));
        self::assertSame([$field=>'螺旋玉米脆'], SnackBagRecipe::contents($row,
            [$field=>'螺旋玉米脆'], ['喷涌内容物：', '螺旋玉米脆', '。'], $facts, true, true));
        $this->expectExceptionMessage('请填写喷涌内容物');
        SnackBagRecipe::contents($row, $stock, $chip, [], true, true);
    }

    public function testSummerCanKeepsSixShotsAndRebindsOnlyTheChangedReferences(): void
    {
        $row = Templates::defaults()[SummerCanRecipe::ID];
        $roles = ['product','model'];
        $stock = ['template','template:model'];
        $brief = str_replace('{{focus_flavor}}', '按商品图选择', $row['brief']);
        self::assertSame([[], []], CaseRemixReferenceRecipe::visionPlan($row, $stock, $roles, false, $brief));
        $original = Templates::render($row, []);
        self::assertSame(6, preg_match_all('/^\d+–\d+ 秒｜/mu', $original));
        foreach (["Wait... why do these make me so happy?", "Okay... this one's calling my name.", "Mmm... that's exactly what I wanted.", "Tiny moment... instantly better."] as $line) {
            self::assertStringContainsString($line, $row['source']['prompt']);
            self::assertSame(1, substr_count($original, $line));
        }

        $facts = ['selection'=>'已确定','hero_can'=>'绿色青柠罐','fridge_display'=>'只陈列绿色青柠罐'];
        [$schema,$selected] = CaseRemixReferenceRecipe::visionPlan($row, ['new-can',$stock[1]], $roles, false, $brief);
        self::assertSame([0=>'product'], $selected);
        $changed = Templates::render(SummerCanRecipe::prepare($row, $schema, $facts, true), []);
        self::assertStringContainsString('绿色青柠罐', $changed);
        self::assertStringContainsString('深棕色长发', $changed);
        self::assertStringNotContainsString('Poppi', $changed);
        [$schema,$selected] = CaseRemixReferenceRecipe::visionPlan($row, [$stock[0],'new-person'], $roles, false, $brief);
        self::assertSame([1=>'model'], $selected);
        $changed = Templates::render(SummerCanRecipe::prepare($row, $schema, ['model_appearance'=>'短发人物'], true), []);
        self::assertStringContainsString('短发人物', $changed);
        self::assertStringContainsString('草莓柠檬', $changed);
        self::assertStringNotContainsString('深棕色长发', $changed);

        [$schema,$selected] = CaseRemixReferenceRecipe::visionPlan($row, [...$stock,'close-up'], [...$roles,'extra'], false, $brief);
        self::assertSame([0=>'product',2=>'extra'], $selected);
        self::assertArrayHasKey('hero_can', $schema);
        [, $edited] = CaseRemixReferenceRecipe::visionPlan($row, $stock, $roles, false, '主推紫色葡萄款');
        self::assertSame([0=>'product'], $edited);
        $this->expectExceptionMessage('请填写主推款或补传同系列的单罐正面图');
        SummerCanRecipe::prepare($row, $schema, ['selection'=>'待指定'], true);
    }

    public function testHomeTravelSubstitutesOnlyTheSixSourceFieldsInTheFullChineseStoryboard(): void
    {
        $this->createCatalogDatabase('home_travel');
        $id = HomeTravelRecipe::ID;
        $row = Templates::defaults()[$id];
        $public = array_column(Templates::rows(1, true), null, 'id')[$id];
        $admin = array_column(Templates::rows(1, false), null, 'id')[$id];
        self::assertSame(['prompt'], array_keys($row['source']));
        foreach ([$public, $admin] as $listing) {
            self::assertArrayNotHasKey('original_prompts', $listing);
            self::assertArrayNotHasKey('translated_prompts', $listing);
        }
        self::assertSame('', $public['story']);
        self::assertSame($row['brief'], $public['brief']);
        self::assertArrayNotHasKey('source', $public);
        self::assertSame($row['story'], $admin['story']);
        $keys = ['product_name','audience','benefit','usp','brand_colors','offer'];
        self::assertSame($keys, array_column($public['variables'], 'key'));
        self::assertSame(array_column($row['variables'], 'key'), array_column($admin['variables'], 'key'));
        preg_match_all('/\{\{(\w+)\}\}/', $public['brief'], $slots);
        self::assertSame($keys, $slots[1]);
        self::assertStringContainsString('优惠活动（选填）：{{offer}}', $public['brief']);
        self::assertArrayNotHasKey('story_durations', $public);
        self::assertSame([true, true, true, '9:16', '480p', 'bytedance-seedance-2-5'], [
            $public['builtin'], $public['single_product_reference'], $public['flexible_video_format'], $public['ratio'],
            $public['quality'], $public['preferred_model_code']]);
        self::assertStringContainsString($row['shared_media']['poster']['uri'], $public['preview_poster_url']);
        $values = array_column($public['variables'], 'default', 'key');
        $parts = array_map(static fn($s) => str_starts_with($s, '{{') ? ['field'=>substr($s,2,-2)] : $s,
            preg_split('/(\{\{\w+\}\})/', $row['brief'], -1, PREG_SPLIT_DELIM_CAPTURE));
        [$text] = Templates::resolveBrief($row, $parts, $values, []);
        $input = ['case_remix'=>['id'=>$id,'version'=>$row['version'],'values'=>$values,'brief_parts'=>json_encode($parts),
            'brief_text'=>$text,'asset_ids'=>['template'],'asset_roles'=>['product']],
            'reference_images'=>['product'], 'reference_assets'=>[['type'=>'image']], 'generation_method'=>'omni_reference'];
        self::assertSame([[],[]], CaseRemixReferenceRecipe::visionPlan($row, ['template'], ['product'], false));
        $compiled = Templates::generation(1, 'video', $input, true, $display, 1);
        self::assertSame($text, $display);
        $defaults = array_column($admin['variables'], 'default', 'key');
        $example = preg_replace_callback('/\{\{(\w+)\}\}/', static fn($m) => $defaults[$m[1]], $admin['story']);
        // The sample storyboard differs from its original only in the two canvas directions.
        self::assertSame('e5f7ee1d7e52837633c39e0e3bc6aa5b551efd7bca18d97b4e6cb9f4b4a42a7a', hash('sha256', str_replace(
            ['制作一条20秒的用户原创', '用于信息流广告'], ['制作一条20秒的竖屏用户原创', '画面比例为9:16，用于信息流广告'], $example)));
        preg_match_all('/\{\{(\w+)\}\}/', $admin['story'], $storySlots);
        self::assertSame(['product_name','benefit','brand_colors','audience','offer','usp'], array_values(array_intersect($storySlots[1], $keys)));
        self::assertEqualsCanonicalizing(array_column($admin['variables'], 'key'), array_unique($storySlots[1]));
        self::assertStringEndsWith($example, $compiled['prompt']);
        self::assertStringNotContainsString('后期行动号召', $compiled['prompt']);
        $custom = ['usp'=>'三台设备一同充电','offer'=>''] + $values;
        $customParts = array_merge($parts, ["\n从打开行李箱的镜头开始。"]);
        [$customBrief] = Templates::resolveBrief($row, $customParts, $custom, []);
        $q = $input;
        $q['case_remix']['values'] = $custom;
        $q['case_remix']['brief_parts'] = json_encode($customParts);
        $q['case_remix']['brief_text'] = $customBrief;
        $updated = Templates::generation(1, 'video', $q, true, $display, 1);
        self::assertSame($customBrief, $display);
        self::assertStringContainsString('从打开行李箱的镜头开始。', $updated['prompt']);
        self::assertStringContainsString('突出卖点“三台设备一同充电”', $updated['prompt']);
        self::assertStringContainsString('字幕：“65W，比一副扑克牌还小。”', $updated['prompt']);
        self::assertStringNotContainsString('七五折', $updated['prompt']);
        self::assertStringNotContainsString($row['source']['prompt'], $compiled['prompt']);
        foreach (['0–2秒','2–14秒','14–20秒','仅限本周，打七五折','65W，比一副扑克牌还小','居家旅行，一个就够',
            '画面不出现价格或折扣文字','拔离插座后绝不能表现为仍在供电'] as $part) {
            self::assertStringContainsString($part, $example);
        }
        self::assertStringNotContainsString('趁优惠结束前入手', $example);
        self::assertSame([$public['reference_url']], $compiled['reference_images']);
        $admin['story'] .= "\n最后一个镜头停在收好的旅行包上。";
        $admin['duration'] = 10;
        $admin['ratio'] = '16:9';
        Templates::save(1, $admin);
        $saved = array_column(Templates::rows(1, false), null, 'id')[$id];
        self::assertSame($admin['story'], $saved['story']);
        $input['case_remix']['version'] = $saved['version'];
        $edited = Templates::generation(1, 'video', $input, true, $display, 1);
        self::assertStringEndsWith('最后一个镜头停在收好的旅行包上。', $edited['prompt']);
        self::assertStringContainsString('制作一条10秒的用户原创内容', $edited['prompt']);
        self::assertStringContainsString('7–10秒，商品特写', $edited['prompt']);
        self::assertSame('16:9', $edited['ratio']);
        self::assertStringNotContainsString('画面比例', $edited['prompt']);
        $input['duration'] = 8;
        $input['ratio'] = '1:1';
        $input['case_remix']['asset_ids'] = ['upload:replacement'];
        $input['reference_images'] = ['replacement'];
        $quoted = Templates::generation(1, 'video', $input, false, $display, 1);
        self::assertSame(['replacement'], $quoted['reference_images']);
        self::assertStringEndsWith('最后一个镜头停在收好的旅行包上。', $quoted['prompt']);
        self::assertSame([8,'1:1'], [$quoted['duration'],$quoted['ratio']]);
        self::assertStringContainsString('制作一条8秒的用户原创内容', $quoted['prompt']);
        self::assertStringContainsString('0.8–5.6秒，交叉剪辑', $quoted['prompt']);
        self::assertStringContainsString('5.6–8秒，商品特写', $quoted['prompt']);
        self::assertStringNotContainsString('画面比例', $quoted['prompt']);
        self::assertStringNotContainsString('20秒', $quoted['prompt']);
        self::assertStringNotContainsString('9:16', $quoted['prompt']);
        foreach (['Volta', '65W', '三台设备', '三根线', '扑克牌', '折平插脚', '借助限时优惠'] as $sample) {
            self::assertStringNotContainsString($sample, $quoted['prompt']);
        }
    }

    public function testHomeTravelRebindsAllProductActionsAndCaptionsToTheReplacement(): void
    {
        $row = Templates::defaults()[HomeTravelRecipe::ID];
        [$schema, $roles] = CaseRemixReferenceRecipe::visionPlan($row, ['upload:replacement'], ['product'], false);
        self::assertSame([0=>'product'], $roles);
        self::assertArrayHasKey('away_setting', $schema);
        self::assertArrayHasKey('detail_view', $schema);
        $defaults = $row['product_replacement_fallbacks'] + array_column($row['variables'], 'default', 'key');
        $compile = static function (array $observed, array $edits = []) use ($row, $schema, $defaults): string {
            $response = $observed + array_fill_keys(array_keys($schema), null);
            $facts = CaseProductVision::parse(json_encode($response, JSON_UNESCAPED_UNICODE), $schema);
            $values = $edits + array_intersect_key($facts, $defaults) + $defaults;
            $prepared = HomeTravelRecipe::prepare($row, $values, $facts, true, true);
            return Templates::render($prepared, $values);
        };
        $charger = ['product_kind'=>'墙插充电器', 'product_name'=>'墙插充电器', 'brand_colors'=>'白色'];
        $single = $compile(['output_ports'=>'1'] + $charger, ['usp'=>'单口 30W 快充']);
        foreach (['在家中书桌旁，','在酒店房间，','切到酒店房间，'] as $scene) {
            self::assertStringContainsString($scene.'把充电头插进墙上插座，用一根线接上手机', $single);
        }
        foreach (['有1个输出接口','近拍唯一的输出接口','字幕：“单口 30W 快充”','手机手持拍摄','0–2秒','2–14秒','14–20秒'] as $kept) {
            self::assertStringContainsString($kept, $single);
        }
        $unknownPorts = $compile($charger);
        self::assertStringContainsString('近拍充电头与线缆连接的位置', $unknownPorts);
        self::assertStringContainsString('字幕：“一根线，接上手机”', $unknownPorts);
        foreach ([$single, $unknownPorts] as $prompt) {
            foreach (['65W','扑克牌','三台设备','三根线','笔记本','耳机','折起','折平','七五折','{{'] as $unsupported) {
                self::assertStringNotContainsString($unsupported, $prompt);
            }
        }
        self::assertStringNotContainsString('唯一', $unknownPorts);
        self::assertStringNotContainsString('个输出接口', $unknownPorts);
        self::assertStringNotContainsString('30W', $unknownPorts);
        $folding = $compile(['output_ports'=>'2','folding_prongs'=>'可折叠'] + $charger);
        self::assertStringContainsString('有2个输出接口', $folding);
        self::assertStringContainsString('拔下充电头，折起插脚，放进随身包', $folding);
        $cup = $compile(['product_kind'=>'其他商品','product_name'=>'随行杯','use_action'=>'拿起杯子喝水。'], ['usp'=>'双层杯壁']);
        self::assertStringContainsString('切到适合这件商品的第二个使用地点，拿起杯子喝水。', $cup);
        self::assertStringContainsString('字幕：“双层杯壁”', $cup);
        $suitcase = $compile(['product_name'=>'拉杆箱','product_kind'=>'其他商品','home_setting'=>'玄关','away_setting'=>'车站',
            'use_action'=>'在箱内放好衣物','away_action'=>'推着箱子走向候车区','transition_action'=>'拉出拉杆，将箱子推出家门',
            'product_appearance'=>'蓝色硬壳箱体','detail_view'=>'跟拍箱轮滚过地砖']);
        foreach (['蓝色硬壳箱体','在玄关，在箱内放好衣物','拉出拉杆，将箱子推出家门','切到车站，推着箱子走向候车区','跟拍箱轮滚过地砖'] as $detail) {
            self::assertStringContainsString($detail, $suitcase);
        }
        foreach (['充电','装进包','掌心','书桌','插座','酒店'] as $unrelated) self::assertStringNotContainsString($unrelated, $suitcase);
        $unknown = $compile([]);
        self::assertStringContainsString('展示这件商品在日常生活中的实际用法', $unknown);
        foreach ([$cup, $unknown] as $prompt) {
            foreach (['插座','接口','插脚','充电','供电','移动电源','扑克牌','65W'] as $unsupported) {
                self::assertStringNotContainsString($unsupported, $prompt);
            }
        }
    }

    public function testDressTryOnKeepsTheSevenShotsAndRebindsGarmentPersonAndClaims(): void
    {
        $this->createCatalogDatabase('dress_try_on');
        $row = Templates::defaults()['pink-dress-try-on'];
        $ids = ['template','template:model'];
        $roles = ['product','model'];
        $approved = array_column($row['variables'], 'default', 'key')['approved_feature'];
        self::assertSame([[], []], CaseRemixReferenceRecipe::visionPlan($row, $ids, $roles, false));
        $input = ['case_remix'=>['id'=>$row['id'], 'version'=>$row['version'], 'asset_ids'=>$ids, 'asset_roles'=>$roles,
            'values'=>['approved_feature'=>$approved], 'brief_parts'=>json_encode(['核准特点：', ['field'=>'approved_feature']]),
            'brief_text'=>'核准特点：'.$approved], 'reference_images'=>['product','model'],
            'reference_assets'=>[['type'=>'image'],['type'=>'image']]];
        foreach ([1, 2] as $tenant) {
            $public = array_column(Templates::rows($tenant,true), null, 'id')[$row['id']];
            self::assertSame([true, ['approved_feature'], [15], '9:16', '768p'], [
                $public['builtin'], array_column($public['variables'],'key'), $public['story_durations'], $public['ratio'], $public['quality']]);
            $compiled = Templates::generation($tenant, 'video', $input);
            self::assertSame([$public['reference_url'], $public['model_reference_url']], $compiled['reference_images']);
            preg_match_all('/“([^”]+)”/u', $compiled['prompt'], $lines);
            self::assertCount(7, $lines[1]);
            foreach ($lines[1] as $line) self::assertStringContainsString($line, $row['source']['prompt']);
            self::assertStringNotContainsString('{{', $compiled['prompt']);
        }
        $reordered = $input;
        $reordered['case_remix']['asset_ids'] = array_reverse($ids);
        $reordered['case_remix']['asset_roles'] = array_reverse($roles);
        $compiled = Templates::generation(1, 'video', $reordered);
        self::assertSame([$public['model_reference_url'], $public['reference_url']], $compiled['reference_images']);
        self::assertStringContainsString('第1张参考图用于模特', $compiled['prompt']);
        self::assertStringContainsString('第2张参考图用于商品', $compiled['prompt']);
        self::assertStringNotContainsString('图1的完整服装', $compiled['prompt']);
        $swap = ['upload:garment', $ids[1]];
        [$fields,$refs] = CaseRemixReferenceRecipe::visionPlan($row, $swap, $roles, false);
        self::assertSame([0=>'product'], $refs);
        self::assertSame(['product_details','demo_action'], array_keys($fields));
        $garment = ['product_details'=>'深蓝色直筒牛仔裤', 'demo_action'=>'waistband'];
        $person = ['model_appearance'=>'银色短发分享者', 'model_styling'=>'白色上衣'];
        $render = static function (array $assets, array $facts, array $values) use ($row): string {
            return Templates::render(ProductModelTrialRecipe::prepare($row, $assets, $facts, true), $values);
        };
        $changed = $render($swap, $garment, $row['product_replacement_fallbacks']);
        self::assertStringContainsString('双手握住腰头两端', $changed);
        self::assertStringContainsString('深蓝色直筒牛仔裤', $changed);
        self::assertStringContainsString('浅粉色长袖翻领睡衣', $changed);
        foreach (['抹胸', '鱼尾', '蹲下来也不卡', '版型基本不会乱'] as $old) self::assertStringNotContainsString($old, $changed);
        $model = $render([$ids[0], 'upload:person'], $person, ['approved_feature'=>$approved]);
        self::assertStringContainsString('银色短发分享者', $model);
        self::assertStringContainsString('白色上衣', $model);
        self::assertStringContainsString('抹胸', $model);
        self::assertStringContainsString('蹲下来也不卡', $model);
        $both = $render(['upload:garment','upload:person'], $garment+$person, ['approved_feature'=>'双侧有口袋']);
        self::assertStringContainsString('“先直接上身试一下，双侧有口袋”', $both);
        self::assertStringNotContainsString('深棕色中分长卷发', $both);
        self::assertStringNotContainsString('转一圈抬抬手，版型基本不会乱', $both);
        self::assertStringNotContainsString('蹲下来也不卡', Templates::render($row, [], '只展示上身效果'));
        $this->expectExceptionMessage('请提供能看清款式的服装商品图');
        $render($swap, ['product_details'=>'白色运动鞋', 'demo_action'=>'unknown'], []);
    }

    public function testGarmentUnboxingKeepsTheThreeShotsAndReplacesTheGarmentAndPresenter(): void
    {
        $this->createCatalogDatabase('garment_unboxing');
        $id = GarmentTryOnRecipe::UNBOXING_ID;
        $row = Templates::defaults()[$id];
        $admin = array_column(Templates::rows(1,false),null,'id')[$id];
        Templates::save(1,$admin);
        $card = array_column(Templates::rows(1,true),null,'id')[$id];
        self::assertSame([10],$card['story_durations']);
        self::assertSame(['opening_line','try_on_line','closing_line'],array_column($card['variables'],'key'));
        $stockIds = ['template','template:model'];
        $roles = ['product','model'];
        self::assertSame([[],[]],CaseRemixReferenceRecipe::visionPlan($row,$stockIds,$roles,false));
        $parts = ['开箱台词：',['field'=>'opening_line'],' 试穿台词：',['field'=>'try_on_line'],' 结尾台词：',['field'=>'closing_line']];
        $defaults = array_column($card['variables'],'default','key');
        [$brief] = Templates::resolveBrief($admin,$parts,$defaults,[]);
        $request = ['case_remix'=>['id'=>$id,'version'=>$card['version'],'asset_ids'=>$stockIds,'asset_roles'=>$roles,
            'values'=>$defaults,'brief_parts'=>json_encode($parts),'brief_text'=>$brief],
            'reference_images'=>['product','model'],'reference_assets'=>[['type'=>'image'],['type'=>'image']]];
        $compiled = Templates::generation(1,'video',$request);
        self::assertSame([$card['reference_url'],$card['model_reference_url']],$compiled['reference_images']);
        self::assertSame(10,$compiled['duration']);
        foreach (['0–3秒','3–7秒','7–10秒','白色基础T恤','匹配剪辑','63°视角'] as $shot) {
            self::assertStringContainsString($shot,$compiled['prompt']);
        }
        foreach ($defaults as $line) self::assertStringContainsString($line,$compiled['prompt']);

        $swap = ['upload:garment',$stockIds[1]];
        [$garmentFields,$garmentRefs] = CaseRemixReferenceRecipe::visionPlan($row,$swap,$roles,false);
        self::assertSame(['product_details','demo_action','first_pose'],array_keys($garmentFields));
        self::assertSame([0=>'product'],$garmentRefs);
        [$modelFields,$modelRefs] = CaseRemixReferenceRecipe::visionPlan($row,[$stockIds[0],'upload:model'],$roles,false);
        self::assertSame(['model_appearance'],array_keys($modelFields));
        self::assertSame([1=>'model'],$modelRefs);
        $facts = ['product_details'=>'深蓝色直筒牛仔裤','demo_action'=>'waistband','first_pose'=>'pockets','model_appearance'=>'银色短发分享者'];
        $both = ProductModelTrialRecipe::prepare($row,['upload:garment','upload:model'],$facts,true);
        $alternate = Templates::render($both,$row['product_replacement_fallbacks']);
        foreach (['深蓝色直筒牛仔裤','双手握住腰头两端','单手插进服装原有的侧兜','银色短发分享者','白色基础T恤',
            $row['product_replacement_fallbacks']['closing_line']] as $line) self::assertStringContainsString($line,$alternate);
        foreach (['象牙白','乌黑色偏分长卷发','尺码和链接我置顶了','@image4','{{'] as $old) self::assertStringNotContainsString($old,$alternate);

        $request['case_remix']['asset_ids'] = $swap;
        $alternate = Templates::generation(1,'video',$request);
        self::assertStringContainsString($row['product_replacement_fallbacks']['closing_line'],$alternate['prompt']);
        self::assertStringNotContainsString($defaults['closing_line'],$alternate['prompt']);
    }

    public function testKitchenDrinkTastingFollowsTheCurrentPackageAndKeepsTheThreeShots(): void
    {
        $this->createCatalogDatabase('kitchen_drink_tasting');
        $id = DrinkTastingRecipe::ID;
        $row = Templates::defaults()[$id];
        $admin = array_column(Templates::rows(1, false), null, 'id')[$id];
        Templates::save(1, $admin);
        $card = array_column(Templates::rows(1, true), null, 'id')[$id];
        self::assertSame([10], $card['story_durations']);
        self::assertSame(['opening_line', 'closing_line'], array_column($card['variables'], 'key'));

        $stock = ['template', 'template:model'];
        $roles = ['product', 'model'];
        self::assertSame([[], []], CaseRemixReferenceRecipe::visionPlan($row, $stock, $roles, false));
        $parts = ['开场台词：', ['field'=>'opening_line'], ' 结尾台词：', ['field'=>'closing_line']];
        $values = array_column($card['variables'], 'default', 'key');
        [$brief] = Templates::resolveBrief($admin, $parts, $values, []);
        $request = [
            'case_remix'=>['id'=>$id, 'version'=>$card['version'], 'asset_ids'=>$stock, 'asset_roles'=>$roles,
                'values'=>$values, 'brief_parts'=>json_encode($parts), 'brief_text'=>$brief],
            'reference_images'=>['product', 'model'], 'reference_assets'=>[['type'=>'image'], ['type'=>'image']],
        ];
        $compiled = Templates::generation(1, 'video', $request);
        self::assertSame([$card['reference_url'], $card['model_reference_url']], $compiled['reference_images']);
        self::assertSame(10, $compiled['duration']);
        foreach (['0–3秒', '3–6秒', '6–10秒', '29°视角', '47°视角', '左侧窗户', '4500K', '拉开拉环',
            '冷凝水珠', '“嗯～”', $values['opening_line'], $values['closing_line']] as $direction) {
            self::assertStringContainsString($direction, $compiled['prompt']);
        }

        $swapped = ['upload:drink', $stock[1]];
        [$drinkFields, $drinkRefs] = CaseRemixReferenceRecipe::visionPlan($row, $swapped, $roles, false);
        self::assertSame(['product_details', 'brand_mark', 'demo_action', 'surface_detail'], array_keys($drinkFields));
        self::assertSame([0=>'product'], $drinkRefs);
        [$modelFields, $modelRefs] = CaseRemixReferenceRecipe::visionPlan($row, [$stock[0], 'upload:presenter'], $roles, false);
        self::assertSame(['model_appearance', 'model_styling'], array_keys($modelFields));
        self::assertSame([1=>'model'], $modelRefs);
        $request['case_remix']['asset_ids'] = $swapped;
        $estimate = Templates::generation(1, 'video', $request);
        self::assertStringContainsString($row['product_replacement_fallbacks']['closing_line'], $estimate['prompt']);
        self::assertStringNotContainsString($values['closing_line'], $estimate['prompt']);

        $both = ProductModelTrialRecipe::prepare($row, ['upload:drink', 'upload:presenter'], [
            'product_details'=>'透明塑料瓶，金色旋盖，金色标签',
            'brand_mark'=>'清楚可见的矿泉水字样',
            'demo_action'=>'screw_cap', 'surface_detail'=>'dry',
            'model_appearance'=>'短发成年分享者', 'model_styling'=>'浅蓝色衬衫',
        ], true);
        $alternate = Templates::render($both, $row['product_replacement_fallbacks']);
        foreach (['拧开瓶盖', '透明塑料瓶', '矿泉水字样', '浅蓝色衬衫', '短发成年分享者'] as $direction) {
            self::assertStringContainsString($direction, $alternate);
        }
        foreach (['LEMON & BUBBLE', '柠檬', '冷凝水珠', '拉环', '黑色细肩带背心', '@image2', '{{', $values['closing_line']] as $old) {
            self::assertStringNotContainsString($old, $alternate);
        }
        self::assertStringContainsString('包装原有的吸管', DrinkTastingRecipe::drink('straw', true));
        self::assertStringContainsString('敞开的杯沿', DrinkTastingRecipe::drink('open_cup', true));
    }

    public function testTumblerUsesTheCurrentCupOpeningAndKeepsItsSpokenLines(): void
    {
        $row = Templates::defaults()[ProductModelTrialRecipe::TUMBLER];
        $roles = ['product', 'model'];
        $original = ['template', 'template:model'];
        $compile = static function (array $ids, array $facts) use ($row): string {
            return Templates::render(ProductModelTrialRecipe::prepare($row, $ids, $facts, true), []);
        };
        self::assertSame([[], []], CaseRemixReferenceRecipe::visionPlan($row, $original, $roles, false));
        $default = $compile($original, []);
        $newCup = ['upload:cup', 'template:model'];
        [$fields, $refs] = CaseRemixReferenceRecipe::visionPlan($row, $newCup, $roles, false);
        self::assertSame([0=>'product'], $refs);
        self::assertArrayHasKey('demo_action', $fields);
        $cupFacts = ['product_details'=>'蓝色陶瓷直筒杯', 'demo_action'=>'open_rim'];
        $cup = $compile($newCup, $cupFacts);
        $personFacts = ['model_appearance'=>'短发分享者', 'model_styling'=>'白色衬衣'];
        $model = $compile(['template', 'upload:model'], $personFacts);
        $both = $compile(['upload:cup', 'upload:model'], $cupFacts + $personFacts);
        foreach ([$default, $cup, $model, $both] as $prompt) {
            preg_match_all('/“([^”]+)”/u', $prompt, $matches);
            self::assertStringContainsString(implode('', $matches[1]), $row['source']['prompt']);
            self::assertCount(3, $matches[1]);
            self::assertStringNotContainsString('{{', $prompt);
        }
        foreach ([$cup, $both] as $changed) {
            self::assertStringContainsString('蓝色陶瓷直筒杯', $changed);
            self::assertStringContainsString('敞开的杯沿', $changed);
            foreach (['LUMORA', '郁金香', '吸管', '侧把'] as $old) self::assertStringNotContainsString($old, $changed);
        }
        foreach ([$model, $both] as $changed) {
            self::assertStringContainsString('短发分享者', $changed);
            self::assertStringContainsString('白色衬衣', $changed);
            self::assertStringNotContainsString('黑色贴身背心', $changed);
        }
        self::assertStringContainsString('黑色贴身背心', $cup);
        self::assertStringContainsString('LUMORA', $model);
        $this->expectExceptionMessage('请提供能看清杯口或吸管的杯具参考图');
        $compile($newCup, ['product_details'=>'黑色耳机', 'demo_action'=>'unknown']);
    }

    public function testSelfieTrialKeepsItsDialogueAndUsesTheSelectedProductAndModel(): void
    {
        $this->createCatalogDatabase('selfie_trial');
        $id = \app\common\service\case_gallery\ProductModelTrialRecipe::SELFIE;
        $row = Templates::defaults()[$id];
        $ids = ['template', 'template:model'];
        $roles = ['product', 'model'];
        $input = ['case_remix'=>['id'=>$id, 'version'=>$row['version'], 'asset_ids'=>$ids, 'asset_roles'=>$roles,
            'values'=>[], 'brief_text'=>$row['brief'], 'brief_parts'=>json_encode([$row['brief']], JSON_THROW_ON_ERROR)],
            'reference_images'=>['product','model'], 'reference_assets'=>[['type'=>'image'],['type'=>'image']]];
        $lines = ['「今天我想聊聊……」','「哇！」','「算了，先聊这个吧。」'];
        foreach ([1, 2] as $tenant) {
            $public = array_column(Templates::rows($tenant, true), null, 'id')[$id];
            self::assertSame(['电商广告','3:4','768p',10,'minimax-h3'],
                [$public['category'],$public['ratio'],$public['quality'],$public['duration'],$public['preferred_model_code']]);
            $compiled = Templates::generation($tenant, 'video', $input, false, $brief, 1);
            self::assertSame([$public['reference_url'],$public['model_reference_url']], array_column($compiled['reference_assets'], 'uri'));
            self::assertStringNotContainsString('通过黑色吸管喝一口', $compiled['prompt']);
            preg_match_all('/「[^」]+」/u', $compiled['prompt'], $dialogue);
            self::assertSame($lines, $dialogue[0]);
        }
        $render = static function (array $ids, array $facts) use ($row): string {
            return Templates::render(\app\common\service\case_gallery\ProductModelTrialRecipe::prepare($row, $ids, $facts, true), []);
        };
        $product = $render(['upload:new', $ids[1]], ['product_details'=>'银色头戴式耳机','demo_action'=>'headphones']);
        foreach (['银色头戴式耳机','戴到双耳','米色针织开衫','左侧横穿到右侧','向下闪躲', ...$lines] as $expected) {
            self::assertStringContainsString($expected, $product);
        }
        foreach (['吸管','饮料','青柠','吞咽','{{'] as $previous) self::assertStringNotContainsString($previous, $product);
        $sampleRow = array_replace($row, ['adapt_builtin_product'=>false]);
        $model = Templates::render(\app\common\service\case_gallery\ProductModelTrialRecipe::prepare($sampleRow, [$ids[0], 'upload:new'], ['model_appearance'=>'成年男性，棕色短发','model_styling'=>'白衬衫'],true),[]);
        foreach (['棕色短发','白衬衫','青柠切片','喝一口', ...$lines] as $expected) self::assertStringContainsString($expected, $model);
        self::assertStringNotContainsString('开衫', $model);
        $this->expectException(InvalidArgumentException::class);
        Templates::generation(1, 'video', $input + ['duration'=>15]);
    }

    public function testStreetHoverPreservesTheTimingAndUsesOnlyTheSelectedReferences(): void
    {
        $this->createCatalogDatabase('street_hover');
        $id = \app\common\service\case_gallery\ProductModelTrialRecipe::HOVER;
        $row = Templates::defaults()[$id];
        $ids = ['template', 'template:model'];
        $roles = ['product', 'model'];
        $timeline = ['0–2秒','2–3秒','3–4秒','4–9秒','9–11秒','11–15秒'];
        $input = ['case_remix'=>['id'=>$id,'version'=>1,'asset_ids'=>$ids,'asset_roles'=>$roles,'values'=>[],
            'brief_text'=>$row['brief'],'brief_parts'=>json_encode([$row['brief']], JSON_THROW_ON_ERROR)],
            'reference_images'=>['',''],'reference_assets'=>[['type'=>'image'],['type'=>'image']]];
        foreach ([1, 2] as $tenant) {
            $compiled = Templates::generation($tenant, 'video', $input, true, $brief, 1);
            $public = array_column(Templates::rows($tenant, true), null, 'id')[$id];
            self::assertSame([$public['reference_url'],$public['model_reference_url']], array_column($compiled['reference_assets'],'uri'));
            self::assertSame(['电商广告','minimax-h3','768p','3:4',15], [$public['category'],$public['preferred_model_code'],$public['quality'],$compiled['ratio'],$compiled['duration']]);
            preg_match_all('/\d+–\d+秒/u', $compiled['prompt'], $shots);
            self::assertSame($timeline, $shots[0]);
            foreach (['LIME HOUR','橘色搭带粗跟鞋','悬停在半空整整五秒','到第11秒时','无对白旁白','湿地脚步声'] as $phrase) {
                self::assertStringContainsString($phrase, $compiled['prompt']);
            }
        }
        $compile = static function (array $ids, array $facts) use ($row): string {
            $prepared = \app\common\service\case_gallery\ProductModelTrialRecipe::prepare($row, $ids, $facts, true);
            return Templates::render($prepared, [], null, true, true, $facts);
        };
        $product = ['product_details'=>'银色包耳式耳机，宽头梁和皮质耳罩'];
        $model = ['model_appearance'=>'成年模特，黑色短发','model_styling'=>'白色夹克、牛仔裤和白色板鞋'];
        $changed = $compile(['upload:p',$ids[1]], $product);
        foreach (['耳机','橘色搭带粗跟鞋','商品底部没有手托着'] as $phrase) self::assertStringContainsString($phrase, $changed);
        foreach (['LIME','青柠','易拉罐','饮料','330 ml'] as $old) self::assertStringNotContainsString($old, $changed);
        $changed = $compile([$ids[0],'upload:m'], $model);
        foreach (['白色板鞋','黑色短发','LIME HOUR'] as $phrase) self::assertStringContainsString($phrase, $changed);
        foreach (['马尾','橘色','眼镜','短裙'] as $old) self::assertStringNotContainsString($old, $changed);
        $both = $compile(['upload:p','upload:m'], $product + $model);
        foreach (['白色板鞋','银色包耳式耳机','第11秒'] as $phrase) self::assertStringContainsString($phrase, $both);
        [$fields] = CaseRemixReferenceRecipe::visionPlan(array_replace($row,['reference_file_id'=>4]), $ids, $roles, false);
        self::assertSame(['product_details','brand_mark'], array_keys($fields));
        $this->expectException(InvalidArgumentException::class);
        Templates::generation(2, 'video', $input + ['duration'=>10]);
    }

    public function testKittenCallResolvesTheSpokenNameAndOnlyTheChangedReference(): void
    {
        $this->createCatalogDatabase('kitten_call');
        $id = \app\common\service\case_gallery\CatSnackCallRecipe::ID;
        $row = Templates::defaults()[$id];
        $parts = ['按上传商品和小猫参考制作15秒、3:4的小猫打电话讨零食视频。'."\n".'口播商品名称：',['field'=>'spoken_name'],'。'];
        $values = ['spoken_name'=>'小鱼饼干猫零食'];
        [$brief] = Templates::resolveBrief($row, $parts, $values, [], false);
        $ids = ['template','template:model'];
        $roles = ['product','model'];
        $input = ['case_remix'=>['id'=>$id,'version'=>$row['version'],'asset_ids'=>$ids,'asset_roles'=>$roles,'values'=>$values,
            'brief_text'=>$brief,'brief_parts'=>json_encode($parts,JSON_THROW_ON_ERROR)],
            'reference_images'=>['p','c'],'reference_assets'=>[['type'=>'image'],['type'=>'image']]];
        foreach ([1,2] as $tenant) {
            $out = Templates::generation($tenant,'video',$input,false,$display,1);
            self::assertStringNotContainsString('小鱼饼干猫零食',$display);
            self::assertStringNotContainsString('FISH BITES',$out['prompt']);
            preg_match_all('/“[^”]+”/u',$out['prompt'],$lines);
            self::assertCount(7,$lines[0]);
            $public = array_column(Templates::rows($tenant,true),null,'id')[$id];
            self::assertSame([$public['reference_url'],$public['model_reference_url']],array_column($out['reference_assets'],'uri'));
            self::assertSame('product_cat',$public['reference_profile']);
        }
        $compile = static function ($ids,$facts,$name='待识别商品名称') use (&$row,$parts): string {
            [$prepared,$brief,$values] = \app\common\service\case_gallery\CatSnackCallRecipe::prepare(
                $row,$parts,['spoken_name'=>$name],$facts,$ids,true);
            return Templates::render($prepared,$values,$brief,true,true,$facts);
        };
        $food = ['product_details'=>'蓝袋独立条装','spoken_name'=>'三文鱼猫条','ask_phrase'=>'cat_snack','table_display'=>'桌上摆着两袋蓝色猫条。'];
        $changed = $compile(['upload:p',$ids[1]], $food);
        foreach (['我能再吃一点三文鱼猫条吗','蓝袋','橘白短毛猫','早上不是刚吃过了'] as $expected) self::assertStringContainsString($expected,$changed);
        foreach (['FISH BITES','小鱼饼干','紫色爪印','待识别'] as $old) self::assertStringNotContainsString($old,$changed);
        self::assertStringContainsString('我能再吃一点小蓝条吗', $compile(['upload:p',$ids[1]],$food,'小蓝条'));
        $row['adapt_builtin_product'] = false;
        $cat = ['cat_appearance'=>'圆脸灰色短毛猫，绿色眼睛'];
        $changed = $compile([$ids[0],'upload:c'],$cat,'小鱼饼干猫零食');
        foreach (['圆脸灰色','FISH BITES','白色蕾丝围兜','粉色手机'] as $expected) self::assertStringContainsString($expected,$changed);
        self::assertStringNotContainsString('橘白',$changed);
        $toy = ['product_details'=>'绿色绒布逗猫球','spoken_name'=>'逗猫球','ask_phrase'=>'display'];
        $changed = $compile(['upload:p','upload:c'],$toy+$cat);
        foreach (['我可以再要一份逗猫球吗','圆脸灰色','早上不是刚要过了'] as $expected) self::assertStringContainsString($expected,$changed);
        foreach (['吃嘛','吃一点','小鱼饼干','橘白'] as $old) self::assertStringNotContainsString($old,$changed);
        [$fields] = CaseRemixReferenceRecipe::visionPlan(array_replace($row,['model_reference_file_id'=>7]),$ids,$roles,false);
        self::assertSame(['cat_appearance'],array_keys($fields));
        $this->expectException(InvalidArgumentException::class);
        $compile(['upload:p',$ids[1]],['product_details'=>'无法读出品名的包装']);
    }

    public function testLipstickFilmKeepsAllSevenShotsAndUsesOnlyTheSelectedProduct(): void
    {
        $this->createCatalogDatabase('lipstick_film');
        $row = Templates::defaults()[LipstickFilmRecipe::ID];
        $request = ['reference_images'=>['client-image'], 'generation_method'=>'omni_reference', 'case_remix'=>[
            'id'=>$row['id'], 'version'=>1, 'asset_ids'=>['template'], 'asset_roles'=>['product'],
            'values'=>[], 'brief_parts'=>json_encode([$row['brief']]), 'display_brief'=>$row['brief'],
        ]];
        foreach ([1,2] as $tenant) {
            $card = array_column(Templates::rows($tenant, true), null, 'id')[$row['id']];
            $out = Templates::generation($tenant, 'video', $request, true, $brief, 1);
            self::assertSame(['9:16',20,[20],[]], [$out['ratio'],$out['duration'],$card['story_durations'],$card['variables']]);
            self::assertSame([$card['reference_url']],$out['reference_images']);
            self::assertSame($card['reference_url'],$out['reference_assets'][0]['uri']);
            self::assertNotSame($card['preview_url'],$card['reference_url']);
            self::assertSame($row['brief'], $brief);
            preg_match_all('/^镜头.+?秒：.+$/mu', $row['source']['prompt'], $shots);
            self::assertCount(7, $shots[0]);
            foreach ($shots[0] as $shot) self::assertStringContainsString($shot, $out['prompt']);
            foreach (['暖砖红色','品牌区留白','Shop now →','黑色缎面睡袍'] as $text) self::assertStringContainsString($text, $out['prompt']);
            self::assertStringNotContainsString('CHANEL', $out['prompt']);
        }
        $observed = ['shade'=>'豆沙粉','bullet'=>'平切哑光膏体','packaging'=>'银色圆管、透明盖','brand_mark'=>'ROSE'];
        foreach ([[$row,['upload:9']], [array_replace($row,['reference_file_id'=>9]),['template']]] as [$template,$ids]) {
            [$schema,$images] = CaseRemixReferenceRecipe::visionPlan($template,$ids,['product'],false);
            self::assertSame(['product'],$images);
            self::assertSame(array_keys($observed),array_keys($schema));
            $text = $template['story'].LipstickFilmRecipe::directions($template,$row,$ids,$observed,true);
            foreach ($observed as $fact) self::assertStringContainsString($fact,$text);
            foreach (['砖红','金色管身','黑色外壳','CHANEL'] as $old) self::assertStringNotContainsString($old,$text);
        }
        $wide = Templates::generation(1, 'video', $request + ['ratio'=>'16:9']);
        self::assertSame('16:9', $wide['ratio']);
        self::assertStringNotContainsString('9:16', $wide['prompt']);
        foreach ([['duration'=>10],['generation_method'=>'image_to_video']] as $incompatible) {
            try {
                Templates::generation(1,'video',array_replace($request,$incompatible));
                self::fail('Expected an incompatible video spec to be rejected');
            } catch (InvalidArgumentException $error) {
                self::assertStringContainsString('请选择', $error->getMessage());
            }
        }
        $this->expectExceptionMessage('能看清膏体颜色');
        LipstickFilmRecipe::directions($row,$row,['upload:9'],['packaging'=>'未开盖'],true);
    }

    public function testBillboardUsesTwoOrderedReferencesAndKeepsTheFinishedPosterOutOfGeneration(): void
    {
        $this->createCatalogDatabase('billboard_poster');
        $row = Templates::defaults()[BillboardPosterRecipe::ID];
        $ids = ['template','template:model'];
        $roles = ['product','model'];
        $request = ['reference_images'=>['client-product','client-person'], 'case_remix'=>[
            'id'=>$row['id'], 'version'=>1, 'asset_ids'=>$ids, 'asset_roles'=>$roles, 'values'=>[],
            'brief_parts'=>json_encode([$row['brief']]), 'display_brief'=>$row['brief'],
        ]];
        foreach ([1,2] as $tenant) {
            $card = array_column(Templates::rows($tenant, true), null, 'id')[$row['id']];
            self::assertSame(['品牌广告','9:16','1k',[]], [$card['category'],$card['ratio'],$card['quality'],$card['variables']]);
            $output = Templates::generation($tenant, 'image', $request, true, $brief, 1);
            self::assertSame([$card['reference_url'],$card['model_reference_url']], $output['reference_images']);
            self::assertNotContains($card['preview_url'], $output['reference_images']);
            self::assertSame($card['brief'], $brief);
            foreach (['RIGHT arm','LEFT edge','BLACK FRIDAY','VOLTA','短深棕发'] as $value) self::assertStringContainsString($value,$output['prompt']);
        }
        $replacement = ['product_details'=>'蓝色方形相机','palette'=>'宝蓝色','grip'=>'托住机身底部','portrait'=>'银色短发，蓝色上衣'];
        foreach ([[['upload:p',$ids[1]],[0=>'product'],true,false], [[$ids[0],'upload:m'],[1=>'model'],false,true],
            [['upload:p','upload:m'],$roles,true,true]] as [$selected,$changed,$product,$model]) {
            [$schema,$references] = CaseRemixReferenceRecipe::visionPlan($row, $selected, $roles, false);
            self::assertSame($changed,$references);
            $facts = array_intersect_key($replacement,$schema);
            $text = BillboardPosterRecipe::directions($row,$row,$selected,$facts,true);
            self::assertSame(!$product,str_contains($text,'VOLTA'));
            self::assertSame($product,str_contains($text,'广告牌顶角留空'));
            self::assertSame($product,str_contains($text,'蓝色方形相机'));
            self::assertSame($model,str_contains($text,'银色短发'));
            self::assertSame(!$model,str_contains($text,'短深棕发'));
        }
        $custom = array_replace($row, ['reference_file_id'=>12,'model_reference_file_id'=>13]);
        self::assertSame($roles,BillboardPosterRecipe::visionPlan($custom,$ids)[1]);
        foreach ([[['template:model','template'],['model','product']], [['template'],['product']],
            [[...$ids,'upload:preview'],[...$roles,'extra']]] as [$badIds,$badRoles]) {
            try {
                CaseRemixReferenceRecipe::referenceRoles($badIds,$badRoles,$row);
                self::fail('Expected exactly two ordered image roles');
            } catch (InvalidArgumentException $error) {
                self::assertSame('请依次选择商品图和人物图',$error->getMessage());
            }
        }
        $this->expectExceptionMessage('看清商品外形和配色');
        BillboardPosterRecipe::directions($custom,$row,$ids,[],true);
    }

    public function testPrimaryReferencesAllowSupplementalViewsThroughQuoteAndVisionPlanning(): void
    {
        $this->createCatalogDatabase('supplemental_references');
        $cards = array_column(Templates::rows(1, true), null, 'id');
        foreach (['london-time-freeze'=>'character', LipstickFilmRecipe::ID=>'product', HomeTravelRecipe::ID=>'product'] as $id=>$primary) {
            $row = Templates::defaults()[$id];
            self::assertTrue($cards[$id]['allow_supplemental_references']);
            $ids = [CaseRemixReferenceRecipe::TEMPLATE_IDS[$primary], 'upload:result:2', 'upload:result:3'];
            $roles = [$primary, 'extra', 'extra'];
            self::assertSame($roles, CaseRemixReferenceRecipe::referenceRoles($ids, $roles, $row));
            [$schema, $selected] = CaseRemixReferenceRecipe::visionPlan($row, $ids, $roles, false);
            self::assertSame($primary === 'product' ? $roles : [], $selected);
            self::assertSame($primary === 'character', $schema === []);
            $values = array_column($cards[$id]['variables'], 'default', 'key');
            $parts = array_map(static fn($s) => str_starts_with($s,'{{') ? ['field'=>substr($s,2,-2)] : $s,
                preg_split('/(\{\{\w+\}\})/', $row['brief'], -1, PREG_SPLIT_DELIM_CAPTURE));
            [$brief] = Templates::resolveBrief($row,$parts,$values,[]);
            $urls = [$cards[$id]['reference_url'], 'side.png', 'detail.png'];
            $request = ['case_remix'=>['id'=>$id, 'version'=>$cards[$id]['version'], 'asset_ids'=>$ids,
                'asset_roles'=>$roles, 'values'=>$values, 'brief_parts'=>json_encode($parts), 'brief_text'=>$brief],
                'reference_images'=>$urls, 'reference_assets'=>array_map(static fn($url)=>['type'=>'image','uri'=>$url,'role'=>'reference_image'], $urls),
                'generation_method'=>'omni_reference'];
            $output = Templates::generation(1,'video',$request,false,$display,1);
            self::assertSame($urls, $output['reference_images']);
            self::assertSame($urls, array_column($output['reference_assets'],'uri'));
            self::assertStringContainsString('后续参考图', $output['prompt']);
        }
    }

    public function testNycFashionUsesTheCharacterPhotoForIdentityAcrossAllSevenLooks(): void
    {
        $this->createCatalogDatabase('nyc_character');
        $id = 'nyc-crosswalk-fashion';
        $row = Templates::defaults()[$id];
        $public = array_column(Templates::rows(1, true), null, 'id')[$id];
        self::assertSame([[], [15], '9:16', 'single_character'], [
            $public['variables'], $public['story_durations'], $public['ratio'], $public['reference_profile'],
        ]);
        $request = ['case_remix'=>['id'=>$id, 'version'=>$public['version'], 'asset_ids'=>['template:character'],
            'asset_roles'=>['character'], 'values'=>[], 'brief_parts'=>json_encode([$row['brief']]), 'brief_text'=>$row['brief']],
            'reference_images'=>['client.png'], 'reference_assets'=>[['type'=>'image', 'role'=>'reference_image']],
            'generation_method'=>'omni_reference', 'duration'=>15];
        $stock = Templates::generation(1, 'video', $request, true, $display, 1);
        self::assertSame([$public['reference_url']], $stock['reference_images']);
        self::assertSame($row['story'], $stock['prompt']);
        self::assertSame(7, preg_match_all('/^LOOK [1-7]\b/m', $stock['prompt']));
        $originalLooks = substr($row['source']['prompt'], strpos($row['source']['prompt'], 'LOOK 1'));
        $actualLooks = substr($stock['prompt'], strpos($stock['prompt'], 'LOOK 1'));
        self::assertStringContainsString('menswear for a male lead, womenswear for a female lead', $stock['prompt']);
        $menswearPattern = '/ For menswear, the center lead ([^.\n]+)\./';
        $looks = preg_split('/^LOOK [1-7]\b/m', $actualLooks);
        $menswearDetails = ['pink bow tie', 'silver metallic trousers', 'chocolate-brown trousers',
            'cuffed cargo trousers', 'rainbow-check short-sleeved shirt', 'brown belted trench coat', 'black Bermuda shorts'];
        foreach ($menswearDetails as $index => $detail) {
            self::assertSame(1, preg_match_all($menswearPattern, $looks[$index + 1], $matches));
            self::assertStringContainsString($detail, $matches[1][0]);
        }
        $womenswear = preg_replace($menswearPattern, '', $actualLooks);
        self::assertSame($originalLooks, str_replace('For womenswear, the center lead', 'Center woman', $womenswear));
        $request['case_remix']['asset_ids'] = ['upload:result:1', 'upload:result:2'];
        $request['case_remix']['asset_roles'] = ['character', 'extra'];
        $request['reference_images'] = ['face.png', 'profile.png'];
        $request['reference_assets'] = array_map(static fn($uri) => ['type'=>'image', 'role'=>'reference_image', 'uri'=>$uri], $request['reference_images']);
        $extra = Templates::generation(1, 'video', $request);
        self::assertSame($request['reference_images'], $extra['reference_images']);
        self::assertSame($stock['prompt'], $extra['prompt']);
        self::assertStringContainsString('the adult in the first character reference image, of any gender', $extra['prompt']);
        self::assertStringNotContainsString('Center woman', $extra['prompt']);
        $wide = Templates::generation(1, 'video', $request + ['ratio'=>'16:9']);
        self::assertSame('16:9', $wide['ratio']);
        self::assertSame(str_replace('vertical 9:16 ', '', $stock['prompt']), $wide['prompt']);
    }

    public function testLondonTimeFreezeUsesOneCharacterPhotoAndKeepsAllSixBeats(): void
    {
        $this->createCatalogDatabase('london_character');
        $category = Categories::save(1, ['name'=>'剧情带货']);
        $defs = Templates::defaults();
        $row = $defs['london-time-freeze'];
        $request = ['case_remix'=>['id'=>$row['id'],'version'=>$row['version'],'asset_ids'=>['template:character'],'asset_roles'=>['character'],
            'values'=>[], 'brief_parts'=>json_encode([$row['brief']]),'brief_text'=>$row['brief']],
            'reference_images'=>['client.png'], 'reference_assets'=>[['type'=>'image','role'=>'reference_image']],
            'generation_method'=>'omni_reference','duration'=>10];
        foreach ([1,2] as $tenant) {
            $public = array_column(Templates::rows($tenant,true),null,'id')[$row['id']];
            if ($tenant === 1) self::assertSame($category,$public['category_id']);
            self::assertSame($tenant === 1 ? '剧情带货' : '品牌广告',$public['category']);
            self::assertSame([[],[10],'16:9'],[$public['variables'],$public['story_durations'],$public['ratio']]);
            $compiled = Templates::generation($tenant,'video',$request,true,$brief,1);
            self::assertSame($row['brief'],$brief);
            self::assertSame($row['story'],$compiled['prompt']);
            self::assertSame(6,preg_match_all('/^\d+\.\d–\d+\.\ds:/m',$compiled['prompt']));
            self::assertStringContainsString('no dialogue, no music.',$compiled['prompt']);
            self::assertSame([$public['reference_url']],$compiled['reference_images']);
            self::assertSame($compiled['reference_images'],array_column($compiled['reference_assets'],'uri'));
            self::assertSame('reference_image',$compiled['reference_assets'][0]['role']);
        }
        self::assertSame([[],[]],CaseRemixReferenceRecipe::visionPlan($row,['upload:result:1'],['character'],true));
        Db::name('tenant_file')->insert(['id'=>4,'tenant_id'=>1,'source'=>0,'type'=>10,'uri'=>'uploads/new-person.png','storage_scope'=>'tenant','storage_engine'=>'local','storage_domain'=>'','delete_time'=>0]);
        Templates::save(1,array_replace($row,['reference_file_id'=>4]));
        $request['case_remix']['version']++;
        $replaced = Templates::generation(1,'video',$request,true,$brief,1);
        self::assertStringEndsWith('/new-person.png',$replaced['reference_images'][0]);
        self::assertSame($compiled['prompt'],$replaced['prompt']);
        foreach ([[[],[]],[['template'],['product']],[['upload:result:1','upload:result:2'],['extra','character']]] as [$ids,$roles]) {
            try {
                CaseRemixReferenceRecipe::referenceRoles($ids,$roles,$row);
                self::fail('Exactly one character reference is required');
            } catch (InvalidArgumentException $error) {
                self::assertNotSame('',$error->getMessage());
            }
        }
        $this->expectExceptionMessage('支持人物参考图');
        Templates::generation(1,'video',array_replace($request,['generation_method'=>'image_to_video']));
    }

    public function testPalaceSkincareBindsBothPhotosAndPreservesTheFourDialogueBeats(): void
    {
        $this->createCatalogDatabase('palace_skincare');
        $row = Templates::defaults()[PalaceSkincareRecipe::ID];
        self::assertSame('ff60ac79a41740ba275058421b1a0e8b4fb6caec652b7643812923a3ea544100',hash('sha256',$row['source']['prompt']));
        self::assertSame(['spoken_name','approved_feature','product_details'], array_column($row['variables'], 'key'));
        $ids = ['template','template:detail'];
        $parts = [['field'=>'spoken_name'],'。',['field'=>'approved_feature']];
        $values = array_column($row['variables'],'default','key');
        [$brief] = Templates::resolveBrief($row,$parts,$values,[]);
        $params = ['case_remix'=>['id'=>$row['id'],'version'=>$row['version'],'brief_text'=>$brief,'asset_ids'=>$ids,
            'asset_roles'=>['product','detail'],'brief_parts'=>json_encode($parts),'values'=>$values],
            'reference_images'=>['p','d'],'reference_assets'=>[['type'=>'image'],['type'=>'image']]];
        foreach ([1,2] as $tenant) {
            $public = array_column(Templates::rows($tenant,true),null,'id')[$row['id']];
            self::assertSame(['电商广告','16:9',[21]],[$public['category'],$public['ratio'],$public['story_durations']]);
            self::assertSame(['spoken_name','approved_feature'], array_column($public['variables'], 'key'));
            $out = Templates::generation($tenant,'video',$params,true,$display,1);
            self::assertSame([$public['reference_url'],$public['model_reference_url']],array_column($out['reference_assets'],'uri'));
            self::assertSame(21,$out['duration']);
            foreach (['0–4秒','4–9秒','9–17秒','17–21秒','比树皮还干','皮肤怎么回事','皇上心头好','姐姐还坐得稳吗','魔性笑声'] as $beat) self::assertStringContainsString($beat,$out['prompt']);
            foreach (['1 周','轮廓立现','{{'] as $old) self::assertStringNotContainsString($old,$out['prompt']);
        }
        $compile = static function (array $ids, array $facts, bool $newProduct, array $values) use ($row,$parts): array {
            [$prepared,$brief,$values] = PalaceSkincareRecipe::prepare($row,$parts,$values,$facts,$newProduct,$ids,true);
            $prompt = Templates::render($prepared,$values,$brief);
            preg_match_all('/^【.+$/mu',$prompt,$match);
            return $match[0];
        };
        $base = $compile($ids,[],false,$values);
        self::assertCount(4,$base);
        self::assertStringContainsString('指尖轻挑乳白色膏体',$base[2]);
        $detail = ['detail_match'=>'compatible','detail_view'=>'罐底压有一圈细纹'];
        $closeup = $compile(['template','upload:detail'],$detail,false,$values);
        self::assertSame([2],array_keys(array_diff_assoc($closeup,$base)));
        self::assertStringContainsString('罐底压有一圈细纹',$closeup[2]);
        self::assertStringNotContainsString('膏体',$closeup[2]);
        self::assertStringNotContainsString('膏体',$compile(['template'],[],false,$values)[2]);
        $manual = $compile(['template','upload:detail'],$detail,false,array_replace($values,['approved_feature'=>'可替换内胆']));
        self::assertStringContainsString('可替换内胆。',$manual[2]);
        $facts = ['spoken_name'=>'精华液','product_kind'=>'skincare','presentation'=>'handheld','product_details'=>'透明瓶身与白色滴管盖'];
        $replacement = $row['product_replacement_fallbacks'];
        $new = $compile(['upload:product','upload:dropper'],$facts+['detail_match'=>'compatible','detail_view'=>'瓶口的玻璃滴管'],true,$replacement);
        self::assertSame([2],array_keys(array_diff_assoc($new,$base)));
        foreach (['精华液','透明瓶身','瓶口的玻璃滴管','皇上心头好'] as $text) self::assertStringContainsString($text,$new[2]);
        self::assertStringContainsString('贵妃说：“姐姐瞧，我用的就是精华液。在这冷宫，本宫也依旧是皇上心头好。”',$new[2]);
        foreach (['面霜','蓝色','银色','膏体','鱼子酱','不添加','{{'] as $old) self::assertStringNotContainsString($old,implode('', $new));
        $set = $compile(['upload:set'],array_replace($facts,['presentation'=>'placed','product_details'=>'金色礼盒']),true,$replacement);
        self::assertSame([2],array_keys(array_diff_assoc($set,$base)));
        self::assertStringContainsString('侧身让开',$set[2]);
        self::assertStringNotContainsString('滴管',$set[2]);
        $unclearDetail = $compile(['template','upload:detail'], ['detail_view'=>'不可确认的细节'],false,$values);
        self::assertStringNotContainsString('不可确认的细节',$unclearDetail[2]);
        $this->expectExceptionMessage('商品细节图与主图不一致');
        $compile(['template','upload:other'],['detail_match'=>'different'],false,$values);
    }

    public function testPalaceSkincareChecksProductKindOnSubmissionEvenWithAManualName(): void
    {
        $row = Templates::defaults()[PalaceSkincareRecipe::ID];
        $parts = [['field'=>'spoken_name']];
        $values = ['spoken_name'=>'手填面霜','approved_feature'=>'不添加'];
        [$quoted] = PalaceSkincareRecipe::prepare($row,$parts,$values,[],true,['upload:product'],false);
        self::assertSame(21,$quoted['duration']);
        foreach (['other'=>'仅适用于护肤品','unclear'=>'无法确认护肤品类别',''=>'无法确认护肤品类别'] as $kind=>$message) {
            try {
                PalaceSkincareRecipe::prepare($row,$parts,$values,['product_kind'=>$kind,'product_details'=>'黑色灯杆'],
                    true,['upload:product'],true);
                self::fail('A typed name must not override the category in the photo');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString($message,$e->getMessage());
            }
        }
    }

    public function testPalaceSkincarePreservesTenantDialogueWhenInliningOldSlots(): void
    {
        $this->createCatalogDatabase('palace_skincare_saved');
        $defs = Templates::defaults();
        $id = PalaceSkincareRecipe::ID;
        $saved = $defs[$id];
        $saved['version'] = 6;
        $saved['name'] = '本店护肤好物';
        $saved['story'] = str_replace(['她拿起护肤品，将包装正面转向镜头。','这后位，姐姐还坐得稳吗？'],
            ['{{reveal_action}}','{{closing_line}}'], $saved['story']);
        $saved['variables'][] = ['key'=>'reveal_action','label'=>'展示','default'=>'贵妃优雅地拿起蓝色面霜罐，将罐身转向镜头，银盖映出窗光。'];
        $saved['variables'][] = ['key'=>'closing_line','label'=>'压轴对白','default'=>'姐姐，何不坐下喝杯茶？'];
        Db::name('tenant_config')->insert(['tenant_id'=>1,'type'=>'case_gallery_remix','name'=>$id,'value'=>json_encode($saved,JSON_THROW_ON_ERROR)]);
        $row = Templates::find(1,$id,$defs);
        self::assertSame(7,$row['version']);
        self::assertSame($defs[$id]['variables'],$row['variables']);
        self::assertSame('本店护肤好物',$row['name']);
        self::assertStringContainsString('姐姐，何不坐下喝杯茶？',$row['story']);
        self::assertStringNotContainsString('蓝色面霜罐',$row['story']);
        self::assertSame($id,Templates::save(1,$row));
        $reopened = Templates::find(1,$id,$defs);
        self::assertSame($row['story'],$reopened['story']);
        self::assertSame($row['variables'],$reopened['variables']);
        self::assertSame(8,$reopened['version']);
        self::assertSame($defs[$id],Templates::find(2,$id,$defs));
    }

    public function testRunningShoeUsesPairedProductPhotosAndCompilesFourTimedVoiceLines(): void
    {
        $this->createCatalogDatabase('shoe_unboxing');
        $row = Templates::defaults()[RunningShoeRecipe::ID];
        self::assertSame('7bebc711661ca7ea434192a18692608c80ae3057d79352fefefa5c920fb3b2a6', hash('sha256', $row['source']['prompt']));
        self::assertSame(['spoken_name','approved_feature','product_details'], array_column($row['variables'], 'key'));
        self::assertSame(4, substr_count($row['story'], '口播：“'));
        $parts = preg_split('/(\{\{[a-z_]+\}\})/', $row['brief'], -1, PREG_SPLIT_DELIM_CAPTURE);
        $parts = array_map(static fn($p) => str_starts_with($p, '{{') ? ['field'=>substr($p,2,-2)] : $p, $parts);
        $values = array_column($row['variables'],'default','key');
        [$brief] = Templates::resolveBrief($row,$parts,$values,[]);
        $ids = ['template','template:detail'];
        $roles = ['product','detail'];
        $request = ['case_remix'=>['id'=>$row['id'],'version'=>$row['version'],'brief_text'=>$brief,'asset_ids'=>$ids,
            'asset_roles'=>$roles,'brief_parts'=>json_encode($parts,JSON_THROW_ON_ERROR),'values'=>$values],
            'reference_images'=>['p','d'],'reference_assets'=>[['type'=>'image'],['type'=>'image']]];
        foreach ([1,2] as $tenant) {
            $public = array_column(Templates::rows($tenant,true),null,'id')[$row['id']];
            self::assertSame(['电商广告','9:16',[22]],[$public['category'],$public['ratio'],$public['story_durations']]);
            $out = Templates::generation($tenant,'video',$request,true,$display,1);
            self::assertSame([$public['reference_url'],$public['model_reference_url']],$out['reference_images']);
            self::assertSame($out['reference_images'],array_column($out['reference_assets'],'uri'));
            self::assertSame(22,$out['duration']);
            self::assertSame(4,substr_count($out['prompt'],'口播：“'));
            foreach (['0–3秒','3–12秒','12–17秒','17–21秒','21–22秒','掀开素色鞋盒','鞋跟','原地踮脚','点赞','粉蓝渐变'] as $text) self::assertStringContainsString($text,$out['prompt']);
            foreach (['不伤膝盖','模特图','{{'] as $old) self::assertStringNotContainsString($old,$out['prompt']);
        }
        self::assertSame([[],[]],ProductDetailReferences::visionPlan($row,$ids,$roles,false));
        [$fields,$images] = ProductDetailReferences::visionPlan($row,['template','upload:detail'],$roles,false);
        self::assertSame($roles,$images);
        self::assertSame(['detail_match','detail_view'],array_keys($fields));
        $detailRequest = $request;
        $detailRequest['case_remix']['asset_ids'][1] = 'upload:detail';
        $quoteRequest = Templates::generation(1,'video',$detailRequest,false);
        self::assertSame($out['prompt'],$quoteRequest['prompt']);
        $replacement = $row['product_replacement_fallbacks'];
        [$prepared,$edited,$resolved] = RunningShoeRecipe::prepare($row,$parts,$replacement,
            ['spoken_name'=>'黑色皮鞋','product_details'=>'黑色皮面和银色系带孔','product_kind'=>'shoe'],true,true);
        $prompt = Templates::render($prepared,$resolved,$edited);
        self::assertSame(4,substr_count($prompt,'口播：“'));
        foreach (['黑色皮鞋','黑色皮面和银色系带孔','塑胶跑道'] as $text) self::assertStringContainsString($text,$prompt);
        foreach (['粉蓝','网眼','不伤膝盖','不添加','待识别','{{'] as $old) self::assertStringNotContainsString($old,$prompt);
        $request['case_remix']['asset_ids'][0] = 'upload:product';
        $this->expectExceptionMessage('更换商品主图后，请移除旧细节图或选择新的商品细节图');
        Templates::generation(1,'video',$request,false);
    }

    public function testShoeDetailCloseupChangesOnlyItsShotAndRespectsEditedVoiceover(): void
    {
        $row = Templates::defaults()[RunningShoeRecipe::ID];
        $parts = [['field'=>'spoken_name'], '，', ['field'=>'approved_feature']];
        $defaults = array_column($row['variables'], 'default', 'key');
        $detail = ['detail_match'=>'compatible','detail_view'=>'鞋跟缝着两排白线'];
        $compile = static function (array $parts, array $values, array $facts, bool $productChanged = false) use ($row): array {
            [$prepared,$brief,$resolved] = RunningShoeRecipe::prepare($row,$parts,$values,$facts,$productChanged,true);
            preg_match_all('/^【.+$/mu', Templates::render($prepared,$resolved,$brief), $scenes);
            return $scenes[0];
        };
        $base = $compile($parts,$defaults,[]);
        $closeup = $compile($parts,$defaults,$detail);
        self::assertCount(5,$base);
        self::assertSame([1],array_keys(array_diff_assoc($base,$closeup)));
        self::assertStringContainsString($detail['detail_view'],$closeup[1]);
        self::assertSame($base,$compile($parts,$defaults,['detail_match'=>'compatible']));
        $feature = '鞋垫可取出';
        $manual = $compile([$parts[0],'，',$feature],array_replace($defaults,['approved_feature'=>$feature]),$detail);
        self::assertStringContainsString($feature.'。',$manual[1]);
        self::assertStringContainsString($detail['detail_view'],$manual[1]);
        $renamed = $compile(['晨跑款','，',$parts[2]],array_replace($defaults,['spoken_name'=>'晨跑款']),[]);
        self::assertSame([0],array_keys(array_diff_assoc($base,$renamed)));
        self::assertStringContainsString('晨跑款',$renamed[0]);

        $main = ['spoken_name'=>'系带跑鞋','product_details'=>'黑色鞋身配银色鞋带孔','product_kind'=>'shoe'];
        $single = $compile($parts,$row['product_replacement_fallbacks'],$main,true);
        $paired = $compile($parts,$row['product_replacement_fallbacks'],$main+$detail,true);
        self::assertSame([1],array_keys(array_diff_assoc($paired,$single)));
        self::assertStringContainsString($main['product_details'],$single[1]);
        self::assertStringContainsString('掀开素色鞋盒',$single[0]);
        self::assertSame(array_slice($base,2),array_slice($single,2));
        $this->expectExceptionMessage('商品细节图与主图不一致');
        $compile($parts,$defaults,['detail_match'=>'different','detail_view'=>'背包拉链']);
    }

    public function testShoeSpokenCopyFitsTheDetailShotWithAManualSellingPoint(): void
    {
        $row = Templates::defaults()[RunningShoeRecipe::ID];
        $parts = [['field'=>'spoken_name'], '。', ['field'=>'approved_feature']];
        $values = ['spoken_name'=>'白色休闲鞋', 'approved_feature'=>'纯白配色，防水鞋面易打理'];
        $facts = ['product_kind'=>'casual_shoe', 'product_details'=>'白色系带鞋，鞋面拼接',
            'detail_match'=>'compatible', 'detail_view'=>'鞋侧有银色小字，后跟有一扇透明视窗'];
        [$prepared, $brief, $resolved] = RunningShoeRecipe::prepare($row, $parts, $values, $facts, true, true);
        $prompt = Templates::render($prepared, $resolved, $brief);
        preg_match_all('/口播：“([^”]+)”/u', $prompt, $voice);
        self::assertCount(4, $voice[1]);
        foreach ([[9,13], [32,40], [16,23], [14,20]] as $shot=>[$min,$max]) {
            $syllables = preg_match_all('/[\p{L}\p{N}]/u', $voice[1][$shot]);
            self::assertGreaterThanOrEqual($min, $syllables);
            self::assertLessThanOrEqual($max, $syllables);
        }
        self::assertStringContainsString($values['approved_feature'], $voice[1][1]);
        self::assertStringContainsString($facts['detail_view'], $voice[1][1]);
        self::assertStringContainsString('无新增口播', $prompt);
        preg_match_all('/口播：“([^”]+)”/u',Templates::render($row,[]),$preset);
        self::assertSame(array_slice($preset[1],2),array_slice($voice[1],2));
        self::assertStringContainsString('短距离慢跑', $prompt);
        foreach (['粉蓝','人行道','网眼'] as $old) self::assertStringNotContainsString($old, $prompt);

        $row['story'] = '【2–6秒 细节】口播：“{{approved_feature}}。”';
        [$shorter,$brief,$resolved] = RunningShoeRecipe::prepare($row, $parts, $values, $facts, true, true);
        preg_match('/口播：“([^”]+)”/u', Templates::render($shorter,$resolved,$brief), $short);
        $shortLine = $short[1];
        self::assertStringContainsString($values['approved_feature'], $shortLine);
        self::assertLessThanOrEqual(20, preg_match_all('/[\p{L}\p{N}]/u',$shortLine));
    }

    public function testShoeRecognitionFieldsFollowTheSelectedReferenceRoles(): void
    {
        $row = Templates::defaults()[RunningShoeRecipe::ID];
        $roles = ['extra','detail','product'];
        $ids = ['upload:extra','template:detail','template'];
        $plan = static fn(array $row, array $ids, array $roles, bool $enhance = false) =>
            CaseRemixReferenceRecipe::visionPlan($row,$ids,$roles,$enhance);
        self::assertSame([[],[]],$plan($row,$ids,$roles));
        [$detail,$refs] = $plan(array_replace($row,['model_reference_file_id'=>42]),$ids,$roles);
        self::assertSame(['detail_match','detail_view'],array_keys($detail));
        self::assertSame([1=>'detail',2=>'product'],$refs);
        [$main,$refs] = $plan(array_replace($row,['reference_file_id'=>17]),['template'],['product']);
        self::assertSame(['product_kind','spoken_name','product_details'],array_keys($main));
        self::assertSame(['product'],$refs);
        [$both,$refs] = $plan($row,['upload:extra','upload:detail','upload:main'],$roles,true);
        self::assertSame($detail+$main,$both);
        self::assertSame($roles,$refs);
    }

    public function testShoeOnlyAdmissionUsesTheMainImageEvenWithAnExplicitShoeName(): void
    {
        $row = Templates::defaults()[RunningShoeRecipe::ID];
        $values = ['spoken_name'=>'白色跑鞋','approved_feature'=>'不添加'];
        foreach (['other','unclear',''] as $kind) {
            try {
                RunningShoeRecipe::prepare($row,[['field'=>'spoken_name']],$values,
                    ['product_kind'=>$kind,'product_details'=>'帆布包身和肩带','detail_match'=>'compatible'],true,true);
                self::fail('A video request was prepared without a confirmed shoe main image');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString($kind === 'other' ? '仅适用于鞋类' : '未能看清鞋款',$e->getMessage());
            }
        }
        // Estimates run before image recognition.
        [$quote] = RunningShoeRecipe::prepare($row,[['field'=>'spoken_name']],$values,[],true,false);
        self::assertSame(22,$quote['duration']);
    }

    public function testSavedShoeScriptKeepsTenantCopyWhenInliningRetiredSlots(): void
    {
        $this->createCatalogDatabase('shoe_script_revision');
        $id = RunningShoeRecipe::ID;
        $defs = Templates::defaults();
        $saved = $defs[$id];
        $saved['version'] = 8;
        $saved['story'] = str_replace('先踮一下脚，再走几步，跟我沿跑道小跑一段。','{{trial_line}}',$saved['story']);
        $saved['variables'][] = ['key'=>'trial_line','label'=>'使用口播','default'=>'先走几步，再跟我跑到红线。'];
        Db::name('tenant_config')->insert(['tenant_id'=>1,'type'=>'case_gallery_remix','name'=>$id,'value'=>json_encode($saved,JSON_THROW_ON_ERROR)]);
        $row = Templates::find(1,$id,$defs);
        self::assertSame(9,$row['version']);
        self::assertSame($defs[$id]['variables'],$row['variables']);
        self::assertStringContainsString('口播：“先走几步，再跟我跑到红线。”',$row['story']);
        self::assertSame($id,Templates::save(1,$row));
        $reopened = Templates::find(1,$id,$defs);
        self::assertSame($row['story'],$reopened['story']);
        self::assertSame($row['variables'],$reopened['variables']);
        self::assertSame(10,$reopened['version']);
        self::assertSame($defs[$id],Templates::find(2,$id,$defs));
    }

    public function testKitchenUnpackingKeepsTheSampleAndResolvesOnlyConfirmedProductClaims(): void
    {
        $this->createCatalogDatabase('mango_unpacking');
        $row = Templates::defaults()[KitchenUnpackingRecipe::ID];
        $parts = ['按上传商品图制作22秒、3:4的生活分享开袋视频。'."\n".'商品简称：',['field'=>'spoken_name'],
            '；真实特点：',['field'=>'approved_feature'],'。'];
        $values = ['spoken_name'=>'芒果干','approved_feature'=>'厚切果肉、柔韧有嚼劲'];
        [$baseBrief] = Templates::resolveBrief($row,$parts,$values,[],false);
        $ids = ['template','template:model'];
        $roles = ['product','model'];
        $params = ['case_remix'=>['id'=>$row['id'],'version'=>$row['version'],'brief_text'=>$baseBrief,'asset_ids'=>$ids,
            'asset_roles'=>$roles,'brief_parts'=>json_encode($parts,JSON_THROW_ON_ERROR),'values'=>$values],
            'reference_images'=>['p','m'],'reference_assets'=>[['type'=>'image'],['type'=>'image']]];
        self::assertStringContainsString('【11–22秒】',$row['source']['prompt']);
        foreach ([1,2] as $tenant) {
            $public = array_column(Templates::rows($tenant,true),null,'id')[$row['id']];
            self::assertSame(['电商广告','wan-3-0-video','720p','3:4',22],[$public['category'],$public['preferred_model_code'],$public['quality'],$public['ratio'],$public['duration']]);
            $out = Templates::generation($tenant,'video',$params,true,$display,1);
            self::assertSame(22, $out['duration']);
            self::assertSame([22], $public['story_durations']);
            self::assertSame($baseBrief,$display);
            self::assertSame([$public['reference_url'],$public['model_reference_url']],array_column($out['reference_assets'],'uri'));
            foreach (['【0–11秒】','置物架','慢慢转动','撕开封条','轻轻弯折','【11–22秒】','实际纹理与色泽','闻一下','轻咬一口','咀嚼后自然点头','白色小碟','与打开的袋子同框','缓慢推近','无刮脸、揉脸、护肤动作','环境声与包装声自然'] as $text) self::assertStringContainsString($text,$out['prompt']);
            self::assertStringNotContainsString('10秒',$out['prompt']);
        }
        $compile = static function (array $ids, array $facts, array $values) use ($row,$parts): string {
            $prepared = ProductModelTrialRecipe::prepare($row,$ids,$facts,true);
            [$brief,$values] = KitchenUnpackingRecipe::brief($row,$parts,$values,$facts,!in_array('template',$ids,true),true);
            return Templates::render($prepared,$values,$brief,true,true,$facts);
        };
        $replacement = ['product_details'=>'灰色皮质耳罩、银色宽头梁','spoken_name'=>'头戴耳机','demo_action'=>'headphones'];
        $changed = $compile(['upload:p',$ids[1]],$replacement,$row['product_replacement_fallbacks']);
        foreach (['头戴耳机','银色宽头梁','戴上耳机','浅金色'] as $text) self::assertStringContainsString($text,$changed);
        foreach (['芒果','MANGO','果肉','有嚼劲','咬','开袋','小碟','真实特点：','待识别'] as $old) self::assertStringNotContainsString($old,$changed);
        $model = ['model_appearance'=>'成年模特，黑色短卷发'];
        $changed = $compile([$ids[0],'upload:m'],$model,$values);
        foreach (['黑色短卷发','芒果干','柔韧有嚼劲','日常素色衬衫'] as $text) self::assertStringContainsString($text,$changed);
        self::assertStringNotContainsString('浅金色',$changed);
        $both = $compile(['upload:p','upload:m'],$replacement+$model,['spoken_name'=>'银耳机','approved_feature'=>'可调节头梁']);
        foreach (['银耳机','可调节头梁','黑色短卷发'] as $text) self::assertStringContainsString($text,$both);
        [$schema] = CaseRemixReferenceRecipe::visionPlan(array_replace($row,['model_reference_file_id'=>8]),$ids,$roles,false);
        self::assertSame(['model_appearance'],array_keys($schema));
        [$schema] = CaseRemixReferenceRecipe::visionPlan($row,['upload:p',$ids[1]],$roles,false);
        self::assertArrayNotHasKey('approved_feature',$schema);
        $this->expectException(InvalidArgumentException::class);
        Templates::generation(1,'video',$params+['duration'=>10]);
    }

    public function testSavedMangoShortCutUpgradesWithoutOverwritingATenantStoryboard(): void
    {
        $this->createCatalogDatabase('mango_revision');
        $id = KitchenUnpackingRecipe::ID;
        $latest = Templates::defaults()[$id];
        $oldStory = <<<'STORY'
10秒，3:4，柔和自然日光下的生活化厨房。出镜博主的面孔与发型：{{model_appearance}}。穿日常素色衬衫，袖口挽起便于操作。商品为{{spoken_name}}。商品外观：{{product_details}}。包装标识：{{brand_mark}}。
0–5秒，中近景。博主从置物架拿起商品，在镜头前转向正面。切到手部近景。{{opening_action}}
5–10秒，微距拍实际表面纹理和色泽。{{demo_action}} 镜头缓慢推近商品定格。
自然商业产品摄影，正面清楚、手部接触连续。只保留厨房环境与手上操作的同期声，无对白或旁白，无额外字幕或水印。
STORY;
        $legacy = array_replace($latest, ['version'=>5, 'duration'=>10, 'name'=>'门店开袋', 'story'=>$oldStory,
            'brief'=>str_replace('制作22秒', '制作10秒', $latest['brief']), 'quality'=>'768p', 'preferred_model_code'=>'minimax-h3']);
        unset($legacy['story_durations']);
        foreach ([1=>$legacy, 2=>array_replace($legacy, ['story'=>'本站自编的10秒镜头'])] as $tenant=>$saved) {
            Db::name('tenant_config')->insert(['tenant_id'=>$tenant, 'type'=>'case_gallery_remix', 'name'=>$id,
                'value'=>json_encode($saved, JSON_THROW_ON_ERROR)]);
        }
        $row = Templates::find(1, $id, Templates::defaults());
        self::assertSame([6, '门店开袋', 22, [22], 'wan-3-0-video', '720p', $latest['brief'], $latest['story']],
            [$row['version'], $row['name'], $row['duration'], $row['story_durations'], $row['preferred_model_code'],
                $row['quality'], $row['brief'], $row['story']]);
        $custom = Templates::find(2, $id, Templates::defaults());
        self::assertSame([5, 10, '本站自编的10秒镜头'], [$custom['version'], $custom['duration'], $custom['story']]);
        $this->expectExceptionMessage('请选择分镜支持的时长');
        Templates::save(1, array_replace($row, ['duration'=>10]));
    }

    public function testTenantCopyKeepsPrintedRatiosAndUsesTheSelectedCanvas(): void
    {
        $this->createCatalogDatabase('remix_canvas');
        $id = 'spatial-editorial-portrait';
        $row = Templates::defaults()[$id];
        $row['story'] = "Create a 9:16 premium editorial portrait poster. Aspect ratio: 9:16.\n标题为“画面比例为9:16。”\n图案按1:7绘制。";
        Db::name('tenant_config')->insert(['tenant_id'=>1, 'type'=>'case_gallery_remix', 'name'=>$id,
            'value'=>json_encode($row, JSON_THROW_ON_ERROR)]);
        $saved = Templates::find(1, $id, Templates::defaults());
        self::assertSame("Create a premium editorial portrait poster. \n标题为“画面比例为9:16。”\n图案按1:7绘制。", $saved['story']);
        foreach (Templates::defaults() as $builtin) {
            self::assertDoesNotMatchRegularExpression('/(?:画面比例为|秒[，、]|portrait orientation |Create a |一张\h*)\d+[:：]\d+|\d+[:：]\d+\h*(?:竖版|竖屏|画幅)/u', $builtin['brief']."\n".$builtin['story'], $builtin['id']);
        }
    }

    public function testBuiltinSourceNotesOnlyStoreCreativeText(): void
    {
        foreach (Templates::defaults() as $row) {
            self::assertSame([], array_diff(array_keys($row['source'] ?? []), ['brief', 'prompt', 'prompt_template', 'prompt_template_zh']));
        }
    }

    public function testPortableDefaultsTenantOverridesAndGeneration(): void
    {
        $this->createCatalogDatabase('remix_test');
        $defaults = Templates::defaults();
        $row = $defaults['osmanthus-gift'];
        $id = $row['id'];
        $art = $row['shared_media']['product']['storage_domain'].'/'.$row['shared_media']['product']['uri'];
        self::assertSame(array_column(Templates::rows(1, true), null, 'id')[$id]['id'], array_column(Templates::rows(2, true), null, 'id')[$id]['id']);
        $public = array_column(Templates::rows(1, true), null, 'id')[$id];
        self::assertSame($art, $public['reference_url']);
        self::assertSame($art, Templates::visionReference(1, Templates::visionTemplate(1, $public))['url']);
        self::assertSame($art, array_column(Templates::rows(2, true), null, 'id')[$id]['reference_url']);
        $preview = $row['shared_media']['preview'];
        self::assertSame($preview['storage_domain'].'/'.$preview['uri'], $public['preview_url']);
        self::assertSame('', $public['story']);
        self::assertSame(['product_name','packaging','selling_points'], array_column($public['variables'], 'key'));
        self::assertSame($row['story'], array_column(Templates::rows(1, false), null, 'id')[$id]['story']);
        // A site that only customized the old template's preview must receive the new sample and keep its settings.
        $legacy = array_replace($row, ['version'=>7,'name'=>'桂花软糖礼盒 · 花窗糖坊','category'=>'礼盒精选','sort'=>28]);
        $oldDefaults = ['桂花软糖礼盒','橙金色方盒、彩色窗棂纹盒盖与四格金色内托','桂花清香，软糯回弹',
            '师傅摇动铜筛，让几粒金桂小花落在温热的糖片上。','逆光透过浅琥珀色的糖片，照亮花瓣。',
            '圆角方形软糖的边缘轻轻回弹。','沿切口移焦，半透明的糖体中散着细小的金色花瓣。','两名师傅抬起细线弓，缓缓切过冷却的软糖。'];
        foreach ($oldDefaults as $index => $oldDefault) $legacy['variables'][$index]['default'] = $oldDefault;
        Db::name('tenant_config')->insert(['tenant_id'=>2,'type'=>'case_gallery_remix','name'=>$id,'value'=>json_encode($legacy)]);
        $upgraded = array_column(Templates::rows(2, false), null, 'id')[$id];
        self::assertSame([$row['name'],8,'礼盒精选',28,$row['variables']],
            [$upgraded['name'],$upgraded['version'],$upgraded['category'],$upgraded['sort'],$upgraded['variables']]);
        self::assertSame(8, Templates::visionTemplate(2, $upgraded)['version']);
        try {
            Templates::save(2, $legacy);
            self::fail('The old editor must refresh before saving');
        } catch (InvalidArgumentException $error) {
            self::assertSame('灵感模板已更新，请刷新后重试', $error->getMessage());
        }
        Templates::save(2, array_replace($upgraded,['name'=>'本站春季礼盒']));
        self::assertSame(9, Templates::find(2, $id, $defaults)['version']);
        self::assertSame('本站春季礼盒', array_column(Templates::rows(2, true), null, 'id')[$id]['name']);

        $input = ['case_remix'=>['id'=>$id,'version'=>$row['version'],'values'=>['product_name'=>'山茶礼盒','cross_section'=>'晶亮的花瓣','selling_points'=>' ']]];
        $request = Templates::generation(1, 'video', $input);
        self::assertSame(15, $request['duration']);
        self::assertGreaterThan(1, substr_count($request['prompt'], '山茶礼盒'));
        self::assertStringNotContainsString('晶亮的花瓣', $request['prompt']);
        self::assertStringNotContainsString('半透明的糖体中散着细小的金色花瓣', $request['prompt']);
        self::assertStringNotContainsString('桂花清香，软糯回弹', $request['prompt']);
        self::assertStringNotContainsString('{{', $request['prompt']);
        foreach (['樱花','粉色壳边','木纹方盒','花瓣压纹'] as $sampleDetail) {
            self::assertStringNotContainsString($sampleDetail, $request['prompt']);
        }
        self::assertTrue($public['product_adaptation']['sample_reference']);
        $photoOnly = ['case_remix'=>['id'=>$id,'version'=>$row['version'],'values'=>[]], 'reference_images'=>['uploads/new-product.jpg']];
        $photoPrompt = Templates::generation(1, 'video', $photoOnly)['prompt'];
        self::assertSame($photoPrompt, Templates::generation(1, 'video', $photoOnly, true)['prompt']);
        self::assertStringContainsString('若用户说明和商品参考图已明确展示或描述内部细节', $photoPrompt);
        self::assertStringContainsString('9-11s [旁白] 轻声：「再近一点。」', $photoPrompt);
        foreach (['桂花','花瓣','细线弓','窗棂','浅琥珀','制糖','软糖','四格'] as $oldFact) {
            self::assertStringNotContainsString($oldFact, $photoPrompt);
        }
        $edited = $input;
        $edited['case_remix']['brief_text'] = "为山茶礼盒拍摄。\n先推镜，再开盒。";
        $edited['case_remix']['template_reference_index'] = 0;
        $edited['reference_images'] = ['old','uploads/second.png'];
        $edited['reference_assets'] = [['role'=>'first_frame_image'],['uri'=>'uploads/second.png','role'=>'last_frame_image']];
        $edited['ratio'] = '9:16';
        $edited['duration'] = 10;
        $edited['prompt'] = $edited['story'] = '客户端不拥有分镜';
        $compiled = Templates::generation(1, 'video', $edited);
        self::assertStringStartsWith($edited['case_remix']['brief_text']."\n\nTimestamped prompts", $compiled['prompt']);
        self::assertStringNotContainsString($edited['prompt'], $compiled['prompt']);
        self::assertStringContainsString('「山茶礼盒。」', $compiled['prompt']);
        self::assertSame('9:16', $compiled['ratio']);
        self::assertSame(10, $compiled['duration']);
        self::assertSame($art, $compiled['reference_images'][0]);
        self::assertSame('uploads/second.png', $compiled['reference_images'][1]);
        self::assertSame($edited['reference_assets'][1], $compiled['reference_assets'][1]);
        self::assertSame(['prompt'=>'普通提示词'], Templates::generation(1, 'video', ['prompt'=>'普通提示词']));
        Db::name('tenant_file')->insert(['id'=>7,'tenant_id'=>1,'source'=>0,'type'=>20,'uri'=>'uploads/demo.mp4','storage_engine'=>'local','storage_domain'=>'','storage_scope'=>'tenant','delete_time'=>0]);
        Templates::save(1, array_replace($row,['kind'=>'image','preview_file_id'=>7,'preview_kind'=>'video']));
        self::assertSame('image', array_column(Templates::rows(1, true), null, 'id')[$id]['kind']);
        self::assertStringEndsWith('demo.mp4', array_column(Templates::rows(1, true), null, 'id')[$id]['preview_url']);
        self::assertSame('video', array_column(Templates::rows(2, true), null, 'id')[$id]['kind']);
        $input['case_remix']['version'] = $row['version'] + 1;
        self::assertSame('image', Templates::visionTemplate(1, $input['case_remix'])['kind']);
        foreach ([false, true] as $submit) {
            try {
                Templates::generation(1, 'image', $input, $submit);
                self::fail('Image remix must end after recognition');
            } catch (InvalidArgumentException $error) {
                self::assertSame('图片模板识别回填后即完成', $error->getMessage());
            }
        }
        $newImage = ['case_remix'=>array_replace($input['case_remix'], [
            'display_brief'=>'我填写的茶礼','brief_text'=>'我填写的茶礼','brief_parts'=>'["我填写的茶礼"]','asset_ids'=>[],
        ])];
        $quoted = Templates::generation(1, 'image', $newImage, false, $displayBrief);
        self::assertSame('我填写的茶礼', $displayBrief);
        self::assertStringContainsString('Timestamped prompts', $quoted['prompt']);
        self::assertSame(['prompt'=>'普通生图'], Templates::generation(1, 'image', ['prompt'=>'普通生图'], true));
        Templates::remove(1, ['id'=>$id,'version'=>$row['version'] + 1], $defaults);
        self::assertSame(['custom_3c7d8cf3674a0413fffa7287','custom_0c2d2e30ade21396e40baf3a','custom_0ef0915e1b3c1329361ecbc6',
            'low-angle-sneaker','sea-salt-lychee-sparkling','noio-speaker-ugc-review','premium-perfume-ugc','selfie-dodge-product-trial','truck-bridge-product-freeze','phone-case-ugc-review',
            'chocolate-cookie-stack-poster','black-friday-helicopter-fooh','palace-drama-product-ad','two-cats-stock-up','rainy-street-product-hover','kitten-snack-phone-call','everyday-mango-unpacking','chocolate-takeaway-poster','running-shoe-unboxing','palace-skincare-reversal','london-time-freeze','black-friday-billboard-reach','french-lipstick-film','tulip-tumbler-ugc','pink-dress-try-on','summer-fridge-can-tasting','home-travel-product-comparison','giant-snack-bag-burst','quilt-sale-showcase','frosted-glass-floating-product','collectible-figure-box','handheld-eye-fashion-poster','spatial-editorial-portrait','paper-bridal-portrait','nyc-crosswalk-fashion','green-apple-soda-closeup','direct-flash-party-grid','brand-identity-six-panel','torn-paper-second-world','handheld-perfume-closeup','tropical-pineapple-product-ad','wide-leg-trousers-poster','kraft-package-inside-poster','blue-sky-action-poster','emerald-suit-chair-poster','lookback-fashion-magazine','morning-commute-product-photo','invisible-seated-outfit-poster','steam-window-private-archive','black-satin-jewelry-editorial','low-angle-summer-product-poster','japanese-bakery-miniature-poster','staircase-blossom-street-portrait','kitchen-drink-tasting','kiwi-torn-paper-drink-poster','garment-unboxing-try-on'],
            array_column(Templates::rows(1,true),'id'));
        self::assertCount(57, Templates::rows(2, true));
        $this->expectException(InvalidArgumentException::class);
        Templates::generation(1, 'image', $input);
    }
}
