<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_llm\agent;

use app\common\service\app\AppAccessService;
use app\common\service\app\aigc_ppt\Projects;
use InvalidArgumentException;
use think\facade\Db;

/**
 * A home turn may propose one deck. Only the PPT endpoints issue the quote and
 * create the document. The private request key joins both records across reloads.
 */
final class AgentPresentation
{
    private const KEY = '_presentation_v1';

    public static function eligible(array $run): bool
    {
        $prefs = AgentStore::json($run['preferences']);
        return !empty($prefs['_ppt_client']) && AgentWorkspaceScope::app() === 'aigc_llm'
            && empty($prefs['_workspace']) && empty($prefs['_sequence'])
            && empty(AgentStore::json($run['attachments'])) && mb_strlen($run['content']) <= 6000;
    }

    public static function tool(array $run): AgentFunctionTool
    {
        $schema = ['type'=>'object', 'additionalProperties'=>false, 'required'=>['title','pages','images','approach'], 'properties'=>[
            'title'=>['type'=>'string','description'=>'简短的作品标题，不重复整段要求','maxLength'=>48],
            'approach'=>['type'=>'string','description'=>'直接给用户看的一句话。用用户的语言，具体说这份稿准备怎么讲。不要重复标题页数、报价、步骤或声称已开工。','maxLength'=>90],
            'pages'=>['type'=>'integer','description'=>'采用指定页数，未指定则建议合理页数','minimum'=>1,'maximum'=>100],
            'images'=>['type'=>'integer','description'=>'用户明确要求的新配图上限，默认零','minimum'=>0,'maximum'=>100],
            'outline_first'=>['type'=>'boolean','description'=>'是否要求先确认大纲'],
            'context'=>['type'=>'string','description'=>'仅在接续同一话题时补充前文已确认的资料和要求，不重复本轮原话','maxLength'=>1200],
        ]];
        return new AgentFunctionTool('prepare_presentation','为明确要求制作演示文稿的用户准备可确认的 PPT。仅准备方案，不提交生成。',$schema,
            static fn(array $args)=>self::prepare($run,$args),2);
    }

    private static function access(int $t,int $u): void
    {
        AgentStore::access($t,$u);
        if (AppAccessService::assertTenantCanUse($t,'aigc_ppt',$u,true,false)) throw new InvalidArgumentException('当前账户不可使用 PPT 创作');
    }

    private static function prompt(array $run,string $context): string
    {
        return $context===''?$run['content']:"同一话题已确认的补充资料\n".$context."\n\n本轮要求\n".$run['content'];
    }

    public static function prepare(array $run,array $args): array
    {
        if (!self::eligible($run)) throw new InvalidArgumentException('请在首页用文字描述演示文稿');
        $t=(int)$run['tenant_id']; $u=(int)$run['user_id'];
        self::access($t,$u);
        AgentTopicService::assertResolved($run);
        $config=Projects::config($t);
        if (!$config['ai_ready']) throw new InvalidArgumentException('暂时无法创建演示文稿');
        $title=trim((string)($args['title']??''));
        $pages=(int)($args['pages']??0);
        $images=(int)($args['images']??0);
        if ($title===''||mb_strlen($title)>48||$pages<1||$pages>$config['max_pages']||$images<0||
            $images>min($pages,$config['max_new_images'])) throw new InvalidArgumentException('请检查标题、页数或配图数量，不可擅自减少用户指定页数');
        $context=trim((string)($args['context']??''));
        if (count(AgentTopicService::runIds($run)??[])<2) $context='';
        $prompt=self::prompt($run,$context);
        if (mb_strlen($context)>1200||mb_strlen($prompt)>6000) throw new InvalidArgumentException('演示文稿资料过长，请先精简');
        $approach=trim((string)($args['approach']??''));
        if (mb_strlen($approach)>90||preg_match('/[\r\n]|已(?:经)?(?:生成|创建|提交|完成|开始)|已扣|已收费|正在(?:生成|制作)/u',$approach)) $approach='';
        $data=['title'=>$title,'pages'=>$pages,'images'=>$images,'context'=>$context,'review_plan'=>!empty($args['outline_first']),'approach'=>$approach];
        return Db::transaction(static function()use($t,$u,$run,$data){
            $row=AgentStore::owner('run',$t,$u)->where('id',$run['id'])->lock(true)->find();
            if (!$row||empty($run['lease_token'])||$row['lease_token']!==$run['lease_token']||$row['status']!=='running'
                ||$row['cancel_requested']||!self::eligible($row)
                ||AgentStore::owner('step',$t,$u)->where('run_id',$row['id'])->count()) throw new InvalidArgumentException('本轮无法追加演示文稿');
            $prefs=AgentStore::json($row['preferences']);
            if (!isset($prefs[self::KEY])) {
                $prefs[self::KEY]=$data+['key'=>'home_ppt_'.bin2hex(random_bytes(20))];
                AgentStore::update($row,['preferences'=>AgentStore::encode($prefs)]);
            }
            $saved=$prefs[self::KEY];
            return ['title'=>$saved['title'],'pages'=>$saved['pages'],'instruction'=>'仅用一句话说明内容安排。会话卡显示报价，用户在卡片确认后才开始制作。'];
        });
    }

    public static function prepared(array $run): bool
    {
        return isset(AgentStore::json($run['preferences'])[self::KEY]);
    }

