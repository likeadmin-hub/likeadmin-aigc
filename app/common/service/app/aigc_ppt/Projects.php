<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_ppt;

use app\common\service\app\aigc_llm\agent\PresentationThread;

use app\common\service\ai\AiTaskJobService;
use app\common\service\point\PointService;
use InvalidArgumentException;
use think\facade\{Db,Cache};

final class Projects
{
    public const BOOK='aigc_ppt_book', RUN='aigc_ppt_run', CHANGE='aigc_ppt_change', JOB='ppt_design_v2';
    public const ACTIVE=['queued','brief','plan','direct','compose','illustrate','proof','verify','reflow','jury','review','assist'];
    public static function owner(int $t,int $u): array { return ['tenant_id'=>$t,'user_id'=>$u]; }
    public static function book(int $t,int $u,int $id,bool $lock=false): array
    {
        $q=Db::name(self::BOOK)->where(self::owner($t,$u)+['id'=>$id,'delete_time'=>0]);
        $row=($lock?$q->lock(true):$q)->find();
        if (!$row) throw new InvalidArgumentException('项目不存在或无权访问');
        foreach (['document','brief'] as $field) $row[$field]=json_decode($row[$field],true,64,JSON_THROW_ON_ERROR);
        return $row;
    }
    public static function run(array $book,bool $lock=false): array
    {
        if (!$book['active_run']) return [];
        $q=Db::name(self::RUN)->where(self::owner($book['tenant_id'],$book['user_id'])+['id'=>$book['active_run'],'project_id'=>$book['id']]);
        $run=($lock?$q->lock(true):$q)->find();
        if (!$run) throw new InvalidArgumentException('任务不存在');
        foreach (['context','events','policy'] as $k) $run[$k]=json_decode($run[$k],true,64,JSON_THROW_ON_ERROR);
        return $run;
    }
    public static function info(array $b,array $r): array
    {
        $c=$r['context']??[];
        if (($r['state']??'')==='await_plan'&&!empty($c['copy_stops'])) $c=CreativeDirection::recheck($c);
        $pending=self::inbox($b,$r);
        $activity='';
        if (!empty($c['uncertain'])) $activity='uncertain';
        elseif (in_array($r['state']??'',self::ACTIVE,true)) {
            $activity=!empty($c['receipt'])?'receipt':(!empty($c['working'])?'running':'waiting');
        }
        if (!empty($c['reconcile']['pending'])&&in_array($r['state'],self::ACTIVE,true)) $activity='reconciling';
        $quality=($c['quality']['revision']??-1)==$b['revision']?$c['quality']:null;
        if ($quality) $quality['review_pending']=StudioCheck::reviewPending($quality,!empty($r['policy']['auto_review']));
        $page=match($r['state']??'') {
            'compose'=>PptPlanner::page($c),
            'reflow','jury','illustrate'=>array_search($r['state']==='illustrate'?($c['slots'][0]['slide_id']??''):($c['reflow'][0]??''),array_column($b['document']['slides'],'slide_id'),true),
            default=>null,
        };
        if (in_array($r['state']??'',['reflow','jury','illustrate'],true)) $page=$page===false?null:$page+1;
        $focus=null;
        if (($r['state']??'')==='assist'&&!empty($r['policy']['collaboration'])) {
            $focus=isset($c['held'])?'proposal':(!empty($c['selected'])?'selection':(empty($c['scope'])?'discuss':'edit'));
        }
        return ['agent'=>PptAgent::present($r,$quality),'can_finish_review'=>($r['state']??'')==='failed'&&StudioCheck::canFinishReview($b,$r,$c),'layout_families'=>$c['director']??[],'schedule'=>PptPlanner::summary($c),'work_plan'=>WorkPlan::view($b,$r),'guide_from'=>WorkPlan::fromPage($r),'guides'=>WorkPlan::guides($b,$r),
            'template_session_id'=>(int)($b['brief']['template_session_id']??0),'template_key'=>$b['brief']['template_key']??null,'template_materials'=>$b['brief']['template_materials']??[],'pinned'=>!empty($b['brief']['pinned']),'conversation'=>$b['brief']['conversation']??[],'asking'=>isset($b['brief']['aside']),
            'live_reply'=>LiveReply::read($b,$r),'live_question'=>$b['brief']['aside']['question']??null,'memory'=>PptMemory::read($b),'focus'=>$focus,'execution'=>PptAgent::execution($c['kernel']['log']??[]),'quality'=>$quality,'page_in_progress'=>$page,'elapsed'=>max(0,time()-(int)($c['working']??$r['update_time']??time())),
            'recovery'=>$c['recovery']??null,'repairing'=>isset($c['correction'])||isset($c['art_feedback']),
            'activity'=>$activity,'auto_review'=>(bool)($r['policy']['auto_review']??false),'estimate_points'=>$r['policy']['estimate_points']??null,
            'pending'=>$pending,'suggestion'=>($b['revision']==($r['base_revision']??-1)?($c['suggestion']??null):null),
            'completed_pages'=>count($c['generated']??[]),'remaining_images'=>count($c['slots']??[]),
            'turns'=>$c['turns']??0,'updates'=>$c['updates']??[]]+ ['id'=>(int)$b['id'],'title'=>$b['title'],'revision'=>(int)$b['revision'],'document'=>$b['document'],
            'run_id'=>(int)$b['active_run'],'state'=>$r['state']??'done','error'=>$r['error']??'','events'=>$r['events']??[],
            'creative'=>isset($c['design'])?array_intersect_key($c['design'],array_flip(['concepts','choice','direction'])):null,
            'audits'=>$c['audits']??[],'planned_pages'=>count($c['plan']??[]),
            'chat'=>PptAgent::displayChat($b,$c['chat']??[]),'question'=>$c['question']??null,'plan'=>$c['plan']??[],'warnings'=>$c['warnings']??[],
            'proposal'=>$c['proposal']??null,'retryable'=>($c['resume']??'')!=='proposal'&&empty($c['uncertain'])&&in_array($r['state']??'',['failed','canceled','paused'],true),'pages'=>$r['policy']['pages']??0,'images'=>$r['policy']['images']??0];
    }
    public static function detail(int $t,int $u,int $id): array
    {
        $b=self::book($t,$u,$id);
        return self::info($b,self::run($b));
    }
    public static function events(int $t,int $u,int $id,array $p): array
    {
        $b=self::book($t,$u,$id);
        $r=self::run($b);
        $info=self::info($b,$r);
        if ((int)($p['revision']??-1)===(int)$b['revision']) unset($info['document']);
        if ((int)($p['run_id']??0)===(int)$b['active_run']) {
            $info['events']=array_values(array_filter($info['events'],static fn($v)=>$v['seq']>(int)($p['since']??0)));
        }
        if ($info['template_session_id'] && $info['events'] && !in_array($info['state'],self::ACTIVE,true)) {
            PresentationThread::syncCompleted($b);
        }
        return $info;
    }
    public const COVER = "JSON_EXTRACT(document, '$.slides[0]') AS cover";

