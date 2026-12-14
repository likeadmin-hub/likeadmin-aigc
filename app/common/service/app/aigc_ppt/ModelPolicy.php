<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_ppt;

use app\common\service\app\AppDisplayConfigService;
use app\common\service\power\{MarketTextModelRuntimeService as Text, MarketImageModelRuntimeService as Image, MarketCatalogReadScope};
use InvalidArgumentException;
use think\facade\Db;

/** Market identities are always looked up in the effective tenant's catalogue. */
final class ModelPolicy
{
    public const ROLES = ['agent'=>'主 Agent','image'=>'默认生图','writing'=>'文案与大纲','layout'=>'版式设计','cover'=>'封面生图','edit'=>'参考图与改图','document'=>'资料识别','vision'=>'视觉审稿'];
    public const FOLLOW = ['writing'=>'agent','layout'=>'agent','cover'=>'image'];
    public const IMAGES = ['image','cover','edit'];
    private const REQUIRED = ['agent','writing','layout'];

    public static function catalog(int $tenant): array
    {
        return MarketCatalogReadScope::run(static function () use ($tenant) {
            $out = array_fill_keys(array_keys(self::ROLES), []);
            $public = array_flip(['name','channel_source','marketing_tags','model_code']);
            foreach (Text::textOptions($tenant) as $m) {
                $model = array_intersect_key($m,$public) + ['id'=>(string)$m['market_product_id'],'skus'=>[]];
                foreach (['input','output'] as $side) {
                    $model[$side] = array_intersect_key($m[$side],array_flip(['sku_id','platform_price','tenant_price','usage_unit_size']));
                }
                $roles = ['writing','layout'];
                if (in_array($m['protocol'],['openai_chat','openai_responses','anthropic_messages'],true)
                    && ($m['capabilities']['supports_tools'] ?? true) !== false) $roles[] = 'agent';
                if ($m['supports_vision']) array_push($roles,'document','vision');
                foreach ($roles as $role) $out[$role][] = $model;
            }
            foreach (Image::options($tenant) as $m) {
                if (!$m['skus']) continue;
                $model = array_intersect_key($m,$public) + ['id'=>(string)$m['market_product_id'],'skus'=>[]];
                foreach ($m['skus'] as $sku) {
                    $model['skus'][] = ['id'=>(string)$sku['market_sku_id'],'label'=>trim($sku['title'].' '.$sku['quality']),
                        'quality'=>$sku['quality'],'ratios'=>$sku['ratio_options'],'price'=>$sku['tenant_unit_price'],
                        'cost'=>$sku['platform_unit_cost'],'unit'=>$sku['usage_unit_size'],'settlement'=>$sku['settlement_mode']];
                }
                $out['image'][] = $out['cover'][] = $model;
                if (!empty($m['supports_reference_images'])) $out['edit'][] = $model;
            }
            return $out;
        });
    }

    public static function current(int $tenant): array
    {
        $access = Db::name('aigc_ppt_config')->where('tenant_id',$tenant)->find();
        $latest = Db::name('aigc_ppt_policy')->where('tenant_id',$tenant)->order('version','desc')->find();
        return ['version'=>(int)($latest['version']??0),'status'=>(int)($access['status']??1),'max_pages'=>(int)($access['max_pages']??50)]
            + json_decode($latest['settings']??'{}',true) + ['max_new_images'=>5,'max_user_points'=>1000,'review_rounds'=>1,'review_seconds'=>300,'roles'=>[]];
    }

    private static function validate(array $input): array
    {
        $result = [];
        $input+=['review_rounds'=>1,'review_seconds'=>300];
        foreach (['review_rounds'=>[0,3],'review_seconds'=>[60,1800],'status'=>[0,1],'max_pages'=>[1,50],'max_new_images'=>[0,50],'max_user_points'=>[1,10000000]] as $key=>[$min,$max]) {
            $v = filter_var($input[$key]??null,FILTER_VALIDATE_INT);
            if ($v===false || $v<$min || $v>$max) throw new InvalidArgumentException('请检查应用开关和创作上限');
            $result[$key]=$v;
        }
        $roles=$input['roles']??null;
        if (!is_array($roles) || array_diff_key($roles,self::ROLES) || array_diff_key(self::ROLES,$roles)) throw new InvalidArgumentException('模型配置项不完整');
        foreach ($roles as $key=>$value) {
            if (!is_array($value)) throw new InvalidArgumentException('请检查模型配置');
            $row=['enabled'=>in_array($key,self::REQUIRED,true) || !empty($value['enabled'])];
            foreach (['model','sku','backup','backup_sku'] as $field) {
                $id=$value[$field]??'';
                if ((!is_int($id)&&!is_string($id)) || !preg_match('/^(?:[1-9][0-9]{0,17})?$/D',(string)$id)) throw new InvalidArgumentException('模型标识无效');
                $row[$field]=(string)$id;
            }
            $result['roles'][$key]=$row;
        }
        return $result;
    }

