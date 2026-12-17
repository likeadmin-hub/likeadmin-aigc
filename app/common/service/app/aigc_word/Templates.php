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

    private static function builtin(string $key): array
    {
        $path = self::path($key);
        $cover = substr($path,0,-5).'.png';
        return ['key'=>$key,'name'=>self::BUILTIN[$key],'revision'=>1,'published'=>true,'builtin'=>true,
            'preview'=>is_file($cover) ? 'data:image/png;base64,'.base64_encode(file_get_contents($cover)) : null,
            'fields'=>WordPackage::inspect($path)];
    }

    // Revisions are immutable. Only the per-tenant catalogue name and visibility are mutable.
    private static function families(int $tenant): array
    {
        $items = [];
        foreach (self::BUILTIN as $key=>$title) $items[$title] = self::builtin($key);
        $query = Db::name('aigc_word_template')->where('tenant_id',$tenant);
        $latest = (clone $query)->group('title')->column('MAX(id)');
        if ($latest) {
            foreach ($query->whereIn('id',$latest)->field('id,title,revision,published,fields')->select() as $row) {
                $items[$row['title']] = self::metadata($row);
            }
        }
        foreach (Db::name('aigc_word_template_setting')->where('tenant_id',$tenant)->select() as $setting) {
            $family = $setting['family'];
            if (!isset($items[$family])) continue;
            $items[$family]['name'] = $setting['name'];
            $items[$family]['builtin'] = false;
            $items[$family]['published'] = $setting['state']==='published';
            $items[$family]['deleted'] = $setting['state']==='deleted';
        }
        return $items;
    }

    public static function catalogue(int $tenant, bool $admin=false): array
    {
        return array_values(array_filter(self::families($tenant),static fn($item)=>
            empty($item['deleted']) && ($admin || $item['published'])));
    }

    private static function family(int $tenant,string $key): string
    {
        if (isset(self::BUILTIN[$key])) return self::BUILTIN[$key];
        $title = self::owned($tenant,$key)->value('title');
        if ($title===null || $title===false) throw new InvalidArgumentException('文档模板不可用');
        return $title;
    }

    public static function one(int $tenant,string $key,bool $historical=false): array
    {
        if ($historical) {
            if (isset(self::BUILTIN[$key])) return self::builtin($key);
            $row=self::owned($tenant,$key)->field('id,title,revision,published,fields')->find();
            if ($row) return self::metadata($row);
        } else {
            $item=self::families($tenant)[self::family($tenant,$key)]??null;
            if ($item && $item['key']===$key && $item['published'] && empty($item['deleted'])) return $item;
        }
        throw new InvalidArgumentException('文档模板不可用');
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

    private static function lockTenant(int $tenant): void
    {
        if ($tenant<1 || !Db::name('tenant')->where('id',$tenant)->lock(true)->find()) throw new InvalidArgumentException('租户不存在');
    }

    private static function setting(int $tenant,string $family,string $name,string $state): void
    {
        $values=['name'=>$name,'state'=>$state];
        Db::name('aigc_word_template_setting')->duplicate($values)->insert(['tenant_id'=>$tenant,'family'=>$family]+$values);
    }

    public static function upload(int $tenant,string $name,string $path): array
    {
        return self::save($tenant,'',$name,$path);
    }

    public static function save(int $tenant,string $key,string $name,?string $path): array
    {
        $name=trim($name);
        if ($name==='' || mb_strlen($name)>80) throw new InvalidArgumentException('请输入 1 至 80 字的模板名称');
        $fields=$path===null ? null : WordPackage::inspect($path);
        $bytes=$path===null ? null : file_get_contents($path);
        return Db::transaction(static function() use($tenant,$key,$name,$bytes,$fields) {
            self::lockTenant($tenant);
            $items=self::families($tenant);
            $family=$key==='' ? $name : self::family($tenant,$key);
            // The legacy title index uses the database collation (including case-insensitive matches).
            if ($key==='') $family=(string)(Db::name('aigc_word_template')->where(['tenant_id'=>$tenant,'title'=>$name])->value('title')??$family);
            foreach ($items as $other=>$item) {
                if (!empty($item['deleted']) || $item['name']!==$name || (string)$other===$family) continue;
                if ($key!=='') throw new InvalidArgumentException('模板名称已被使用');
                $family=(string)$other;
            }
            $current=$items[$family]??null;
            if ($key!=='' && (!$current || !empty($current['deleted']) || $current['key']!==$key)) throw new InvalidArgumentException('模板已更新，请刷新');
            if ($bytes===null && !$current) throw new InvalidArgumentException('请选择 DOCX 文件');
            if ($bytes!==null) {
                $digest=hash('sha256',$bytes);
                $query=Db::name('aigc_word_template')->where(['tenant_id'=>$tenant,'title'=>$family]);
                $last=(clone $query)->order('id','desc')->field('id,digest,revision,published')->find();
                if (!$last || !$last['published'] || $last['digest']!==$digest) {
                    (clone $query)->update(['published'=>0]);
                    $query=Db::name('aigc_word_template');
                    $query->insert(['tenant_id'=>$tenant,'title'=>$family,'revision'=>(int)($last['revision']??(in_array($family,self::BUILTIN,true)?1:0))+1,
                        'digest'=>$digest,'fields'=>json_encode($fields,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),
                        'published'=>1,'create_time'=>time(),'source_docx'=>$bytes]);
                }
            }
            $state=$key!=='' && !$current['published'] ? 'withdrawn' : 'published';
            self::setting($tenant,$family,$name,$state);
            return self::families($tenant)[$family];
        });
    }

    public static function status(int $tenant,string $key,string $state): void
    {
        if (!in_array($state,['published','withdrawn','deleted'],true)) throw new InvalidArgumentException('模板状态无效');
        Db::transaction(static function() use($tenant,$key,$state) {
            self::lockTenant($tenant);
            $family=self::family($tenant,$key);
            $item=self::families($tenant)[$family];
            if (!empty($item['deleted']) || $item['key']!==$key) throw new InvalidArgumentException('模板已更新，请刷新');
            self::setting($tenant,$family,$item['name'],$state);
        });
    }

    public static function withdraw(int $tenant,string $key): void
    {
        self::status($tenant,$key,'withdrawn');
    }
}