    /** Finish a single successful handoff using the saved, lease-checked proposal.
     * Mixed tools, corrections, unsuccessful calls and old clients continue normally. */
    public static function closingReply(array $run,array $history): ?string
    {
        $result=array_pop($history);
        if (($result['role']??'')!=='tool'||empty($result['tool_call_id'])) return null;
        $request=array_pop($history);
        $calls=$request['tool_calls']??[];
        if (($request['role']??'')!=='assistant'||count($calls)!==1||
            ($calls[0]['function']['name']??'')!=='prepare_presentation'||
            ($calls[0]['id']??null)!==$result['tool_call_id']||!self::eligible($run)||
            $run['status']!=='running'||empty($run['lease_token'])||!empty($run['cancel_requested'])) return null;
        $plan=AgentStore::json($run['preferences'])[self::KEY]??null;
        $receipt=json_decode((string)($result['content']??''),true);
        if (!$plan||!is_array($receipt)||($receipt['title']??null)!==$plan['title']||
            ($receipt['pages']??null)!==$plan['pages']) return null;
        return !empty($plan['approach'])?$plan['approach']:'确认下方方案后，我会按这次的要求制作演示文稿。';
    }

    private static function book(array $run,array $plan): ?array
    {
        return Db::name(Projects::BOOK)->where(Projects::owner((int)$run['tenant_id'],(int)$run['user_id'])+
            ['request_key'=>$plan['key']])->field('id,title,page_count,revision,delete_time,active_run')->find()?:null;
    }

    public static function view(array $run): ?array
    {
        if ($run['status']!=='success'||!self::prepared($run)||!self::eligible($run)) return null;
        $plan=AgentStore::json($run['preferences'])[self::KEY];
        // An unavailable optional studio must not break retrieval of the parent chat.
        try {
            if (AppAccessService::assertTenantCanUse((int)$run['tenant_id'],'aigc_ppt',(int)$run['user_id'],true,false)) return null;
            $book=self::book($run,$plan);
        } catch (\Throwable $e) {
            \think\facade\Log::warning('PPT card unavailable for run '.(int)$run['id'].' '.get_class($e));
            return null;
        }
        if (!empty($book['delete_time'])) return null;
        $out=['title'=>$book['title']??$plan['title'],'pages'=>$plan['pages'],'review_plan'=>$plan['review_plan'],
            'project_id'=>(int)($book['id']??0),'revision'=>(int)($book['revision']??0),'written'=>(int)($book['page_count']??0)];
        if (!$book) $out['context']=$plan['context'];
        else $out['state']=Db::name(Projects::RUN)->where(Projects::owner((int)$run['tenant_id'],(int)$run['user_id'])+
            ['project_id'=>$book['id'],'id'=>$book['active_run']])->value('state')?:'done';
        return $out;
    }

    /** No client-supplied brief, identity, model, price or document is accepted here. */
    public static function dispatch(int $t,int $u,array $input,bool $create): array
    {
        $id=$input['agent_run_id']??null;
        if ((!is_int($id)&&!is_string($id))||!preg_match('/^[1-9][0-9]*$/D',(string)$id)
            ||array_diff(array_keys($input),$create?['agent_run_id','quote_id']:['agent_run_id'])
            ||($create&&(!is_string($input['quote_id']??null)||$input['quote_id']===''))) throw new InvalidArgumentException('请从原对话确认演示文稿');
        self::access($t,$u);
        AgentWorkspaceScope::assertRun($t,$u,(int)$id);
        $run=AgentStore::run($t,$u,(int)$id);
        return Db::transaction(static function()use($t,$u,$id,$run,$input,$create){
            $session=AgentWorkspaceScope::sessions($t,$u)->where('id',$run['session_id'])->lock(true)->find();
            $current=AgentStore::owner('run',$t,$u)->where(['id'=>$id,'session_id'=>$run['session_id']])->lock(true)->find();
            if (!$session||!$current||$current['status']!=='success'||$current['cancel_requested']||!self::eligible($current)
                ||!self::prepared($current)||AgentStore::owner('step',$t,$u)->where('run_id',$id)->count())
                throw new InvalidArgumentException('当前会话没有可确认的文稿');
            $plan=AgentStore::json($current['preferences'])[self::KEY];
            $book=self::book($current,$plan);
            if ($book) {
                if (!empty($book['delete_time'])) throw new InvalidArgumentException('项目不存在或无权访问');
                return $create?Projects::detail($t,$u,(int)$book['id']):['project_id'=>(int)$book['id']];
            }
            if (AgentStore::owner('run',$t,$u)->where('session_id',$run['session_id'])->where('id','>',$id)->count())
                throw new InvalidArgumentException('要求已更新，请使用最新的方案');
            $payload=['prompt'=>self::prompt($current,$plan['context']),
                'request_key'=>$plan['key'],'pages'=>$plan['pages'],'images'=>$plan['images'],'review_plan'=>$plan['review_plan']];
            if (!$create) return Projects::quote($t,$u,$payload);
            $result=Projects::create($t,$u,$payload+['quote_id'=>$input['quote_id']]);
            Db::name(Projects::BOOK)->where(Projects::owner($t,$u)+['id'=>$result['id'],'request_key'=>$plan['key']])->update(['title'=>$plan['title']]);
            $result['title']=$plan['title'];
            return $result;
        });
    }
}
