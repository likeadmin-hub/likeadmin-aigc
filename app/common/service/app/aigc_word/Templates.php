<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_word;

use app\common\service\app\AppAccessService;
use InvalidArgumentException;
use think\facade\Db;

final class Templates
{
    private const BUILTIN = ['holiday-v1'=>'放假通知', 'minutes-v1'=>'会议纪要'];

    public static function allowed(int $tenant, int $user): bool
    {
        return !AppAccessService::assertTenantCanUse($tenant,'aigc_word',$user,true,false);
    }

    public static function assertAccess(int $tenant, int $user): void
    {
        if (!self::allowed($tenant,$user)) throw new InvalidArgumentException('当前账户不可使用 AI 文档');
    }

    private static function path(string $key): string
    {
        return base_path().'apps/aigc_word/templates/'.$key.'.docx';
    }

    private static function metadata(array $row): array
    {
        return ['key'=>'custom-'.$row['id'],'name'=>$row['title'],'revision'=>(int)$row['revision'],
            'published'=>(bool)$row['published'],'builtin'=>false,'fields'=>json_decode($row['fields'],true,flags:JSON_THROW_ON_ERROR)];
    }

    public static function catalogue(int $tenant, bool $admin=false): array
    {
        $items = [];
        foreach (self::BUILTIN as $key=>$title) $items[] = self::one($tenant,$key);
        if ($tenant>0) {
            $query = Db::name('aigc_word_template')->where('tenant_id',$tenant);
            if (!$admin) $query->where('published',1);
            $rows = $query->field('id,title,revision,published,fields')->order('id','desc')->select()->toArray();
            foreach ($rows as $row) $items[] = self::metadata($row);
        }
        return $items;
    }

    public static function one(int $tenant, string $key, bool $historical=false): array
    {
        if (isset(self::BUILTIN[$key])) {
            $path = self::path($key);
            return ['key'=>$key,'name'=>self::BUILTIN[$key],'revision'=>1,'published'=>true,
                'builtin'=>true,'preview'=>is_file($preview=substr($path,0,-5).'.png') ? 'data:image/png;base64,'.base64_encode(file_get_contents($preview)) : null,
                'fields'=>WordPackage::inspect($path)];
        }
        $q = self::owned($tenant,$key);
        if (!$historical) $q->where('published',1);
        $row = $q->field('id,title,revision,published,fields')->find();
        if (!$row) throw new InvalidArgumentException('文档模板不可用');
        return self::metadata($row);
    }

    private static function owned(int $tenant,string $key)
    {
        if ($tenant<1 || !preg_match('/^custom-([1-9][0-9]{0,17})$/D',$key,$m)) throw new InvalidArgumentException('文档模板不可用');
        return Db::name('aigc_word_template')->where(['tenant_id'=>$tenant,'id'=>$m[1]]);
    }

    public static function render(int $tenant,string $key,string $path,array $values): array
    {
        $source = isset(self::BUILTIN[$key]) ? file_get_contents(self::path($key)) : self::owned($tenant,$key)->value('source_docx');
        if (!is_string($source) || !$source || file_put_contents($path,$source)!==strlen($source)) throw new InvalidArgumentException('模板底稿不可用');
        return WordPackage::fill($path,$values);
    }

    public static function upload(int $tenant,string $name,string $path): array
    {
        $name = trim($name);
        if ($tenant<1 || $name==='' || mb_strlen($name)>80) throw new InvalidArgumentException('请输入 1 至 80 字的模板名称');
        $fields = WordPackage::inspect($path);
        $bytes = file_get_contents($path);
        $digest = hash('sha256',$bytes);
        return Db::transaction(static function()use($tenant,$name,$fields,$bytes,$digest){
            // Serialize revisions, including two concurrent first uploads with the same name.
            if (!Db::name('tenant')->where('id',$tenant)->lock(true)->find()) throw new InvalidArgumentException('租户不存在');
            $family = Db::name('aigc_word_template')->where(['tenant_id'=>$tenant,'title'=>$name]);
            $latest = (clone $family)->field('id,title,revision,digest,published,fields')->order('revision','desc')->find();
            if ($latest && hash_equals($latest['digest'],$digest) && $latest['published']) return self::metadata($latest);
            (clone $family)->update(['published'=>0]);
            $row = ['tenant_id'=>$tenant,'title'=>$name,'revision'=>1+(int)($latest['revision']??0),'digest'=>$digest,
                'published'=>1,'fields'=>json_encode($fields,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),'create_time'=>time()];
            $row['id'] = Db::name('aigc_word_template')->insertGetId($row+['source_docx'=>$bytes]);
            return self::metadata($row);
        });
    }

    public static function withdraw(int $tenant,string $key): void
    {
        self::one($tenant,$key,true);
        self::owned($tenant,$key)->update(['published'=>0]);
    }
}
