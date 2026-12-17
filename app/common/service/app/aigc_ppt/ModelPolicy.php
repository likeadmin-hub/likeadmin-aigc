<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_ppt;

use app\common\service\app\{AppAccessService, AppDisplayConfigService};
use app\common\service\app\aigc_llm\agent\AgentComposerSettings;
use app\common\service\power\{MarketTextModelRuntimeService as Text, MarketImageModelRuntimeService as Image, MarketCatalogReadScope};
use InvalidArgumentException;
use think\facade\Db;

/** Market identities are always looked up in the effective tenant's catalogue. */
final class ModelPolicy
{
    // Resolve a shared capability before any role that can reuse it.
    public const ROLES = ['agent'=>'PPT 制作','image'=>'默认生图','vision'=>'视觉审稿','writing'=>'文案与大纲','layout'=>'版式设计','cover'=>'封面生图','edit'=>'图片编辑','document'=>'参考图识别'];
    public const MAX_REVIEW_ROUNDS = 2;
    public const FOLLOW = ['writing'=>'agent','layout'=>'agent','cover'=>'image'];
    // Only an explicit choice may activate additional paid capabilities on existing installations.
    private const INHERIT = self::FOLLOW + ['vision'=>'agent','edit'=>'image','document'=>'vision'];
    public const IMAGES = ['image','cover','edit'];
    private const REQUIRED = ['agent','writing','layout'];

