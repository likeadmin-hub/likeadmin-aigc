<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

use DOMElement;
use DOMXPath;

/** Materialize a requested numeric exhibit from a single source matrix, never model literals. */
final class PptSourceExhibits
{
    public static function requested(string $instructions): bool
    {
        return (bool)preg_match('/(?:图表|柱状图|折线图|条形图|\bchart\b)/iu',$instructions)
            && (bool)preg_match('/(?:表格|原表|数据表|\btable\b)/iu',$instructions)
            && !preg_match('/(?:不(?:要|用|需|生成)|避免|禁止|without|no\s+)[^，。;\n]{0,6}(?:图表|表格|数据表|原表|chart|table)/iu',$instructions);
    }

    /** Resolve the whole matrix, including sources whose metrics run across rows. */
    private static function series(array $rows, string $source): array
    {
        if (count($rows)<2 || count($rows[0])<2) return [];
        $headers=array_slice($rows[0],1);
        $names=array_column(array_slice($rows,1),0);
        $units=static fn(array $labels)=>array_filter($labels,static fn(string $s)=>preg_match('/[(（][^()（）]+[)）]$/u',$s));
        // Never turn incompatible units into categories to bypass the shared-axis check.
        if ($units($names)) return PptStandardEvidence::sourceSeries($names,$headers,$source);
        if ($units($headers)) return PptStandardEvidence::sourceSeries($headers,$names,$source);
        $periods=static fn(array $labels)=>count(array_filter($labels,static fn(string $s)=>
            preg_match('/^(?:[上本下去今明前当一二三四五六七八九十0-9]+[年月季周期度]+|Q[1-4]|[12]\d{3}|[春夏秋冬]季)$/iu',$s)))===count($labels);
        if ($periods($headers) && !$periods($names)) return PptStandardEvidence::sourceSeries($names,$headers,$source);
        return PptStandardEvidence::sourceSeries($headers,$names,$source) ?: PptStandardEvidence::sourceSeries($names,$headers,$source);
    }

    /** Scope identical axes to the matrix selected by the approved page.
     * Order in the input remains authoritative even when the outline transposes it.
     * Never infer the sheet from a title, a subset of values or its position.
     */
    public static function pageSource(array $page, string $source): string
    {
        $tables = PptStandardEvidence::tables($source);
        if (count($tables) < 2) return $source;
        $selected = PptStandardEvidence::tables($page['summary'] ?? '');
        if (count($selected) !== 1) return '';
        $match = null;
        $transposed = array_map(null, ...$selected[0]);
        foreach ($tables as $matrix) {
            if ($matrix !== $selected[0] && $matrix !== $transposed) continue;
            if ($match !== null) return '';
            $match = $matrix;
        }
        if (!$match) return '';
        $scoped = implode("\n", array_map(static fn(array $row): string => implode("\t", $row), $match));
        return PptStandardEvidence::tables($scoped) === [$match] ? $scoped : '';
    }

    public static function pair(array $page, string $source, string $instructions): array
    {
        if (!self::requested($instructions) || in_array($page['layout'] ?? '',['cover','toc','closing'],true)) return [];
        $source = self::pageSource($page, $source);
        $rows=PptStandardEvidence::catalogTable('', $source, 7, 5);
        if (!$rows) return [];
        $tables=PptStandardEvidence::tables($page['summary'] ?? '');
        if ($tables) {
            if ($tables!==[$rows] && $tables!==[array_map(null,...$rows)]) return [];
        } elseif (!in_array($page['layout'] ?? '',['chart','table'],true)
            || PptStandardEvidence::exhibits($page,$source)['table']!==$rows) return [];
        $chart=self::series($rows,$source);
        return $chart && count($chart['series'])<=5 ? ['chart'=>$chart,'table'=>$rows] : [];
    }

    /** Prefer the model's original choice. If it loses a requested object, use a
     * compatible layout from the same template before generating any slot text. */
    public static function choose(int $choice, array $layouts, callable $load, array $pair): int
    {
        if (!$pair) return $choice;
        $best=$choice;
        $score=0;
        foreach (array_unique([$choice,...array_keys($layouts)]) as $i) {
            $layout=$load($layouts[$i]['id']);
            $slots=self::slots($layout,$pair);
            if (isset($slots['chart'],$slots['table'])) return $i;
            if (isset($slots['split']) && ($i===$choice || $slots['score']>$score)) {
                $score=$i===$choice ? INF : $slots['score'];
                $best=$i;
            }
        }
        return $best;
    }

