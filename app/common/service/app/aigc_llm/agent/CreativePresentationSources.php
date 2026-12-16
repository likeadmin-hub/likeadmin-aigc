<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_llm\agent;

use app\common\service\app\aigc_ppt\Assets;
use app\common\service\agent\AgentPilot;
use app\common\service\open_platform\{OpenAssets,OpenException};
use InvalidArgumentException;

/** Bridge one immutable, authorized set of Agent receipts into studio assets.
 * The model cannot send an asset id or a location to this adapter. */
final class CreativePresentationSources
{
    /** Files attached to this request only. Never turn prior dialogue,
     * a page-subject lookup, or a subset chosen by the model into assets. */
    public static function allowsUploads(array $run): bool
    {
        $prefs=AgentStore::json($run['preferences']);
        if (!AgentPilot::orchestrated($prefs)||isset($prefs['_pilot_limit'])||!empty($prefs['_sequence'])
            ||!empty($prefs['_guided'])||!empty($prefs['_turn'])||!empty($prefs['_ppt_options']['project_work_ids'])) return false;
        $files=AgentStore::json($run['attachments']??[]);
        $text=$run['content']??'';
        if (!$files||count($files)>8||!preg_match('/ppt|幻灯片|演示文稿|slide\s*deck/iu',$text)
            || preg_match('/(?:别|不要|无需|不用|忽略|排除|跳过|去掉|不参考|不读取|不使用|不采用|不加入|不放|不带).{0,10}(?:图|附件|文件|文档|材料|资料)|\b(?:ignore|exclude|without)\b/iu',$text)
            || (count($files)>1 && (!preg_match('/全部|全套|所有|一起|整合|合并|\ball\b/iu',$text)
                || preg_match('/[仅只]|第.{1,4}份|除了?|except/iu',$text)))) return false;
        foreach ($files as $file) {
            if (isset($file['subject_id'])||isset($file['project_reference'])||empty($file['file_id'])
                || ($file['size']??0)>AgentDocumentReader::MAX_BYTES) return false;
            if (in_array($file['mime']??'',['image/png','image/jpeg','image/webp'],true)) continue;
            if (preg_match('~^(image|audio|video)/~',$file['mime']??'')||!AgentDocumentReader::supports($file['name']??'')) return false;
        }
        return true;
    }

    public static function uploads(array $run): array
    {
        if (!self::allowsUploads($run)) throw new InvalidArgumentException('请明确选择本次演示资料。');
        CreativeProjectHistory::recheck($run);
        $sources=[];
        $selected=array_column(AgentStore::json($run['preferences'])['_project_inputs']??[],null,'file_id');
        foreach (AgentStore::json($run['attachments']) as $i=>$file) {
            $sources[]=($selected[$file['file_id']]??[])+['attachment_order'=>$i+1,
                'title'=>mb_substr($file['name'],0,100),'file_id'=>$file['file_id'],
                'kind'=>str_starts_with($file['mime'],'image/')?'image':'document'];
        }
        return $sources;
    }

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

    public static function prepare(int $t,int $u,array $works): array
    {
        return array_map(static fn($work)=>self::material($t,$u,$work),$works);
    }

    /** Only a unique, explicitly selected project mark may occupy the cover.
     * Never read placement instructions from project memory, files or the model. */
    public static function coverLogo(string $request,array $works): ?int
    {
        $marks=array_values(array_filter($works,static fn($w)=>($w['role']??'')==='logo'&&$w['kind']==='image'));
        if (count($marks)!==1 || empty($marks[0]['id'])) return null;
        if (preg_match('/(?:不要|不放|不加|不用|别用|去掉|去除|移除|取消|禁止|忽略|不需要|无需|不使用|不要再|不出现在).{0,18}(?:封面|首页|第[一1]页|商标|标志|标识|logo)|\b(?:no|never|not|omit|remove|without)\b.{0,25}(?:logo|cover)/iu',$request)) return null;
        $cover='(?:封面|首页|第\s*[一1]\s*页|\bcover\b|first slide)';
        $logo='(?:标志|商标|标识|标誌|標誌|標識|logo)';
        $place='(?:放|使用|沿用|复用|放入|加入|加上|嵌入|保留|展示|加到|印上|显示|作为|用作|放在|放到|置于|put|use|keep|place|include|show)';
        foreach (preg_split('/[。！？；\n!?;]/u',$request) as $part) {
            if (preg_match('/(?:不|勿|别|除外|除去|仅作参考|如果|假如|是否)/u',$part)) continue;
            if (preg_match("/$cover.{0,28}$place.{0,28}$logo|$logo.{0,16}$place.{0,12}$cover|$place.{0,18}$logo.{0,12}$cover/iu",$part)) {
                return (int)$marks[0]['id'];
            }
        }
        return null;
    }

