<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

use InvalidArgumentException;

/** Presenton component tools. Only project-owned blocks may be copied, never model-authored asset references. */
final class PptCatalogComponents
{
    public array $seen = [];

    public static function definitions(): array
    {
        $index=['type'=>'integer','minimum'=>0,'maximum'=>1000];
        $id=['type'=>'string','minLength'=>1,'maxLength'=>120];
        $optional=['type'=>['string','null'],'minLength'=>1,'maxLength'=>300];
        $position=['type'=>'object','properties'=>['x'=>['type'=>'number','minimum'=>0,'maximum'=>1280],
            'y'=>['type'=>'number','minimum'=>0,'maximum'=>720]],'required'=>['x','y'],'additionalProperties'=>false];
        $edge=['type'=>['integer','null']]+$index;
        $definitions=[];
        $define=static function (string $name,string $description,array $fields,array $required) use (&$definitions): void {
            $definitions[$name]=compact('name','description')+['parameters'=>['type'=>'object','properties'=>$fields,
                'required'=>$required,'additionalProperties'=>false]];
        };
        $define('getAvailableBlocks','Find reusable components from the current deck. Read the target slide separately before edits.',[
            'query'=>$optional,'layoutId'=>$optional,'elementType'=>$optional,'blockId'=>$optional,
            'includeFullContent'=>['type'=>['boolean','null']],'maxResults'=>['type'=>['integer','null'],'minimum'=>1,'maximum'=>50],
        ],[]);
        $define('updateComponent','Modify a component identified in getSlideAtIndex. Position is the new absolute origin. Use componentIds for grouping.',[
            'index'=>$index,'componentId'=>$id,'position'=>['type'=>['object','null']]+$position,
            'componentIds'=>['type'=>['array','null'],'items'=>$id,'minItems'=>2,'maxItems'=>20],
            'action'=>['type'=>'string','enum'=>['update','group','ungroup','duplicate','bringToFront','bringForward','sendBackward','sendToBack']],
        ],['index','componentId','action']);
        $define('deleteComponent','Remove one explicitly requested component by its inspected id.',
            ['index'=>$index,'componentId'=>$id],['index','componentId']);
        foreach (['addComponent','createComponent'] as $name) {
            $define($name,'Reuse an inspected block with its actual content. Pass sourceBlockId and the component JSON string {"position":{"x":0,"y":0}} with desired origin.',[
                'index'=>$index,'component'=>['type'=>'string','minLength'=>2,'maxLength'=>512],
                'sourceBlockId'=>['type'=>'string','minLength'=>1,'maxLength'=>300],'insertIndex'=>$edge,
            ],['index','component','sourceBlockId']);
        }
        $define('addNewSlide','Add a blank slide at the specified index. Use null to append.',['index'=>$edge],['index']);
        return $definitions;
    }

    private static function check(bool $ok): void
    {
        if (!$ok) throw new InvalidArgumentException('请先读取指定组件并确认选区、图层和画布边界');
    }

    private static function allowed(array $component): bool
    {
        if (empty($component['id']) || empty($component['elements']) || !empty($component['decorative'])
            || !empty($component['hidden']) || !empty($component['locked'])) return false;
        foreach ($component['elements'] as $node) {
            if (!empty($node['locked']) || !isset($node['position']['x'],$node['position']['y'],$node['size']['width'],$node['size']['height'])) return false;
        }
        return (bool)array_filter($component['elements'],static fn($el)=>empty($el['decorative']));
    }

    private static function summary(array $component,int $page,int $index): array
    {
        $types=[];
        PptCatalogSlide::mapLayout(['components'=>[$component]], static function ($node) use (&$types) {
            $types[$node['type']]=true;
            return $node;
        });
        return ['componentId'=>$component['id'],'blockId'=>"slide-$page-block-$index",'path'=>"components.$index",
            'description'=>mb_substr($component['description'] ?? '',0,140),'position'=>$component['position'] ?? ['x'=>0,'y'=>0],
            'types'=>array_keys($types)];
    }

