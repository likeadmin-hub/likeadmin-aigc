<?php
use app\common\service\case_gallery\CaseRemixTemplates as Templates;
use PHPUnit\Framework\TestCase;
use think\facade\Config;
use think\facade\Db;

final class CaseRemixTemplatesTest extends TestCase
{
    public function testOriginalAndSubstitutedFactsReachTheRightShots(): void
    {
        $row = Templates::defaults()['osmanthus-gift'];
        $sample = Templates::render($row, []);
        self::assertSame(7, preg_match_all('/\{\{\w+\}\}/', $row['story']));
        foreach (['金桂小花','浅琥珀色','细线弓','金色花瓣','「桂花软糖礼盒。」'] as $fact) self::assertStringContainsString($fact, $sample);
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
        self::assertStringContainsString('半透明的糖体中散着细小的金色花瓣', $packagingOnly);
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
        $picked = ['product_name'=>'桂花软糖礼盒', 'packaging'=>'绿盒', 'selling_points'=>'抹茶风味'];
        self::assertStringEndsWith('「桂花软糖礼盒。」', Templates::render($row, $picked, null, true, true));

        $row['story'] = '本站分镜：{{cross_section}}';
        self::assertStringEndsWith('本站分镜：沿切口移焦，半透明的糖体中散着细小的金色花瓣。', Templates::render($row, $values, null, true));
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

    public function testAnUploadAloneDoesNotStartBillableAnalysis(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('请提交创作描述');
        \app\common\service\case_gallery\CaseProductVision::recognize(1, 1, ['asset_id'=>'upload:result:7']);
    }

    public function testPortableDefaultsTenantOverridesAndGeneration(): void
    {
        (new \think\App())->initialize();
        Config::set(['default'=>'remix_test','connections'=>['remix_test'=>[
            'type'=>'sqlite','database'=>':memory:','prefix'=>'la_','fields_cache'=>false,
        ]]], 'database');
        Db::execute('CREATE TABLE la_tenant (id INTEGER PRIMARY KEY)');
        Db::execute('CREATE TABLE la_tenant_config (id INTEGER PRIMARY KEY, tenant_id INTEGER, type TEXT, name TEXT, value TEXT, create_time INTEGER, update_time INTEGER)');
        Db::execute('CREATE TABLE la_tenant_file (id INTEGER PRIMARY KEY, tenant_id INTEGER, source INTEGER, type INTEGER, uri TEXT, storage_scope TEXT, storage_engine TEXT, storage_domain TEXT, delete_time INTEGER)');
        Db::name('tenant')->insertAll([['id'=>1],['id'=>2]]);
        $defaults = Templates::defaults();
        $row = reset($defaults);
        $id = $row['id'];
        self::assertFileExists(public_path().'resource/image/case-gallery/osmanthus-gift.png');
        self::assertSame(Templates::rows(1, true)[0]['id'], Templates::rows(2, true)[0]['id']);
        $public = Templates::rows(1, true)[0];
        self::assertSame('', $public['preview_url']);
        self::assertSame('', $public['story']);
        self::assertSame(['product_name','packaging','selling_points'], array_column($public['variables'], 'key'));
        self::assertSame($row['story'], Templates::rows(1, false)[0]['story']);
        $input = ['case_remix'=>['id'=>$id,'version'=>1,'values'=>['product_name'=>'山茶礼盒','cross_section'=>'晶亮的花瓣','selling_points'=>' ']]];
        $request = Templates::generation(1, 'video', $input);
        self::assertSame(15, $request['duration']);
        self::assertGreaterThan(1, substr_count($request['prompt'], '山茶礼盒'));
        self::assertStringNotContainsString('晶亮的花瓣', $request['prompt']);
        self::assertStringNotContainsString('半透明的糖体中散着细小的金色花瓣', $request['prompt']);
        self::assertStringNotContainsString('桂花清香，软糯回弹', $request['prompt']);
        self::assertStringNotContainsString('{{', $request['prompt']);
        self::assertTrue($public['product_adaptation']['sample_reference']);
        $photoOnly = ['case_remix'=>['id'=>$id,'version'=>1,'values'=>[]], 'reference_images'=>['uploads/new-product.jpg']];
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
        self::assertSame('uploads/second.png', $compiled['reference_images'][1]);
        self::assertSame($edited['reference_assets'][1], $compiled['reference_assets'][1]);
        self::assertSame(['prompt'=>'普通提示词'], Templates::generation(1, 'video', ['prompt'=>'普通提示词']));
        Db::name('tenant_file')->insert(['id'=>7,'tenant_id'=>1,'source'=>0,'type'=>20,'uri'=>'uploads/demo.mp4','storage_engine'=>'local','storage_domain'=>'','storage_scope'=>'tenant','delete_time'=>0]);
        Templates::save(1, array_replace($row,['kind'=>'image','preview_file_id'=>7,'preview_kind'=>'video']));
        self::assertSame('image', Templates::rows(1, true)[0]['kind']);
        self::assertStringEndsWith('demo.mp4', Templates::rows(1, true)[0]['preview_url']);
        self::assertSame('video', Templates::rows(2, true)[0]['kind']);
        $input['case_remix']['version'] = 2;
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
        Templates::remove(1, ['id'=>$id,'version'=>2], $defaults);
        self::assertSame([], Templates::rows(1, true));
        self::assertCount(1, Templates::rows(2, true));
        $this->expectException(InvalidArgumentException::class);
        Templates::generation(1, 'image', $input);
    }
}