    private static function slots(array $layout, array $pair): array
    {
        $slots=$areas=[];
        PptCatalogSlide::mapLayout($layout,static function (array $node,string $id) use (&$slots,&$areas,$pair): array {
            $type=$node['type'];
            if (!empty($node['decorative']) || !in_array($type,['chart','table'],true)) return $node;
            $w=$node['size']['width'] ?? 0;
            $h=$node['size']['height'] ?? 0;
            $split=self::partition($node,$pair['table']);
            if ($split && $w*$h>($slots['score'] ?? 0)) {
                $slots['split']=$id;
                $slots['score']=$w*$h;
            }
            if ($type==='chart' && (!in_array($node['chart_type'] ?? 'bar',['bar','line','area','horizontal_bar'],true)
                || $w<250 || $h<150)) return $node;
            if ($type==='table' && ($w<70*count($pair['table'][0]) || $h<26*count($pair['table']))) return $node;
            if ($w*$h>($areas[$type] ?? 0)) {
                $slots[$type]=$id;
                $areas[$type]=$w*$h;
            }
            return $node;
        });
        return $slots;
    }

    /** Fit two editable children inside a template's existing data frame. */
    private static function partition(array $node,array $rows): array
    {
        $w=(int)($node['size']['width'] ?? 0);
        $h=(int)($node['size']['height'] ?? 0);
        $columns=count($rows[0]);
        $lines=count($rows);
        $longest=max(array_map('mb_strwidth',array_merge(...$rows)));
        $minWidth=max(74,7*$longest+16)*$columns;
        $minHeight=$lines*30;
        if ($w>=$minWidth+286 && $h>=max(170,$minHeight)) {
            $width=max($minWidth,(int)floor($w*.44));
            return [$w-$width-16,$h,$w-$width,0,$width,$h];
        }
        if ($w>=max($minWidth,290) && $h>=$minHeight+180) {
            $height=max($minHeight,(int)floor($h*.31));
            return [$w,$h-$height-12,0,$h-$height,$w,$height];
        }
        return [];
    }

    private static function expand(array $frame,array $rows): array
    {
        [$cw,$ch,$x,$y,$tw,$th]=self::partition($frame,$rows);
        $group=array_intersect_key($frame,array_flip(['name','position','size','rotation','id','margin']));
        $chart=$frame['type']==='chart' ? $frame : ['type'=>'chart'];
        $table=$frame['type']==='table' ? $frame : ['type'=>'table'];
        unset($chart['id'],$table['id'],$chart['rotation'],$table['rotation']);
        if (!in_array($chart['chart_type'] ?? '',['line','bar','horizontal_bar','area'],true)) $chart['chart_type']='bar';
        if (($chart['x_axis'] ?? true)===false && ($chart['y_axis'] ?? true)===false) {
            // Compact charts without axes need labels when used for a whole matrix.
            $chart['x_axis']=true;
            if (!empty($chart['axis_color'])) $chart['text_color']=$chart['axis_color'];
        }
        $chart['position']=['x'=>0,'y'=>0];
        $chart['size']=['width'=>$cw,'height'=>$ch];
        $chart['name']='chart';
        $table['position']=compact('x','y');
        $table['size']=['width'=>$tw,'height'=>$th];
        $table['name']='table';
        $table['font']=['size'=>min(18,(int)floor($th/count($rows)*.48))]+($table['font'] ?? ['family'=>'Arial','color'=>'#172033']);
        $first=$table['columns'][0] ?? [];
        if ($frame['type']==='chart' || ($first['font']['opacity'] ?? 1)==0 || ($first['runs'][0]['font']['opacity'] ?? 1)==0) {
            // A template can use a transparent backing table with separate text boxes.
            // The native replacement needs visible text and its own opaque surface.
            $table['font']['color']='#172033';
            $table['font']['opacity']=1;
            $header=['fill'=>['color'=>'#E5ECF4'],'runs'=>[['text'=>'']]];
            $body=['fill'=>['color'=>'#FFFFFF'],'runs'=>[['text'=>'']]];
            $table['columns']=array_fill(0,count($rows[0]),$header);
            $table['rows']=[array_fill(0,count($rows[0]),$body)];
        }
        // A separate header stripe cannot follow a resized table. Keep the
        // original ink and give translucent header cells an opaque backing.
        foreach ($table['columns'] ?? [] as $i=>$cell) {
            $background=$cell['color'] ?? $cell['fill'] ?? null;
            if (!is_array($background) || ($background['opacity'] ?? 1)>=0.5) continue;
            $ink=$cell['runs'][0]['font']['color'] ?? $cell['font']['color'] ?? '';
            if (!preg_match('/^#?([a-f0-9]{6})$/iD',$ink,$match)) continue;
            if (min(array_map('hexdec',str_split($match[1],2)))<190) continue;
            $key=isset($cell['color']) ? 'color' : 'fill';
            $table['columns'][$i][$key]=['color'=>'#29394E','opacity'=>1];
        }
        return $group+['type'=>'group','children'=>[$chart,$table]];
    }

