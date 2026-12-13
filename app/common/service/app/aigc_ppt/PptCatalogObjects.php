<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

use InvalidArgumentException;

/** Structured subset of Presenton's updateElement. Never round-trip an entire model-authored scene. */
final class PptCatalogObjects
{
    public static function fields(array $slide): array
    {
        $layout=$slide['presenton_layout'] ?? [];
        $fields=[];
        $text=static fn(array $runs)=>implode('',array_column($runs,'text'));
        $cell=static fn(array $cell)=>$text($cell['runs'] ?? []);
        PptCatalogSlide::mapLayout($layout,static function(array $node,string $_,string $path) use ($layout,&$fields,$text,$cell): array {
            $type=$node['type'];
            if (!in_array($type,['chart','table','text-list','text','image','shape','vector','infographic'],true)) return $node;
            $cursor=$layout;
            foreach (explode('.',$path) as $key) {
                $cursor=$cursor[$key];
                if (!empty($cursor['decorative']) || !empty($cursor['hidden']) || !empty($cursor['locked'])) return $node;
            }
            $data=isset($node['position'],$node['size']) ? array_intersect_key($node,array_flip(['position','size'])) : [];
            if ($type==='chart') {
                $data+=['chartType'=>$node['chart_type'] ?? 'bar','categories'=>$node['categories'] ?? [],
                    'series'=>array_map(static fn($s)=>['name'=>$s['name'],'values'=>$s['values']],$node['series'] ?? []),
                    'legend'=>$node['legend'] ?? false,'colors'=>$node['colors'] ?? []];
            } elseif ($type==='table') {
                $data+=['columns'=>array_map($cell,$node['columns'] ?? []),
                    'rows'=>array_map(static fn(array $row)=>array_map($cell,$row['cells'] ?? $row),$node['rows'] ?? [])];
            } elseif ($type==='text-list') {
                $data['items']=array_map($text,$node['items'] ?? []);
            }
            if ($data) $fields[$path]=['type'=>$type,'value'=>$data];
            return $node;
        });
        return $fields;
    }

    public static function schema(array $upstream): array
    {
        $dimensions=static function(string $x,string $y,int $min): array {
            return ['type'=>['object','null'],'properties'=>[
                $x=>['type'=>'number','minimum'=>$min,'maximum'=>1280],
                $y=>['type'=>'number','minimum'=>$min,'maximum'=>720],
            ],'required'=>[$x,$y],'additionalProperties'=>false];
        };
        $props=array_intersect_key($upstream,array_flip(['chart','tableCell','items']));
        $chart=&$props['chart']['properties'];
        $chart['chartType']['enum']=['bar','horizontal_bar','line','area','stacked_bar','pie','donut'];
        $chart['colors']=['type'=>'array','minItems'=>1,'maxItems'=>14,'items'=>['type'=>'string','pattern'=>'^#[0-9a-fA-F]{6}$']];
        $chart['legend']=['type'=>'boolean'];
        $chart['categories']['maxItems']=$chart['series']['items']['properties']['values']['maxItems']=14;
        $chart['series']['maxItems']=8;
        $props['tableCell']['properties']['rowIndex']['maximum']=12;
        $props['tableCell']['properties']['columnIndex']['maximum']=8;
        $props['tableCell']['properties']['text']['maxLength']=55;
        return $props+['position'=>$dimensions('x','y',0),'size'=>$dimensions('width','height',1)];
    }

    private static function demand(bool $test): void
    {
        if (!$test) throw new InvalidArgumentException('请使用已读取的元素、原始数据或用户明确给出的修改值');
    }

