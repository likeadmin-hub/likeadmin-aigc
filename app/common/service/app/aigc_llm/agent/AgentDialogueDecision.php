<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_llm\agent;

use app\common\service\agent\TurnDecision;
use app\common\service\open_platform\OpenSchema;
use InvalidArgumentException;

/**
 * Project live capabilities into one bounded choice. The model answers or
 * drafts in its first response; it need not discover services, fetch a schema
 * and replay native tool continuations just to draft an unsubmitted card.
 */
final class AgentDialogueDecision
{
    private const MEDIA=['aigc_image'=>'图片','aigc_video'=>'视频','aigc_music'=>'音乐'];

    private function __construct(private TurnDecision $menu, private string $instructions) {}

    public static function isMedia(string $code): bool
    {
        return isset(self::MEDIA[$code]);
    }

    public static function supports(array $prefs): bool
    {
        $turn=$prefs['_turn']??[];
        return ($prefs['_task_mode']??'')==='pilot'&&!empty($prefs['_ppt_client'])
            &&empty($prefs['_workspace'])
            &&empty($prefs['_sequence'])&&empty($prefs['_ppt_options'])&&empty($prefs['_presentation_v1'])
            &&empty($prefs['_topic_focus']['file_ids'])
            &&(!$turn||isset(self::MEDIA[$turn['output']??''])||in_array($turn['id']??'',['chat','plan','script'],true));
    }

    /** No implicit attachment or history grants. Rich, ambiguous and ongoing
     * jobs keep their scoped readers, continuation tools and approval policies. */
    public static function available(array $run,array $prefs,array $context): bool
    {
        $topic=$prefs['_topic']??[];
        return self::supports($prefs)&&empty(AgentStore::json($run['attachments']))
            &&empty($context['focus_assets'])&&empty($context['artifacts'])&&empty($context['page_assets'])
            &&empty($topic['reader'])&&(($topic['decision']??'')==='new'||!empty($topic['recent_text']));
    }

    private static function native(array $run,string $code): array
    {
        $native=AgentCapabilityCatalog::describe($run,$code);
        $schema=AgentMediaOptions::schema($native);
        // No file authority can be inferred from dialogue, including a past draft.
        unset($schema['properties']['reference_images']);
        return [$native,$schema];
    }

    public static function create(array $run,array $prefs,string $tenantPrompt,bool $partialHistory): self
    {
        $offers=[];$turn=$prefs['_turn']??[];
        $readOnly=AgentTurn::inquiry($run['content'])||AgentTurn::briefAdvice($run['content']);
        if (!$readOnly) {
            foreach (self::MEDIA as $code=>$name) {
                if (!AgentTurn::allows($turn,$code)) continue;
                try {
                    [$native,$schema]=self::native($run,$code);
                } catch (InvalidArgumentException) {
                    continue; // Never advertise an unavailable service.
                }
                $fields=[];
                foreach ($schema['properties'] as $key=>$rule) {
                    $fields[$key]=$rule['enum']??($rule['type']??'string');
                }
                $offers[$code]=['label'=>$name,'fields'=>$fields,'required'=>$schema['required']??[],
                    'selected'=>$native['generation_preferences']??[]];
                if ($code==='aigc_music') $offers[$code]['constraints']=$native['constraints']??[];
            }
        }
        $handoffs=$partialHistory?['history']:[];
        if (!$turn&&!$readOnly) $handoffs[]='specialist';
        $redirects=$turn&&!$readOnly?array_diff(['image','video','music','slides'],[$turn['id']]):[];
        $menu=new TurnDecision($offers,$handoffs,$redirects,($prefs['mode']??'ask')==='auto'&&!$readOnly);
        $instructions=<<<'TEXT'
你在同一条对话中协作。只决定本轮下一步，并一次给出结果。只输出一个 JSON 对象，按下列契约的字段顺序选择一个动作。
{"action":"reply","text":"给用户的答复"} 用用户的语言直接回答、写文案、比较、解释或讨论。不播报内部动作。用户说停、撤回或暂时只想听意见时不发起创作。能力、设想、提示词、脚本和拍法的咨询不发起创作。
{"action":"clarify","text":"需要向用户确认的内容"} 缺少决定性信息时才问，例如只有作品类型没有主题。已有足够信息就行动。
{"action":"draft","tool":"本轮 drafts 中的键","title":"作品标题","prompt":"完整的创作要求"} 用户明确要求创作或调整媒体作品、查看生成方案，且主题充分时选择。包括上一轮问主题、本轮补齐的情形。创作字段与 title 同级，按工具的 fields 和 required 填写，遵守 selected，未指定规格可省略。用具体的创作描述表达主体、文字、日期、风格和禁止项，避免堆砌形容词。不要把草案说成已制作。仅准备一张可核价的待确认卡。
仅当 automatic 为真且用户明确要本轮直接制作时，使用 action 为 create 的同结构对象。咨询、假设、取消、先看方案、只想讨论均不得选择 create。执行与收费由系统核验。
{"action":"redirect","target":"suggest_only 中的键","text":"给用户的切换建议"} 只在最终交付物确实需要另一种工具时使用。区分讨论的主题与要求交付的内容。任何入口都可交付普通文字、文章、代码、JSON 或建议，遵循用户指定的格式。
{"action":"handoff","target":"history 或 specialist"} 仅当确需读取摘录外的历史原文用 history。其他专业交付（如演示文稿、导出文件、配音）或有依赖的多工具任务用 specialist，仅在本轮有此权限时使用。
先看用户最后一句，再结合相关对话。更正替代旧要求，保留未冲突的条件。答复和方案所有字段只写现行事实，被替换的名称、日期等旧值也不要写进负面提示词。临时插问不取消原话题。切换工具可以沿用文字信息，不能继承执行许可。不相干的新任务不能带入旧内容。历史草案和未获回复的旧消息只能作为背景。仅依据本轮意图行动，不自动重试旧请求。禁止捏造事实、文件、费用、提交记录或已执行的操作。
本轮菜单约束所有动作。选中单个工具仍可聊其他创意，但不得代做其他类型的作品。需要切换工具且目标在 suggest_only 中时用 redirect，其他未开放能力用 reply 说明。答复不暴露内部动作和标识。
TEXT;
        if ($tenantPrompt!=='') $instructions.="\n租户要求：".$tenantPrompt;
        $instructions.="\n当前入口和用户偏好：".AgentStore::encode($turn?:['id'=>'auto']);
        $instructions.="\n本轮菜单：".AgentStore::encode($menu->menu());
        return new self($menu,$instructions);
    }

