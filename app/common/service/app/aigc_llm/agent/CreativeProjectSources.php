<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_llm\agent;

use app\common\service\open_platform\OpenAssets;
use InvalidArgumentException;
use think\facade\Db;

final class CreativeProjectSources
{
    public static function edit(int $tenant, int $user, array &$project, array $input): void
    {
        $sources = $project['sources'] ?? [];
        if ($input['action'] === 'remove_source') {
            $key = $input['source_id'] ?? null;
            if (!is_string($key) || !isset($sources[$key])) throw new InvalidArgumentException('来源不存在');
            unset($sources[$key]);
        } elseif ($input['action'] === 'add_file') {
            $file = $input['file_id'] ?? null;
            if (!is_string($file) || $file === '') throw new InvalidArgumentException('请选择文件');
            $asset = OpenAssets::detail($tenant, $user, $file);
            $source = ['kind'=>'file','file_id'=>$file,'title'=>$asset['name'],'created'=>time()];
            if (AgentDocumentReader::supports($asset['name'])) {
                $source['excerpt'] = mb_substr(AgentDocumentReader::read($tenant, $user, $file), 0, 4000);
            }
            $sources[$file] = $source;
        } else {
            $message = $input['message_id'] ?? null;
            if (!is_int($message) || $message < 1) throw new InvalidArgumentException('请选择回复');
            $reply = Db::name('aigc_llm_message')->where(['id'=>$message,'tenant_id'=>$tenant,'user_id'=>$user,
                'role'=>'assistant','status'=>'done','delete_time'=>0])->field('content,session_id')->find();
            if (!$reply || trim($reply['content']) === '' || CreativeProjectSessions::current($tenant, $user, (int)$reply['session_id']) !== $project['id']) {
                throw new InvalidArgumentException('回复不属于当前项目');
            }
            $sources['reply:'.$message] = ['kind'=>'reply','title'=>mb_substr(trim($reply['content']),0,60),
                'text'=>$reply['content'],'session_id'=>(int)$reply['session_id'],'created'=>time()];
        }
        $project['sources'] = $sources;
    }

    public static function visible(int $tenant, int $user, array $sources): array
    {
        $files = OpenAssets::visibleDetails($tenant, $user, array_column($sources,'file_id'));
        $rows = [];
        foreach (array_reverse($sources, true) as $key=>$source) {
            if ($source['kind'] === 'file') {
                if (!isset($files[$key])) continue;
                $source += array_intersect_key($files[$key], array_flip(['url','mime','size']));
            }
            $rows[] = ['id'=>$key] + $source;
        }
        return $rows;
    }

    public static function context(array $sources): array
    {
        $rows = [];
        $remaining = 12000;
        foreach ($sources as $source) {
            if ($remaining <= 0) break;
            $text = mb_substr($source['text'] ?? $source['excerpt'] ?? '', 0, min($remaining, 4000));
            $rows[] = ['title'=>$source['title'], 'kind'=>$source['kind'], 'excerpt'=>$text];
            $remaining -= mb_strlen($source['title']) + mb_strlen($text) + 1;
        }
        return $rows;
    }
}