    public static function inspected(array $slide,int $page,array $visible): array
    {
        $components=[];
        foreach ($slide['presenton_layout']['components'] ?? [] as $index=>$component) {
            if (!self::allowed($component)) continue;
            foreach ($visible as $path=>$value) {
                if (str_starts_with($path,"components.$index.")) {
                    $components[]=self::summary($component,$page,$index);
                    break;
                }
            }
        }
        return $components;
    }

    public function blocks(array $slides,array $args): array
    {
        $blocks=[];
        foreach ($slides as $page=>$slide) {
            $layout=$slide['presenton_layout'];
            if (isset($args['layoutId']) && $args['layoutId']!==$layout['id']) continue;
            foreach ($layout['components'] ?? [] as $index=>$component) {
                if (!self::allowed($component)) continue;
                $row=self::summary($component,$page,$index)+['layoutId'=>$layout['id'],'index'=>$page];
                if (isset($args['blockId']) && $args['blockId']!==$row['blockId']) continue;
                if (isset($args['elementType']) && !in_array($args['elementType'],$row['types'],true)) continue;
                if (isset($args['query']) && mb_stripos(implode(' ',[$row['componentId'],$row['description'],$layout['id'],...$row['types']]),$args['query'])===false) continue;
                // Do not send tenant URLs, media bytes or figure receipts to the model.
                if (!empty($args['includeFullContent'])) {
                    $row['content']=array_slice(array_values(PptCatalogEdit::fields(['presenton_layout'=>['components'=>[$component]]])),0,12);
                }
                $blocks[]=$row;
                $this->seen[$row['blockId']]=[$page,$index];
                if (count($blocks)>=($args['maxResults'] ?? 8)) break 2;
            }
        }
        return compact('blocks');
    }

    private static function place(array &$component,array $position): void
    {
        self::check(isset($position['x'],$position['y']) && count($position)===2);
        foreach (['x'=>'width','y'=>'height'] as $axis=>$length) {
            self::check(is_int($position[$axis]) || is_float($position[$axis]));
            foreach ($component['elements'] as $node) {
                $from=$position[$axis]+$node['position'][$axis];
                self::check($from>=0 && $from+$node['size'][$length]<=($axis==='x'?1280:720)+0.001);
            }
        }
        $component['position']=$position;
    }

    private static function copy(array $component,array $source,array &$target): array
    {
        $owned=array_column($source['figures'] ?? [],null,'id');
        $component['id']='block-'.bin2hex(random_bytes(8));
        $layout=PptCatalogSlide::mapLayout(['components'=>[$component]],static function($node) use (&$target,$owned) {
            if ($node['type']==='image' && isset($node['asset_slot'])) {
                $id=$node['asset_slot'];
                self::check(isset($owned[$id]['asset']));
                $node['asset_slot']='image-'.bin2hex(random_bytes(8));
                $target['figures'][]=['id'=>$node['asset_slot']]+$owned[$id];
            }
            return $node;
        });
        return $layout['components'][0];
    }

