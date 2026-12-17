<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_llm\agent;

use app\common\service\agent\{CreativeAccess, TurnInput};

/**
 * The requested output survives a clarification. It is a routing constraint,
 * never a payment citation. A draft, a produced file and an answered question
 * have distinct receipts even though each can end a dialogue turn.
 */
final class AgentWorkRequest
{
    public static function orderText(string $content): string
    {
        // Normalize polite orders for the checklist only. A description in a
        // later sentence does not turn a concrete first sentence into advice.
        // Authorization and topic selection always see the original wording.
        return preg_replace_callback(
            '/(?:^|(?<=[。！？!?\n]))\h*(?:请问[，,]?\h*)?(?:你(?:们)?\h*)?(?:能不能|可不可以|可以|能否|能)\h*((?:帮我|给我|为我)\h*(?:制作|生成|创建|做|画|写|导出|设计)[^。？！!?\n]+?)(?:吗|么|嘛)?(?=[。！？!?\n]|$)/u',
            static fn(array $m): string=>AgentCapabilityQuery::intent(trim($m[0]))===null?$m[1]:$m[0],
            $content
        );
    }

    /** Called after topic and attachment ownership have been resolved. */
    public static function resolve(array $run,array $prefs,array $context): ?array
    {
        if (empty($prefs['_work_contract']) || !empty($prefs['_sequence']) || !empty($prefs['_guided'])
            || !empty($prefs['_workspace']) || !empty($prefs['_creative_skill']) || CreativeSkills::command($run['content'])
            || !empty($context['continuity']['pending']) || !empty($context['continuity']['unfinished'])
            || ($prefs['_topic']['decision']??'')==='clarify'
            || ($prefs['_turn']['id']??'chat')!=='chat') return null;
        $text=trim($run['content']);
        $policy=CreativeAccess::policy(TurnInput::fromEvents($text,null,''),false,false,'',false,extended:true);
        if ($policy->readOnly || $policy->noTools || AgentCapabilityQuery::intent($text)!==null) return null;
        $items=$prefs['_deliverables']??[];
        $origin=(int)$run['id'];
        if (!$items && ($prefs['_topic']['decision']??'')==='continue') {
            $open=self::previous($run,$text,$context['recent']);
            if (!$open) return null;
            $origin=$open['origin'];
            $items=[$open['item']];
        }
        if (count($items)!==1 || $items[0]['count']!==1 || $items[0]['tool']==='text') return null;
        return ['origin'=>$origin,'item'=>$items[0]];
    }

    /** A legacy turn may have promised a file before work requests were
     * recorded. Only a new, explicit continuation can resume that brief.
     * Never re-admit a prior effect, cancellation or ambiguous receipt. */
    private static function previous(array $run,string $text,array $recent): ?array
    {
        if (preg_match('/[?？]|^(?:谢谢|不用了|取消|停止|暂停|算了|先等等|不做了|换个话题|为什么|怎么|什么是|解释|thanks\b|stop\b|cancel\b)/iu',$text)) return null;
        $resume=(bool)preg_match('/^(?:请|可以|好[的了]?|直接|现在|确认|按(?:以上|刚才的|原)方案|\h)*(?:执行|开始(?:制作|生成)?|继续(?:制作|生成|执行)?|生成|制作|go ahead|proceed|continue)[。！!\s]*$/iuD',$text);
        $prior=AgentStore::owner('run',(int)$run['tenant_id'],(int)$run['user_id'])->where('session_id',$run['session_id'])
            ->whereIn('id',AgentTopicService::runIds($run)??[])->where('id','<',$run['id'])
            ->order('id','desc')->find();
        if (!$prior || $prior['status']!=='success' || !empty($prior['cancel_requested'])
            || !AgentContinuity::hasExchange($prior,$recent)) return null;
        $prefs=AgentStore::json($prior['preferences']);
        $open=$prefs['_work_request']??null;
        if ($open) return !empty($open['needs_input'])?$open:null;
        if (!$resume || !empty($prefs['_sequence']) || AgentPresentation::prepared($prior)) return null;
        foreach (['step','artifact'] as $table) {
            $query=AgentStore::owner($table,(int)$run['tenant_id'],(int)$run['user_id'])->where('run_id',$prior['id']);
            if ($query->count()) return null;
        }
        $items=($prefs['_deliverables']??[]) ?: CreativeDelivery::targets(self::orderText($prior['content']),true);
        if (count($items)!==1 || $items[0]['tool']==='text' || $items[0]['count']!==1) return null;
        return ['origin'=>(int)$prior['id'],'item'=>$items[0]];
    }