    /** Some templates draw a table using a data node under vector fills and
     * separate labels. Bring the native data above those masks within its own
     * absolute layer. Do not reorder flex or grid items. */
    private static function lift(array &$layout,string $path): void
    {
        $parts=explode('.',$path);
        $index=array_pop($parts);
        if (array_pop($parts)!=='elements') return;
        $parent=&$layout;
        foreach ($parts as $key) $parent=&$parent[$key];
        $items=&$parent['elements'];
        $frame=$items[$index];
        if (!isset($frame['position'])) return;
        $keep=[];
        foreach ($items as $i=>$item) {
            if ((string)$i===$index) continue;
            if (($item['type'] ?? '')==='text' && preg_match('/^table_(?:row|header)_/i',$item['name'] ?? '')
                && isset($item['position'],$item['size'])) {
                $x=$item['position']['x']-$frame['position']['x'];
                $y=$item['position']['y']-$frame['position']['y'];
                if ($x>=0 && $y>=0 && $x+$item['size']['width']<=$frame['size']['width']
                    && $y+$item['size']['height']<=$frame['size']['height']) continue;
            }
            $keep[]=$item;
        }
        $items=[...$keep,$frame];
    }

    public static function bind(array $layout,array $pair): array
    {
        if (!$pair) return $layout;
        $slots=self::slots($layout,$pair);
        if (!isset($slots['chart'],$slots['table']) && isset($slots['split'])) {
            $lift='';
            $layout=PptCatalogSlide::mapLayout($layout,static function(array $node,string $id,string $path) use ($slots,$pair,&$lift): array {
                if ($id!==$slots['split']) return $node;
                if ($node['type']==='table') $lift=$path;
                return self::expand($node,$pair['table']);
            });
            if ($lift!=='') self::lift($layout,$lift);
            $slots=self::slots($layout,$pair);
        }
        $chart=$pair['chart'];
        $last=array_key_last($chart['categories']);
        $labels=array_column($chart['series'],'name');
        $values=array_map(static fn(array $s)=>(string)$s['values'][$last],$chart['series']);
        $details=[];
        foreach ($chart['series'] as $series) {
            $details[]=$series['name'].'  '.implode('  ·  ',array_map(static fn($c,$v)=>$c.' '.$v,$chart['categories'],$series['values']));
        }
        $captions=[
            'chart_summary_text'=>implode("\n",$details),
            'insight_label'=>$chart['categories'][$last],
            'insight_value'=>implode('  /  ',$values),
            'insight_comparison_label'=>implode('  /  ',$labels),
        ];
        $palette=[];
        PptCatalogSlide::mapLayout($layout,static function (array $node) use (&$palette): array {
            if ($node['type']==='chart') array_push($palette,...($node['colors'] ?? []));
            return $node;
        });
        $colors=[];
        foreach (array_unique([...$palette,'#3674B5','#AF5720','#604491','#0C7772','#94566F','#4A8126','#9147B2']) as $color) {
            if (!is_string($color) || !preg_match('/^#?([0-9a-f]{6})$/iD',$color,$hex)) continue;
            $rgb=array_map('hexdec',str_split($hex[1],2));
            foreach ($colors as $other) {
                if (array_sum(array_map(static fn($v,$w)=>abs($v-$w),$rgb,$other))<108) continue 2;
            }
            $colors['#'.$hex[1]]=$rgb;
        }
        $palette=array_keys($colors);
        return PptCatalogSlide::mapLayout($layout,static function(array $node,string $id) use ($slots,$pair,$palette,$captions): array {
            if ($node['type']==='text' && empty($node['decorative']) && isset($captions[$node['name'] ?? ''])
                && trim(implode('',array_column($node['runs'] ?? [],'text')))==='') {
                $text=$captions[$node['name']];
                if (mb_strlen($text)<=($node['max_length'] ?? 100)) $node['runs']=[array_replace($node['runs'][0] ?? [],['text'=>$text])];
            }
            if ($id===($slots['chart'] ?? null)) {
                $node['series']=$pair['chart']['series'];
                $node['categories']=$pair['chart']['categories'];
                $node['title']=$pair['chart']['label'];
                if (count($node['series'])>1) {
                    $node['legend']=true;
                    $node['colors']=array_slice($palette,0,count($node['series']));
                }
            }
            if ($id===($slots['table'] ?? null)) $node=PptCatalogSlide::fillTable($node,$pair['table']);
            return $node;
        });
    }