    public static function compile(array $platform,array $local,array $catalog,bool $tenant): array
    {
        $resolved=$issues=[];
        foreach (self::ROLES as $key=>$label) {
            $p=$platform['roles'][$key]??[];
            $r=$local['roles'][$key]??[];
            if (!($r['enabled']??true) || !($p['enabled']??true)
                || (in_array($key,['edit','cover'],true) && empty($resolved['image']))) continue;
            $source='fixed';
            $model=$r['model']??'';
            $sku=$r['sku']??'';
            if ($model==='') {
                $parent=self::FOLLOW[$key]??null;
                if ($tenant && !empty($p['model'])) {
                    $source='platform'; $model=$p['model']; $sku=$p['sku']??'';
                } elseif ($parent) {
                    $source=$parent;
                    $model=$resolved[$parent]['id']??'';
                    $sku=$resolved[$parent]['sku']['id']??'';
                }
            }
            $main=self::match($catalog[$key],$model,$sku);
            $fallback=!empty($r['backup'])?$r:($source==='platform'?$p:[]);
            $backup=empty($fallback['backup'])?null:self::match($catalog[$key],$fallback['backup'],$fallback['backup_sku']??'');
            if (!$main || (!empty($fallback['backup']) && (!$backup || $main['id']===$backup['id']))) {
                if ($model!=='' || !empty($r['backup']) || in_array($key,self::REQUIRED,true)) $issues[$key]=$label.'模型或规格不可用，请重新选择';
                continue;
            }
            $resolved[$key]=$main+['source'=>$source,'backup'=>$backup];
        }
        $limits=[];
        foreach (['status','max_pages','max_new_images','max_user_points'] as $key) $limits[$key]=min($platform[$key],$local[$key]);
        foreach (['review_rounds'=>1,'review_seconds'=>300] as $key=>$default) {
            $limits[$key]=min($platform[$key]??$default,$local[$key]??$default);
        }
        return $limits+['models'=>$resolved,'issues'=>$issues,'platform_version'=>$platform['version']??0,'version'=>$local['version']??0];
    }

    private static function match(array $catalog,string $id,string $sku): ?array
    {
        foreach ($catalog as $m) {
            if ($m['id']!==$id) continue;
            unset($m['marketing_tags'],$m['channel_source']);
            if (!$m['skus']) return $m;
            foreach ($m['skus'] as $s) {
                if ($s['id']===$sku) { unset($m['skus']); return $m+['sku'=>$s]; }
            }
        }
        return null;
    }

    public static function resolve(int $tenant,?array $draft=null,?array $catalog=null): array
    {
        $local=$draft===null ? self::current($tenant) : self::validate($draft);
        return self::compile($tenant?self::current(0):$local,$local,$catalog??self::catalog($tenant),$tenant>0);
    }

    public static function detail(int $tenant): array
    {
        $data=self::current($tenant);
        return $tenant ? AppDisplayConfigService::appendToConfig($tenant,'aigc_ppt',$data) : $data;
    }

    public static function save(int $tenant,int $admin,array $data): array
    {
        $next=self::validate($data);
        $effective=self::resolve($tenant,$data);
        if ($next['status'] && $effective['issues']) throw new InvalidArgumentException(implode('。',$effective['issues']));
        return Db::transaction(static function () use($tenant,$admin,$data,$next){
            $q=Db::name('aigc_ppt_config')->where('tenant_id',$tenant);
            $exists=$q->lock(true)->find();
            $version=self::current($tenant)['version'];
            if ($version!==(int)($data['expected_version']??-1)) throw new InvalidArgumentException('配置已更新，请重新加载后再修改');
            if ($tenant) AppDisplayConfigService::saveFromConfigPayload($tenant,'aigc_ppt',$data);
            $row=['status'=>$next['status'],'max_pages'=>$next['max_pages']];
            if ($exists) Db::name('aigc_ppt_config')->where('tenant_id',$tenant)->update($row);
            else Db::name('aigc_ppt_config')->insert(['tenant_id'=>$tenant]+$row);
            Db::name('aigc_ppt_policy')->insert(['tenant_id'=>$tenant,'version'=>$version+1,'admin_id'=>$admin,
                'settings'=>json_encode($next,JSON_THROW_ON_ERROR),'create_time'=>time()]);
            return ['version'=>$version+1];
        });
    }

