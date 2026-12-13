<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

use InvalidArgumentException;

/** Presenton component tools. Copy project-owned blocks or compose grounded text and geometry. */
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
        $define('updateComponent','Modify a component identified in getSlideAtIndex. Position is the new absolute origin. Pass size with the desired width and height to resize children together. Use componentIds for grouping.',[
            'index'=>$index,'componentId'=>$id,'position'=>['type'=>['object','null']]+$position,
            'size'=>['type'=>['object','null'],'properties'=>['width'=>['type'=>'number','minimum'=>1,'maximum'=>1280],
                'height'=>['type'=>'number','minimum'=>1,'maximum'=>720]],'required'=>['width','height'],'additionalProperties'=>false],
            'componentIds'=>['type'=>['array','null'],'items'=>$id,'minItems'=>2,'maxItems'=>20],
            'action'=>['type'=>'string','enum'=>['update','group','ungroup','duplicate','bringToFront','bringForward','sendBackward','sendToBack']],
        ],['index','componentId','action']);
        $define('deleteComponent','Remove one explicitly requested component by its inspected id.',
            ['index'=>$index,'componentId'=>$id],['index','componentId']);
        $define('addComponent','Reuse an inspected block with its actual content. Pass sourceBlockId and the component JSON string {"position":{"x":0,"y":0}} with desired origin.',[
            'index'=>$index,'component'=>['type'=>'string','minLength'=>2,'maxLength'=>512],
            'sourceBlockId'=>['type'=>'string','minLength'=>1,'maxLength'=>300],'insertIndex'=>$edge,
        ],['index','component','sourceBlockId']);
        $define('createComponent','Compose a new block using a JSON string {position:{x,y},elements:[{type,x,y,width,height,text,color}]}. Each element is text (exact source wording) or rectangle, local integer coordinates, optional hex color. To reuse a block use addComponent.',[
            'index'=>$index,'component'=>['type'=>'string','minLength'=>2,'maxLength'=>12000],'insertIndex'=>$edge,
        ],['index','component']);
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
            'size'=>self::extent($component),'types'=>array_keys($types)];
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

    public static function element(array $data,string $evidence): array
    {
        self::check(!array_diff(array_keys($data),['type','x','y','width','height','text','color']));
        foreach (['x','y','width','height'] as $field) self::check(is_int($data[$field] ?? null) && $data[$field]>=0);
        self::check($data['width']>0 && $data['height']>0 && $data['x']+$data['width']<=1280 && $data['y']+$data['height']<=720);
        $color=$data['color'] ?? '#233652';
        self::check(is_string($color) && preg_match('/^#[a-f0-9]{6}$/iD',$color)===1);
        $node=['position'=>['x'=>$data['x'],'y'=>$data['y']],'size'=>['width'=>$data['width'],'height'=>$data['height']]];
        if (($data['type'] ?? '')==='text') {
            $text=PptDeck::text($data['text'] ?? '',240,true);
            self::check(str_contains($evidence,$text));
            $node+=['type'=>'text','runs'=>[['text'=>$text,'font'=>['size'=>22,'color'=>$color]]]];
        } else {
            self::check(($data['type'] ?? '')==='rectangle');
            $node+=['type'=>'vector','shape'=>'polygon','closed'=>true,'fill'=>['color'=>$color],
                'points'=>[['x'=>0,'y'=>0],['x'=>$data['width'],'y'=>0],['x'=>$data['width'],'y'=>$data['height']],['x'=>0,'y'=>$data['height']]]];
        }
        return $node;
    }

    // Presenton memory_layer.py scales the child coordinate space, not a wrapper box.
    private static function metrics(array &$record,float $factor): void
    {
        foreach ($record as $key=>&$value) {
            if (!is_array($value) || in_array($key,['children','elements','child'],true)) continue;
            if ($key!=='font') {
                self::metrics($value,$factor);
                continue;
            }
            foreach (['size','letter_spacing','letterSpacing'] as $metric) {
                if (!is_numeric($value[$metric] ?? null)) continue;
                $v=round($value[$metric]*$factor,2);
                $value[$metric]=$metric==='size' ? min(512,max(1,$v)) : $v;
            }
        }
    }

    private static function scale(array &$node,float $x,float $y): void
    {
        self::check(empty($node['locked']));
        foreach (['x'=>['width',$x],'y'=>['height',$y]] as $axis=>[$dimension,$ratio]) {
            if (isset($node['position'][$axis])) $node['position'][$axis]*=$ratio;
            if (isset($node['size'][$dimension])) $node['size'][$dimension]=max(1,$node['size'][$dimension]*$ratio);
            if (($node['type'] ?? '')==='vector') {
                foreach ($node['points'] ?? [] as $i=>$point) {
                    if (isset($point[$axis])) $node['points'][$i][$axis]*=$ratio;
                }
            }
        }
        if (in_array($node['type'] ?? '',['text','math','text-list','table'],true)) self::metrics($node,sqrt($x*$y));
        foreach (['children','elements'] as $key) {
            foreach ($node[$key] ?? [] as $i=>$child) self::scale($node[$key][$i],$x,$y);
        }
        if (isset($node['child'])) self::scale($node['child'],$x,$y);
    }

    private static function extent(array $component): array
    {
        $bounds=['width'=>1,'height'=>1];
        foreach ($component['elements'] as $node) {
            foreach (['x'=>'width','y'=>'height'] as $axis=>$length) {
                $bounds[$length]=max($bounds[$length],$node['position'][$axis]+$node['size'][$length]);
            }
        }
        return $bounds;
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

    public function apply(string $name,array $args,array &$slides,array $read,array $request,string $sourceText=''): void
    {
        $page=$args['index'];
        $draft=$slides[$page];
        $parts=$draft['presenton_layout']['components'] ?? [];
        $message=$request['message'];
        if (in_array($name,['addComponent','createComponent'],true)) {
            $patch=json_decode($args['component'],true,5);
            self::check(is_array($patch) && is_array($patch['position'] ?? null));
            if ($name==='addComponent') {
                self::check(array_keys($patch)===['position'] && isset($this->seen[$args['sourceBlockId']]));
                [$source,$i]=$this->seen[$args['sourceBlockId']];
                $component=self::copy($slides[$source]['presenton_layout']['components'][$i],$slides[$source],$draft);
            } else {
                self::check(!preg_match('/复用|重用|reuse/iu',$message) && count($patch)===2 && is_array($patch['elements'] ?? null)
                    && array_is_list($patch['elements']) && count($patch['elements'])>0 && count($patch['elements'])<=24);
                $component=['id'=>'block-'.bin2hex(random_bytes(8)),'elements'=>[]];
                foreach ($patch['elements'] as $item) {
                    self::check(is_array($item));
                    $component['elements'][]=self::element($item,$sourceText."\n".$message);
                }
            }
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
                'update'=>'缩放|放大|缩小|调整大小|尺寸|resize|scale|位置|移动|移到|平移|左移|右移|上移|下移|move|position',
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
                self::check(isset($args['position']) || isset($args['size']));
                if (isset($args['position']) && $args['position']!=($component['position'] ?? ['x'=>0,'y'=>0])) {
                    self::check(preg_match('/位置|移动|移到|平移|左移|右移|上移|下移|move|position/iu',$message)===1);
                }
                if (isset($args['size'])) {
                    self::check(preg_match('/缩放|放大|缩小|调整大小|尺寸|resize|scale/iu',$message)===1);
                    $old=self::extent($component);
                    foreach ($parts[$at]['elements'] as &$element) {
                        self::scale($element,$args['size']['width']/$old['width'],$args['size']['height']/$old['height']);
                    }
                    unset($element);
                }
                self::place($parts[$at],$args['position'] ?? $component['position'] ?? ['x'=>0,'y'=>0]);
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
        if ($name==='createComponent') {
            $before=$draft['presenton_layout'];
            PptCanvasLayout::apply($draft,json_encode($before,JSON_THROW_ON_ERROR),
                json_encode(['components'=>array_values($parts)]+$before,JSON_THROW_ON_ERROR),null);
        } else {
            $draft['presenton_layout']['components']=array_values($parts);
        }
        unset($draft['_exhibit_styles']);
        $slides[$page]=$draft;
    }
}