    // Replace a duplicate numeric caption only when the source row, chart labels
    // and every value agree. Keep the template's geometry and editable chart.
    public static function standard(array $layout, string $source, string $instructions, array $page = []): array
    {
        if (!self::requested($instructions)) return $layout;
        $source = self::pageSource($page, $source);
        $table=PptStandardEvidence::catalogTable('', $source, 12, 9);
        if (!$table) return $layout;
        $tables=$charts=[];
        PptCatalogSlide::mapLayout($layout,static function (array $node) use (&$tables,&$charts): array {
            if ($node['type']==='table' && empty($node['decorative'])) $tables[]=$node;
            if ($node['type']==='chart' && empty($node['decorative'])) $charts[]=$node;
            return $node;
        });
        // A queued worker can return just the table. Split only an exact,
        // complete copy of the reviewed matrix, never an edited subset.
        if ($tables) {
            if ($charts || count($tables)!==1 || !self::partition($tables[0],$table)) return $layout;
            $rows=[$tables[0]['columns'] ?? []];
            foreach ($tables[0]['rows'] ?? [] as $row) $rows[]=$row['cells'] ?? $row;
            foreach ($rows as &$line) {
                $line=array_map(static fn($cell)=>is_array($cell)
                    ? implode('',array_column($cell['runs'] ?? [],'text')) : (string)$cell,$line);
            }
            unset($line);
            if ($rows!==$table) return $layout;
            return self::bind($layout,self::pair($page,$source,$instructions));
        }
        // Multiple plots can repeat the same matrix in different orientations.
        // Split the largest eligible frame only when all series are identical.
        if (count($charts)>1) {
            foreach ($charts as $other) {
                if (($other['categories'] ?? [])!==($charts[0]['categories'] ?? [])
                    || ($other['series'] ?? [])!==($charts[0]['series'] ?? [])) return $layout;
            }
            if (!self::pair($page,$source,$instructions)) return $layout;
        }
        if ($charts && array_filter($charts,static fn(array $chart): bool => (bool)self::partition($chart,$table))) {
            $chart=$charts[0];
            $series=$chart['series'] ?? [];
            $labels=array_column($series,'name');
            $categories=$chart['categories'] ?? [];
            if ($labels && $categories && count($labels)===count($series)) {
                foreach ([$table,array_map(null,...$table)] as $matrix) {
                    if (array_slice($matrix[0],1)!==$categories || array_slice(array_column($matrix,0),1)!==$labels) continue;
                    $match=PptStandardEvidence::sourceSeries($labels,$categories,$source);
                    if (!$match) continue;
                    foreach ($match['series'] as $i=>$expected) {
                        $values=$series[$i]['values'] ?? null;
                        if (!is_array($values) || !array_is_list($values) || count($values)!==count($expected['values'])) continue 2;
                        foreach ($expected['values'] as $j=>$value) {
                            if (!is_numeric($values[$j]) || (float)$values[$j] !== (float)$value) continue 3;
                        }
                    }
                    return self::bind($layout,['chart'=>$match,'table'=>$table]);
                }
            }
        }
        $visit=static function (array &$node) use (&$visit,$table,$source): void {
            foreach (['elements','components','children'] as $list) {
                if (!isset($node[$list])) continue;
                foreach ($node[$list] as &$item) $visit($item);
                unset($item);
                $charts=array_values(array_filter($node[$list],static fn($item)=>($item['type'] ?? '')==='chart'));
                if (count($charts)!==1 || in_array('table',array_column($node[$list],'type'),true)) continue;
                $chart=$charts[0];
                if (count($chart['series'] ?? [])!==1) continue;
                $series=$chart['series'][0];
                $label=$series['name'] ?? '';
                $categories=$chart['categories'] ?? [];
                $match=PptStandardEvidence::sourceSeries([$label],$categories,$source);
                if (!$match || $match['series'][0]['values']!=($series['values'] ?? [])) continue;
                $rows=$table;
                if ($categories!==array_slice($rows[0],1)) $rows=array_map(null,...$rows);
                if ($categories!==array_slice($rows[0],1)) continue;
                $index=array_search($label,array_column($rows,0),true);
                if (!$index) continue;
                foreach ($node[$list] as &$caption) {
                    if (($caption['type'] ?? '')!=='text' || !empty($caption['decorative'])) continue;
                    $text=implode('',array_column($caption['runs'] ?? [],'text'));
                    $values=array_slice($rows[$index],1);
                    if (!str_contains($text,$label) || array_filter($values,static fn($v)=>!str_contains($text,$v))) continue;
                    $width=$caption['size']['width'] ?? 0;
                    $height=$caption['size']['height'] ?? 0;
                    $weights=array_map(static fn($a,$b)=>max(4,mb_strwidth($a),mb_strwidth($b))+2,$rows[0],$rows[$index]);
                    $font=min(18,(int)floor($width*1.6/array_sum($weights)),(int)floor($height/3.6));
                    if ($font<12) continue;
                    $cells=static fn(array $data)=>array_map(static fn($v)=>['runs'=>[['text'=>$v]]],$data);
                    $caption=array_intersect_key($caption,array_flip(['position','size','rotation','name','id']))+[
                        'type'=>'table','columns'=>$cells($rows[0]),'rows'=>[$cells($rows[$index])],
                        'column_widths'=>$weights,'font'=>['family'=>'Arial','size'=>$font,'color'=>$chart['text_color'] ?? '#172033']
                    ];
                    break;
                }
                unset($caption);
            }
            if (isset($node['child'])) $visit($node['child']);
        };
        $visit($layout);
        return $layout;
    }

