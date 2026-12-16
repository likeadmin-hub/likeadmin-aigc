<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_llm\agent;

use app\common\service\app\aigc_llm\AigcLlmService;
use app\common\service\power\MarketTextModelRuntimeService;
use app\common\service\power\MarketCatalogReadScope;

/** Validate explicit market selections; existing configuration remains the default for new runs. */
final class AgentComposerSettings
{
    public static function textOptions(int $tenant): array
    {
        // Reuse market reads only while assembling this advisory list. Actual
        // task admission and billing run outside this request-local scope.
        return MarketCatalogReadScope::run(static fn(): array => self::buildTextOptions($tenant));
    }

    private static function buildTextOptions(int $tenant): array
    {
        $config=AigcLlmService::config($tenant);
        $options=$config['option_config']??[];
        $options['models']=array_values(array_filter($options['models']??[],static function($model)use($tenant){
            try{MarketTextModelRuntimeService::resolveAgentModel($tenant,(string)$model['code']);return true;}catch(\Exception){return false;}
        }));
        $configured=self::configuredModel($config);
        // Empty legacy configuration follows the first eligible backend catalogue default.
        $codes=array_column($options['models'],'code');
        $default=(string)($options['defaults']['model']??'');
        $options['defaults']['configured_model']=$configured;
        $options['defaults']['model']=$configured!==''?$configured:(in_array($default,$codes,true)?$default:(string)($codes[0]??''));
        return $options;
    }

    private static function configuredModel(array $config): string
    {
        return trim((string)($config['config_json']['agent_text_model']??''));
    }

    public static function textModel(int $tenant,bool $vision=false,string $selection='',bool $storedPreference=false): string
    {
        return self::resolveTextModel($tenant,$vision,$selection,$storedPreference)[0];
    }

    /** @return array{0:string,1:array} Persist only the selected code. The
     * resolved model is for this submission's admission and protocol checks. */
    public static function resolveTextModel(int $tenant,bool $vision=false,string $selection='',bool $storedPreference=false): array
    {
        $model=trim($selection);
        if($model==='' || $storedPreference){
            // Only a legacy account without either choice needs the full list
            // to find its first eligible default. Never fall back on rejection.
            $configured=self::configuredModel(AigcLlmService::executionConfig($tenant));
            $model=$configured ?: ($model ?: self::textOptions($tenant)['defaults']['model']);
        }
        if($model==='')throw new \InvalidArgumentException('后台尚未配置可用的 Agent 文本模型');
        try{$resolved=MarketTextModelRuntimeService::resolveAgentModel($tenant,$model,$vision);}catch(\Exception $e){throw new \InvalidArgumentException('所选 Agent 文本模型不可用：'.$e->getMessage());}
        return [$model,$resolved];
    }
    public static function generation($input): array
    {
        if(!is_array($input))throw new \InvalidArgumentException('生成偏好无效');
        $mode=$input['mode']??'auto';
        if(!in_array($mode,['auto','custom'],true))throw new \InvalidArgumentException('生成偏好模式无效');
        $out=['mode'=>$mode];
        foreach(['image'=>['ratio','quality','quantity'],'video'=>['ratio','resolution','duration']] as $type=>$fields){
            $values=$input[$type]??[];
            if(!is_array($values))throw new \InvalidArgumentException('生成参数无效');
            $out[$type]=[];
            foreach($fields as $key){
                $value=$values[$key]??'';
                if($value===''||$value===null)continue;
                if(in_array($key,['quantity','duration'],true)){
                    if(filter_var($value,FILTER_VALIDATE_INT)===false || (int)$value<1 || (int)$value>($key==='quantity'?4:60))throw new \InvalidArgumentException('生成数量或时长无效');
                    $value=(int)$value;
                }elseif(!is_string($value)||strlen($value)>40||!preg_match('/^[a-zA-Z0-9_:.-]+$/D',$value))throw new \InvalidArgumentException('生成规格无效');
                $out[$type][$key]=$value;
            }
        }
        return $out;
    }
    public static function parameters(array $preferences,string $code): array
    {
        $generation=$preferences['generation']??[];
        $fixed=isset($preferences['_turn'])?AgentTurn::parameters($preferences['_turn'],$code):[];
        if(($generation['mode']??'auto')!=='custom')return $fixed;
        $type=match($code){'aigc_image'=>'image','aigc_video'=>'video',default=>''};
        $settings=$fixed+($type===''?[]:(self::generation($generation)[$type]??[]));
        // An adaptive canvas is a default, not an explicit size constraint.
        if (($preferences['_task_mode']??'')==='pilot'&&in_array($settings['ratio']??null,['auto','adaptive'],true)) unset($settings['ratio']);
        return $settings;
    }
}