    public static function lists(int $t,int $u,int $page,bool $covers=false,string $search=''): array
    {
        $q=Db::name(self::BOOK)->where(self::owner($t,$u)+['delete_time'=>0]);
        if ($search!=='') $q->whereLike('title','%'.addcslashes(mb_substr($search,0,100),'%_\\').'%');
        $count=(clone $q)->count();
        $q->field('id,title,page_count,update_time,revision');
        if ($covers) $q->fieldRaw(self::COVER);
        $q->fieldRaw("COALESCE(JSON_EXTRACT(brief, '$.pinned'),0) AS pinned");
        $lists=$q->order('pinned desc,update_time desc,id desc')->page(max(1,$page),24)->select()->toArray();
        foreach ($lists as &$book) {
            $book['pinned']=(bool)(int)$book['pinned'];
            if ($covers) $book['cover']=json_decode((string)$book['cover'],true);
        }
        unset($book);
        return compact('count','lists');
    }
    /** An existing book has already been authenticated. Only changes with a complete
     * document can be previewed, restored or downloaded. */
    private static function snapshot(array $book,mixed $revision): array
    {
        if ((!is_int($revision)&&!is_string($revision))||!preg_match('/^[1-9]\d{0,9}$/D',(string)$revision)||
            (int)$revision>(int)$book['revision']) throw new InvalidArgumentException('版本不存在');
        $t=(int)$book['tenant_id'];$u=(int)$book['user_id'];
        $row=Db::name(self::CHANGE)->where(self::owner($t,$u)+['project_id'=>$book['id'],'revision'=>(int)$revision])
            ->whereNotNull('document')->field('revision,action,create_time,document')->find();
        if (!$row) throw new InvalidArgumentException('版本不存在');
        $row['document']=json_decode($row['document'],true,64,JSON_THROW_ON_ERROR);
        Assets::imageIds($t,$u,$row['document']);
        return $row;
    }

    public static function history(int $t,int $u,int $id,array $options=[]): array
    {
        $book=self::book($t,$u,$id);
        if (array_key_exists('revision',$options)) return self::snapshot($book,$options['revision']);
        $q=Db::name(self::CHANGE)->where(self::owner($t,$u)+['project_id'=>$id])->whereNotNull('document');
        if (isset($options['before_revision'])) $q->where('revision','<',(int)$options['before_revision']);
        return $q->field('revision,action,create_time')->order('revision desc')->limit(100)->select()->toArray();
    }
    public static function config(int $t): array
    {
        $p=ModelPolicy::resolve($t);
        $models=$p['status']?$p['models']:[];
        $images=isset($models['image'])?$p['max_new_images']:0;
        return ['continuous'=>true,'collaboration'=>true,'max_pages'=>$p['max_pages'],'max_new_images'=>$images,
            'ai_ready'=>isset($models['agent'],$models['writing'],$models['layout']),
            'agent_ready'=>isset($models['agent']),'layout_ready'=>isset($models['layout']),'document_ready'=>isset($models['document']),
            'redesign_ready'=>isset($models['agent'],$models['layout']),'outline_ready'=>isset($models['writing'],$models['layout']),
            'can_insert_image'=>$images>0,'can_edit_image'=>$images>0&&isset($models['edit']),
            'auto_review_ready'=>!empty($p['status'])&&ModelPolicy::canAutoReview($p),
            'vision_ready'=>isset($models['vision'])];
    }
    private static function key(mixed $value): string
    {
        if (!is_string($value)||!preg_match('/^[\w-]{12,88}$/D',$value)) throw new InvalidArgumentException('请求标识无效');
        return $value;
    }
    private static function fingerprint(array $p): string
    {
        unset($p['quote_id']);
        ksort($p);
        return hash('sha256',Deck::encode($p));
    }
    private static function noImages(string $prompt): bool
    {
        return (bool)preg_match('/(?:不要|禁止|无需|無需|不需要|不加|不使用|不生成|不配)(?:任何|生成|使用|添加)?(?:配图|配圖|图片|圖片|插图|插圖|图像|圖像|图|圖)|(?:配图|配圖|图片|圖片|插图|插圖|图|圖)(?:都|全)?(?:不要|取消|不需要|不用|停掉)|纯文字|純文字|\b(?:no (?:more )?images|without images|text only|skip (?:the )?(?:remaining )?images)\b/iu',$prompt);
    }

