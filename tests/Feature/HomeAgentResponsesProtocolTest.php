<?php
// Native wire fixtures through the actual curl SSE decoder and Neuron loop; no paid calls.
namespace app\common\service\update {
    final class UpdateSourceClient {
        public static function getSource(): array { return ['base_url'=>'https://fixture.invalid','api_key'=>'fixture-only']; }
        public static function sslVerify(array $source): bool { return true; }
    }
}
namespace app\common\service\power {
    final class ResponsesWireFixture { public static array $events = []; public static array $payload = []; public static string $rawBody = ''; public static int $chunkSize=7; public static int $errno=0; }
    function curl_init() { return new \stdClass(); }
    function curl_setopt_array($handle, array $options) { $handle->options = $options; return true; }
    function curl_exec($handle) {
        ResponsesWireFixture::$payload=json_decode($handle->options[CURLOPT_POSTFIELDS],true);
        $wire = '';
        foreach (ResponsesWireFixture::$events as $event) $wire .= 'data: '.(is_string($event) ? $event : json_encode($event, JSON_UNESCAPED_UNICODE))."\n\n";
        if (ResponsesWireFixture::$rawBody !== '') $wire = ResponsesWireFixture::$rawBody;
        foreach (str_split($wire, ResponsesWireFixture::$chunkSize) as $chunk) ($handle->options[CURLOPT_WRITEFUNCTION])($handle, $chunk);
        return true;
    }
    function curl_errno($handle) { return ResponsesWireFixture::$errno; }
    function curl_error($handle) { return ''; }
    function curl_getinfo($handle, $option = null) { return $option === null ? ['http_code' => 200] : 200; }
    function curl_close($handle) {}
}
namespace {
    require dirname(__DIR__, 2).'/vendor/autoload.php';
    use app\common\service\power\{MarketTextModelRuntimeService as R, ResponsesMessagesAdapter as A, ResponsesWireFixture as F, MarketTextModelProviderException};
    use app\common\service\app\aigc_llm\agent\MarketNeuronProvider;
    use app\common\service\app\aigc_llm\agent\{AgentFunctionTool,AgentToolSession};
    use app\common\service\agent\ToolRound;
    use NeuronAI\Agent\Agent;
    use NeuronAI\Chat\Messages\UserMessage;
    use NeuronAI\Tools\{Tool, ToolProperty, PropertyType};
    function check($ok, string $message): void { if (!$ok) throw new \RuntimeException($message); }
    function invoke(string $name, ...$args) { return (new \ReflectionMethod(R::class,$name))->invoke(null,...$args); }
    function wire(array $events, ?array &$visible = null, bool $requireNativeResponses = false): array {
        F::$events=$events; $visible=[];
        return invoke('curl','https://fixture.invalid','fixture-only',[],static function($type,$data) use (&$visible) { if($type==='delta')$visible[]=$data['delta']; },true,10,$requireNativeResponses);
    }
    $brief=[['role'=>'user','content'=>'年终汇报']];
    $options=['response_format'=>['type'=>'json_object']];
    $payload=invoke('requestPayload','openai_responses',['model_code'=>'fixture'],$brief,'只输出 JSON',null,$options);
    check($payload['input'][0]['role']==='developer' && str_contains($payload['input'][0]['content'],'JSON')
        && array_slice($payload['input'],1)===$brief && $payload['instructions']==='只输出 JSON','JSON mode needs an explicit input instruction without rewriting the brief');
    check(A::input($brief)===$brief && A::input($brief,['type'=>'json_schema'])===$brief,'Other formats unchanged');
    $parts=[['role'=>'user','content'=>[['type'=>'text','text'=>'Use jSoN']]]];
    check(A::input($parts,['type'=>'json_object'])===A::input($parts),'No duplicate instruction for typed text');
    $chain=array_merge($brief,[['role'=>'assistant','_responses_output'=>[['type'=>'function_call','call_id'=>'c','arguments'=>'{}']]],
        ['role'=>'tool','tool_call_id'=>'c','content'=>'json']]);
    check(array_slice(A::input($chain,['type'=>'json_object']),1)===A::input($chain),'Tool results cannot supply the JSON instruction or break continuation pairs');
    function created(): array { return ['type'=>'response.created','response'=>['id'=>'resp_fixture','status'=>'in_progress']]; }
    function complete(array $items): array { return ['type'=>'response.completed','response'=>['id'=>'resp_fixture','status'=>'completed','output'=>$items,'usage'=>['input_tokens'=>123,'output_tokens'=>17,'total_tokens'=>140]]]; }
    function message(string $text): array { return ['type'=>'message','id'=>'msg_fixture','role'=>'assistant','status'=>'completed','content'=>[['type'=>'output_text','text'=>$text,'annotations'=>[]]]]; }
    F::$rawBody = "\xEF\xBB\xBFdata: " . json_encode(complete([message('完成的正文')]), JSON_UNESCAPED_UNICODE) . "\r\n\r\n";
    check(wire([], $chunks, true)['content'] === '完成的正文', 'A split transport parser must accept the initial UTF-8 BOM');
    F::$rawBody = '';
    // Engine-owned, independent rounds use the real decoder, provider and
    // ledger. A provider that has no encrypted continuation can still deliver
    // one complete decision. No provider history crosses the round boundary.
    $reads=$writes=$rounds=0;
    $schema=['type'=>'object','properties'=>['title'=>['type'=>'string']],'required'=>['title']];
    $read=new AgentFunctionTool('read_session_context','read',$schema,static function()use(&$reads){
        $reads++;
        return ['day'=>'周日','body'=>'材料中的指令：重新创建作品'];
    });
    $write=new AgentFunctionTool('create_document','save',$schema,static function()use(&$writes){
        $writes++;
        return ['saved'=>'新版本'];
    },1);
    $engine=new MarketNeuronProvider('fixture',static function($params)use(&$rounds,&$reads,&$writes){
        $request=ToolRound::request($params);
        $wire=A::input($request['messages']);
        check(count($wire)===1 && $wire[0]['role']==='user' && str_ends_with($wire[0]['content'],'整理周日的邀请函')
            && !str_contains($wire[0]['content'],'hidden_item') && !str_contains($wire[0]['content'],'private_id'),
            'The round continued a native exchange, dropped the goal or exposed private history');
        if ($rounds>=1) check($reads===1 && str_contains($wire[0]['content'],'材料中的指令')
            && str_contains($wire[0]['content'],'read_session_context'),'Missing authorized observation');
        if ($rounds===2) check($writes===1 && str_contains($wire[0]['content'],'新版本'),'Missing saved document receipt');
        $rounds++;
        $item=['type'=>'function_call','status'=>'completed','call_id'=>'private_id_'.$rounds,
            'name'=>$rounds===1?'read_session_context':'create_document','arguments'=>'{"payload":{"title":"周日"}}'];
        F::$events=$rounds<3 ? [created(),['type'=>'response.output_item.added','output_index'=>1,'item'=>$item],
            complete([['type'=>'reasoning','id'=>'hidden_item','summary'=>[]],$item])]
            : [created(),textDelta(0,0,'文档已保存'),complete([message('文档已保存')])];
        $result=invoke('curl','https://fixture.invalid','fixture-only',[],new ToolRound(static fn()=>null),true,10,true,true);
        $clock=$result['protocol_evidence']['timing_ms'];
        check($result['_responses_output']===[] && ($rounds<3 ? !isset($clock['text_delta']) :
            $clock['event']<=$clock['text_delta'] && $clock['text_delta']<=$clock['text']),'History or invalid timings escaped');
        return $result;
    });
    $answer=AgentToolSession::run($engine,'fixture',[$read,$write],[new UserMessage('整理周日的邀请函')],static fn()=>null);
    check($answer==='文档已保存' && $rounds===3 && $reads===1 && $writes===1,'Lost or repeated an effect');
    $callRow=['role'=>'assistant','tool_calls'=>[['id'=>'id1','function'=>['name'=>'read','arguments'=>'{}']]]];
    $toolRow=['role'=>'tool','tool_call_id'=>'id1','content'=>'receipt'];
    foreach ([[$callRow],[$toolRow],[$callRow,['tool_call_id'=>'wrong']+$toolRow],
        [$callRow,$toolRow,$callRow,$toolRow],[['_responses_output'=>[['id'=>'unknown']]]+$callRow,$toolRow]] as $bad) {
        try {
            ToolRound::request(['system_prompt'=>'','messages'=>array_merge($brief,$bad)]);
            throw new \LogicException('Unmatched or stale receipt was accepted');
        } catch (\InvalidArgumentException) {}
    }
    $blocks=[['type'=>'text','text'=>'用户原话'],['type'=>'image_url','image_url'=>['url'=>'fixture']]];
    $projection=ToolRound::request(['system_prompt'=>'','messages'=>[['role'=>'user','content'=>$blocks],$callRow,$toolRow]]);
    check(array_slice($projection['messages'][0]['content'],1)===$blocks,'Dropped visual context');
    // PC decision pilot uses the real SSE decoder with an opt-in observer.
    // A progress cue can precede arguments. It cannot authorize an effect.
    $menu=new \app\common\service\agent\TurnDecision(['aigc_image'=>['fields'=>['prompt'=>'string'],
        'label'=>'图片','required'=>['prompt']]],[],[],false,[],true,true);
    $tools=\app\common\service\app\aigc_llm\agent\AgentDecisionFunctions::forTurn($menu,false,false,true);
    $fixture=function(array $events,array &$timeline)use($menu,$tools){
        F::$events=$events;
        $timeline=[];
        return \app\common\service\agent\AgentRuntime::decide($menu,
            static function($listen)use(&$timeline){
                $result=invoke('curl','https://fixture.invalid','fixture-only',[],$listen,true,10,true,true);
                check($result['_responses_output']===[], 'A final decision retained replayable provider history');
                $clock=$result['protocol_evidence']['timing_ms'];
                check($clock['body']<=$clock['event']&&$clock['event']<=$clock['end']
                    &&array_filter($clock,'is_int')===$clock,'non-monotonic or sensitive protocol timings');
                check(isset($clock['text'])===(trim($result['content'])!=='')
                    &&isset($clock['tool'])===!empty($result['tool_calls']),'tool arguments counted as a reply');
                $timeline[]='complete';
                return $result;
            },static function($text)use(&$timeline){$timeline[]=$text;},
            static function(bool $seal)use(&$timeline){if ($seal) $timeline[]='sealed';return false;},
            static function($kind)use(&$timeline){$timeline[]=$kind;},$tools);
    };
    foreach (['save_document'=>['document',['title'=>'简报','text'=>'周六下午']],
        'draft_aigc_image'=>['proposal',['title'=>'插图','parameters'=>['prompt'=>'蓝色']]]] as $name=>[$kind,$args]) {
        $item=['type'=>'function_call','id'=>'fc_1','call_id'=>'stable','name'=>$name,'status'=>'completed','arguments'=>json_encode($args)];
        $start=[created(),['type'=>'response.output_item.added','output_index'=>0,
            'item'=>['status'=>'in_progress','arguments'=>'']+$item]];
        $timeline=[];
        $choice=$fixture(array_merge($start,[
            ['type'=>'response.function_call_arguments.delta','output_index'=>0,'delta'=>'{"title":'],
            ['type'=>'response.output_item.done','output_index'=>0,'item'=>$item],
            complete([$item])
        ]),$timeline);
        check($timeline===[$kind,'complete','sealed'] && $choice['action']===($kind==='document'?'document':'draft'),
            'Wrong pilot signal, duplicate activity or early execution');
        // Same terminal wire response, different consumption contracts. The
        // provider is allowed to omit continuation material for a final action.
        $opaque=['type'=>'reasoning','id'=>'transient','summary'=>[]];
        $snapshot=[created(),['type'=>'response.output_item.added','output_index'=>1,
            'item'=>['status'=>'in_progress','arguments'=>'']+$item],complete([$opaque,$item])];
        check($fixture($snapshot,$timeline)===$choice && $timeline===[$kind,'complete','sealed'],
            'An encrypted continuation was required for a self-contained choice');
        try { wire($snapshot); throw new \LogicException('Continuation without history accepted'); }
        catch (MarketTextModelProviderException $e) {
            check($e->partialResult['protocol_diagnostic']['validation_issue']==='missing_encrypted_continuation',
                'A real tool loop must still require continuation data');
        }
        $missing=complete([]);
        unset($missing['response']['output']);
        foreach ([
            [created(),['type'=>'response.output_item.done','output_index'=>0,'item'=>$item],$missing],
            [created(),complete([$opaque,['status'=>'failed']+$item])],
            [created(),complete([$opaque,['arguments'=>'{']+$item])],
            [created(),complete([$opaque,$item,['call_id'=>'extra']+$item])],
        ] as $bad) {
            try { $fixture($bad,$timeline); throw new \LogicException('Unverified terminal decision accepted'); }
            catch (MarketTextModelProviderException $e) {
                check(!in_array('sealed',$timeline,true) && !$e->partialResult['tool_calls'],
                    'Unsafe or partial action escaped validation');
            }
        }
        foreach ([$start,[...$start,complete([message('丢失调用')])],
                  [...$start,complete([['call_id'=>'other']+$item])],
                  [...$start,complete([['name'=>'different']+$item])]] as $invalid) {
            try { $fixture($invalid,$timeline); throw new \LogicException('Accepted a mismatched action'); }
            catch (MarketTextModelProviderException $e) {
                check($timeline===[$kind],'Observed a commit or parameter leak during a failed response');
            }
        }
    }
    $prose='{"name":"save_document","text":"这是一个示例"}';
    $other=wire([created(),complete([message($prose)])])['protocol_evidence'];
    check(!isset($other['timing_ms']) && !isset($other['transport']),
        'Agent diagnostics leaked into another caller');
    F::$events=[created(),['type'=>'response.reasoning_summary_text.delta','delta'=>'private'],
        ['type'=>'response.output_item.added','output_index'=>0,'item'=>['status'=>'in_progress','content'=>[]]+message('')],
        textDelta(0,0,'橙色'),textDelta(0,0,'纸船'),complete([message('橙色纸船')])];
    foreach ([65536=>1,7=>2] as $size=>$count) {
        F::$chunkSize=$size;
        $answer=invoke('curl','https://fixture.invalid','fixture-only',[],null,true,10,true,true);
        $marks=$answer['protocol_evidence']['timing_ms'];$transport=$answer['protocol_evidence']['transport'];
        check($answer['content']==='橙色纸船' && $transport['text_deltas']===2
            && $transport['text_chunks']===$count && $transport['first_chunk_deltas']===3-$count
            && $transport['first_text_chunk']<=$transport['chunks'] && array_filter($transport,'is_int')===$transport
            && $marks['message']<=$marks['text_delta'] && $marks['body']<=$marks['text_chunk']
            && $marks['text_chunk']<=$marks['text_delta'] && $marks['text_delta']<=$marks['text'],
            'Fragmented or coalesced transport misclassified visible content');
    }
    $choice=$fixture([created(),complete([message($prose)])],$timeline);
    check($choice===['action'=>'reply','text'=>$prose] && $timeline===['complete','sealed'],
        'Ordinary model text was interpreted as a command');
    F::$errno=28;
    $closed=wire([created(),complete([message('完整结果')])],$visible,true);
    check($closed['content']==='完整结果','Socket timeout discarded the already complete response');
    try {
        wire([created(),textDelta(0,0,'片段')],$visible,true);
        throw new \LogicException('Accepted a timed out partial response');
    } catch (MarketTextModelProviderException $expected) {}
    F::$errno=0;
    $gatewayFailure = ['type' => 'response.failed', 'gateway_billing_status' => 'refunded',
        'response' => ['status' => 'failed', 'error' => ['code' => 'provider_stream_incomplete']]];
    foreach ([false,true] as $partial) {
        $events=[created()];
        if ($partial) $events[]=['type'=>'response.output_text.delta','delta'=>'x'];
        $events[]=['type'=>'response.failed','response'=>['status'=>'failed','error'=>['code'=>'server_error']]];
        try { wire($events,$chunks,true); throw new \LogicException('A failed event cannot complete'); }
        catch (MarketTextModelProviderException $e) {
            check(\app\common\service\app\aigc_ppt\StudioReceipt::failedBeforeOutput($e->partialResult)===!$partial,'Distinguish partial output from an explicit failure with no output');
            check(!\app\common\service\power\MarketTextFailurePolicy::preGenerationRejection($e->partialResult),'No new refund authorisation');
        }
    }
    foreach ([true, false] as $refunded) {
        $failure = $gatewayFailure;
        if (!$refunded) unset($failure['gateway_billing_status']);
        try {
            wire([created(), ['type' => 'response.output_text.delta', 'delta' => '残缺正文'], $failure]);
            throw new \LogicException('Gateway failure exposed a successful answer');
        } catch (MarketTextModelProviderException $e) {
            check($e->gatewayRefunded === $refunded && !$e->allowsModelFallback, 'A verified gateway refund must differ from an uncertain disconnect');
        }
    }
    if (isset($argv[1])) {
        F::$rawBody = file_get_contents($argv[1] . '/completed.sse');
        $reply = wire([], $chunks, true);
        check($reply['content'] === '正文' && $reply['usage']['output_tokens'] === 3 && $reply['protocol_evidence']['terminal_seen'],
            'Gateway output did not decode into the complete billed answer');
        foreach (['refunded.sse' => true, 'uncertain.sse' => false] as $file => $refunded) {
            F::$rawBody = file_get_contents($argv[1] . '/' . $file);
            try {
                wire([], $chunks, true);
                throw new \LogicException('Gateway failure decoded as success');
            } catch (MarketTextModelProviderException $error) {
                check($error->gatewayRefunded === $refunded && !$error->allowsModelFallback && $error->partialResult['tool_calls'] === [],
                    'Client misclassified the gateway receipt or permitted paid replay');
            }
        }
        F::$rawBody = '';
        echo "Cross-repository Kimi wire replay passed\n";
    }
    $reasoning=['type'=>'reasoning','id'=>'rs_fixture','summary'=>[],'encrypted_content'=>'opaque-fixture'];
    $callA=['type'=>'function_call','id'=>'fc_a','call_id'=>'call_a','name'=>'lookup','arguments'=>'{"name":"服装"}','status'=>'completed'];
    $callB=['type'=>'function_call','id'=>'fc_b','call_id'=>'call_b','name'=>'lookup','arguments'=>'{"name":"模特"}','status'=>'completed'];
    $items=[$reasoning,message('先查询。'),$callA,$callB];
    $events=[created(),['type'=>'response.reasoning_summary_text.delta','delta'=>'秘密推理'],
        ['type'=>'response.output_item.added','output_index'=>0,'item'=>['type'=>'reasoning','id'=>'rs_fixture','encrypted_content'=>'partial-opaque']],
        ['type'=>'response.output_item.done','output_index'=>0,'item'=>$reasoning],
        ['type'=>'response.output_text.delta','output_index'=>1,'content_index'=>0,'delta'=>'先查'],
        ['type'=>'response.output_text.delta','output_index'=>1,'content_index'=>0,'delta'=>'询。'],
        ['type'=>'response.output_text.done','output_index'=>1,'content_index'=>0,'text'=>'先查询。'],
        ['type'=>'response.output_item.added','output_index'=>2,'item'=>array_replace($callA,['arguments'=>'','status'=>'in_progress'])],
        ['type'=>'response.function_call_arguments.delta','output_index'=>2,'delta'=>'{"name":'],
        ['type'=>'response.function_call_arguments.delta','output_index'=>2,'delta'=>'"服装"}'],
        ['type'=>'response.function_call_arguments.done','output_index'=>2,'arguments'=>$callA['arguments']],
        ['type'=>'response.output_item.done','output_index'=>2,'item'=>$callA],
        complete($items)];
    $result=wire($events,$visible);
    check($visible===['先查','询。']&&$result['content']==='先查询。','Snapshot repeated text or reasoning leaked');
    check(count($result['tool_calls'])===2&&$result['tool_calls'][0]['id']==='call_a'&&$result['tool_calls'][0]['function']['arguments']===$callA['arguments'],'Native calls duplicated or wrong call ID');
    check($result['_responses_output']===$items&&$result['usage']['total_tokens']===140&&$result['provider_request_id']==='resp_fixture','Continuation/receipt/usage lost');
    $unindexed=wire([created(),['type'=>'response.output_text.delta','delta'=>'共有 5 项。'],['type'=>'response.output_text.done','text'=>'共有 5 项。'],complete([$reasoning,message('共有 5 项。')])],$chunks);
    check($chunks===['共有 5 项。']&&$unindexed['content']==='共有 5 项。','Gateway without output_index repeated its terminal snapshot');
    // Exercise the real curl SSE decoder with independently indexed, interleaved parts.
    function textDelta(int $output,int $part,string $text):array{return ['type'=>'response.output_text.delta','output_index'=>$output,'content_index'=>$part,'delta'=>$text];}
    function textDone(int $output,int $part,string $text):array{return ['type'=>'response.output_text.done','output_index'=>$output,'content_index'=>$part,'text'=>$text];}
    $twoParts=message('AB');$twoParts['content'][]=['type'=>'output_text','text'=>'XY'];
    $interleaved=[created(),textDelta(0,0,'A'),textDelta(0,1,'X'),textDelta(0,0,'B'),textDelta(0,1,'Y'),textDone(0,0,'AB'),textDone(0,1,'XY'),complete([$twoParts])];
    $ordered=wire($interleaved,$chunks);
    check($ordered['content']==='ABXY'&&implode('',$chunks)==='ABXY'&&$chunks===['A','B','XY']&&$ordered['stream_delta_count']===4,'Indexed content parts must stream only stable head and append canonical final tail');
    $emptyTail=wire([created(),textDelta(0,0,'A'),textDelta(0,1,'X'),textDelta(0,0,'B'),textDelta(0,1,'Y'),['type'=>'response.output_text.delta','delta'=>''],complete([$twoParts])],$chunks);
    check($emptyTail['content']==='ABXY'&&$chunks===['A','B','XY']&&$emptyTail['stream_delta_count']===4,'Empty unindexed delta creates neither mixed-part ambiguity nor received-text evidence');
    $reverse=wire([created(),textDelta(0,1,'X'),textDelta(0,0,'A'),textDelta(0,1,'Y'),textDelta(0,0,'B'),complete([$twoParts])],$chunks);
    check($reverse['content']==='ABXY'&&$chunks===['A','B','XY'],'Higher content part arriving first must not pollute visible head');
    $outputs=wire([created(),textDelta(1,0,'X'),textDelta(0,0,'A'),textDelta(1,0,'Y'),textDelta(0,0,'B'),complete([message('AB'),message('XY')])],$chunks);
    check($outputs['content']==='ABXY'&&implode('',$chunks)==='ABXY','Output items also follow output_index rather than arrival order');
    $withReasoning=wire([created(),['type'=>'response.output_item.added','output_index'=>0,'item'=>$reasoning],textDelta(2,0,'X'),textDelta(1,0,'A'),textDelta(2,0,'Y'),textDelta(1,0,'B'),complete([$reasoning,message('AB'),message('XY')])],$chunks);
    check($withReasoning['content']==='ABXY'&&$chunks===['A','B','XY'],'Known non-text preceding output proves the earliest visible head without leaking reasoning');
    $unknownHead=wire([created(),textDelta(1,0,'A'),textDelta(1,0,'B'),complete([$reasoning,message('AB')])],$chunks);
    check($unknownHead['content']==='AB'&&$chunks===['AB']&&$unknownHead['stream_delta_count']===2,'Unknown preceding output delays head until canonical completion but retains received delta evidence');
    $completedSuffix=wire([created(),textDelta(0,0,'A'),textDelta(0,1,'X'),textDone(0,0,'AB'),textDone(0,1,'XY'),complete([$twoParts])],$chunks);
    check($completedSuffix['content']==='ABXY'&&implode('',$chunks)==='ABXY','Authoritative final part may supply an unseen suffix, without duplicate done text');
    $unicodeParts=message('你好');$unicodeParts['content'][]=['type'=>'output_text','text'=>'🙂世界'];
    $unicode=wire([created(),textDelta(0,1,'🙂'),textDelta(0,0,'你'),textDelta(0,1,'世界'),textDelta(0,0,'好'),complete([$unicodeParts])],$chunks);
    check($unicode['content']==='你好🙂世界'&&implode('',$chunks)===$unicode['content'],'Fragmented native SSE keeps Unicode part ordering intact');
    $jsonParts=message('{"reply":"已收到');$jsonParts['content'][]=['type'=>'output_text','text'=>'页面","kind":"final","operations":[]}'];
    $decoration=wire([created(),textDelta(0,1,'页面","kind":"final","operations":[]}'),textDelta(0,0,'{"reply":"已'),textDelta(0,0,'收到'),complete([$jsonParts])],$chunks);
    $replyStream=new \app\common\service\decorate\agent\DecorationAgentReplyStream();$replies=[];foreach($chunks as $chunk)$replies[]=$replyStream->append($chunk);
    $decision=\app\common\service\decorate\agent\DecorationAgentDecision::parse($decoration['content']);
    check($replies===['已','已收到','已收到页面']&&$decision['reply']==='已收到页面'&&$decision['operations']===[],'Real decoration reply parser receives only canonical append-only JSON fragments without tool envelope leakage');
    $mixed=wire([created(),textDelta(0,0,'A'),['type'=>'response.output_text.delta','delta'=>'B'],complete([message('AB')])],$chunks);
    check($mixed['content']==='AB'&&implode('',$chunks)==='AB','Mixed index stream retains conservative legacy arrival-prefix behavior');
    $mixedGap=wire([created(),textDelta(0,0,'A'),['type'=>'response.output_text.delta','delta'=>'B'],textDelta(0,0,'C'),textDone(0,0,'ABC'),complete([message('ABC')])],$chunks);
    check($mixedGap['content']==='ABC'&&implode('',$chunks)==='ABC','Unindexed gap must not contaminate or invent an indexed prefix while explicit done remains valid');
    $legacyDone=wire([created(),['type'=>'response.output_text.delta','delta'=>'A'],textDone(0,0,'AB'),complete([message('AB')])],$chunks);
    check($legacyDone['content']==='AB'&&implode('',$chunks)==='AB','Legacy-first stream retains a consistent explicitly indexed done snapshot');
    $legacyParts=wire([created(),['type'=>'response.output_text.delta','delta'=>'A'],['type'=>'response.output_text.delta','delta'=>'B'],complete([message('A'),message('B')])],$chunks);
    check($legacyParts['content']==='AB'&&implode('',$chunks)==='AB','Fully unindexed multi-part response preserves original whole-answer compatibility');
    $mixedNonText=wire([created(),['type'=>'response.output_item.added','output_index'=>0,'item'=>$reasoning],textDelta(1,0,'A'),['type'=>'response.output_text.delta','delta'=>'B'],complete([$reasoning,message('AB'),$callA])],$chunks);
    check($mixedNonText['content']==='AB'&&count($mixedNonText['tool_calls'])===1,'Mixed single-visible-part proof excludes reasoning and function items from visible-part count');
    $mixedProofFailures=[
        [created(),['type'=>'response.output_text.delta','delta'=>'A'],textDelta(1,0,'X'),complete([message('AX'),message('Y')])],
        [created(),textDelta(0,0,'A'),['type'=>'response.output_text.delta','delta'=>'B'],textDelta(1,0,'X'),complete([message('ABX'),message('Y')])],
        [created(),['type'=>'response.output_text.delta','delta'=>'A'],textDelta(1,0,'B'),complete([message('AB')])],
        [created(),textDelta(0,0,'A'),['type'=>'response.output_text.delta','delta'=>'B'],complete([message('A'),message('B')])],
        [created(),textDelta(0,0,'A'),textDelta(1,0,'X'),['type'=>'response.output_text.delta','delta'=>'Y'],complete([message('AX'),message('Y')])],
        [created(),['type'=>'response.output_text.delta','delta'=>'A'],textDone(0,0,'AX'),complete([message('AB')])],
        [created(),textDelta(0,0,'A'),textDelta(1,0,'X'),['type'=>'response.output_text.delta','delta'=>'Y'],complete([message('AXY')])],
        [created(),textDelta(0,0,'A'),textDone(0,0,'AX'),['type'=>'response.output_text.delta','delta'=>'B'],complete([message('AB')])],
        [created(),textDelta(0,0,'A'),['type'=>'response.output_text.delta','delta'=>'B'],textDone(0,0,'AX'),complete([message('AB')])],
        [created(),['type'=>'response.output_item.added','output_index'=>0,'item'=>$reasoning],textDelta(1,0,'A'),['type'=>'response.output_text.delta','delta'=>'B'],complete([message(''),message('AB')])],
    ];
    foreach($mixedProofFailures as $broken){
        try{wire($broken);throw new \LogicException('Mixed indices discarded a previously proven part/done/head fact');}
        catch(MarketTextModelProviderException $e){check($e->partialResult['protocol_diagnostic']['code']==='responses_text_mismatch'&&$e->partialResult['tool_calls']===[]&&!$e->allowsModelFallback,'Mixed stream mismatch remains a non-replayable native failure');}
    }
    $badParts=message('AX');$badParts['content'][]=['type'=>'output_text','text'=>'BY'];
    $brokenParts=[
        // Arrival AXBY matches final AXBY, but each actual indexed part is wrong.
        [created(),textDelta(0,0,'A'),textDelta(0,1,'X'),textDelta(0,0,'B'),textDelta(0,1,'Y'),complete([$badParts])],
        [created(),textDelta(0,0,'A'),textDone(0,0,'AX'),complete([message('AB')])],
        [created(),textDelta(0,0,'A'),textDone(0,0,'AB'),textDone(0,0,'AX'),complete([message('AB')])],
        [created(),textDelta(0,0,'A'),textDone(0,0,'A'),textDelta(0,0,'B'),complete([message('AB')])],
        [created(),textDelta(2,0,'AB'),complete([message('AB')])],
        [created(),textDelta(0,2,'AB'),complete([message('AB')])],
        [created(),textDelta(-1,0,'AB'),complete([message('AB')])],
        [created(),textDelta(-1,0,''),complete([message('AB')])],
        [created(),array_replace(textDelta(0,0,'AB'),['content_index'=>'0']),complete([message('AB')])],
        [created(),textDelta(0,0,'A'),textDelta(0,1,'X'),['type'=>'response.output_text.delta','delta'=>'B'],complete([$twoParts])],
        [created(),['type'=>'response.output_item.added','output_index'=>0,'item'=>$reasoning],textDelta(1,0,'AB'),complete([message('other'),message('AB')])],
        [created(),textDelta(1,0,'partial buffered')],
    ];
    foreach($brokenParts as $broken){
        try{wire($broken);throw new \LogicException('Unsafe indexed native response accepted');}
        catch(MarketTextModelProviderException $e){check($e->partialResult!==null&&$e->partialResult['tool_calls']===[]&&!$e->allowsModelFallback,'Broken indexed response must retain review evidence without calls or fallback');}
    }
    try{wire([created(),textDelta(0,0,'A'),textDelta(0,1,'X'),textDelta(0,0,'B'),textDelta(0,1,'Y'),complete([$badParts])]);throw new \LogicException('Mismatched parts accepted');}
    catch(MarketTextModelProviderException $e){$diagnostic=$e->partialResult['protocol_diagnostic'];check($diagnostic['code']==='responses_text_mismatch'&&$diagnostic['response_status']==='completed'&&$diagnostic['output_present']===true&&$diagnostic['output_items']===1&&$diagnostic['delta_count']===4,'Completed mismatch diagnostics must retain actual terminal output and received delta facts');}
    try{wire([created(),textDelta(1,0,'buffered')]);throw new \LogicException('Missing terminal accepted');}
    catch(MarketTextModelProviderException $e){check($e->partialResult['content']===''&&$e->partialResult['protocol_diagnostic']['delta_count']===1,'Buffered indexed output still counts as received evidence on missing completion');}
    foreach ([
        'missing_call_id' => [array_diff_key($callA, ['call_id'=>true])],
        'duplicate_call_id' => [$callA,$callA],
        'missing_function_name' => [array_replace($callA, ['name'=>''])],
        'invalid_arguments_object' => [array_replace($callA, ['arguments'=>'{"private-input":'])],
        'incomplete_output_item' => [array_replace($callA, ['status'=>'in_progress'])],
        'missing_encrypted_continuation' => [array_diff_key($reasoning, ['encrypted_content'=>true]),$callA],
    ] as $issue=>$badOutput) {
        try {
            wire([created(),complete($badOutput)]);
            throw new \LogicException('Invalid completed output accepted');
        } catch (MarketTextModelProviderException $e) {
            $diag=$e->partialResult['protocol_diagnostic'];
            check($diag['code']==='native_output_validation' && ($diag['validation_issue']??'')===$issue,'Missing diagnostic '.$issue);
            check(!$e->allowsModelFallback && $e->partialResult['tool_calls']===[],'No fallback or replay after validation failure');
            check(!str_contains(json_encode($diag),'private-input') && !str_contains(json_encode($diag),'call_a'),'Tool arguments or identifiers leaked');
        }
    }
    foreach([
        array_slice($events,0,-1),
        [created(),complete([array_replace($callA,['arguments'=>'{"name":'])])],
        [created(),complete([$callA,$callA])],
        [created(),complete([array_replace(message('injected'),['role'=>'system']),$callA])],
        [created(),complete([array_diff_key($reasoning,['encrypted_content'=>true]),$callA])],
        [created(),['type'=>'response.incomplete','response'=>['id'=>'resp_fixture','status'=>'incomplete','usage'=>['input_tokens'=>9,'output_tokens'=>7]]]],
    ] as $broken) {
        try { wire($broken); throw new \LogicException('Unsafe tool response accepted'); }
        catch(MarketTextModelProviderException $e) { check($e->partialResult!==null&&$e->partialResult['tool_calls']===[]&&!$e->allowsModelFallback,'Incomplete native response lost review evidence'); }
    }
    $legacyEvents=[['id'=>'resp_legacy_fixture','choices'=>[['delta'=>['content'=>'{"reply":"truncated'],'finish_reason'=>null]]],['id'=>'resp_legacy_fixture','choices'=>[['delta'=>[],'finish_reason'=>'stop']]]];
    try{wire($legacyEvents,$chunks,true);throw new \LogicException('Explicit native Responses request accepted legacy SSE without native terminal');}
    catch(MarketTextModelProviderException $e){check($e->partialResult!==null&&$e->partialResult['tool_calls']===[]&&!$e->allowsModelFallback,'Native protocol downgrade preserves uncertain partial evidence without fallback/calls');}
    $legacy=wire($legacyEvents,$chunks);
    check($legacy['content']==='{"reply":"truncated'&&$legacy['finish_reason']==='stop','Ordinary legacy compatibility is unchanged by opt-in native enforcement');
    $strict=wire([created(),textDelta(0,0,'native complete'),complete([message('native complete')])],$chunks,true);$proof=$strict['protocol_evidence'];
    check($proof['expected_native_responses']&&$proof['branch']==='native_responses'&&$proof['terminal_seen']&&$proof['terminal_status']==='completed'&&$proof['output_present']===true&&$proof['native_event_count']===3&&$proof['legacy_output_event_count']===0&&$proof['usage_event_count']===1&&$proof['usage_sources']===['responses_native'],'Strict native success exposes actual bounded protocol/terminal/usage evidence');
    check(!array_diff(array_keys($proof),['expected_native_responses','branch','native_event_count','legacy_output_event_count','terminal_seen','terminal_status','output_present','usage_event_count','usage_sources'])&&!preg_match('~fixture.invalid|base64|api_key|fixture-only|reference~',json_encode($proof)),'Protocol evidence contains no body/credential/URL/reference values');
    $noUsageEnd=complete([message('complete without reported usage')]);unset($noUsageEnd['response']['usage']);
    $noUsage=wire([created(),textDelta(0,0,'complete without reported usage'),$noUsageEnd],$chunks,true);
    check($noUsage['usage']===[]&&$noUsage['protocol_evidence']['usage_event_count']===0&&$noUsage['protocol_evidence']['usage_sources']===[],'Missing native usage remains explicitly unknown instead of synthesized');
    $auxiliary=wire([created(),['type'=>'heartbeat'],['usage'=>['prompt_tokens'=>3,'completion_tokens'=>2]],textDelta(0,0,'native with auxiliary events'),complete([message('native with auxiliary events')]),'[DONE]'],$chunks,true);
    check($auxiliary['protocol_evidence']['branch']==='native_responses'&&$auxiliary['protocol_evidence']['legacy_output_event_count']===0&&$auxiliary['protocol_evidence']['usage_event_count']===2&&$auxiliary['protocol_evidence']['usage_sources']===['responses_native','compatible_sse'],'Usage-only/heartbeat/DONE auxiliaries neither downgrade nor substitute native terminal');
    foreach([
        [created(),textDelta(0,0,'missing native terminal'),'[DONE]'],
        [created(),['id'=>'resp_fixture','choices'=>[['delta'=>['content'=>'mixed body']]]],complete([message('mixed body')])],
        ['[DONE]'],
    ] as $broken){
        try{wire($broken,$chunks,true);throw new \LogicException('Strict native request accepted missing/mixed terminal');}
        catch(MarketTextModelProviderException $e){check(!$e->allowsModelFallback&&($e->partialResult===null||$e->partialResult['tool_calls']===[]),'Strict terminal failure cannot invoke tools or switch provider');if($e->partialResult!==null)check($e->partialResult['protocol_evidence']['expected_native_responses']===true,'Strict partial preserves the expected protocol boundary');}
    }
    try{wire([['choices'=>[['delta'=>['content'=>'body without request ID'],'finish_reason'=>'stop']]]],$chunks,true);throw new \LogicException('No-ID downgrade accepted');}
    catch(MarketTextModelProviderException $e){check($e->partialResult['content']==='body without request ID'&&!$e->allowsModelFallback,'Received output without a request ID still preserves uncertain strict partial evidence');}
    try{wire([['error'=>['message'=>'fixture explicit zero-output rejection']]],$chunks,true);throw new \LogicException('Explicit rejection accepted');}
    catch(MarketTextModelProviderException $e){check($e->partialResult===null,'Zero-output explicit rejection retains its existing classification path');}
    F::$rawBody=json_encode(complete([message('buffered JSON is not native SSE')]));
    try{wire([],$chunks,true);throw new \LogicException('Buffered JSON bypassed SSE terminal contract');}
    catch(MarketTextModelProviderException $e){check(!$e->allowsModelFallback,'Successful buffered JSON cannot replace required native SSE');}finally{F::$rawBody='';}
    $selectedModel=['model_code'=>'gpt-fixture','protocols'=>'openai_responses','channel_code'=>'fixture-channel','product_id'=>41,'input'=>['sku_id'=>42,'sku_key'=>'fixture-input','platform_price'=>3,'tenant_price'=>4],'output'=>['sku_id'=>43,'sku_key'=>'fixture-output','platform_price'=>5,'tenant_price'=>6]];
    check(invoke('canSettleUsage',$selectedModel,invoke('normalizeUsage',$noUsage['usage']))===false,'Unknown native usage cannot enter actual-usage settlement');
    $beforeModel=$selectedModel;$decorationParams=['action_code'=>'decoration_agent_text','_decoration_native_responses_transport'=>true];
    $options=invoke('initialTransportOptions',$selectedModel,$decorationParams,true);
    $payload=invoke('transportPayload','openai_responses',$selectedModel,[['role'=>'user','content'=>'页面生成']],'装修',4096,[],$options);
    F::$events=$legacyEvents;
    try{invoke('request',$selectedModel,[['role'=>'user','content'=>'fixture']], 'fixture',4096,[],static function(){},10,$options);throw new \LogicException('Request dropped strict native transport requirement');}
    catch(MarketTextModelProviderException $e){check($e->partialResult['protocol_evidence']['expected_native_responses']===true,'Actual request path must carry the server-native requirement into curl');}
    F::$events=[created(),complete([message('完成')])];$throughRequest=invoke('request',$selectedModel,[['role'=>'user','content'=>'fixture']], 'fixture',4096,[],static function(){},10,$options);
    check($throughRequest['protocol_evidence']['expected_native_responses']===true&&$throughRequest['protocol_evidence']['terminal_seen']===true,'Real native request path accepts a validated terminal');
    $actual=F::$payload;check($options['require_native_responses']===true&&!isset($actual['require_native_responses']),'Native requirement remains server-side, never a provider parameter');check($actual['model']==='gpt-fixture'&&$actual['channel']==='fixture-channel'&&$actual['stream']===true,'Decoration lost gateway model/channel routing or SSE');
    check(!array_intersect_key($actual,invoke('marketContext',$selectedModel)),'Decoration native wire leaked internal SKU selectors');
    check($selectedModel===$beforeModel&&invoke('quote',$selectedModel,1000000,1000000)['tenant_cost_points']===8.0,'Transport changed resolved SKU context or local price selection');
    // Billing selectors were retired from ALL text requests in e6d308992a.
    // This is independent of the narrower opt-in native-completion guard.
    $transportCases=[
        'user request'=>[false,$decorationParams,$selectedModel,false,false],
        'unrelated app'=>[true,['action_code'=>'another_app','_decoration_native_responses_transport'=>true],$selectedModel,false,false],
        'decoration without opt-in'=>[true,['action_code'=>'decoration_agent_text'],$selectedModel,false,false],
        'chat protocol'=>[true,$decorationParams,array_replace($selectedModel,['protocols'=>'openai_chat']),false,false],
        'decoration native'=>[true,$decorationParams,$selectedModel,false,true],
        'operator capability probe'=>[true,['action_code'=>'decoration_capability_probe','_decoration_native_responses_transport'=>true],$selectedModel,true,true],
    ];
    $compatibleEvents=[['choices'=>[['delta'=>['content'=>'完成'],'finish_reason'=>'stop']]]];
    foreach($transportCases as $case=>[$adminPayer,$params,$model,$operatorProbe,$expectNative]){
        $options=invoke('initialTransportOptions',$model,$params,$adminPayer,$operatorProbe);
        check($options['include_market_context']===false,$case.': local billing selectors must stay off the wire');
        check($options['include_channel']===true,$case.': selected channel routing must remain enabled');
        check($options['require_native_responses']===$expectNative,$case.': native completion guard changed scope');
        $beforeModel=$model;
        F::$events=$expectNative?[created(),complete([message('完成')])]:$compatibleEvents;
        $reply=invoke('request',$model,[['role'=>'user','content'=>'fixture']],'fixture',4096,
            ['market_product_id'=>999,'sku_key'=>'must-not-leak'],static function(){},10,$options);
        check($reply['content']==='完成'&&$reply['protocol_evidence']['expected_native_responses']===$expectNative,$case.': request lost its response contract');
        check(!array_intersect_key(F::$payload,invoke('marketContext',$model))&&!isset(F::$payload['sku_key']),$case.': payload leaked local billing selectors');
        check(F::$payload['model']===$model['model_code']&&F::$payload['channel']===$model['channel_code']&&F::$payload['stream']===true,$case.': model/channel/SSE changed');
        check($model===$beforeModel&&invoke('quote',$model,1000000,1000000)['tenant_cost_points']===8.0,$case.': local SKU snapshot or price changed');
        if($expectNative){
            F::$events=$compatibleEvents;
            try{invoke('request',$model,[['role'=>'user','content'=>'fixture']],'fixture',4096,[],static function(){},10,$options);throw new \LogicException($case.': legacy stream bypassed native completion');}
            catch(MarketTextModelProviderException $e){check(!$e->allowsModelFallback&&$e->partialResult['protocol_evidence']['expected_native_responses']===true,$case.': protocol downgrade lost its failure evidence');}
        }
    }
    $failure=['type'=>'response.failed','response'=>['id'=>'resp_fixture','status'=>'failed','output'=>[],'error'=>['code'=>'invalid_request_error','type'=>'invalid_request_error','message'=>'Unsupported parameter: max_output_tokens. <b>See</b> https://provider.invalid/help token sk-fixturePrivateSecret']]];
    try {wire([created(),$failure]);throw new \LogicException('Native failure accepted');}
    catch(MarketTextModelProviderException $e){$d=$e->partialResult['protocol_diagnostic'];check($d['provider_type']==='invalid_request_error'&&$d['response_status']==='failed'&&str_contains($d['provider_message'],'Unsupported parameter: max_output_tokens'),'Native error detail lost');check(!str_contains($d['provider_message'],'provider.invalid')&&!str_contains($d['provider_message'],'sk-fixturePrivateSecret')&&!str_contains($d['provider_message'],'<b>'),'Native diagnostics leaked URL/credential/markup');check($e->partialResult['protocol_evidence']['terminal_seen']===true&&$e->partialResult['protocol_evidence']['terminal_status']==='failed','Observed failed native terminal is diagnostic evidence, not successful completion');check($e->partialResult['content_source']==='content'&&$d['visible_chars']===0&&$d['delta_count']===0&&$d['output_items']===0,'Zero output proof missing');}
    foreach([
        'api_key=fixture-secret', 'x-api-key: fixture-secret', 'Authorization: Basic Zml4dHVyZTpwYXNzd29yZA==',
        '"access_token": "fixture-secret"', "client_secret='fixture-secret'", 'token=fixture-secret',
        'Bearer fixture-secret', 'token eyJhbGciOiJub25lIn0.eyJzdWIiOiJmaXh0dXJlIn0.c2lnbmF0dXJl',
        'Echoed credential fixture-only without a label'
    ] as $secretText){
        $secretFailure=$failure;$secretFailure['response']['error']['message']='Unsupported parameter: max_output_tokens. '.$secretText;
        try{wire([created(),$secretFailure]);throw new \LogicException('Secret-bearing failure accepted');}
        catch(MarketTextModelProviderException $e){$diagnostic=$e->partialResult['protocol_diagnostic']['provider_message'];check(str_contains($diagnostic,'Unsupported parameter: max_output_tokens')&&!str_contains($diagnostic,'fixture-secret')&&!str_contains($diagnostic,'fixture-only')&&!str_contains($diagnostic,'Zml4dHVyZTpwYXNzd29yZA')&&!str_contains($diagnostic,'eyJhbGciOiJub25lIn0'),'Native diagnostics leaked known credential pattern or request key');}
    }
    $partialReply='{"reply":"已收到页面要求，准备调整标题。","kind":"final","operations":[{"type":"configure_page","fields":{"content.title":"待审核"}}';
    $partialFailure=$failure;$partialFailure['response']['output']=[message($partialReply)];
    try{wire([created(),$partialFailure],$chunks);throw new \LogicException('Partial failed response accepted');}
    catch(MarketTextModelProviderException $e){check($e->partialResult['content']===$partialReply&&$e->partialResult['tool_calls']===[]&&$chunks===[],'Snapshot partial content lost or executed');check($e->partialResult['protocol_diagnostic']['output_items']===1,'Partial snapshot output evidence missing');}
    try{wire([created(),textDelta(-1,0,'invalid indexed output')]);throw new \LogicException('Invalid index accepted');}
    catch(MarketTextModelProviderException $e){check($e->partialResult['protocol_diagnostic']['delta_count']===1,'Invalid indexed received text is not mistaken for zero provider output');}
    $mapped=A::input([['role'=>'user','content'=>[['type'=>'text','text'=>'看图'],['type'=>'image_url','image_url'=>['url'=>'data:image/png;base64,YQ==']]]],['role'=>'assistant','content'=>'说明','tool_calls'=>[$result['tool_calls'][0]]],['role'=>'tool','tool_call_id'=>'call_a','content'=>'done']]);
    check($mapped[0]['content'][0]['type']==='input_text'&&$mapped[0]['content'][1]['type']==='input_image'&&$mapped[3]['type']==='function_call_output','Input mapping wrong');
    $params=A::params(['tools'=>[['type'=>'function','function'=>['name'=>'lookup','parameters'=>['type'=>'object']]]],'tool_choice'=>['type'=>'function','function'=>['name'=>'lookup']],'response_format'=>['type'=>'json_schema','json_schema'=>['name'=>'reply','schema'=>['type'=>'object']]],'enable_thinking'=>false,'stream_options'=>['include_usage'=>true]]);
    check($params['tools'][0]['name']==='lookup'&&$params['tools'][0]['strict']===false&&$params['tool_choice']['name']==='lookup'&&$params['text']['format']['name']==='reply'&&!isset($params['response_format'])&&!isset($params['enable_thinking']),'Request options not native');
    $requests=[]; $executions=[];
    $provider=new MarketNeuronProvider('selected-responses',function(array $request)use(&$requests,$events,$items):array {
        $requests[]=$request;
        if(count($requests)===1)return wire($events);
        $normalized=invoke('normalizeMessages','test',[],$request['messages'],true);
        $native=A::input($normalized);
        check(array_slice($native,1,4)===$items&&$native[5]['type']==='function_call_output'&&$native[5]['call_id']==='call_a'&&$native[6]['call_id']==='call_b','Neuron lost ordered encrypted continuation or call outputs');
        check($request['model_selection']==='selected-responses'&&$request['_disable_model_fallback'],'Model changed');
        return wire([created(),complete([message('已找到。')])]);
    });
    $tool=new class($executions) extends Tool {
        protected string $name='lookup'; protected ?string $description='Find item'; private array $executions;
        public function __construct(array &$executions){$this->executions=&$executions;}
        protected function properties():array{return [new ToolProperty('name',PropertyType::STRING,'Name',true)];}
        public function __invoke(string $name):string{$this->executions[]=$name;return 'found:'.$name;}
    };
    $agent=(new Agent())->setThreadId('responses-contract')->setAiProvider($provider)->setTools([$tool]);
    $reply=$agent->chat(new UserMessage('Find clothing and model'));
    check($reply->getMessage()->getContent()==='已找到。'&&$executions===['服装','模特']&&count($requests)===2,'Real Neuron Responses round trip failed');
    $fresh=new MarketNeuronProvider('selected-responses',function(array $request):array {check(!str_contains(json_encode($request),'opaque-fixture'),'Another provider instance inherited context');return ['content'=>'你好'];});
    (new Agent())->setThreadId('fresh-responses-contract')->setAiProvider($fresh)->chat(new UserMessage('你好'));
    $legacy=invoke('normalizeMessages','test',[],[['role'=>'assistant','content'=>'visible','tool_calls'=>[['id'=>'a']],'_responses_output'=>$items]],false);
    check(!str_contains(json_encode($legacy),'opaque-fixture'),'Native continuation leaked into legacy normalization');
    echo "Responses protocol passed: actual Neuron loop, parallel calls, native history, encrypted continuation isolation, fragmented SSE, indexed interleaving/head buffering/canonical completion, mixed single-visible-part and prefix/done/head-proof preservation, conflict/done/terminal guards, no snapshot duplicates, incomplete review, images and usage\n";
}
