<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_llm\agent;

use NeuronAI\Tools\{Tool,ToolProperty,PropertyType,ToolOutput};

final class AgentFunctionTool extends Tool
{
    public function __construct(string $name,string $description,private array $schema,private \Closure $handler,int $maxRuns=4,
        public readonly ?\Closure $finish=null)
    {
        $this->name=$name;$this->description=$description;$this->maxRuns=max(1,$maxRuns);
    }
    protected function properties(): array {return [new ToolProperty('payload',PropertyType::OBJECT,'工具参数',true)];}
    public function getInputSchema(): array
    {
        $properties=['payload'=>$this->schema];
        if ($this->finish) $properties['reply_on_success']=['type'=>'string','minLength'=>1,
            'description'=>'这是最后一步且成功后就能完整答复用户时，在此写给用户的自然回复。还有其他操作或需要先查看结果时省略。'];
        return ['type'=>'object','properties'=>$properties,'required'=>['payload'],'additionalProperties'=>false];
    }
    /** Schema-only pass. Never run the handler while validating a batch. */
    public function validateCall(array $arguments): ?string
    {
        if (array_keys($arguments)!==['payload'] || !is_array($arguments['payload'])) {
            return '需要使用 payload 对象传递本次工具参数。';
        }
        try {
            \app\common\service\open_platform\OpenSchema::validateRequest($arguments['payload'],$this->schema,false);
            return null;
        } catch (\InvalidArgumentException|\app\common\service\open_platform\OpenException $error) {
            return $error->getMessage();
        }
    }

    public function __invoke(array|\stdClass $payload): ToolOutput
    {
        try{
            // Neuron already decoded JSON objects to associative PHP arrays.
            \app\common\service\open_platform\OpenSchema::validateRequest((array)$payload,$this->schema,false);
            return ToolOutput::text(AgentStore::encode(($this->handler)((array)$payload)));
        }
        catch(\InvalidArgumentException|\app\common\service\open_platform\OpenException $e){return ToolOutput::error($e->getMessage());}
    }
}