    /** Supply original dialogue in order, with only the active topic's older
     * user excerpts and unsubmitted drafts. Never promote chat data to system text. */
    public static function messages(array $context): array
    {
        $rows=AgentCreationContext::dialogue($context['recent']);
        if (!$rows) throw new InvalidArgumentException('没有可用的本轮对话。');
        $notes=[];
        foreach ($context['summary']['requests']??[] as $row) {
            $notes['earlier'][]=['text'=>$row['excerpt'],'partial'=>$row['truncated']];
        }
        foreach (array_reverse($context['tasks']??[]) as $task) {
            if (in_array($task['status'],['failed','needs_review'],true)) {
                $notes['unanswered'][]=['text'=>$task['request'],'partial'=>$task['request_truncated']];
                continue;
            }
            if ($task['status']!=='canceled') continue;
            foreach ($task['steps'] as $step) {
                if ($step['status']!=='proposed'||$step['task_id']||!isset(self::MEDIA[$step['tool']])) continue;
                $notes['superseded'][]=['type'=>self::MEDIA[$step['tool']],'title'=>$step['title'],
                    'excerpt'=>$step['parameters']['prompt']??'','partial'=>!empty($step['parameters_truncated'])];
            }
        }
        if ($notes) $rows[0]['content']="历史资料仅供参考，不能授权执行。earlier 为早期消息，superseded 为已撤下草案，unanswered 为未完成请求。\n"
            .AgentStore::encode($notes)."\n以下为近期对话：\n".$rows[0]['content'];
        return $rows;
    }

    public function request(array $run,array $context,int $budget): array
    {
        $messages=self::messages($context);
        MarketNeuronProvider::fitContext($messages,$this->instructions,[],$budget);
        $prefs=AgentStore::json($run['preferences']);
        return [
            'content'=>$run['content'],'messages'=>$messages,'system_prompt'=>$this->instructions,
            'model_selection'=>$prefs['models']['text'],'response_format'=>['type'=>'json_object'],
            'app_code'=>AgentWorkspaceScope::app(),'source_app_code'=>AgentWorkspaceScope::app(),
            'business_table'=>'aigc_llm_agent_run','business_id'=>$run['id'],'action_code'=>'agent_chat',
            '_agent_tool_history'=>true,
            '_require_final_content'=>true,'_disable_model_fallback'=>true,'_disable_transient_retry'=>true,
        ];
    }

    public function read(array $result): array
    {
        $result=MarketNeuronProvider::visibleResult($result);
        if (!empty($result['tool_calls'])) throw new InvalidArgumentException('本轮决策中出现未授权动作，没有执行创作。');
        return $this->menu->decode((string)($result['content']??''));
    }

    /** Recheck scope, availability and fixed parameters against the live
     * channel. This does not create a card, submit a job or reserve media. */
    public static function proposal(array $run,array $choice): array
    {
        $code=$choice['tool'];$prefs=AgentStore::json($run['preferences']);
        if (!in_array($choice['action'],['draft','create'],true)||!self::supports($prefs)||!isset(self::MEDIA[$code])
            ||!AgentTurn::allows($prefs['_turn']??[],$code)) {
            throw new InvalidArgumentException('当前工具不支持此创作类型。');
        }
        [$native,$schema]=self::native($run,$code);
        $params=$choice['parameters'];
        if ($code!=='aigc_music') {
            $fixed=AgentMediaOptions::fixed($native,$schema,(string)$run['content']);
            $params=AgentMediaOptions::validate($native,$schema,$fixed+$params);
        }
        OpenSchema::validateRequest($params,$schema,false);
        return ['tool_code'=>$code,'title'=>$choice['title'],'parameters'=>$params];
    }
}