    /** Run under the caller's owner lock. Never duplicate a file or a signed URL. */
    public static function bind(int $t,int $u,array &$options,array $works,array $materials=[],string $request=''): void
    {
        $ids=$options['asset_ids']??[];
        if (count($ids)+count($works)>8) throw new InvalidArgumentException('演示资料合计最多 8 份，请减少引用。');
        $cover=self::coverLogo($request,$works);
        $offset=count($options['source_assets']??[]);
        foreach ($works as $i=>$work) {
            if (!in_array($work['kind'],['image','document'],true)) throw new InvalidArgumentException('演示资料只支持图片和文档。');
            $data=$materials[$i]??self::material($t,$u,$work);
            if ($work['kind']==='image'&&($work['role']??'')==='logo'&&!empty($work['id'])) {
                $data['agent_logo']=$cover===$work['id']?'cover':'original';
                $options['logo_placements'][$offset+$i]=$data['agent_logo'];
            }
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
        if (count($ids)!==count($works)||count($ids)!==count($rows)||count($options['project_sources']??[])!==count($ids)
            || ($ids && array_slice($options['asset_ids']??[],-count($ids))!==$ids)) {
            throw new InvalidArgumentException('演示资料已变化，请重新确认。');
        }
        foreach ($works as $i=>$work) {
            $row=$rows[$ids[$i]];
            $expected=self::material($t,$u,$work);
            // Earlier immutable proposals have no placement metadata.
            if (isset($options['logo_placements'][$i]) && ($work['role']??'')==='logo') {
                $expected['agent_logo']=$options['logo_placements'][$i];
            }
            if ($row['kind']!==$work['kind'] || !self::exact($row['data'],$expected)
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
        return CreativeProjectHistory::publicInfo($work)+array_intersect_key($work,['attachment_order'=>true]);
    }

    private static function material(int $t,int $u,array $work): array
    {
        try {
            $asset=OpenAssets::detail($t,$u,$work['file_id']);
        } catch (OpenException) {
            throw new InvalidArgumentException('所选作品已不可用，请重新选择。');
        }
        $data=['agent_work_id'=>$work['id']??0,'file_id'=>$work['file_id']];
        if (isset($work['attachment_order'])) {
            $data['attachment_order']=$work['attachment_order'];
            if ($work['kind']==='document') {
                $text=AgentDocumentReader::read($t,$u,$work['file_id']);
                if (trim($text)===''||mb_strlen($text)>64000) throw new InvalidArgumentException('请提供 64000 字以内的有效演示资料。');
                return $data+['text'=>$text];
            }
        }
        if ($work['kind']==='image' && in_array($asset['mime'],['image/jpeg','image/png','image/webp'],true)
            && (int)$asset['size']<=AgentDocumentReader::MAX_BYTES) return $data;
        if ($work['kind']==='document') {
            $row=AgentStore::owner('artifact',$t,$u)->where(['id'=>$work['id'],'kind'=>'document','step_id'=>0])->find();
            $receipt=AgentStore::json($row['data']??'');
            if (($receipt['file_id']??'')===$work['file_id'] && trim($receipt['content']??'')!=='' && mb_strlen($receipt['content'])<=64000) {
                return $data+['text'=>$receipt['content']];
            }
        }
        throw new InvalidArgumentException('请选择已保存的文档或 10 MB 以内的 JPG、PNG、WebP 图片。');
    }
}
