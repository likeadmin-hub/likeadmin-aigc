<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_llm\agent;

use app\common\service\app\aigc_ppt\Assets;
use app\common\service\open_platform\{OpenAssets,OpenException};
use InvalidArgumentException;

/** Bridge one immutable, authorized set of Agent receipts into studio assets.
 * The model cannot send an asset id or a location to this adapter. */
final class CreativePresentationSources
{
    public static function sequence(array $run): array
    {
        $state=AgentSequenceService::state($run);
        $inputs=$state['input_ids']??[];
        $outputs=AgentSequenceService::outputs($run);
        if (array_diff($inputs,array_column($outputs,'artifact_id'))) {
            throw new InvalidArgumentException('所选的前序作品已不可用，请重新选择。');
        }
        $sources=[];
        foreach ($outputs as $output) {
            // A completion dependency on a video is not an image attachment.
            if (!in_array($output['kind'],['image','document'],true)) continue;
            $row=AgentStore::owner('artifact',(int)$run['tenant_id'],(int)$run['user_id'])
                ->where(['session_id'=>$run['session_id'],'id'=>$output['artifact_id']])->find();
            if (!$row || !($work=AgentArtifactService::projectWork($row))
                || $work['file_id']!==$output['file_id']) {
                throw new InvalidArgumentException('演示文稿所用作品已不可用。');
            }
            $sources[]=$work+['stage'=>$output['source_stage']??count($state['completed'])+1];
        }
        return $sources;
    }

    /** Run under the caller's owner lock. Never duplicate a file or a signed URL. */
    public static function bind(int $t,int $u,array &$options,array $works): void
    {
        $ids=$options['asset_ids']??[];
        if (count($ids)+count($works)>8) throw new InvalidArgumentException('演示资料合计最多 8 份，请减少引用。');
        foreach ($works as $work) {
            $data=self::material($t,$u,$work);
            $pointer=Assets::add($t,$u,$work['kind'],$work['title'],$data);
            $ids[]=$pointer['id'];
            $options['source_assets'][]=$pointer['id'];
            $options['project_sources'][]=self::publicInfo($work);
        }
        $options['asset_ids']=$ids;
    }

    /** Rebuild the exact ordered set including document contents before
     * quoting or opening a book. A deleted work cannot become a blank slide. */
    public static function verify(int $t,int $u,array $options,array $works): void
    {
        $ids=$options['source_assets']??[];
        $rows=Assets::owned($t,$u,$ids);
        if (count($ids)!==count($works)||count($ids)!==count($rows)
            || ($ids && array_slice($options['asset_ids']??[],-count($ids))!==$ids)) {
            throw new InvalidArgumentException('演示资料已变化，请重新确认。');
        }
        foreach ($works as $i=>$work) {
            $row=$rows[$ids[$i]];
            if ($row['kind']!==$work['kind'] || !self::exact($row['data'],self::material($t,$u,$work))
                || !self::exact($options['project_sources'][$i]??[],self::publicInfo($work))) {
                throw new InvalidArgumentException('演示资料已变化，请重新确认。');
            }
        }
    }

    // JSON object keys may be reordered by the database. Preserve scalar
    // types and every value, and never reorder the outer list of sources.
    private static function exact(array $left,array $right): bool
    {
        ksort($left);
        ksort($right);
        return $left===$right;
    }

    private static function publicInfo(array $work): array
    {
        return array_intersect_key($work,array_flip(['id','kind','title','create_time','stage']));
    }

    private static function material(int $t,int $u,array $work): array
    {
        try {
            $asset=OpenAssets::detail($t,$u,$work['file_id']);
        } catch (OpenException) {
            throw new InvalidArgumentException('所选作品已不可用，请重新选择。');
        }
        $data=['agent_work_id'=>$work['id'],'file_id'=>$work['file_id']];
        if ($work['kind']==='image' && in_array($asset['mime'],['image/jpeg','image/png','image/webp'],true)
            && (int)$asset['size']<=AgentDocumentReader::MAX_BYTES) return $data;
        if ($work['kind']==='document') {
            $row=AgentStore::owner('artifact',$t,$u)->where(['id'=>$work['id'],'kind'=>'document','step_id'=>0])->find();
            $receipt=AgentStore::json($row['data']??'');
            if (($receipt['file_id']??'')===$work['file_id'] && trim($receipt['content']??'')!=='') {
                return $data+['text'=>$receipt['content']];
            }
        }
        throw new InvalidArgumentException('请选择已保存的文档或 10 MB 以内的 JPG、PNG、WebP 图片。');
    }
}