    public static function imageSelection(array $m,?float $aspect=null): array
    {
        $sku=$m['sku'];
        $ratio=in_array('16:9',$sku['ratios'],true)?'16:9':($sku['ratios'][0]??'');
        if ($aspect!==null && $aspect>0) {
            $best=INF;
            foreach ($sku['ratios'] as $option) {
                if (!preg_match('/^([1-9]\d*):([1-9]\d*)$/D',(string)$option,$parts)) continue;
                $distance=abs(log(($parts[1]/$parts[2])/$aspect));
                if ($distance<$best) { $best=$distance;$ratio=$option; }
            }
        }
        return array_filter(['market_product_id'=>(int)$m['id'],'market_sku_id'=>(int)$sku['id'],'quality'=>$sku['quality'],'ratio'=>$ratio]);
    }

    public static function estimate(array $policy,int $pages,int $images,string $action='create'): array
    {
        if (!empty($policy['redesign'])) $action='redesign';
        if (!empty($policy['collaboration'])) $action='collaborate';
        $n=min($images,$pages,$policy['max_new_images']);
        $cost=$sale=0; $items=[];
        foreach ($policy['models'] as $role=>$m) {
            $roles=match($action) {
                'resume_review'=>['vision','layout','agent'],
                'redesign'=>['layout',!empty($policy['creative_retry'])?'agent':'',!empty($policy['compare_visual'])?'vision':''],
                'assist'=>['agent'],'collaborate'=>[!empty($policy['design_advice'])?'layout':'agent'],'review'=>['vision'],'edit_image'=>['edit'],
                default=>['agent','writing','document','layout','image','cover',!empty($policy['auto_review'])?'vision':'']
            };
            if (!in_array($role,$roles,true)||($role==='document'&&empty($policy['read_images']))) continue;
            if (isset($m['sku'])) {
                $count=$role==='edit'?1:($role==='cover'?min(1,$n):max(0,$n-(int)isset($policy['models']['cover'])));
                if (!$count) continue;
                $s=$m['sku'];
                $c=$count*$s['cost']/max(1,$s['unit']); $p=$count*$s['price']/max(1,$s['unit']);
                if (!empty($m['backup']['sku'])) {
                    $alt=$m['backup']['sku'];
                    $c=max($c,$count*$alt['cost']/max(1,$alt['unit']));
                    $p=max($p,$count*$alt['price']/max(1,$alt['unit']));
                }
                $unit=$s['settlement']==='actual_usage'?'按量':'张';
            } else {
                $i=$role==='layout'?2500+$pages*2200:2000+$pages*300;
                $o=match($role){'layout'=>1000+$pages*1850,'writing'=>$pages*500,default=>1200};
                if ($role==='writing'&&!empty($policy['page_batches'])) {
                    $segments=(int)ceil($pages/WritingBatch::SIZE);
                    $i+=$segments*(2000+40*$pages);$o+=60*$pages;
                }
                if ($role==='vision'&&!empty($policy['auto_review'])) {
                    $rounds=2*($policy['review_rounds']??1)*(int)ceil($pages/VisualCheck::BATCH);
                    $i=$rounds*7500;$o=$rounds*1200;
                }
                if ($action==='redesign'||($action==='resume_review'&&$role!=='vision')) { $i=0;$o=0; }
                $comparisons=$action==='redesign'?1:(!empty($policy['allow_reflow'])?$pages:0);
                if ($role==='layout') { $i+=4000*$comparisons;$o+=4600*$comparisons; }
                if (!empty($policy['creative_retry'])) {
                    if ($role==='agent') { $i+=3800*$comparisons;$o+=2400*$comparisons; }
                    if ($role==='vision') { $i+=7500*$comparisons;$o+=900*$comparisons; }
                }
                if ($role==='vision') { $i+=7500*$comparisons;$o+=900*$comparisons; }
                if ($action==='collaborate') {
                    $i=Collaboration::TURNS*16000;
                    $o=Collaboration::TURNS*3000;
                }
                $count=$i+$o; $unit='Token';
                $rate=static fn($m,$key)=>$i*$m['input'][$key]/max(1,$m['input']['usage_unit_size'])+$o*$m['output'][$key]/max(1,$m['output']['usage_unit_size']);
                $c=$rate($m,'platform_price');$p=$rate($m,'tenant_price');
                if (!empty($m['backup'])) {
                    $c=max($c,$rate($m['backup'],'platform_price'));
                    $p=max($p,$rate($m['backup'],'tenant_price'));
                }
            }
            $items[]=['label'=>self::ROLES[$role],'model'=>$m['name'],'quantity'=>$count.' '.$unit,'cost'=>round($c,6),'sale'=>round($p,6)];
            $cost+=$c; $sale+=$p;
        }
        return ['items'=>$items,'total_tenant_cost'=>round($cost,6),'total_user_price'=>round($sale,6),'issues'=>$policy['issues']];
    }
}
