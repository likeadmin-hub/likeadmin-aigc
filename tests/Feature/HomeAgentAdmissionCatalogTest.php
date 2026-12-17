<?php
declare(strict_types=1);

// Count catalogue reads with no database, network, worker or wallet.
namespace app\common\service\power {
    function request(): object
    {
        static $request;
        return $request??=(object)['marketCatalogReadScope'=>null];
    }
    final class MarketTextModelRuntimeService {
        public static array $calls=[];
        public static function resolveAgentModel(int $tenant,string $code,bool $vision=false): array
        {
            self::$calls[]=[$tenant,$code,$vision];
            if ($code==='unavailable'||($vision&&$code==='text-only')) throw new \InvalidArgumentException('Unavailable');
            return ['id'=>$tenant.'-'.$code,'vision'=>$vision];
        }
    }
}
namespace app\common\service\app\aigc_llm {
    final class AigcLlmService {
        public static string $configured='tenant-choice';
        public static int $lists=0;
        public static function executionConfig(int $tenant): array
        {
            return ['config_json'=>['agent_text_model'=>self::$configured]];
        }
        public static function config(int $tenant): array
        {
            ++self::$lists;
            return self::executionConfig($tenant)+['option_config'=>['models'=>[['code'=>'unavailable'],['code'=>'legacy']],
                'defaults'=>['model'=>'unavailable']]];
        }
    }
}
namespace app\common\service\app\aigc_image {
    final class AigcImageService {
        public static int $calls=0;
        public static function config(int $tenant): array {
            ++self::$calls;
            return ['option_config'=>['defaults'=>['channel'=>'img-'.$tenant,'model'=>'ignored']]];
        }
    }
}
namespace app\common\service\app\aigc_video {
    final class AigcVideoService {
        public static int $calls=0;
        public static function creationConfig(int $tenant): array {
            ++self::$calls;
            return ['option_config'=>['defaults'=>['model'=>'video-'.$tenant]]];
        }
    }
}
namespace app\common\service\app\aigc_music {
    final class AigcMusicService {
        public static int $calls=0;
        public static function config(int $tenant): array {
            ++self::$calls;
            return ['option_config'=>['defaults'=>['channel'=>'music-'.$tenant]]];
        }
    }
}
namespace app\common\service\app\aigc_llm\agent {
    final class AgentSpeechTool {
        public const CODE='speech_synthesis';
        public static function defaultServices(int $tenant): array {return ['short'=>'speech-'.$tenant];}
    }
}
namespace {
    require dirname(__DIR__,2).'/vendor/autoload.php';
    use app\common\service\app\aigc_llm\agent\{AgentCapabilityCatalog as Catalog,AgentComposerSettings as Settings};
    use app\common\service\app\aigc_llm\AigcLlmService as Llm;
    use app\common\service\power\MarketTextModelRuntimeService as Runtime;
    use app\common\service\app\{aigc_image\AigcImageService as Image,aigc_video\AigcVideoService as Video,aigc_music\AigcMusicService as Music};
    function check(bool $ok,string $message): void {if (!$ok) throw new RuntimeException($message);}

    [$code,$resolved]=Settings::resolveTextModel(7,true,' explicit ');
    check($code==='explicit'&&$resolved===['id'=>'7-explicit','vision'=>true]&&Runtime::$calls===[[7,'explicit',true]],
        'Explicit model was rerouted, resolved twice or lost its vision check');
    $prefs=['models'=>['text'=>$code,'image'=>'saved','video'=>'custom','voice'=>'old','music'=>'old'],'generation'=>['mode'=>'auto']];
    $auto=Catalog::withGenerationDefaults(7,$prefs);
    check($auto['models']===['text'=>$code,'image'=>'img-7','video'=>'video-7'],'Auto visual defaults diverged');
    check($auto['_audio_defaults']===['music'=>'music-7','speech'=>['short'=>'speech-7']],'Audio routing changed');
    check(Music::$calls===1&&count(Runtime::$calls)===1,'Auto defaults re-read music or text models');
    $prefs['generation']['mode']='custom';
    $custom=Catalog::withGenerationDefaults(8,$prefs);
    check($custom['models']===['text'=>$code,'image'=>'saved','video'=>'custom']&&$custom['_audio_defaults']['music']==='music-8',
        'Custom preferences overwritten or tenant catalogue reused');
    check(Image::$calls===1&&Video::$calls===1,'Custom mode enumerated visual models');
    check(Settings::textModel(7,false,'saved',true)==='tenant-choice','Tenant default lost precedence');
    Llm::$configured='';
    check(Settings::textModel(7,false,'saved',true)==='saved'&&Llm::$lists===0,'Stored choice ignored or catalogue enumerated');
    check(Settings::textModel(7)==='legacy'&&Llm::$lists===1,'First eligible legacy default lost');
    foreach (['unavailable','text-only'] as $bad) {
        Llm::$configured=$bad;
        try {Settings::resolveTextModel(7,true,'saved',true); throw new RuntimeException('Invalid default silently rerouted');}
        catch (InvalidArgumentException) {}
    }
    echo "Home Agent admission catalogue passed\n";
}