    private static function chart(array &$node,array $patch,string $source,string $message): void
    {
        self::demand($patch!==[]);
        $categories=$patch['categories'] ?? $node['categories'] ?? [];
        $series=$patch['series'] ?? $node['series'] ?? [];
        $type=$patch['chartType'] ?? $node['chart_type'] ?? 'bar';
        self::demand($categories && $series && (count($series)===1 || !in_array($type,['pie','donut'],true)));
        if (isset($patch['series']) || isset($patch['categories'])) {
            $names=array_column($series,'name');
            $matrix=PptStandardEvidence::sourceSeries($names,$categories,$source);
            $verified=$matrix && array_column($matrix['series'],'values')==array_column($series,'values');
            // Without a complete source association, permit one explicit correction only.
            if (!$verified) {
                self::demand($categories===($node['categories'] ?? []) && $names===array_column($node['series'] ?? [],'name'));
                $changes=0;
                foreach ($series as $i=>$row) {
                    self::demand(count($row['values'])===count($categories));
                    foreach ($row['values'] as $j=>$number) {
                        if (isset($node['series'][$i]['values'][$j]) && $number==$node['series'][$i]['values'][$j]) continue;
                        self::demand(++$changes===1 && self::explicit((string)$number,$message));
                    }
                }
            }
            $node['categories']=$categories;
            $node['series']=array_map(static fn($s,$i)=>array_replace($node['series'][$i] ?? [],$s),$series,array_keys($series));
        }
        if (isset($patch['chartType'])) $node['chart_type']=$type;
        if (isset($patch['legend'])) $node['legend']=$patch['legend'];
        if (isset($patch['colors'])) {
            foreach ($patch['colors'] as $color) self::demand((bool)preg_match('/^#[0-9a-f]{6}$/iD',$color));
            $node['colors']=$patch['colors'];
        }
    }

    private static function explicit(string $value,string $message): bool
    {
        return $value!=='' && (bool)preg_match('/(?:改为|换成|设为|调整为|改成|替换为|更正为|更新为|\bto\b)\s*[「“"\']?'
            .preg_quote($value,'/').'(?![\d.])/iu',$message);
    }

    public static function update(array $slide,string $path,array $before,array $patch,string $source,string $message): array
    {
        self::demand((self::fields($slide)[$path] ?? null)===$before);
        $layout=$slide['presenton_layout'];
        $node=&$layout;
        foreach (explode('.',$path) as $part) $node=&$node[$part];
        $type=$node['type'];
        if (isset($patch['chart'])) {
            self::demand($type==='chart');
            self::chart($node,$patch['chart'],$source,$message);
        }
        if (isset($patch['tableCell'])) {
            self::demand($type==='table');
            $cell=$patch['tableCell'];
            $col=$cell['columnIndex'];
            $row=$cell['rowIndex'] ?? null;
            if ($cell['section']==='columns') {
                self::demand($row===null && isset($node['columns'][$col]));
                $target=&$node['columns'][$col];
            } else {
                self::demand(is_int($row) && isset($node['rows'][$row]));
                $line=&$node['rows'][$row];
                if (isset($line['cells'])) $line=&$line['cells'];
                self::demand(isset($line[$col]));
                $target=&$line[$col];
            }
            $text=$cell['text'];
            self::demand(count($target['runs'] ?? [])===1 && trim($text)!=='');
            $target['runs'][0]['text']=$text;
            $new=self::fields(['presenton_layout'=>$layout])[$path]['value'];
            self::demand(self::explicit($text,$message) || in_array([$new['columns'],...$new['rows']],PptStandardEvidence::tables($source),true));
        }
        if (isset($patch['items'])) {
            self::demand($type==='text-list' && count($patch['items'])===count($node['items'] ?? []));
            foreach ($patch['items'] as $i=>$item) {
                self::demand(count($node['items'][$i])===1);
                $slide=PptCatalogEdit::apply($slide,"$path.items.$i.0.text",$item,$node['items'][$i][0]['text'],$source."\n".$message);
                $node['items'][$i][0]['text']=$item;
            }
        }
        if (isset($patch['position']) || isset($patch['size'])) {
            self::demand(isset($node['size'],$node['position']));
            $node['size']=$patch['size'] ?? $node['size'];
            $node['position']=$patch['position'] ?? $node['position'];
            self::demand($node['position']['x']+$node['size']['width']<=1280 && $node['position']['y']+$node['size']['height']<=720);
        }
        self::demand(!isset($patch['text']) && $patch!==[]);
        // Use the same validators as a manual save, without changing any other slide metadata.
        $validated=$slide;
        PptCanvasLayout::apply($validated,json_encode($slide['presenton_layout'],JSON_THROW_ON_ERROR),
            json_encode($layout,JSON_THROW_ON_ERROR),null);
        $slide['presenton_layout']=$validated['presenton_layout'];
        return $slide;
    }
}
