<?php
declare(strict_types=1);

namespace Tests\Feature;

use app\common\service\app\aigc_ppt\TemplateDraft;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class PptTemplateDraftTest extends TestCase
{
    private function book(): array
    {
        $frame = ['kind'=>'text', 'object_id'=>'title', 'name'=>'slot:公司全称', 'text'=>'样例',
            'fontSize'=>30, 'color'=>'#f3cf86', 'box'=>[70, 90, 450, 100]];
        return ['document'=>['schema_version'=>'deck.v2', 'slides'=>[['slide_id'=>'cover',
            'background'=>'#133d47', 'objects'=>[$frame, ['locked'=>true] + $frame,
                ['manual_fields'=>['text']] + $frame, ['runs'=>[['bold'=>true]]] + $frame,
                ['name'=>'footer'] + $frame]]]]];
    }

    public function testFillsOnlyWritableFramesAndPreservesGeometry(): void
    {
        $book = $this->book();
        $context = ['instruction'=>'按模板生成公司介绍', 'chat'=>[]];
        $title = '溪桥社区商业空间运营有限公司';
        $state = TemplateDraft::write($book, $context, function ($system, $data) use ($title) {
            self::assertCount(1, $data['frames']);
            self::assertSame('公司全称', $data['frames'][0]['example_role']);
            return ['slides'=>[['layout'=>1,'texts'=>[1=>$title]]], 'title'=>$title];
        },10);
        $expected = $book['document'];
        $expected['slides'][0]['objects'][0]['text'] = $title;
        self::assertSame('done', $state);
        self::assertSame($expected, $context['template_result']['document']);
    }

    public function testClarificationDoesNotProduceARevision(): void
    {
        $context = ['instruction'=>'做一份', 'chat'=>[]];
        self::assertSame('done', TemplateDraft::write($this->book(), $context, fn()=>['question'=>'介绍哪家公司？'],10));
        self::assertArrayNotHasKey('template_result', $context);
        self::assertSame('介绍哪家公司？', $context['chat'][0]['text']);
    }

    public function testInvalidAndOverflowingModelOutputCannotPartiallyWrite(): void
    {
        $context = ['instruction'=>'公司介绍', 'chat'=>[]];
        self::assertSame('assist', TemplateDraft::write($this->book(), $context, fn()=>['slides'=>[]],10));
        self::assertArrayNotHasKey('template_result', $context);
        $this->expectException(InvalidArgumentException::class);
        TemplateDraft::write($this->book(), $context, fn()=>['slides'=>[['layout'=>1,'texts'=>[1=>str_repeat('超长',120)]]]],10);
    }

    public function testReusesOneVisualLayoutForDifferentContentAndPageCount(): void
    {
        $sample=$this->book()['document']['slides'][0];
        $sample['objects']=[$sample['objects'][0],['kind'=>'text','name'=>'page-number','object_id'=>'footer','text'=>'01']];
        $book=['document'=>['schema_version'=>'deck.v2','slides'=>[$sample]]];
        $materials=[['name'=>'访谈.txt','text'=>'晚间回收点识别困难']];
        $context=['instruction'=>'根据访谈做两页','chat'=>[],'template_pages'=>2];
        $status=TemplateDraft::write($book,$context,function($system,$data) use($materials){
            self::assertSame($materials,$data['materials']);
            self::assertFalse($data['fixed_order']);
            return ['slides'=>[['layout'=>1,'texts'=>[1=>'回收点识别困难']],['layout'=>1,'texts'=>[1=>'建议加装标牌']]]];
        },10,$materials);
        self::assertSame('done',$status);
        [$first,$second]=$context['template_result']['document']['slides'];
        self::assertNotSame($first['slide_id'],$second['slide_id']);
        self::assertNotSame($first['objects'][0]['object_id'],$second['objects'][0]['object_id']);
        self::assertSame($first['objects'][0]['box'],$second['objects'][0]['box']);
        self::assertSame('02',$second['objects'][1]['text']);
        self::assertSame('建议加装标牌',$second['objects'][0]['text']);
    }

    public function testExplicitPageEditTakesPrecedenceOverTemplateMode(): void
    {
        self::assertTrue(TemplateDraft::localEdit('只改第3页，把开业培训换成开业陪跑'));
        self::assertFalse(TemplateDraft::localEdit('按整个模板做我的演示，只改文字，保留配色和版式'));
        self::assertTrue(TemplateDraft::localEdit('第3页把原来的服务名改成开业陪跑'));
        self::assertFalse(TemplateDraft::localEdit('做公司介绍，第3页介绍服务，第5页介绍流程'));
    }
}