    public static function quote(int $t,int $u,array $input,bool $check=false): array
    {
        $p=ModelPolicy::resolve($t);
        if (!$p['status']) throw new InvalidArgumentException('当前不可继续生成，已保留完成的页面');
        $action=$input['action']??'create';
        $default=in_array($action,['create','outline','retry'],true)?min(6,$p['max_pages']):1;
        $pages=filter_var($input['pages']??$default,FILTER_VALIDATE_INT);
        $images=filter_var($input['images']??0,FILTER_VALIDATE_INT);
        if ($pages===false||$images===false||$images>$pages||$pages<1||$pages>50||$images<0
            ||($images&&!in_array($action,['create','outline','retry','edit_image','insert_image'],true))) {
            throw new InvalidArgumentException('页数或生图数量超出限制');
        }
        $p['no_art']=self::noImages((string)($input['prompt']??''));
        if ($p['no_art']) $images=0;
        $p['pages']=$pages; $p['images']=$images;
        if (array_key_exists('design_advice',$input)) {
            if ($action!=='ask_live'||!in_array($input['design_advice'],[true,false,1,0,'0','1'],true)) throw new InvalidArgumentException('试算操作无效');
            // Opt-in, read-only advice. The requester can never supply a model id or route a write.
            if (!empty($input['design_advice'])) $p['design_advice']=true;
        }
        if ($action!=='create'&&isset($input['prompt'])) throw new InvalidArgumentException('请求用途无效');
        if (!in_array($action,['assist','redesign','edit_image','insert_image','review','collaborate','ask_live','outline','retry','create'],true)) throw new InvalidArgumentException('试算操作无效');
        if (isset($input['request_key'])&&$action!=='create') throw new InvalidArgumentException('请求用途无效');
        if (in_array($action,['assist','redesign','review','edit_image','insert_image','retry','collaborate','ask_live','outline'],true)) {
            $book=self::book($t,$u,(int)($input['project_id']??0));
            if (!empty($input['template_fill']) && ($action!=='collaborate' || empty($book['brief']['template_key'])
                || !empty($input['selected']) || !empty($input['read_only']) || !empty($input['images']))) {
                throw new InvalidArgumentException('请选择模板副本并确认整稿创作范围');
            }
            if (isset($input['template_material_ids'])) {
                if ($action!=='collaborate' || empty($book['brief']['template_key']) || !is_array($input['template_material_ids'])) throw new InvalidArgumentException('请选择可读取正文的参考资料');
                TemplateDraft::materials($t,$u,$input['template_material_ids']);
            }
            if (!empty($input['template_fill']) && (!is_int($input['template_pages']??0) || ($input['template_pages']??0)<0 || ($input['template_pages']??0)>$p['max_pages'])) throw new InvalidArgumentException('页数或生图数量超出限制');
            if ($action==='retry'||$action==='outline') $previous=self::run($book);
            if ($action==='ask_live') {
                $parent=self::run($book);
                if (!$parent||$parent['id']!=($input['run_id']??-1)||!in_array($parent['state'],self::ACTIVE,true)) throw new InvalidArgumentException('任务状态已经改变，请刷新');
                $p['aside']=(int)$parent['id'];
            } elseif ((int)$book['revision']!==(int)($input['base_revision']??-1)) throw new InvalidArgumentException('版本冲突，请刷新');
            // An explicit correction can be previewed as a manual edit. Never issue a
            // free model quote or accept a preview as proof of payment in command().
            if (!$check && ($input['cell_preview']??false)===true && empty($input['read_only'])
                && in_array($action,['assist','collaborate'],true)) {
                $cell=DataCellEdit::preview($book['document'],$input);
                if ($cell!==null) {
                    $run=self::run($book);
                    if (($run['state']??'done')!=='done'||($run['id']??0)!=($input['run_id']??-1)) {
                        throw new InvalidArgumentException('任务状态已经改变，请刷新');
                    }
                    return ['cell_edit'=>$cell,'revision'=>(int)$book['revision']];
                }
            }
            if ($action==='insert_image') {
                $slot=$input['slide_id']??null;
                $page=is_string($slot)?(array_column($book['document']['slides'],null,'slide_id')[$slot]??null):null;
                if (!$page||count($page['objects'])>=180||$images!==1||$pages!==1||!empty($input['selected']))
                    throw new InvalidArgumentException('请选择一页插入一张配图');
                Deck::text($input['instruction']??null,3000,true);
            }
            if ($action==='edit_image'&&$images!==1) throw new InvalidArgumentException('改图不可用');
        }
        $stage=TaskModelPolicy::stage($action,$previous??[]);
        $canAskDesigner=$action==='ask_live'&&isset($p['models']['agent'],$p['models']['layout'])
            &&$p['models']['agent']['id']!==$p['models']['layout']['id'];
        $base=$action==='retry'?($previous['policy']??[]):[];
        if ($action==='retry') {
            if (!$base||!empty($base['aside'])||!in_array($previous['state'],['failed','canceled','paused'],true)||!empty($previous['context']['uncertain'])) {
                throw new InvalidArgumentException('请先核对原任务回执');
            }
            if ($images&&($images!=$base['images']||in_array($stage,['assist','review'],true))) {
                throw new InvalidArgumentException('继续生成需要保持原页数和配图数量');
            }
            $p['no_art']=!empty($base['no_art']);
        }
        $p['collaboration']=$action==='retry'?($base['collaboration']??false):in_array($action,['collaborate','ask_live'],true);
        if ($p['collaboration']&&($images!==0||$pages!==1)) throw new InvalidArgumentException('对话模式不包含生图或整稿生成');
        if ($action==='outline'&&self::noImages(($book['brief']['prompt']??'')."\n".($input['instruction']??''))) {
            $p['no_art']=true;
            $images=$p['images']=0;
        }
        $resume=$action==='retry'?$previous['context']:[];
        if ($action==='retry'&&(!empty($input['skip_images'])||!empty($resume['skip_images'])
            || (($resume['resume']??'')==='illustrate'&&empty($resume['slots']))
            || self::noImages(implode("\n",$resume['updates']??[])))) {
            $images=$p['images']=0;
            $p['no_art']=true;
        }
        if ($action==='retry') {
            if ($pages!=$base['pages']||($images!=$base['images']&&(!$p['no_art']||$images!==0))) {
                throw new InvalidArgumentException('继续生成需要保持原页数和配图数量');
            }
            if ($p['no_art']&&$stage==='illustrate'&&empty($base['auto_review'])) $p['finish_locally']=true;
            if ($previous['state']==='paused') $resume['active_update']=implode("\n",$resume['interruption']??$resume['updates']??[]);
        }
        if (($action==='create'&&!empty($input['brief_confirmed']))||!empty($base['brief_confirmed'])) $p['brief_confirmed']=true;
        $p['auto_pages']=$action==='retry'?($base['auto_pages']??false):(in_array($action,['create','outline'],true)&&!empty($input['auto_pages']));
        $p['auto_review']=$action==='retry'?($base['auto_review']??false):(!$p['collaboration']&&in_array($action,['create','outline'],true)&&!empty($input['auto_review']));
        if ($action==='outline'&&($previous['state']??'')==='await_plan') $p['auto_review']=!empty($previous['policy']['auto_review']);
        $p['redesign']=$action==='redesign'||!empty($base['redesign']);
        $p['allow_reflow']=$action==='retry'?($base['allow_reflow']??false):$p['auto_review'];
        $p['creative_retry']=$action==='retry'?($base['creative_retry']??false):($p['redesign']||$p['allow_reflow']);
        $p['compare_visual']=$action==='retry'?($base['compare_visual']??false):
            ($p['redesign']&&$p['review_rounds']>0&&isset($p['models']['vision'])&&SlideProof::available());
        if ($p['redesign']&&($pages!==1||$images!==0||!empty($input['selected']))) throw new InvalidArgumentException('整页重设计仅限一页，使用现有素材');
        if (($p['auto_review']||$p['compare_visual'])&&!ModelPolicy::canAutoReview($p)) throw new InvalidArgumentException('自动审稿暂不可用，请取消自动审稿或检查模型与渲染环境');
        $brief=$book['brief']??['prompt'=>trim(Deck::text($input['prompt']??'',6000)),'review_plan'=>!empty($input['review_plan'])];
        if ($stage==='queued') {
            $ids=$brief['asset_ids']??($input['asset_ids']??[]);
            if (!is_array($ids)||count($ids)>8) throw new InvalidArgumentException('最多上传八份资料');
            $p['read_images']=in_array('image',array_column(Assets::owned($t,$u,$ids),'kind'),true);
        }
        if ($action==='outline'&&$book['document']['slides']) throw new InvalidArgumentException('已有文稿请直接提出修改建议');
        if ($action==='outline') $resume['replan']=true;
        if ($action==='insert_image') $resume['slots']=[['role'=>'image']];
        if ($action==='edit_image') $resume['slots']=[['role'=>'edit']];
        if ($pages>=13&&empty($p['auto_pages'])&&in_array($action,['create','retry'],true)&&
            (!empty($base['page_batches'])||isset($base['agent_allowance'])||isset($input['creation_limit'])||
                (!empty($input['agent_engine'])&&\app\common\service\agent\AgentPilot::mode($t)==='pilot'))) $p['page_batches']=true;
        if ($action==='retry'&&$p['auto_review']) {
            $p['review_ceiling']=(int)($base['review_rounds']??1);
            $p['review_rounds']=min($p['review_rounds'],$p['review_ceiling']);
        }
        $p=TaskModelPolicy::scope($p,$stage,$brief,$resume);
        $estimate=TaskModelPolicy::estimate($p);
        if ($action==='create'&&isset($input['creation_limit'])) {
            if (!is_numeric($input['creation_limit'])||$input['creation_limit']<=0)
                throw new InvalidArgumentException('任务限额无效');
            $p['max_user_points']=min($p['max_user_points'],(float)$input['creation_limit']);
            $p['agent_allowance']=$p['max_user_points'];
        } elseif (in_array($action,['retry','outline'],true)&&isset($previous['policy']['agent_allowance'])) {
            // The previous cap already deducted its own ancestors. Never recharge the same link.
            $prior=\app\common\service\agent\TaskCharges::read($t,$u,[self::RUN=>[(int)$previous['id']]]);
            $p['max_user_points']=min($p['max_user_points'],\app\common\service\agent\TaskCharges::remaining(
                $prior,(float)$previous['policy']['agent_allowance']));
            $p['agent_allowance']=$p['max_user_points'];
        }
        $p['estimate_points']=$estimate['total_user_price'];
        if ($estimate['total_user_price']>$p['max_user_points']) throw new InvalidArgumentException('预计消耗超过单次任务上限，请减少页数或图片数量');
        if ($p['collaboration']) $p['conversation_cap']=$estimate['total_user_price'];
        $digest=hash('sha256',Deck::encode([$t,$u,self::fingerprint($input),TaskModelPolicy::snapshot($p),$estimate]));
        if ($check) {
            $key=self::key($input['quote_id']??null);
            if (Cache::get('ppt_quote_'.$key)!==$digest) throw new InvalidArgumentException('报价已过期或配置已变更，请重新试算');
            try {
                PointService::assertCanConsumeAmounts($t,$u,(float)$estimate['total_tenant_cost'],(float)$estimate['total_user_price']);
            } catch (\RuntimeException $e) {
                // Surface wallet admission errors in chat. Database and transport failures keep their normal handling.
                if (empty($p['brief_confirmed'])||get_class($e)!==\RuntimeException::class) throw $e;
                throw new InvalidArgumentException($e->getMessage(),0,$e);
            }
            return $p;
        }
        $key=bin2hex(random_bytes(16));
        Cache::set('ppt_quote_'.$key,$digest,300);
        return ['design_advice'=>$action==='ask_live'&&!empty($p['design_advice']),
            'can_ask_designer'=>$canAskDesigner,
            'conversation_turns'=>$p['collaboration']?Collaboration::TURNS:0,'quote_id'=>$key,'expires_at'=>time()+300,
            'terms_id'=>$digest,'points'=>$estimate['total_user_price'],'images'=>isset($p['image_counts'])?array_sum($p['image_counts']):$images,
            'limit'=>$p['max_user_points'],'creative_retry'=>$p['creative_retry'],'allow_reflow'=>$p['allow_reflow'],'compare_visual'=>$p['compare_visual'],'auto_review'=>$p['auto_review'],'auto_pages'=>$p['auto_pages'],'pages'=>$pages,'review_rounds'=>$p['auto_review']?$p['review_rounds']:0];
    }