    // Refill empty visual containers only. Never replace prose, media, a valid
    // exhibit, or choose between multiple plausible matrices.
    public static function smart(DOMElement $root, string $source, string $instructions, int $index, array $anchors = []): bool
    {
        if (!self::requested($instructions) || $root->getAttribute('data-slide-type')!=='content') return false;
        $doc=$root->ownerDocument;
        $xpath=new DOMXPath($doc);
        $hasChart=$xpath->query('.//canvas',$root)->length;
        $hasTable=$xpath->query('.//table',$root)->length;
        if (($hasChart && $hasTable) || $hasChart>1 || $hasTable>1) return false;
        $rows=PptStandardEvidence::catalogTable('', $source, 7, 5);
        if (!$rows) return false;
        $chart=self::series($rows,$source);
        if (!$chart || count($chart['series'])>5) return false;
        $context=$root->getAttribute('data-slide-title').' '.$root->textContent;
        $labels=array_unique([...array_slice($rows[0],1),...array_column(array_slice($rows,1),0)]);
        $matched=array_filter($labels,static function(string $label) use ($context): bool {
            $label=trim((string)preg_replace('/[(（][^()（）]+[)）]$/u','',$label));
            if ($label!=='' && str_contains($context,$label)) return true;
            $metric=preg_replace('/(?:数量|总数|次数|件数|人数|笔数|册数|金额|总量|数|量)$/u','',$label);
            return mb_strlen($metric)>=2 && str_contains($context,$metric);
        });
        $bothRemoved=isset($anchors['chart'],$anchors['table']);
        if (!$bothRemoved && (count($matched)<2 || !preg_match('/图表|统计|对比|趋势|数据|chart|comparison|trend/iu',$context))) return false;
        $slots=[];
        // Use the position of the discarded object even inside a non-empty frame.
        // Only use an unambiguous visual placeholder when there is no anchor.
        foreach ($xpath->query('.//div[not(*) and not(normalize-space()) and not(@aria-hidden) and not(@data-decorative)]',$root) as $node) {
            $class=$node->getAttribute('class');
            if (preg_match('/(?:^|\s)(?:absolute|fixed|hidden|invisible|text-xs|text-2xs)(?:\s|$)/',$class)) continue;
            if (preg_match('/\b(?:flex-1|grow|h-\[|min-h-|h-full|aspect-)/',$class)) $slots['chart'][]=[$node,null];
            elseif (preg_match('/\b(?:overflow-hidden|overflow-auto|border|rounded-|shadow-)/',$class)) $slots['table'][]=[$node,null];
        }
        if (empty($slots['table']) && empty($anchors['table'])) {
            foreach ($xpath->query('.//div[not(*[not(self::p or self::span)]) and not(normalize-space()) and contains(concat(" ",@class," ")," mt-auto ")]',$root) as $node) {
                if (!preg_match('/hidden|absolute|invisible/',$node->getAttribute('class'))) $slots['table'][]=[$node,null];
            }
        }
        // Two flexible columns may use the same flex-1 utility. A framed
        // data card and a separate centered plotting area disambiguate them.
        if (!$hasTable && empty($anchors['table']) && empty($slots['table']) && count($slots['chart'] ?? [])===2) {
            $cards=$plots=[];
            foreach ($slots['chart'] as $slot) {
                $class=$slot[0]->getAttribute('class');
                if (preg_match('/\b(?:border|shadow-|rounded-)/',$class) && str_contains($class,'overflow-hidden')) $cards[]=$slot;
                elseif (preg_match('/\b(?:relative|items-center|justify-center)\b/',$class)) $plots[]=$slot;
            }
            if (count($cards)===1 && count($plots)===1) {
                $slots['chart']=$plots;
                $slots['table']=$cards;
            }
        }
        $slots=$anchors+$slots;
        foreach (['chart'=>!$hasChart,'table'=>!$hasTable] as $kind=>$needed) {
            if (!$needed) continue;
            if (count($slots[$kind] ?? [])!==1) return false;
            [$parent]=$slots[$kind][0];
            if (!$parent instanceof DOMElement || !$xpath->query('ancestor-or-self::section',$parent)->length) return false;
        }
        if (!$hasChart && !$hasTable && $slots['chart'][0][0]===$slots['table'][0][0]) return false;
        if (!$hasChart) {
            [$chartSlot,$next]=$slots['chart'][0];
            self::insertChart($root,$chartSlot,$next,$rows,$chart,$index);
        }
        if ($hasTable) return true;
        [$tableSlot,$next]=$slots['table'][0];
        $table=$doc->createElement('table');
        $table->setAttribute('class','w-full text-center text-base text-slate-800 bg-white');
        foreach ($rows as $i=>$row) {
            $tr=$doc->createElement('tr');
            foreach ($row as $value) {
                $cell=$doc->createElement($i===0?'th':'td');
                $cell->setAttribute('class',($i===0?'bg-slate-100 ':'').'px-2 py-4 border-b border-slate-200');
                $cell->appendChild($doc->createTextNode((string)$value));
                $tr->appendChild($cell);
            }
            $table->appendChild($tr);
        }
        $class=trim((string)preg_replace('/(?:^|\s)overflow-hidden(?=\s|$)/',' ',$tableSlot->getAttribute('class')));
        if (preg_match('/(?:^|\s)flex-col(?:\s|$)/',$class) && str_contains($class,'flex-1') && !str_contains($class,'justify-')) {
            $class.=' justify-center';
        }
        $tableSlot->setAttribute('class',$class);
        foreach (iterator_to_array($xpath->query('./p[not(*) and not(normalize-space())]',$tableSlot)) as $empty) {
            if ($empty!==$next) $tableSlot->removeChild($empty);
        }
        $tableSlot->insertBefore($table,$next?->parentNode===$tableSlot ? $next : null);
        // An earlier pass can leave a lone metric label in a multi-card grid with no values.
        foreach (iterator_to_array($xpath->query('./preceding-sibling::div[contains(@class,"grid-cols-") and count(*)=1]',$tableSlot)) as $grid) {
            $label=trim($grid->textContent);
            if ($label!=='' && mb_strlen($label)<18 && !str_contains($source,$label)
                && !preg_match('/\d/u',$label) && !$xpath->query('.//img|.//table|.//svg|.//canvas|.//h2|.//h3',$grid)->length
                && $xpath->query('.//p',$grid)->length===1) $grid->parentNode->removeChild($grid);
        }
        // A heading without any remaining body is an empty card after filtering.
        foreach ($xpath->query('./following-sibling::div',$tableSlot) as $card) {
            $head=$xpath->query('./h3|./h4',$card);
            if ($head->length!==1 || trim($card->textContent)!==trim($head[0]->textContent)
                || $xpath->query('.//img|.//canvas|.//table|.//svg',$card)->length) continue;
            $card->parentNode->removeChild($card);
            $tableSlot->parentNode->setAttribute('class',$tableSlot->parentNode->getAttribute('class').' justify-center');
        }
        return true;
    }