    public function apply(string $name,array $args,array &$slides,array $read,array $request): void
    {
        $page=$args['index'];
        $draft=$slides[$page];
        $parts=$draft['presenton_layout']['components'] ?? [];
        $message=$request['message'];
        if (in_array($name,['addComponent','createComponent'],true)) {
            self::check(isset($this->seen[$args['sourceBlockId']]));
            [$source,$i]=$this->seen[$args['sourceBlockId']];
            $patch=json_decode($args['component'],true,5);
            self::check(is_array($patch) && array_keys($patch)===['position'] && is_array($patch['position']));
            $component=self::copy($slides[$source]['presenton_layout']['components'][$i],$slides[$source],$draft);
            self::place($component,$patch['position']);
            $at=$args['insertIndex'] ?? count($parts);
            self::check($at<=count($parts));
            array_splice($parts,$at,0,[$component]);
        } else {
            $action=$name==='deleteComponent'?'delete':$args['action'];
            $intent=match ($action) {
                'duplicate'=>'复制|复刻|duplicate|copy', 'group'=>'(?<!取消)组合|编组|合并|(?<!un)group',
                'ungroup'=>'取消组合|解组|拆分|ungroup', 'delete'=>'删除|移除|删掉|delete|remove',
                'bringToFront'=>'置顶|最上层|顶层|front', 'sendToBack'=>'置底|最下层|底层|to back',
                'bringForward'=>'上移一层|向前一层|forward', 'sendBackward'=>'下移一层|向后一层|backward',
                'update'=>'位置|移动|移到|平移|左移|右移|上移|下移|move|position',
            };
            self::check(preg_match('/(?:'.$intent.')/iu',$message)===1);
            $ids=$action==='group' ? ($args['componentIds'] ?? []) : [$args['componentId']];
            self::check(in_array($args['componentId'],$ids,true) && count(array_unique($ids))===count($ids));
            $seen=array_column(self::inspected($draft,$page,$read[$page] ?? []),'componentId');
            $scope=$request['target'] ?? 'page';
            $selected=str_starts_with($scope,'catalog-scope:') ? explode(',',substr($scope,14)) : null;
            $targets=[];
            foreach ($parts as $i=>$part) {
                if (!in_array($part['id'] ?? null,$ids,true)) continue;
                self::check(in_array($part['id'],$seen,true) && (!$selected || in_array("components.$i",$selected,true)));
                $targets[$i]=$part;
            }
            self::check(count($targets)===count($ids));
            $at=array_key_first($targets);
            $component=$parts[$at];
            if ($action==='group') {
                self::check(count($ids)>=2);
                $origin=[];
                foreach (['x','y'] as $axis) $origin[$axis]=min(array_map(static fn($c)=>$c['position'][$axis] ?? 0,$targets));
                $component=['id'=>'group-'.bin2hex(random_bytes(8)),'description'=>'组合','position'=>$origin,'elements'=>[]];
                foreach ($targets as $i=>$part) {
                    foreach ($part['elements'] as $node) {
                        foreach ($origin as $axis=>$value) $node['position'][$axis]+=($part['position'][$axis] ?? 0)-$value;
                        $component['elements'][]=$node;
                    }
                    unset($parts[$i]);
                }
                array_splice($parts,$at,0,[$component]);
            } elseif ($action==='ungroup') {
                self::check(count($component['elements'])>1);
                $split=[];
                foreach ($component['elements'] as $node) {
                    $split[]=['id'=>'block-'.bin2hex(random_bytes(8)),'position'=>$component['position'] ?? ['x'=>0,'y'=>0],
                        'description'=>$component['description'] ?? '','elements'=>[$node]];
                }
                array_splice($parts,$at,1,$split);
            } elseif ($action==='duplicate') {
                $component=self::copy($component,$draft,$draft);
                if (isset($args['position'])) self::place($component,$args['position']);
                array_splice($parts,$at+1,0,[$component]);
            } elseif ($action==='update') {
                self::check(isset($args['position']));
                self::place($parts[$at],$args['position']);
            } else {
                array_splice($parts,$at,1);
                if ($action==='delete') {
                    $discard=[];
                    PptCatalogSlide::mapLayout(['components'=>[$component]],static function($node) use (&$discard) {
                        if (isset($node['asset_slot'])) $discard[$node['asset_slot']]=true;
                        return $node;
                    });
                    PptCatalogSlide::mapLayout(['components'=>$parts]+$draft['presenton_layout'],static function($node) use (&$discard) {
                        unset($discard[$node['asset_slot'] ?? '']);
                        return $node;
                    });
                    if ($discard) $draft['figures']=array_values(array_filter($draft['figures'] ?? [],static fn($fig)=>!isset($discard[$fig['id']])));
                }
                if ($action!=='delete') {
                    $to=match ($action) {
                        'bringToFront'=>count($parts), 'sendToBack'=>0,
                        'bringForward'=>min(count($parts),$at+1), 'sendBackward'=>max(0,$at-1),
                    };
                    // Keep protected background components behind editable content.
                    $floor=0;
                    while ($floor<$at && !self::allowed($parts[$floor])) ++$floor;
                    array_splice($parts,max($floor,$to),0,[$component]);
                }
            }
        }
        self::check(count($parts)<=512 && strlen(json_encode($parts,JSON_THROW_ON_ERROR))<=800000);
        $draft['presenton_layout']['components']=array_values($parts);
        unset($draft['_exhibit_styles']);
        $slides[$page]=$draft;
    }
}