    public static function create(int $t,int $u,array $p,?string $agentRequest=null): array
    {
        $owner=self::owner($t,$u);
        $where=$owner+['request_key'=>self::key($p['request_key']??null)];
        $hash=self::fingerprint($p);
        $existing=Db::name(self::BOOK)->where($where)->find();
        if ($existing) {
            if ($hash!==$existing['fingerprint']) throw new InvalidArgumentException('请求标识重复');
            return self::detail($t,$u,(int)$existing['id']);
        }
        $prompt=trim(Deck::text($p['prompt']??'',6000));
        $ids=array_values(array_unique(array_map('intval',$p['asset_ids']??[])));
        if (count($ids)>8) throw new InvalidArgumentException('最多上传八份资料');
        Assets::owned($t,$u,$ids);
        $brief=['prompt'=>$prompt,'asset_ids'=>$ids,'style'=>Deck::text($p['style']??'',800),'language'=>Deck::text($p['language']??'zh-CN',30),'review_plan'=>!empty($p['review_plan'])];
        if ($agentRequest!==null) {
            $brief['user_request']=$agentRequest;
            if (!empty($p['brief_confirmed'])&&!empty($p['approach'])) $brief['approach']=mb_substr($p['approach'],0,6000);
        }
        $import=isset($p['document']);
        if (isset($p['template_key'])) {
            if (!$import || !is_string($p['template_key'])) throw new InvalidArgumentException('模板版本不可用');
            $template=SlideTemplates::select($t,$p['template_key']);
            $p['document']=SlideTemplates::apply($p['document'],$template['fields']);
            $brief['template_key']=$template['key'];
            $brief['template_materials']=array_map(static fn($row)=>array_diff_key($row,['text'=>true]),TemplateDraft::materials($t,$u,$ids));
        }
        if (!$import&&!$prompt&&!$ids) throw new InvalidArgumentException('请描述主题或上传资料');
        if (isset($p['action'])) throw new InvalidArgumentException('请求用途无效');
        $policy=$import?[]:self::quote($t,$u,$p,true);
        $doc=$import?Deck::check($p['document'],self::config($t)['max_pages'],Assets::imageIds($t,$u,$p['document'])):Deck::EMPTY;
        if ($import&&!$doc['slides']) throw new InvalidArgumentException('没有可编辑页面');
        $title=$import?trim(Deck::text($p['title']??'',255)):$prompt;
        if (!$import&&empty($policy['auto_pages'])) {
            $copy=WorkPlan::supplied($prompt,$policy['pages']);
            if ($copy) $title=$copy[0]['title'];
        }
        $id=Db::transaction(static function() use($where,$hash,$brief,$prompt,$title,$doc,$policy,$import) {
            $now=time();
            $created=Db::name(self::BOOK)->extra('IGNORE')->insert($where+['fingerprint'=>$hash,'title'=>mb_substr($title?:'演示文稿',0,80),
                'document'=>Deck::encode($doc),'brief'=>Deck::encode($brief),'create_time'=>$now,'update_time'=>$now,'page_count'=>count($doc['slides'])]);
            $b=Db::name(self::BOOK)->where($where)->lock(true)->find();
            if (!$b||$hash!==$b['fingerprint']) throw new InvalidArgumentException('请求标识重复');
            if ($created) {
                if ($import) self::write($b,$doc,'import');
                else self::start($b,$policy,'queued',['chat'=>[['role'=>'user','text'=>$prompt?:'根据资料生成演示文稿']]]);
            }
            return (int)$b['id'];
        });
        return self::detail($t,$u,$id);
    }

    /** This mailbox lives outside worker context so a provider response cannot overwrite a new instruction. */
    public static function inbox(array $b,array $r): array
    {
        $mail=$b['brief']['steering']??[];
        return !empty($r)&&($mail['run_id']??0)==$r['id']&&in_array($r['state'],self::ACTIVE,true)?$mail['messages']:[];
    }

    public static function pause(array $b,array $r,array $c): void
    {
        $c['interruption']=self::inbox($b,$r);
        foreach ($c['interruption'] as $line) {
            $c['chat'][]=['role'=>'user','text'=>$line];
            $c['updates'][]=$line;
        }
        $c['updates']=array_slice($c['updates']??[],-8);
        $c['resume']=$r['state'];
        unset($c['working'],$c['observations'],$c['turns'],$c['suggestion'],$c['kernel']);
        Collaboration::record($c,'paused');
        self::advance($b,$r,'paused',$c);
    }

    private static function saveBrief(array $book): void
    {
        Db::name(self::BOOK)->where(self::owner($book['tenant_id'],$book['user_id'])+['id'=>$book['id']])
            ->update(['brief'=>Deck::encode($book['brief'])]);
    }

    private static function askLive(array $b,array $r,array $policy,array $p): void
    {
        if (isset($b['brief']['aside'])) throw new InvalidArgumentException('上一条追问还在处理');
        $question=Deck::text(trim((string)($p['instruction']??'')),1500,true);
        $ctx=$r['context'];
        $chat=[];
        foreach ($b['brief']['conversation']??[] as $pair) {
            if (empty($pair['answer'])) continue;
            $chat[]=['role'=>'user','text'=>$pair['question']];
            $chat[]=['role'=>'assistant','text'=>$pair['answer']];
        }
        $chat[]=['role'=>'user','text'=>$question];
        $ids=array_column($b['document']['slides'],'slide_id');
        $current=in_array($p['slide_id']??null,$ids,true)?$p['slide_id']:($ids[0]??'');
        $summary=['stage'=>$r['state'],'completed'=>count($ctx['generated']??[]),'outline'=>[],
            'objective'=>$ctx['instruction']??$b['brief']['prompt'],'decisions'=>PptAgent::execution(array_slice($ctx['kernel']['log']??[],-5))];
        if ($schedule=PptPlanner::summary($ctx)) {
            $summary['layout_target']=$r['state']==='compose'?$schedule['target']:0;
            $summary['visible_pages']=count($ids);
            $summary['prepared_not_published']=$schedule['held'];
            foreach ($schedule['trail'] as $item) {
                if (in_array($item['page'],$schedule['held'],true)) $summary['prepared_reasons'][$item['page']]=$item['reason'];
            }
            $summary['layout_reason']=$schedule['reason'];
            $summary['reviewed_pages']=$schedule['reviewed'];
            $summary['pending_redesign']=$schedule['pending_review'];
            $summary['pending_images']=[];
            $summary['illustrated']=[];
            foreach ($b['document']['slides'] as $i=>$s) {
                foreach ($s['objects'] as $o) {
                    if ($o['kind']==='image') $summary['illustrated'][]=$i+1;
                    elseif (($o['name']??'')==='配图') $summary['pending_images'][]=$i+1;
                }
            }
            foreach (['pending_images','illustrated'] as $k) $summary[$k]=array_values(array_unique($summary[$k]));
            $summary['planned_images']=array_keys($ctx['design']['scenes']??[]);
        }
        foreach ($ctx['plan']??[] as $i=>$entry) {
            $summary['outline'][]=['page'=>$i+1,'title'=>$entry['title'],'summary'=>mb_substr($entry['summary'],0,120)];
        }
        // The plan is not evidence of a committed slide. Keep the snapshot separate from the user's request.
        PresentationThread::append($b,[['role'=>'user','text'=>$question]]);
        self::start($b,$policy,'assist',[
            'instruction'=>$question,'chat'=>$chat,'live_snapshot'=>$summary,'current'=>$current,'scope'=>[],'selected'=>[]]);
    }

