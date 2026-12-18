<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_llm\agent;

use Generator;
use app\common\service\agent\DecisionTools;
use NeuronAI\Providers\{AIProviderInterface, ProviderResponse};
use NeuronAI\HttpClient\HttpClientInterface;
use NeuronAI\Chat\Messages\{Message, SystemMessage, AssistantMessage, ToolCallMessage, ToolResultMessage, Usage};
use NeuronAI\Chat\Messages\Stream\Chunks\TextChunk;
use NeuronAI\Tools\ToolCall;
use NeuronAI\Chat\Messages\ContentBlocks\ImageContent;

/** Keeps Neuron decisions on the application's metered model transport. */
final class MarketNeuronProvider implements AIProviderInterface
{
    private string $instructions = '';
    private array $tools = [];
    private int $calls = 0;
    /** Native continuation evidence lives only in this run's provider instance. */
    private array $responsesHistory = [];

    public function __construct(private string $model, private \Closure $transport, private ?\Closure $validateReply = null, private int $inputBudget = 0) {}
    public function getModel(): string { return $this->model; }
    public function systemPrompt(SystemMessage|string|null $prompt): AIProviderInterface
    {
        $this->instructions = $prompt instanceof SystemMessage ? (string)$prompt->getContent() : (string)$prompt;
        return $this;
    }
    public function setTools(array $tools): AIProviderInterface { $this->tools = $tools; return $this; }
    public function setHttpClient(HttpClientInterface $client): AIProviderInterface
    {
        throw new \LogicException('首页 Agent 使用模型市场的统一传输服务');
    }
    public function chat(Message ...$messages): ProviderResponse
    {
        ++$this->calls;
        $schemas = array_map(static fn($tool) => [
            'type'=>'function', 'function'=>['name'=>$tool->getName(), 'description'=>$tool->getDescription(), 'parameters'=>$tool->getInputSchema()],
        ], $this->tools);
        $request = [
            'content'=>'继续完成当前用户请求', 'model_selection'=>$this->model,
            'messages'=>$this->requestMessages($messages), 'system_prompt'=>$this->instructions,
            'tools'=>$schemas, 'tool_choice'=>'auto', '_agent_tool_history'=>true,
            '_disable_model_fallback'=>true, '_disable_transient_retry'=>true,
        ];
        $request['messages']=self::fitContext($request['messages'],$request['system_prompt'],$schemas,$this->inputBudget);
        $result = self::visibleResult(($this->transport)($request));
        $baseInstructions=$request['system_prompt'];
        while (empty($result['tool_calls']) && $this->validateReply !== null) {
            $correction=($this->validateReply)((string)($result['content']??''));
            if (!$correction) break;
            // A required tool was ignored and the reply is still ungrounded.
            // Stop only this correction loop. A real tool response starts a
            // fresh decision with new evidence and its own opportunity to repair.
            // A read-only turn cannot repair a claim by forcing an unavailable tool.
            if (!$schemas||$request['tool_choice']==='required') {
                $result['content']='尚未创建生成方案，制作任务没有提交。';
                break;
            }
            ++$this->calls;
            // Reuse the original evidence and one correction, never accumulate duplicate prompts.
            // The metered transport checkpoints cancellation and leases for every real request.
            $request['system_prompt']=$baseInstructions."\n".$correction;
            $request['tool_choice']='required';
            $request['messages']=self::fitContext($request['messages'],$request['system_prompt'],$schemas,$this->inputBudget);
            $result=self::visibleResult(($this->transport)($request));
        }
        $calls=[];
        if (isset($result['tool_calls']) && (!is_array($result['tool_calls']) || !array_is_list($result['tool_calls']))) {
            throw new \RuntimeException('模型返回了无效的工具调用。');
        }
        if (!empty($result['tool_calls']) && !empty($result['_responses_output'])) {
            $key = self::toolHistoryKey($result['tool_calls']);
            $this->responsesHistory[$key] = $result['_responses_output'];
        }
        foreach ((array)($result['tool_calls']??[]) as $call) {
            $arguments=$call['function']['arguments']??'{}';
            if (is_string($arguments)) {
                $trimmed=trim($arguments);
                try {
                    $arguments=$trimmed===''?[]:json_decode($trimmed,true,32,JSON_THROW_ON_ERROR);
                } catch (\JsonException $e) {
                    throw new \InvalidArgumentException('模型返回的工具参数格式不完整，请重试或缩小本次请求范围',0,$e);
                }
            }
            if (!is_array($arguments)) throw new \InvalidArgumentException('模型返回了无效工具参数，请重试');
            $id=$call['id']??null;
            $name=$call['function']['name']??null;
            if (!is_string($id)||trim($id)===''||!is_string($name)||trim($name)==='') {
                throw new \RuntimeException('模型未返回工具调用标识');
            }
            $calls[]=new ToolCall($name,$id,$arguments);
        }
        $message=$calls ? new ToolCallMessage((string)($result['content']??''),$calls) : new AssistantMessage((string)($result['content']??''));
        $usage=(array)($result['usage']??[]);
        $message->setUsage(new Usage((int)($usage['prompt_tokens']??0),(int)($usage['completion_tokens']??0)));
        return new ProviderResponse($message, metadata:['billing'=>$result['billing']??[]]);
    }
    /** Reasoning-only tool turns are valid, but reasoning is never reply text. */
    public static function visibleResult(array $result): array
    {
        DecisionTools::requireComplete($result);
        if (($result['content_source'] ?? 'content') === 'reasoning') {
            $result['content'] = '';
            if (empty($result['tool_calls'])) {
                throw new \RuntimeException('模型未返回正式回复，请稍后重试');
            }
        }
        return $result;
    }
    public function stream(Message ...$messages): Generator
    {
        // The metered transport publishes durable deltas as it receives them.
        $response=$this->chat(...$messages);
        if ($response->message()->getContent()) yield new TextChunk($response->message()->getContent());
        return $response;
    }
    public function structured(array|Message $messages,string $class,array $response_schema): ProviderResponse
    {
        throw new \LogicException('请使用已注册工具的结构化参数');
    }
    public static function messages(array $messages): array
    {
        $out=[];
        foreach ($messages as $message) {
            if ($message instanceof ToolResultMessage) {
                foreach ($message->getToolCalls() as $call) $out[]=['role'=>'tool','tool_call_id'=>$call->getCallId(),'content'=>(string)$call->getResult()];
                continue;
            }
            $row=['role'=>$message->getRole(),'content'=>$message->getContent()??''];
            $images=array_filter($message->getContentBlocks(),static fn($block)=>$block instanceof ImageContent);
            if($images && $row['role']==='user') {
                $row['content']=[['type'=>'text','text'=>$row['content']]];
                foreach($images as $image)$row['content'][]=['type'=>'image_url','image_url'=>['url'=>$image->content]];
            }
            if ($message instanceof ToolCallMessage) $row['tool_calls']=array_map(static fn(ToolCall $call)=>[
                'id'=>$call->getCallId(),'type'=>'function','function'=>['name'=>$call->getName(),'arguments'=>json_encode((object)$call->getInputs(),JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)],
            ],$message->getToolCalls());
            $out[]=$row;
        }
        return $out;
    }
    private function requestMessages(array $messages): array
    {
        $rows = self::messages($messages);
        foreach ($rows as &$row) {
            if (empty($row['tool_calls'])) continue;
            $key = self::toolHistoryKey($row['tool_calls']);
            if (isset($this->responsesHistory[$key])) $row['_responses_output'] = $this->responsesHistory[$key];
        }
        unset($row);
        return $rows;
    }
    private static function toolHistoryKey(array $calls): string
    {
        return hash('sha256', json_encode(array_column($calls, 'id'), JSON_THROW_ON_ERROR));
    }
    /** Honor declared per-request capacity; zero means the provider has not advertised a limit. */
    public static function inputBudget(array $model): int
    {
        $capacity=\app\common\service\power\TextModelCapacity::metadata($model);
        $limits=[];
        if($capacity['max_input_tokens']>0)$limits[]=$capacity['max_input_tokens'];
        if($capacity['context_window']>0)$limits[]=max(1,$capacity['context_window']-\app\common\service\power\TextModelCapacity::output($model,0));
        return $limits?min($limits):0;
    }
    /** Preserve complete supplied evidence. Reject overflow before transport, never silently drop turns. */
    public static function fitContext(array $messages,string $instructions,array $tools,int $budget=0): array
    {
        $estimate=static function($value):int{
            $text=is_string($value)?$value:AgentStore::encode($value);
            $nonAscii=preg_match_all('/[^\x00-\x7F]/u',$text);
            return (int)ceil((mb_strlen($text)-$nonAscii)/4)+$nonAscii*2;
        };
        $base=$estimate($instructions)+$estimate($tools);
        $size=static function(array $rows)use($estimate,$base):int{
            $total=$base;
            foreach($rows as $row){
                if(is_array($row['content']??null))foreach($row['content'] as &$block)if(($block['type']??'')==='image_url'){
                    // Encoded image bytes are not text tokens; retain only a vision allowance in this estimate.
                    $block=['type'=>'image_url'];$total+=1024;
                }
                unset($block);$total+=$estimate($row)+12;
            }
            return $total;
        };
        if($budget>0 && $size($messages)>$budget)throw new AgentContextCapacityExceeded('本轮完整上下文超出可处理容量，未删减原文或提交本次模型请求。请分段处理资料，或请管理员配置更大上下文的模型后继续');
        return $messages;
    }
}
