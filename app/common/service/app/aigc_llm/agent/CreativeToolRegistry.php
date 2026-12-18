<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_llm\agent;

use app\common\service\agent\{AgentPilot,CreativeOrder,DecisionTools};
use InvalidArgumentException;

/**
 * One inventory of reviewed PC executors. A descriptor explains a capability,
 * it never grants it. Discovery is scoped to the live tenant, model and turn.
 * Provider parameters, quotes and submissions stay with the original adapter.
 */
final class CreativeToolRegistry
{
    private const CATALOGUE=[
        'text'=>['文字对话','reply','text','message','reply','turn',null],
        'aigc_image'=>['图片生成','plan_creation','image','image_file','direct','quote','image'],
        'aigc_video'=>['视频生成','plan_creation','video','video_file','direct','quote','video'],
        'aigc_music'=>['音乐生成','plan_creation','audio','audio_file','direct','quote','music'],
        'aigc_fitting'=>['AI 试衣','plan_creation','image','image_file','specialist','quote','fitting'],
        'speech_synthesis'=>['文字配音','plan_creation','audio','audio_file','specialist','quote','speech'],
        'audio_transcription'=>['语音转文字','plan_creation','text','transcript','reader','quote','transcript'],
        'document'=>['Word 或 TXT 文档','create_document','document','document_file','document','turn','document'],
        'presentation'=>['幻灯片','prepare_presentation','presentation','verified_revision','presentation','studio_quote','slides'],
    ];

    public static function codes(): array
    {
        return array_keys(self::CATALOGUE);
    }

    public static function definition(string $code): array
    {
        if (!isset(self::CATALOGUE[$code])) throw new InvalidArgumentException('此工具未接入当前创作入口。');
        [$name,$action,$output,$receipt,$adapter,$billing]=self::CATALOGUE[$code];
        $followup=!in_array($adapter,['reader','reply'],true);
        $retry=match ($billing) {
            'quote'=>'settled_step','studio_quote'=>'studio_revision',default=>'new_turn',
        };
        $inputs=match ($code) {
            'aigc_image','aigc_video'=>['text','image'],
            'aigc_fitting'=>['garment_image','model_image'],
            'audio_transcription'=>['audio','video'],
            'document','presentation'=>['text','image','document'],
            default=>['text'],
        };
        return compact('code','name','action','inputs','output','receipt','adapter','billing','retry','followup');
    }

    public static function direct(): array
    {
        return array_keys(array_filter(self::CATALOGUE,static fn($row)=>$row[4]==='direct'));
    }

    /** A selected or recognized capability already has a stable identity.
     * Display names are never parsed to reconstruct it after a clarification. */
    public static function workItem(string $code): ?array
    {
        $kind=self::CATALOGUE[$code][6]??null;
        if ($kind===null) return null;
        return ['kind'=>$kind,'tool'=>$code,'label'=>CreativeOrder::describe($kind)['label']??self::CATALOGUE[$code][0],'count'=>1];
    }

    public static function inScope(array $prefs,string $code): bool
    {
        if (!isset(self::CATALOGUE[$code]) || !AgentTurn::allows($prefs['_turn']??[],$code)) return false;
        $work=$prefs['_work_request']??[];
        if ($code===AgentTranscriptionTool::CODE && !empty($work['reader_inputs'])) return true;
        if (isset($work['item'])) return $work['item']['tool']===$code;
        return !isset($work['items']) || !empty($prefs['_sequence']['active']) || in_array($code,array_column($work['items'],'tool'),true);
    }

    /** The tools list remains unchanged for old media pickers and canvas. */
    public static function desk(int $t,int $u,array $licensed): array
    {
        $run=['tenant_id'=>$t,'user_id'=>$u,'attachments'=>'[]','content'=>'','preferences'=>AgentStore::encode(['_ppt_client'=>true])];
        $codes=['text',...array_keys($licensed)];
        if (self::documentAvailable($run)) $codes[]='document';
        if (AgentPresentation::available($run)) $codes[]='presentation';
        return array_map(self::definition(...),$codes);
    }