    private static function finishLive(array $b,array $r,array $c,string $state): void
    {
        $aside=$b['brief']['aside']??[];
        if (($aside['id']??0)!=$r['id']) return;
        $answer='';
        if ($state==='done'&&(end($c['chat'])['kind']??'')!=='stalled') foreach (array_reverse($c['chat']) as $line) {
            if ($line['role']==='user') break;
            if (!empty($line['text'])&&empty($line['transient'])) { $answer=$line['text'];break; }
        }
        $b['brief']['conversation'][]=['question'=>$aside['question'],'answer'=>$answer,
            'revision'=>(int)$r['base_revision'],'design_advice'=>!empty($r['policy']['design_advice']),'recovery'=>$c['recovery']['state']??null,'status'=>$answer!==''?'answered':(!empty($c['uncertain'])?'uncertain':'stopped')];
        $b['brief']['conversation']=array_slice($b['brief']['conversation'],-8);
        unset($b['brief']['aside']);
        self::saveBrief($b);
    }

    public static function start(array $b,array $policy,string $state,array $context): int
    {
        $rid=Db::name(self::RUN)->insertGetId(self::owner($b['tenant_id'],$b['user_id'])+['project_id'=>$b['id'],'state'=>$state,
            'base_revision'=>$b['revision'],'policy'=>Deck::encode($policy),'events'=>'[]','context'=>Deck::encode($context),'create_time'=>time(),'update_time'=>time()]);
        if (!empty($policy['aside'])) {
            // This job has its own quote, receipt, cursor and chat. Never replace the main run.
            $b['brief']['aside']=['id'=>(int)$rid,'question'=>$context['instruction']];
            self::saveBrief($b);
        } else {
            Db::name(self::BOOK)->where('id',$b['id'])->update(['active_run'=>$rid,'update_time'=>time()]);
        }
        self::enqueue($b,(int)$rid,0,!empty($policy['aside']));
        return (int)$rid;
    }
    private static function enqueue(array $b,int $run,int $step,bool $aside): void
    {
        AiTaskJobService::enqueue(self::JOB,0,0,self::owner($b['tenant_id'],$b['user_id'])+['project_id'=>$b['id'],'run_id'=>$run,'step'=>$step],$aside?1:0,false,"ppt:v2:$run:$step");
    }
    public static function advance(array $b,array $run,string $state,array $context,string $error='',bool $executed=false): void
    {
        // A question about an unaccepted proposal must never consume or replace that proposal.
        if (isset($context['held'])&&in_array($state,['done','failed','canceled'],true)) {
            $held=$context['held'];
            unset($context['held']);
            if ($held['revision']==$b['revision']) {
                $context['proposal']=$held['proposal'];
                $context['instruction']=$held['instruction'];
                $context['warnings']=$held['warnings'];
                $state='proposal';
            }
        }
        if (empty($run['policy']['aside'])) $context['guides']=WorkPlan::guides($b,$run);
        if ($state==='compose') {
            PptPlanner::schedule($context);
            PptPlanner::strategy($context,PptPlanner::page($context));
        }
        $entries=array_slice($context['chat']??[],count($run['context']['chat']??[]));
        if ($state==='failed' && $error!=='') $entries[]=['role'=>'assistant','text'=>$error];
        PresentationThread::append($b,$entries);
        $step=(int)$run['step']+1;
        $events=$run['events'];
        $events[]=['seq'=>$step,'stage'=>$state,'revision'=>$b['revision'],'time'=>time(),
            'finished'=>$run['state'],'pages'=>count($context['generated']??[]),'remaining_images'=>count($context['slots']??[])];
        $events[array_key_last($events)]['time_ms']=(int)round(microtime(true)*1000);
        if (isset($context['writing'])||$run['state']==='plan')
            $events[array_key_last($events)]['planned']=count($context['writing']['pages']??$context['plan']??[]);
        if ($executed) $events[array_key_last($events)]['agent']=PptAgent::runtime($run['policy'])->owner($run['state']);
        Db::name(self::RUN)->where('id',$run['id'])->update(['state'=>$state,'step'=>$step,'events'=>Deck::encode($events),
            'context'=>Deck::encode($context),'error'=>$error,'update_time'=>time()]);
        if (!empty($run['policy']['aside'])&&!in_array($state,self::ACTIVE,true)) self::finishLive($b,$run,$context,$state);
        if (in_array($state,self::ACTIVE,true)) self::enqueue($b,$run['id'],$step,!empty($run['policy']['aside']));
    }

    public static function write(array &$b,array $doc,string $action,string $command='',string $hash=''): void
    {
        $b['revision']++;
        $b['document']=$doc;
        $json=Deck::encode($doc);
        Db::name(self::BOOK)->where('id',$b['id'])->update(['revision'=>$b['revision'],'document'=>$json,'page_count'=>count($doc['slides']),'update_time'=>time()]);
        self::log($b,$command?:Deck::id(),$hash,$action,$json);
    }
    private static function log(array $b,string $cmd,string $hash,string $action,?string $json=null): void
    {
        Db::name(self::CHANGE)->insert(self::owner($b['tenant_id'],$b['user_id'])+['project_id'=>$b['id'],'command_id'=>$cmd,'fingerprint'=>$hash,
            'revision'=>$b['revision'],'action'=>$action,'document'=>$json,'create_time'=>time()]);
    }

    private static function editedPlan(array $ctx,array $p): array
    {
        $plan=$p['plan']??$ctx['plan'];
        if (!is_array($plan)||count($plan)!==count($ctx['plan'])) throw new InvalidArgumentException('大纲页数已变化');
        if (!array_is_list($plan)) throw new InvalidArgumentException('大纲顺序已变化');
        foreach ($plan as $i=>$entry) {
            foreach (['title','summary'] as $k) $ctx['plan'][$i][$k]=Deck::text($entry[$k]??'',$k==='title'?120:600,$k==='title');
            if (isset($entry['blocks'])) {
                if (!is_array($entry['blocks'])||!array_is_list($entry['blocks'])||count($entry['blocks'])>6) throw new InvalidArgumentException('正文段落超出限制');
                $ctx['plan'][$i]['blocks']=array_map(static fn($text)=>Deck::text($text,300),$entry['blocks']);
            }
        }
        return $ctx['plan'];
    }

