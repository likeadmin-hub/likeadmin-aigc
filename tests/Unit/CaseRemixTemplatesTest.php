<?php
use app\common\service\case_gallery\CaseRemixTemplates as Templates;
use PHPUnit\Framework\TestCase;
use think\facade\Config;
use think\facade\Db;

final class CaseRemixTemplatesTest extends TestCase
{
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
        self::assertSame('', Templates::rows(1, true)[0]['preview_url']);
        $input = ['case_remix'=>['id'=>$id,'version'=>1,'values'=>['product_name'=>'山茶礼盒','cross_section'=>'晶亮的花瓣','selling_points'=>' ']]];
        $request = Templates::generation(1, 'video', $input);
        self::assertSame(15, $request['duration']);
        self::assertGreaterThan(1, substr_count($request['prompt'], '山茶礼盒'));
        self::assertGreaterThan(1, substr_count($request['prompt'], '晶亮的花瓣'));
        self::assertStringContainsString('桂花清香，软糯回弹', $request['prompt']);
        self::assertStringNotContainsString('{{', $request['prompt']);
        self::assertSame(['prompt'=>'普通提示词'], Templates::generation(1, 'video', ['prompt'=>'普通提示词']));
        Db::name('tenant_file')->insert(['id'=>7,'tenant_id'=>1,'source'=>0,'type'=>20,'uri'=>'uploads/demo.mp4','storage_engine'=>'local','storage_domain'=>'','storage_scope'=>'tenant','delete_time'=>0]);
        Templates::save(1, array_replace($row,['kind'=>'image','preview_file_id'=>7,'preview_kind'=>'video']));
        self::assertSame('image', Templates::rows(1, true)[0]['kind']);
        self::assertStringEndsWith('demo.mp4', Templates::rows(1, true)[0]['preview_url']);
        self::assertSame('video', Templates::rows(2, true)[0]['kind']);
        $input['case_remix']['version'] = 2;
        self::assertSame('3:4', Templates::generation(1, 'image', $input)['ratio']);
        Templates::remove(1, ['id'=>$id,'version'=>2], $defaults);
        self::assertSame([], Templates::rows(1, true));
        self::assertCount(1, Templates::rows(2, true));
        $this->expectException(InvalidArgumentException::class);
        Templates::generation(1, 'image', $input);
    }
}