    private static function insertChart(DOMElement $root, DOMElement $chartSlot, ?\DOMNode $next, array $rows, array $chart, int $index): void
    {
        $doc=$root->ownerDocument;
        $id='chart-'.substr(hash('sha256', $index.json_encode($rows,JSON_THROW_ON_ERROR)),0,12);
        $canvas=$doc->createElement('canvas');
        $canvas->setAttribute('id',$id);
        $chartSlot->insertBefore($canvas,$next?->parentNode===$chartSlot ? $next : null);
        // Chart.js supplies its own series key. Remove an exact, duplicate
        // colour key from the chart header, never arbitrary sibling labels.
        $names=array_map(static fn($name)=>trim((string)preg_replace('/[(（][^()（）]+[)）]$/u','',$name)),array_column($chart['series'],'name'));
        if (count($names)>1) {
            $xpath=new DOMXPath($doc);
            foreach ($xpath->query('./preceding-sibling::div/div[div and not(*[not(self::div)])]',$chartSlot) as $key) {
                $items=iterator_to_array($xpath->query('./div[span[not(*) and not(normalize-space()) and contains(@class,"bg-")]]',$key));
                if (count($items)!==$key->childElementCount || $xpath->query('.//img|.//svg|.//canvas|.//table',$key)->length) continue;
                if (array_map(static fn($node)=>trim($node->textContent),$items)===$names) $key->parentNode->removeChild($key);
            }
        }
        $palette=['#059669','#2563eb','#d97706','#7c3aed','#dc2626'];
        $datasets=[];
        foreach ($chart['series'] as $i=>$series) {
            $datasets[]=['label'=>$series['name'],'data'=>$series['values'],'backgroundColor'=>$palette[$i]];
        }
        $config=['type'=>'bar','data'=>['labels'=>$chart['categories'],'datasets'=>$datasets],
            'options'=>['responsive'=>true,'maintainAspectRatio'=>false,'animation'=>false,
                'layout'=>['padding'=>['top'=>20,'bottom'=>16]],
                'scales'=>['y'=>['beginAtZero'=>true]],
                'plugins'=>['legend'=>['position'=>'bottom'],
                    // Keep values off the coloured bars and use the same outside position as PowerPoint.
                    'datalabels'=>['anchor'=>'end','align'=>'end','offset'=>2,'display'=>'auto',
                        'color'=>'#1e293b','backgroundColor'=>'#ffffff','borderRadius'=>2,'padding'=>1]]]];
        $json=json_encode($config,JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP|JSON_THROW_ON_ERROR);
        $script=$doc->createElement('script');
        $script->appendChild($doc->createTextNode('new Chart(document.getElementById("'.$id.'"),'.$json.');'));
        $root->appendChild($script);
    }
}