    public static function documentAvailable(array $run): bool
    {
        if (AgentWorkspaceScope::app()!=='aigc_llm') return true;
        // Plain-text export in ordinary chat predates the Word application.
        $turn=AgentStore::json($run['preferences'])['_turn']['id']??'chat';
        if ($turn==='chat' && preg_match('/\bTXT\b/iu',$run['content']??'')) return true;
        return \app\common\service\app\aigc_word\Templates::allowed((int)$run['tenant_id'],(int)$run['user_id']);
    }

    public static function enabled(array $run,string $code,array $known=[]): bool
    {
        $prefs=AgentStore::json($run['preferences']);
        if (!self::inScope($prefs,$code)) return false;
        if ($code==='text') return true;
        if ($code==='document') return self::documentAvailable($run);
        if ($code==='presentation') return AgentPresentation::available($run);
        try {
            $model=$known[$code]??AgentCapabilityCatalog::describe($run,$code)['selected_model']??[];
            return $code===AgentTranscriptionTool::CODE || ($model && ($model['available']??true)!==false);
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    /** Exclude operations that cannot deliver an artifact, including
     * transcription which resumes a conversation through its own receipt. */
    public static function followups(array $run,?array $available=null): array
    {
        $prefs=AgentStore::json($run['preferences']);
        if (!AgentPilot::orchestrated($prefs) || !empty($prefs['_turn']) || isset($prefs['_work_request']['item'])) return [];
        if (!empty($prefs['_sequence'])) {
            // The caller is checking replacements for a future step. The current
            // step's tool restriction is enforced again at execution.
            unset($prefs['_sequence'],$prefs['_work_request']['items']);
            $run['preferences']=AgentStore::encode($prefs);
        }
        $codes=[];
        foreach (self::codes() as $code) {
            if (!self::definition($code)['followup'] || !self::inScope($prefs,$code)) continue;
            if ($code==='presentation' && (isset($prefs['_pilot_limit'])||empty($prefs['_ppt_client']))) continue;
            if ($available!==null ? isset($available[$code]) : self::enabled($run,$code)) $codes[]=$code;
        }
        return $codes;
    }

    public static function planned(array $run,?\app\common\service\agent\TurnPolicy $policy,?array $available=null): array
    {
        $limits=$policy?->stageLimits();
        if ($limits!==null && array_sum($limits)<=1) return [];
        $allowed=self::followups($run,$available);
        return $limits===null?$allowed:array_values(array_intersect($allowed,array_keys($limits)));
    }

    public static function search(array $run,string $query): array
    {
        $prefs=AgentStore::json($run['preferences']);
        $stage=$prefs['_sequence']['active']['tool_code']??null;
        $rows=[];
        foreach (self::codes() as $code) {
            if (($stage!==null && $stage!==$code) || !self::enabled($run,$code)) continue;
            $rows[]=self::definition($code);
        }
        $matches=array_filter($rows,static fn($row)=>mb_stripos($row['name'].' '.$row['code'].' '.$row['output'],$query)!==false);
        return array_values($matches?:$rows);
    }

    public static function describe(array $run,string $code): array
    {
        $prefs=AgentStore::json($run['preferences']);
        $stage=$prefs['_sequence']['active']['tool_code']??null;
        if (($stage!==null && $stage!==$code) || !self::enabled($run,$code)) {
            throw new InvalidArgumentException('当前步骤无法使用此工具。');
        }
        $schema=match ($code) {
            'presentation'=>['schema'=>AgentPresentation::proposalSchema($run)],
            'document'=>['schema'=>DecisionTools::object(['title'=>['type'=>'string'],'content'=>['type'=>'string']],['title','content'])],
            'text'=>['schema'=>DecisionTools::object(['text'=>['type'=>'string']],['text'])],
            default=>AgentCapabilityCatalog::describe($run,$code),
        };
        return self::definition($code)+$schema;
    }
}
