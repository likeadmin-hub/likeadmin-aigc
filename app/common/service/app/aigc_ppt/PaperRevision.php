<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_ppt;

/** Changes to already generated slides are reviewable even when an image job is interrupted. */
final class PaperRevision
{
    private static function color(string $note): ?string
    {
        if (preg_match('/(?:不要|不用|保持|别|別|do not|don.t)[^，,。；.!！\n]{0,5}(?:白底|黑底|背景|background)/iu',$note)) return null;
        if (preg_match('/(?:改|换|換|设|設|切换|用|采用|採用)(?:成|为|為|到)?\s*(白|黑)(?:色)?(?:底|背景)|\b(white|black) background\b/iu',$note,$m)) {
            return in_array($m[1]?:strtolower($m[2]),['白','white'],true)?'#FFFFFF':'#111111';
        }
        return preg_match('/(?:背景色?|底色|background)\s*(?:改为|改成|設為|设为|to)?\s*(#[a-f0-9]{6})\b/iu',$note,$m)?strtoupper($m[1]):null;
    }

    public static function propose(array $b,array &$c): bool
    {
        $note=$c['active_update']??'';
        $paper=self::color($note);
        if (!$paper||empty($c['generated'])) return false;
        $doc=$b['document'];
        $pages=$ops=[];
        $scope=array_column($c['skipped_slots']??[],'object_id','slide_id');
        $targets=array_keys($doc['slides']);
        if (preg_match('/第.+?[页頁]|\bslides?\s+\d/iu',$note)) {
            $targets=PptEditScope::requestedPages(Collaboration::index($doc['slides']),$note,0);
        }
        $preserveCover=preg_match('/(?:保留|不[动動改])(?:原有)?封面|封面(?:保留|不[动動改变變])|(?:keep|preserve).*cover/iu',$note);
        foreach ($doc['slides'] as $i=>&$slide) {
            $sid=$slide['slide_id'];
            if (!in_array($sid,$c['generated'],true)||!in_array($i,$targets,true)||!isset($scope[$sid])) continue;
            if ($preserveCover&&($i===0||$sid===$c['generated'][0])) continue;
            if (array_filter($slide['objects'],static fn($o)=>!empty($o['manual_fields'])||!empty($o['locked']))) {
                $c['warnings'][]='已跳过手工改动或移除的图位';
                continue;
            }
            $prior=$slide['background'];
            $changes=[];
            $record=static function($id,$field,$before,$after)use(&$changes,$sid){
                if ($before!==$after) $changes[]=['slide_id'=>$sid,'object_id'=>$id,'field'=>$field,'before'=>$before,'after'=>$after];
            };
            $record($sid,'background',$prior,$paper);
            $slide['background']=$paper;
            foreach ($slide['objects'] as $j=>&$o) {
                $id=$o['object_id'];
                if ($id===$scope[$sid]&&$o['kind']==='shape'&&($o['name']??'')==='配图') {
                    unset($slide['objects'][$j]);
                    $record($id,'placeholder','',null);
                } elseif ($o['kind']==='shape'&&strcasecmp($o['fill']??'',$prior)===0&&$o['box'][2]*$o['box'][3]>1280*720*.45) {
                    $record($id,'fill',$o['fill'],$paper);
                    $o['fill']=$paper;
                }
            }
            unset($o);
            $slide['objects']=array_values($slide['objects']);
            foreach ($slide['objects'] as $j=>&$o) {
                if (!in_array($o['kind'],['text','chart'],true)) continue;
                $bg=ArtDirection::surfaceAt($slide,$j);
                if (ArtDirection::contrast($bg,$o['color']??'#172021')>=4.5) continue;
                $ink=ArtDirection::ink($bg);
                $record($o['object_id'],'color',$o['color']??null,$ink);
                $o['color']=$ink;
            }
            unset($o);
            if ($changes) {
                $pages[]=$i+1;
                array_push($ops,...$changes);
                foreach (ArtDirection::inspect($slide) as $warning) $c['warnings'][]=$warning;
            }
        }
        unset($slide);
        if (!$ops) return false;
        $doc=Deck::check($doc,50,Assets::imageIds($b['tenant_id'],$b['user_id'],$doc),$b['document']);
        $c['proposal']=['document'=>$doc,'operations'=>$ops,'digest'=>hash('sha256',Deck::encode($doc))];
        $c['instruction']=$note;
        Collaboration::record($c,'paper_proposal',['pages'=>$pages,'count'=>count($ops)]);
        return true;
    }
}