    /** Only directly selected, usable images may bypass the multimodal reader.
     * Bind the one selected original. Ambiguous selections still use the reader. */
    public static function references(array $prefs,array $context,array $run): array
    {
        $item=$prefs['_work_request']['item']??null;
        if (!$item || ($context['focus']['source']??'')!=='current_attachments'
            || !empty($context['page_assets']) || !empty($prefs['_image_input'])) return [];
        $tool=CreativeToolRegistry::definition($item['tool']);
        if ($tool['adapter']!=='direct' || !in_array('image',$tool['inputs'],true)) return [];
        $assets=$context['focus_assets']??[];
        $ids=array_column($assets,'file_id');
        if (count($ids)!==1 || count($ids)!==count($assets)
            || array_filter($assets,static fn($row)=>!str_starts_with($row['mime']??'','image/'))) return [];
        // An explicit reference is creative input. Describing or inspecting the
        // source pixels still needs the ordinary vision/reader path.
        $source=self::source($run,$prefs['_work_request']);
        if (!$source || array_column(AgentStore::json($source['attachments']),'file_id')!==$ids) return [];
        $text=CreativeAccess::unquoted($source['content']);
        if ((int)$source['id']!==(int)$run['id'] && preg_match('/(?:不|别|勿|无需|忽略).{0,12}(?:图|照片|参考|素材)/u',$run['content'])) return [];
        if (!preg_match('/(?:用|根据|基于|参考|换成|使用|using|use)\s*(?:我(?:刚)?上传|(?:这|那|所选|上传的)|the (?:uploaded|attached)|my (?:image|photo))/iu',$text)
            || preg_match('/(?:不要|不用|无需|禁止|别|不必).{0,12}(?:图|照片|参考|上传)|读图|分析|解读|识别|描述|像素|逐帧|精确替换|一比一换脸|\b(?:analy[sz]e|inspect|without|ignore)\b/iu',$text)) return [];
        return $ids;
    }

    private static function source(array $run,array $work): ?array
    {
        if (!empty(AgentStore::json($run['attachments'])) || (int)$work['origin']===(int)$run['id']) return $run;
        if (!in_array((int)$work['origin'],AgentTopicService::runIds($run)??[],true)) return null;
        return AgentStore::owner('run',(int)$run['tenant_id'],(int)$run['user_id'])
            ->where(['id'=>$work['origin'],'session_id'=>$run['session_id']])->find()?:null;
    }

    public static function attachReferences(array $run,string $code,array $params): array
    {
        $prefs=AgentStore::json($run['preferences']);
        $work=$prefs['_work_request']??[];
        if (empty($work['references'])) return $params;
        $source=self::source($run,$work);
        if (!$source || $work['item']['tool']!==$code || array_column(AgentStore::json($source['attachments']),'file_id')!==$work['references']) {
            throw new \InvalidArgumentException('本轮参考素材已变更，请重新选择。');
        }
        foreach ($work['references'] as $id) {
            if (!str_starts_with(AgentContextService::authorizedAsset($run,$id)['mime']??'','image/')) {
                throw new \InvalidArgumentException('参考图片不可用，请重新选择。');
            }
        }
        if (isset($params['reference_images']) && $params['reference_images']!==$work['references']) {
            throw new \InvalidArgumentException('参考图与本轮所选素材不一致。');
        }
        $params['reference_images']=$work['references'];
        return $params;
    }

    /** A read, a model message and a successfully billed chat are not file receipts. */
    public static function canFinishTurn(array $run,array $work,array $steps): bool
    {
        if (!empty($work['needs_input'])) return true;
        $tool=$work['item']['tool'];
        if ($tool==='presentation') return AgentPresentation::prepared($run);
        if ($tool==='document') {
            foreach (AgentSequenceService::outputs($run) as $output) if ($output['kind']==='document') return true;
            return false;
        }
        foreach ($steps as $step) {
            if ($step['tool_code']===$tool && !in_array($step['status'],['failed','canceled'],true)
                && ((int)$step['task_id']>0 || $step['status']==='proposed')) return true;
        }
        return false;
    }
}
