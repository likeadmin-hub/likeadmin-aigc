<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_llm\agent;

use app\common\service\agent\AgentPilot;
use app\common\service\app\AppAccessService;

/** Answer catalogue questions from live permissions, with no topic model, tool turn or submission. */
final class AgentCapabilityQuery
{
    // Only a whole, unqualified capability question can use this path. A subject,
    // requested option, price, reference or second clause belongs to the normal conversation.
    private const TOPICS=[
        'aigc_image'=>['图片生成','生图|出图|画图|绘图|绘画|图|画|图片|图像|插画|海报|画画'],
        'aigc_video'=>['视频生成','视频|短视频|短片|动画'],
        'aigc_music'=>['音乐生成','音乐|歌曲|配乐|作曲'],
        'presentation'=>['幻灯片','PPT|幻灯片|演示文稿'],
        'document'=>['Word 文档','Word(?:文档)?|docx'],
        'speech_synthesis'=>['文字配音','配音|文字转语音|语音合成'],
        'aigc_fitting'=>['AI 试衣','(?:AI)?试衣|虚拟试穿']
    ];

    public static function intent(string $input): ?string
    {
        if (mb_strlen($input)>48) return null;
        $text=preg_replace('/\s+/u','',trim($input));
        $text=preg_replace('/^(?:你好[，,！!]?|请问[，,]?)/u','',$text);
        $text=preg_replace('/[?？。！!]+$/u','',$text);
        if (preg_match('/^(?:你们?|这里|这个助手)?(?:都)?(?:会|能|可以|支持|有)(?:帮我|为我)?(?:做|干|提供)?(?:点|些)?(?:什么|啥|哪些)(?:功能|工具|服务|技能|事情|能力)?(?:呢|呀|啊)?$/u',$text)) return 'overview';
        if (!preg_match('/^(?:你们?|这里|这个助手)?(?:能不能|可不可以|会不会|是否支持|能否|可以|能|会|支持)(?:帮我|给我|为我)?(?:直接)?(?:生成|制作|创作|设计|做|画|写|导出)?(.+?)(?:功能)?(?:吗|么|嘛|不|呢|呀|啊)?$/u',$text,$m)) return null;
        foreach (self::TOPICS as $code=>[, $subject]) {
            if (preg_match('/^(?:'.$subject.')(?:生成|创作)?$/iu',$m[1])) return $code;
        }
        return null;
    }

    public static function target(array $run): ?string
    {
        $prefs=AgentStore::json($run['preferences']);
        if (empty($prefs['_ppt_client'])||!AgentPilot::active($prefs)||!empty($prefs['_workspace'])||
            !empty($prefs['_sequence'])||!empty($prefs['_guided'])||!empty($prefs['_ppt_options']['asset_ids'])||
            !empty($prefs['_presentation_v1'])||!empty(AgentStore::json($run['attachments']??[]))||
            str_starts_with($prefs['_turn']['id']??'','custom_')) return null;
        $text=trim($run['content']);
        if (preg_match('/^[?？]{1,3}$/u',$text)) {
            // A nudge after an empty, interrupted capability answer must not replay a model or a tool.
            $last=AgentStore::owner('run',(int)$run['tenant_id'],(int)$run['user_id'])
                ->where('session_id',$run['session_id'])->where('id','<',$run['id'])->order('id','desc')->find();
            if (!$last||$last['status']!=='needs_review'||$last['phase']!=='chat'||$last['reply']!==''
                ||!self::intent($last['content'])||!empty(AgentStore::json($last['attachments']))) return null;
            $text=$last['content'];
        }
        return self::intent($text);
    }

    private static function enabled(array $run,string $code): bool
    {
        if ($code==='document') return true;
        if ($code==='presentation') return AgentPresentation::eligible($run)
            &&!AppAccessService::assertTenantCanUse((int)$run['tenant_id'],'aigc_ppt',(int)$run['user_id'],true,false);
        try {
            $model=AgentCapabilityCatalog::describe($run,$code)['selected_model']??[];
            return $model&&($model['available']??true)!==false;
        } catch (\InvalidArgumentException) {
            return false;
        }
    }

    public static function answer(array $run,string $target): string
    {
        $prefs=AgentStore::json($run['preferences']);
        $turn=$prefs['_turn']??[];
        if ($target==='overview') {
            $names=[];
            foreach (self::TOPICS as $code=>[$label]) {
                if (AgentTurn::allows($turn,$code)&&self::enabled($run,$code)) $names[]=$label;
            }
            return '我可以帮你写作、改稿、分析资料。'.($names?'当前还支持'.implode('、',$names).'。':'');
        }
        $label=self::TOPICS[$target][0];
        if (!AgentTurn::allows($turn,$target)) return '当前工具可以讨论这个需求。要实际创作，请切换到'.$label.'或回到通用对话。';
        if (!self::enabled($run,$target)) return '当前没有可用的'.$label.'服务。我可以先帮你整理创作思路。';
        $question=match($target) {
            'aigc_image'=>'你想画什么？',
            'aigc_video'=>'你想做一段什么样的视频？',
            'aigc_music'=>'你想做什么风格的音乐？',
            'presentation'=>'这份 PPT 想讲什么？',
            'document'=>'你想写什么内容？',
            'speech_synthesis'=>'把想要配音的文字发给我就可以了。',
            'aigc_fitting'=>'请发一张服装图和一张模特图。'
        };
        $confirm=!in_array($target,['presentation','document'],true)&&($prefs['mode']??'ask')==='auto'
            ?'当前是自动执行模式，提出具体创作要求后可能直接生成并扣费。':'';
        return '可以。'.$question.$confirm;
    }
}
