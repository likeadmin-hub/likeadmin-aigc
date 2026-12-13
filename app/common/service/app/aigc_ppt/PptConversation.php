<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

use InvalidArgumentException;

/** Conversation identifiers are scoped to an already authorised project and stage. */
final class PptConversation
{
    public static function turns(array $history, int $project, string $id): array
    {
        return array_values(array_filter($history,static fn(array $turn)=>
            ($turn['conversation_id'] ?? (string)$project)===$id));
    }

    public static function remove(array $history, int $project, string $id): array
    {
        if ($id==='' || !self::turns($history,$project,$id)) throw new InvalidArgumentException('此对话已不存在');
        return array_values(array_filter($history,static fn(array $turn)=>
            ($turn['conversation_id'] ?? (string)$project)!==$id));
    }

    public static function request(array $history,int $project,array $input): array
    {
        $id=$input['conversation_id'] ?? (string)$project;
        if (!is_string($id) || ($id!=='' && $id!==(string)$project && !self::turns($history,$project,$id))) {
            throw new InvalidArgumentException('请重新选择当前项目中的对话');
        }
        $docs=$input['documents'] ?? [];
        if (!is_array($docs) || !array_is_list($docs) || count($docs)>8) throw new InvalidArgumentException('一次最多使用 8 份文档');
        $files=[];
        foreach ($docs as $doc) {
            if (!is_array($doc) || array_diff(array_keys($doc),['name','text']) || !is_string($doc['text'] ?? null)
                || mb_strlen($doc['text'])>PptDeck::MAX_SOURCE) throw new InvalidArgumentException('请重新上传可读取的参考文档');
            $files[]=['name'=>PptDeck::text($doc['name'] ?? '',180,true),'text'=>PptDeck::text($doc['text'],PptDeck::MAX_SOURCE,true)];
        }
        $text=implode("\n\n",array_map(static fn($doc)=>$doc['name']."\n".$doc['text'],$files));
        if (mb_strlen($text)>PptDeck::MAX_SOURCE) throw new InvalidArgumentException('材料总字数超过上限');
        return ['conversation_id'=>$id==='' ? bin2hex(random_bytes(12)) : $id,'document_text'=>$text];
    }

    public static function context(array $project,array $options,string $key): array
    {
        $request=$options['agent_request'];
        $options[$key]=self::turns($options[$key] ?? [],(int)$project['id'],$request['conversation_id'] ?? (string)$project['id']);
        if (!empty($request['document_text'])) {
            $project['source']=$request['document_text']."\n\n".$project['source'];
        }
        return [$project,$options];
    }
}