    public static function command(int $t,int $u,array $p,array $allowed): array
    {
        $action=$p['action']??'';
        if (!in_array($action,$allowed,true)) throw new InvalidArgumentException('操作无效');
        $id=(int)($p['project_id']??0);
        $cmd=self::key($p['command_id']??null);
        $hash=self::fingerprint($p);
        $where=self::owner($t,$u)+['project_id'=>$id,'command_id'=>$cmd];
        $paid=in_array($action,['assist','redesign','review','retry','edit_image','insert_image','collaborate','ask_live','outline'],true);
        $policy=$paid&&!Db::name(self::CHANGE)->where($where)->find()?self::quote($t,$u,$p,true):[];
        Db::transaction(static function() use($t,$u,$id,$where,$cmd,$hash,$p,$action,$policy) {
            $b=self::book($t,$u,$id,true);
            if ($existing=Db::name(self::CHANGE)->where($where)->find()) {
                if ($existing['fingerprint']!==$hash) throw new InvalidArgumentException('请求标识重复');
                return;
            }
            $r=self::run($b,true);
            $state=$r['state']??'done';
            $ctx=$r['context']??[];
            $active=in_array($state,self::ACTIVE,true);
            if ($action==='memory') {
                PptMemory::save($b,$p);
            } elseif ($action==='pin') {
                if (!is_bool($p['pinned']??null)) throw new InvalidArgumentException('请选择置顶状态');
                $b['brief']['pinned']=(int)$p['pinned'];
                Db::name(self::BOOK)->where(self::owner($t,$u)+['id'=>$id])->update(['brief'=>Deck::encode($b['brief'])]);
            } elseif ($action==='rename'||$action==='delete') {
                if ($action==='delete') PresentationThread::detach($b);
                if (($active||isset($b['brief']['aside']))&&$action==='delete') throw new InvalidArgumentException('请先停止当前任务');
                if ($action==='delete') Db::name(PptMemory::TABLE)->where(self::owner($t,$u)+['project_id'=>$id])->delete();
                $delta=$action==='rename'?['title'=>Deck::text($p['title']??'',120,true)]:['delete_time'=>time()];
                Db::name(self::BOOK)->where('id',$id)->update($delta+['update_time'=>time()]);
            } elseif (in_array($action,['patch','restore','apply_proposal'],true)) {
                if ((int)($p['base_revision']??-1)!==(int)$b['revision']) throw new InvalidArgumentException('版本冲突，请保留本地副本并重新载入');
                $doc=$p['document']??[];
                if ($action==='apply_proposal') {
                    $proposal=$ctx['proposal']??[];
                    if ($state!=='proposal'||empty($proposal['digest'])||(int)$r['base_revision']!==(int)$b['revision']) throw new InvalidArgumentException('提案已过期，请重新生成');
                    $doc=Composition::apply($proposal,(string)($p['digest']??''));
                    if (!empty($proposal['variants'])&&!empty($ctx['audits'])) {
                        $last=array_key_last($ctx['audits']);
                        $ctx['audits'][$last]['applied']=1;
                        $ctx['audits'][$last]['user_choice']=1+array_search($p['digest'],array_column($proposal['variants'],'digest'),true);
                    }
                    $choice=!empty($proposal['variants'])?1+array_search($p['digest'],array_column($proposal['variants'],'digest'),true):0;
                    $decision=['revision'=>(int)$b['revision']+1,'choice'=>$choice,
                        'pages'=>array_values(array_unique(array_column($proposal['operations'],'slide_id'))),
                        'instruction'=>$ctx['instruction']??''];
                    $ctx['decisions'][]=$decision;
                    $ctx['decisions']=array_slice($ctx['decisions'],-12);
                    Collaboration::record($ctx,'applied',['revision'=>$decision['revision'],'choice'=>$choice]);
                } elseif ($action==='restore') {
                    if ($active) throw new InvalidArgumentException('请先停止当前任务');
                    $doc=self::snapshot($b,$p['target']??null)['document'];
                }
                $limit=min(ModelPolicy::current(0)['max_pages'],ModelPolicy::current($t)['max_pages']);
                $doc=Deck::check($doc,max(count($b['document']['slides']),$limit),Assets::imageIds($t,$u,$doc),$b['document'],$action==='patch');
                if (!$doc['slides']) throw new InvalidArgumentException('至少保留一页');
                if ($active&&!empty($ctx['slots'][0]['insert'])) {
                    $slot=$ctx['slots'][0];
                    $target=array_column($doc['slides'],null,'slide_id')[$slot['slide_id']]??null;
                    if (!$target||count($target['objects'])>=180) throw new InvalidArgumentException('请为正在生成的图片保留位置');
                }
                self::write($b,$doc,$action,$cmd,$hash);
                if ($state==='proposal') {
                    if ($action!=='apply_proposal') Collaboration::record($ctx,'expired');
                    unset($ctx['proposal']);
                    self::advance($b,$r,'done',$ctx);
                }
                return;
            } else {
                if (in_array($action,['guide','replace'],true)&&$active&&(int)($p['run_id']??-1)===(int)$b['active_run']) {
                    if ($action==='replace') WorkPlan::replace($b,$r,$p);
                    else WorkPlan::guide($b,$r,$p);
                    self::saveBrief($b);
                    if ($state==='compose'&&!isset($ctx['working'])&&!empty($ctx['agenda'])) {
                        $ctx['guides']=WorkPlan::guides($b,$r);
                        PptPlanner::schedule($ctx);
                        PptPlanner::strategy($ctx,PptPlanner::page($ctx));
                        Db::name(self::RUN)->where('id',$r['id'])->update(['context'=>Deck::encode($ctx)]);
                    }
                    self::log($b,$cmd,$hash,$action);
                    return;
                }
                if ($action==='ask_live'&&$active&&$policy&&(int)($p['run_id']??-1)===(int)$b['active_run']) {
                    self::askLive($b,$r,$policy,$p);
                    self::log($b,$cmd,$hash,$action);
                    return;
                }
                if ($action==='ask_live') throw new InvalidArgumentException('任务状态已经改变，请刷新');
                if ($action==='steer'&&$active&&(int)($p['run_id']??-1)===(int)$b['active_run']) {
                    $lines=self::inbox($b,$r);
                    if (count($lines)>=4) throw new InvalidArgumentException('补充要求已收到，请稍候');
                    $lines[]=Deck::text(trim((string)($p['instruction']??'')),1500,true);
                    $b['brief']['steering']=['run_id'=>(int)$r['id'],'messages'=>$lines];
                    Db::name(self::BOOK)->where(self::owner($t,$u)+['id'=>$id])->update(['brief'=>Deck::encode($b['brief'])]);
                    if (empty($ctx['working'])&&empty($ctx['receipt'])&&empty($ctx['reconcile'])) self::pause($b,$r,$ctx);
                    self::log($b,$cmd,$hash,$action);
                    return;
                }
                if ((int)($p['run_id']??-1)!==(int)$b['active_run']||($p['expected_state']??'')!==$state) throw new InvalidArgumentException('任务状态已经改变，请刷新');
                if ($action==='finish_review'&&$state==='failed') {
                    if ((int)($p['base_revision']??-1)!==(int)$b['revision']||!StudioCheck::canFinishReview($b,$r,$ctx)) {
                        throw new InvalidArgumentException('任务状态已经改变，请刷新');
                    }
                    StudioCheck::finishReview($b,$ctx);
                    self::advance($b,$r,'done',$ctx);
                } elseif ($action==='layout_review'&&$state==='done') {
                    StudioCheck::reviewLayout($b,$ctx,$p,!empty($r['policy']['auto_review']));
                    self::advance($b,$r,'done',$ctx);
                } elseif ($action==='layout_check'&&$state==='done') {
                    StudioCheck::measure($b,$ctx,$p);
                    self::advance($b,$r,'done',$ctx);
                } elseif ($action==='cancel'&&($active||in_array($state,['await_plan','await_answer','proposal'],true))) {
                    if (isset($ctx['working'])||isset($ctx['receipt'])||isset($ctx['reconcile'])) $ctx['uncertain']=true;
                    if ($state==='proposal') Collaboration::record($ctx,'discarded');
                    $ctx['resume']=$state;
                    unset($ctx['proposal'],$ctx['question']);
                    self::advance($b,$r,'canceled',$ctx);
                } elseif ($action==='answer'&&$state==='await_answer') {
                    $ctx['answer']=Deck::text($p['answer']??'',2000,true);
                    if (!empty($ctx['question']['text'])) $ctx['chat'][]=['role'=>'assistant','text'=>$ctx['question']['text']];
                    $ctx['chat'][]=['role'=>'user','text'=>$ctx['answer']];
                    unset($ctx['question']);
                    self::advance($b,$r,'plan',$ctx);
                } elseif ($action==='approve_plan'&&$state==='await_plan') {
                    $original=$ctx['plan'];
                    $ctx=CreativeDirection::recheck($ctx,is_array($p['plan']??null)?$p['plan']:[]);
                    foreach (is_array($p['plan']??null)?$p['plan']:[] as $i=>$page) {
                        if (isset($page['blocks'],$original[$i]['blocks'])&&$page['blocks']===$original[$i]['blocks'])
                            $p['plan'][$i]['blocks']=$ctx['plan'][$i]['blocks'];
                    }
                    $ctx['plan']=self::editedPlan($ctx,$p);
                    CreativeDirection::approveDraft($ctx['plan'],$ctx['copy_stops']??[]);
                    unset($ctx['copy_stops']);
                    $ctx['page_tasks']=WorkPlan::tasks($ctx['plan'],$ctx['page_tasks']??[]);
                    self::advance($b,$r,'direct',$ctx);
                } elseif (!$active&&$policy&&(in_array($state,['done','proposal','failed','canceled','paused'],true)
                    || ($action==='outline'&&in_array($state,['await_plan','await_answer'],true)))) {
                    if ((int)($p['base_revision']??-1)!==(int)$b['revision']) throw new InvalidArgumentException('版本冲突，请刷新');
                    $followUp=$action==='collaborate'&&($state==='proposal'||isset($ctx['held']));
                    if ($state==='proposal'&&!$followUp) Collaboration::record($ctx,'expired');
                    $next=['chat'=>array_slice($ctx['chat']??[],-80)]+array_intersect_key($ctx,array_flip(['design','audits','decisions','answer','requirements','updates']));
                    if ($action==='outline') {
                        if ($b['document']['slides']) throw new InvalidArgumentException('已有文稿请直接提出修改建议');
                        $note=Deck::text($p['instruction']??'',3000,true);
                        $next['chat'][]=['role'=>'user','text'=>$note];
                        $next['replan']=true;
                        $next['outline_input']=$state==='await_plan'?self::editedPlan($ctx,$p):($ctx['plan']??[]);
                        $stage='queued';
                    } elseif ($action==='retry') {
                        if (!in_array($state,['failed','canceled','paused'],true)||!empty($ctx['uncertain'])) throw new InvalidArgumentException('请先核对原任务回执');
                        if ($policy['pages']!=$r['policy']['pages']||($policy['images']!=$r['policy']['images']&&empty($policy['no_art']))) throw new InvalidArgumentException('继续生成需要保持原页数和配图数量');
                        $next+=array_intersect_key($ctx,array_flip(['plan','answer','cursor','direction','facts','instruction','scope','selected','images','slots','previous','screens','generated','proof_offset','draft_review','correction','first_layout','round','feedback',
                            'redesign','reflow','after_reflow','reflow_note','candidates','comparison_revision','reflow_correction','art_feedback','art_attempted','invalid_designs','supplement','current','replan','outline_input','turns','observations','active_update','held','skipped_slots','design_note','local_repairs','kernel','constraints','agenda','rhythm','director','page_tasks','guides','page_constraints','applied_copy','proof_started','delivery_prompt','writing','writing_receipts','proof_retry','template_fill','template_start_title','template_pages']));
                        $stage=TaskModelPolicy::stage('retry',$r);
                        if ($stage==='plan'&&isset($next['writing'])) {
                            // A newly authorized retry may fill exhausted holes, never rewrite accepted pages.
                            foreach ($next['writing']['attempts'] as $n=>$attempts)
                                if ($attempts>=2&&!isset($next['writing']['pages'][$n])) $next['writing']['attempts'][$n]=0;
                        }
                        if (isset($next['proof_started'])) {
                            // Preserve spent review time, excluding the period waiting for user input.
                            $next['proof_started']=time()-max(0,(int)$r['update_time']-(int)$next['proof_started']);
                        }
                        if (!empty($policy['collaboration'])&&$r['base_revision']!=$b['revision']) {
                            throw new InvalidArgumentException('版本冲突，请刷新');
                        }
                        if ($state==='paused') {
                            $next['active_update']=implode("\n",$ctx['interruption']??$ctx['updates']);
                            if ($stage==='compose'&&isset($next['agenda'])) {
                                foreach ($next['agenda']['held'] as $page=>$held) unset($next['rhythm'][$page],$next['page_constraints'][$held['slide_id']],$next['local_repairs'][$held['slide_id']]);
                                $next['agenda']['held']=[];
                                unset($next['agenda']['target']);
                                $next['agenda']['trail']=array_values(array_filter($next['agenda']['trail'],static fn($item)=>$item['page']<=$next['cursor']));
                            }
                            unset($next['candidates'],$next['draft_review'],$next['correction'],$next['first_layout'],$next['art_feedback'],$next['suggestion']);
                            if ($stage==='illustrate'&&empty($next['slots'])) $next['skip_images']=true;
                        }
                        if (!empty($policy['no_art'])) $next['skip_images']=true;
                        if (!empty($ctx['skip_images'])) $next['skip_images']=true;
                        if ($stage==='proof') VisualCheck::reopen($next);
                        if ($stage==='compose') PptPlanner::schedule($next);
                    if ($stage==='assist'&&$state==='paused'&&!empty($policy['collaboration'])) {
                            // Steering may narrow an existing authorization but may not silently expand it.
                            $slides=$b['document']['slides'];
                            $page=array_search($next['current'],array_column($slides,'slide_id'),true);
                            unset($next['template_fill'],$next['template_start_title']);
                            if (Collaboration::readOnly($next['active_update'])) $next['scope']=[];
                            elseif ($page!==false&&$next['scope']&&preg_match('/第.+?[页頁]|封面|最后一页|最後一頁|slides?\s+\d+|只分析|只[讨討][论論]|不[要用]?(?:改|修改)|[別别]改|do not (?:edit|modify)/iu',$next['active_update'])) {
                                $bounds=Collaboration::scope(Collaboration::index($slides),$next['active_update'],$page);
                                $next['scope']=array_values(array_intersect($next['scope'],array_map(static fn($i)=>$slides[$i]['slide_id'],$bounds)));
                            }
                            $next['instruction'].="\n".$next['active_update'];
                            $next['instruction']=mb_substr($next['instruction'],-4500);
                        }
                        if (!in_array($stage,self::ACTIVE,true)) throw new InvalidArgumentException('请使用新指令继续编辑');
                    } elseif ($action==='collaborate') {
                        if (isset($p['template_material_ids'])) {
                            $materials=TemplateDraft::materials($t,$u,$p['template_material_ids']);
                            $b['brief']['asset_ids']=array_column($materials,'id');
                            $b['brief']['template_materials']=array_map(static fn($row)=>array_diff_key($row,['text'=>true]),$materials);
                            self::saveBrief($b);
                        }
                        if ($followUp) {
                            $next['held']=$ctx['held']??['proposal'=>$ctx['proposal'],'revision'=>$r['base_revision'],
                                'instruction'=>$ctx['instruction']??'','warnings'=>$ctx['warnings']??[]];
                            if ($next['held']['revision']!=$b['revision']) throw new InvalidArgumentException('提案已过期，请重新生成');
                        }
                        $slides=$b['document']['slides'];
                        $current=array_search($p['slide_id']??'',array_column($slides,'slide_id'),true);
                        if ($slides&&$current===false) throw new InvalidArgumentException('请选择有效页面');
                        $instruction=Deck::text(trim((string)($p['instruction']??'')),3000,true);
                        $next['instruction']=$instruction;
                        $next['current']=$slides[$current]['slide_id']??'';
                        $next['chat'][]=['role'=>'user','text'=>$instruction];
                        $next['selected']=array_values(array_intersect((array)($p['selected']??[]),array_column($slides[$current]['objects']??[],'object_id')));
                        if (count($next['selected'])!==count((array)($p['selected']??[]))) throw new InvalidArgumentException('选区已经改变');
                        $scope=$slides?Collaboration::scope(Collaboration::index($slides),$instruction,$current):[];
                        $next['scope']=array_map(static fn($i)=>$slides[$i]['slide_id'],$scope);
                        if ($followUp||!empty($p['read_only'])) $next['scope']=[];
                        if (!empty($p['template_fill'])) {
                            if ($followUp || empty($b['brief']['template_key'])) throw new InvalidArgumentException('请先处理当前改稿提案');
                            // Explicit discussion and page-limited edits keep the regular scoped collaboration path.
                            if (!Collaboration::readOnly($instruction) && !TemplateDraft::localEdit($instruction)) {
                                $next['template_fill']=true;
                                $next['template_pages']=$p['template_pages']??0;
                                $next['template_start_title']=$b['title'];
                            }
                        }
                        $stage='assist';
                    } else {
                        $slides=$b['document']['slides'];
                        $page=array_search($p['slide_id']??'',array_column($slides,'slide_id'),true);
                        if ($page===false) throw new InvalidArgumentException('请选择有效页面');
                        $instruction=Deck::text($p['instruction']??'',3000,true);
                        $next['instruction']=$instruction;
                        $next['chat'][]=['role'=>'user','text'=>$instruction];
                        $next['selected']=array_values(array_intersect((array)($p['selected']??[]),array_column($slides[$page]['objects'],'object_id')));
                        if (!empty($p['selected'])&&count($next['selected'])!==count($p['selected'])) throw new InvalidArgumentException('选区已经改变');
                        $outline=[];
                        foreach ($slides as $s) {
                            $titles=array_values(array_filter($s['objects'],static fn($o)=>$o['kind']==='text'));
                            usort($titles,static fn($a,$b)=>[($b['name']??'')==='heading',$b['fontSize']??0]<=>[($a['name']??'')==='heading',$a['fontSize']??0]);
                            $outline[]=['title'=>$titles[0]['text']??''];
                        }
                        $scope=$action==='insert_image'?[$page]:($action==='redesign'?Collaboration::scope($outline,$instruction,$page):PptEditScope::requestedPages($outline,$instruction,$page));
                        if (!$scope) throw new InvalidArgumentException('未找到指定页面');
                        if ($next['selected']&&!in_array($page,$scope,true)) throw new InvalidArgumentException('选区与指令页码不一致，请重新选择');
                        $next['scope']=array_map(static fn($i)=>$slides[$i]['slide_id'],$scope);
                        $stage='assist';
                        if ($action==='redesign') {
                            if (count($scope)!==1||$next['selected']) throw new InvalidArgumentException('请指定一页进行整页重设计');
                            Composition::source($slides[reset($scope)]);
                            $suggested=$ctx['suggestion']??null;
                            if ($suggested&&$suggested['slide_id']===$next['scope'][0]&&$suggested['instruction']===$instruction
                                &&$r['base_revision']==$b['revision']) $next['design_note']=$ctx['design_note']??'';
                            $next['redesign']=true;
                            $next['reflow']=$next['scope'];
                            $stage='reflow';
                        } elseif ($action==='review') {
                            if (!isset($policy['models']['vision'])) throw new InvalidArgumentException('未启用视觉审稿');
                            $next['screens']=array_slice(array_map('intval',(array)($p['screens']??[])),0,4);
                            if (!$next['screens']) throw new InvalidArgumentException('请提供审稿画面');
                            Assets::owned($t,$u,$next['screens']);
                            $stage='review';
                        } elseif ($action==='insert_image') {
                            $next['scope']=[$slides[$page]['slide_id']];
                            $next['slots']=[['slide_id'=>$slides[$page]['slide_id'],'object_id'=>Deck::id(),'insert'=>true,
                                'aspect'=>16/9,'role'=>'image','prompt'=>$instruction]];
                            $stage='illustrate';
                        } elseif ($action==='edit_image') {
                            $object=array_column($slides[$page]['objects'],null,'object_id')[$next['selected'][0]??'']??[];
                            if (empty($object['asset_id'])||!empty($object['locked'])||!isset($policy['models']['edit'])||!$policy['images']) throw new InvalidArgumentException('改图不可用');
                            $next['slots']=[['slide_id'=>$slides[$page]['slide_id'],'object_id'=>$object['object_id'],'asset_id'=>$object['asset_id'],'role'=>'edit','prompt'=>$instruction]];
                            $stage='illustrate';
                        }
                    }
                    if ($action!=='retry'&&$action!=='collaborate') {
                        $next['requirements'][]=$next['instruction']??$note;
                        $next['requirements']=array_slice($next['requirements'],-20);
                    }
                    if ($stage!==$policy['task_stage']) throw new InvalidArgumentException('任务状态已经改变，请刷新');
                    if ($action!=='retry') PresentationThread::append($b,[['role'=>'user','text'=>$next['instruction']??$next['chat'][array_key_last($next['chat'])]['text']??'']]);
                    self::start($b,$policy,$stage,$next);
                } else throw new InvalidArgumentException('当前状态无法执行此操作');
            }
            self::log($b,$cmd,$hash,$action);
        });
        return $action==='delete'?['deleted'=>true]:self::detail($t,$u,$id);
    }

    public static function export(int $t,int $u,array $p): array
    {
        $b=self::book($t,$u,(int)($p['project_id']??0));
        if (array_key_exists('history_revision',$p)) {
            $saved=self::snapshot($b,$p['history_revision']);
            return ['title'=>$b['title'],'document'=>$saved['document'],'revision'=>$saved['revision']];
        }
        if ((int)$b['revision']!==(int)($p['revision']??-1)) throw new InvalidArgumentException('导出前请同步最新版本');
        Assets::imageIds($t,$u,$b['document']);
        return ['document'=>$b['document'],'title'=>$b['title'],'revision'=>$b['revision']];
    }
}