    public static function catalog(int $tenant): array
    {
        return MarketCatalogReadScope::run(static function () use ($tenant) {
            $out = array_fill_keys(array_keys(self::ROLES), []);
            $public = array_flip(['name','channel_source','marketing_tags','model_code']);
            foreach (Text::textOptions($tenant) as $m) {
                $model = array_intersect_key($m,$public) + ['id'=>(string)$m['market_product_id'],'skus'=>[],'protocol'=>$m['protocol']];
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

    private static function validate(int $tenant,array $input): array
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
            $parent=$value['inherit']??'';
            if ($parent!=='') {
                if (!isset(self::INHERIT[$key]) || $parent!==self::INHERIT[$key]) {
                    throw new InvalidArgumentException('请选择有效的模型来源');
                }
                if ($row['model']!=='' || $row['sku']!=='') {
                    throw new InvalidArgumentException('跟随其他模型时不能同时指定模型或规格');
                }
                $row['inherit']=$parent;
            }
            if (array_key_exists('follow_dialog',$value)) {
                if ($key!=='agent'||!in_array($value['follow_dialog'],[true,false,1,0,'1','0'],true))
                    throw new InvalidArgumentException('请选择有效的 PPT 制作模型来源');
                if ($value['follow_dialog']) {
                    if ($tenant<=0) throw new InvalidArgumentException('仅租户可跟随 Agent 对话模型');
                    if ($row['model']!==''||$row['sku']!=='') throw new InvalidArgumentException('跟随 Agent 对话模型时不能同时指定制作模型');
                    $row['follow_dialog']=true;
                }
            }
            $result['roles'][$key]=$row;
        }
        return $result;
    }

    public static function compile(array $platform,array $local,array $catalog,bool $tenant,?array $dialog=null): array
    {
        $resolved=$issues=[];
        foreach (self::ROLES as $key=>$label) {
            $p=$platform['roles'][$key]??[];
            $r=$local['roles'][$key]??[];
            if (!($r['enabled']??true) || !($p['enabled']??true)
                || (in_array($key,['edit','cover'],true) && empty($resolved['image']))) continue;
            $source='fixed';
            $usesPlatform=false;
            $model=$r['model']??'';
            $sku=$r['sku']??'';
            if ($tenant && $key==='agent' && !empty($r['follow_dialog'])) {
                // A missing or incompatible default must not fall back to the platform model.
                if (empty($dialog['id'])) {
                    $issues[$key]=$dialog['reason']??'Agent 对话模型不可用';
                    continue;
                }
                $source='dialog';
                $model=$dialog['id'];
            } elseif ($model==='') {
                $usesPlatform=$tenant && empty($r['inherit']) && (!empty($p['model']) || !empty($p['inherit']));
                $binding=$usesPlatform?$p:$r;
                $parent=$binding['inherit']??(self::FOLLOW[$key]??null);
                if ($usesPlatform && !empty($binding['model'])) {
                    $source='platform'; $model=$p['model']; $sku=$p['sku']??'';
                } elseif ($parent) {
                    // Resolve against this tenant's effective parent, including its SKU.
                    if ($parent!==(self::INHERIT[$key]??null)) {
                        $issues[$key]=$label.'模型来源无效';
                        continue;
                    }
                    $source=$parent;
                    $model=$resolved[$parent]['id']??'';
                    $sku=$resolved[$parent]['sku']['id']??'';
                }
            }
            $main=self::match($catalog[$key],$model,$sku);
            // An inherited text or image model may lack vision or reference-image support.
            // Do not substitute a backup or enable a new charge for that capability.
            if (!$main && $source===(self::INHERIT[$key]??null) && !in_array($key,self::REQUIRED,true)) continue;
            $fallback=!empty($r['backup'])?$r:($usesPlatform?$p:[]);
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
        // Older admin clients accepted 3. Keep those policies readable, but quote only executable rounds.
        $limits['review_rounds']=min(self::MAX_REVIEW_ROUNDS,$limits['review_rounds']);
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

    /** Use the same server default as a new turn, without any user preference or client model ID. */
    private static function dialogModel(int $tenant,array $catalog): array
    {
        $none=['id'=>'','name'=>''];
        if (!AppAccessService::tenantCanUse($tenant,'aigc_llm',false))
            return $none+['reason'=>'AIGC 对话未启用或未上架'];
        try {
            [, $resolved]=AgentComposerSettings::resolveTextModel($tenant);
        } catch (InvalidArgumentException) {
            return $none+['reason'=>'Agent 对话模型不可用，请检查 AIGC 对话基础配置'];
        }
        $id=(string)($resolved['market_product_id']??'');
        $model=self::match($catalog['agent'],$id,'');
        if (!$model) return $none+['reason'=>'Agent 对话模型不支持 PPT 所需的工具调用，请指定其他制作模型'];
        foreach (['input','output'] as $side) {
            $price=$model[$side];
            if ((int)($price['sku_id']??0)<=0 || $price['sku_id']!==($resolved[$side]['sku_id']??null)
                || ($price['usage_unit_size']??0)<=0 || ($price['platform_price']??-1)<0 || ($price['tenant_price']??-1)<0)
                return $none+['reason'=>'Agent 对话模型的计费规格不可用'];
        }
        return ['id'=>$id,'name'=>$model['name'],'reason'=>''];
    }

    /** Share one market snapshot between Agent and slides. Never cache across a quote and its confirmation. */
    private static function snapshot(int $tenant,array $local,?array $catalog,bool $admin): array
    {
        return MarketCatalogReadScope::run(static function()use($tenant,$local,$catalog,$admin){
            $platform=$tenant?self::current(0):$local;
            $catalog??=self::catalog($tenant);
            $dialog=$tenant && ($admin || !empty($local['roles']['agent']['follow_dialog']))
                ? self::dialogModel($tenant,$catalog) : null;
            $policy=self::compile($platform,$local,$catalog,$tenant>0,$dialog);
            if (!$admin) return $policy;
            return ['options'=>$catalog,'effective'=>$policy['models'],'issues'=>$policy['issues'],
                'platform_limits'=>$tenant?array_intersect_key($platform,array_flip(['status','max_pages','max_new_images','max_user_points','review_rounds','review_seconds'])):[],
                'renderer_ready'=>SlideProof::available(),
                'platform'=>$tenant?$platform['roles']:[]]+($dialog?['dialog_model'=>$dialog]:[]);
        });
    }

    public static function adminModels(int $tenant): array
    {
        return self::snapshot($tenant,self::current($tenant),null,true);
    }

    /** Automatic review can request new layouts. Manual review only reads the supplied screenshot. */
    public static function canAutoReview(array $policy): bool
    {
        $models=$policy['models'];
        return $policy['review_rounds']>0 && isset($models['agent'],$models['layout'],$models['vision']) && SlideProof::available();
    }

    public static function resolve(int $tenant,?array $draft=null,?array $catalog=null): array
    {
        $local=$draft===null ? self::current($tenant) : self::validate($tenant,$draft);
        return self::snapshot($tenant,$local,$catalog,false);
    }

    public static function detail(int $tenant): array
    {
        $data=self::current($tenant);
        return $tenant ? AppDisplayConfigService::appendToConfig($tenant,'aigc_ppt',$data) : $data;
    }

    public static function save(int $tenant,int $admin,array $data): array
    {
        $next=self::validate($tenant,$data);
        $effective=self::snapshot($tenant,$next,null,false);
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
                // A resumed illustration job already knows the exact remaining slide slots.
                $count=isset($policy['image_counts']) ? ($policy['image_counts'][$role]??0)
                    : ($role==='edit'?1:($role==='cover'?min(1,$n):max(0,$n-(int)isset($policy['models']['cover']))));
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
