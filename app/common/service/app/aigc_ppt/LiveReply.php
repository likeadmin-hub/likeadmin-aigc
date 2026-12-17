<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_ppt;

use think\facade\Cache;

/** A transient read-only preview. The durable answer always comes from the settled worker step. */
final class LiveReply
{
    private static function key(array $run): string
    {
        return implode('_',['ppt_reply_v1',$run['tenant_id'],$run['user_id'],$run['project_id'],$run['id'],$run['step']]);
    }

    public static function read(array $book,array $main): ?array
    {
        $id=$book['brief']['aside']['id']??0;
        if (!$id||!$main) return null;
        $side=$book;$side['active_run']=$id;
        $run=Projects::run($side);
        if (empty($run['policy']['aside'])||!in_array($run['state'],Projects::ACTIVE,true)) return null;
        $context=$run['context'];
        $state=isset($context['reconcile'])?'confirming':(empty($context['working'])?'queued':'reading');
        $preview='';
        if ($state==='reading') {
            try { $preview=(string)Cache::get(self::key($run),''); } catch (\Throwable) {}
            if ($preview!=='') $state='writing';
        }
        return ['phase'=>$state,'preview'=>$preview,'revision'=>(int)$run['base_revision'],
            'seconds'=>max(0,time()-(int)$run['create_time'])];
    }

    public static function listener(array $run): callable
    {
        $buffer='';$last=0;$published='';
        return static function(string $event,array $payload)use($run,&$buffer,&$last,&$published): void {
            if ($event!=='delta'||strlen($buffer)>=16000||!is_string($payload['delta']??null)) return;
            $buffer.=$payload['delta'];
            $now=microtime(true);
            if ($now-$last<.22&&!str_contains($payload['delta'],'}')) return;
            try {
                $text=self::preview($buffer);
                if ($text===$published||($text!==''&&mb_strlen($text)<6)) return;
                Cache::set(self::key($run),$text,25);
                $last=$now;$published=$text;
            } catch (\Throwable) {
                // Cache failures cannot cancel a generation or resubmit the provider request.
            }
        };
    }

    public static function preview(string $raw): string
    {
        // Only the answer's first public field may stream. Never display reasoning, tools or arbitrary JSON.
        if (!preg_match('/^\s*\{\s*"tool"\s*:\s*"answer"\s*,\s*"(message|sentences)"\s*:\s*/D',$raw,$m)) return '';
        $body=substr($raw,strlen($m[0]));
        $list=$m[1]==='sentences';
        if ($list) {
            if (!str_starts_with($body,'[')) return '';
            $body=ltrim(substr($body,1));
        }
        $lines=[];
        while (str_starts_with($body,'"')&&count($lines)<5) {
            $i=1;$n=strlen($body);
            for (;$i<$n&&$body[$i]!=='"';++$i) if ($body[$i]==='\\') ++$i;
            $line=json_decode(substr($body,0,min($i,$n)).'"',true);
            if (!is_string($line)) break;
            $lines[]=$line;
            if (!$list||$i>=$n) break;
            $body=ltrim(substr($body,$i+1));
            if (!str_starts_with($body,',')) break;
            $body=ltrim(substr($body,1));
        }
        $text=implode("\n",$lines);
        if (preg_match('/[{}<>]|(?:system_prompt|function_call|tool_calls|object_id|chain_of_thought)/iu',$text)) return '';
        return Collaboration::safeAnswer($text);
    }
}
