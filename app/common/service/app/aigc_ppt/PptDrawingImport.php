<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_ppt;

use DOMElement;
use DOMXPath;
use InvalidArgumentException;
use ZipArchive;

/** Convert supported DrawingML objects into the same 1280 x 720 scene used by the built-in templates. */
final class PptDrawingImport
{
    private array $media = [];
    private int $mediaBytes = 0;
    private array $warnings = [];
    private const NS = [
        'a'=>'http://schemas.openxmlformats.org/drawingml/2006/main',
        'p'=>'http://schemas.openxmlformats.org/presentationml/2006/main',
        'c'=>'http://schemas.openxmlformats.org/drawingml/2006/chart',
        'r'=>'http://schemas.openxmlformats.org/officeDocument/2006/relationships',
    ];

    public function __construct(private ZipArchive $archive, private int $width, private int $height, private array $colors, private $storeImage) {}

    private function part(string $name): DOMXPath
    {
        $xml = PptInput::xmlPart($this->archive, $name);
        foreach (self::NS as $prefix=>$uri) $xml->registerNamespace($prefix, $uri);
        return $xml;
    }

    /** Follow only package-local relationships in the named archive. */
    private function links(string $part): array
    {
        $dir = dirname($part);
        $rels = $dir.'/_rels/'.basename($part).'.rels';
        if ($this->archive->locateName($rels) === false) return [];
        $out = [];
        foreach ($this->part($rels)->query('/*/*') as $r) {
            $target = $r->getAttribute('Target');
            if ($r->getAttribute('TargetMode') === 'External' || strpbrk($target, ":?#\\") !== false) continue;
            $parts = [];
            foreach (explode('/',str_starts_with($target,'/') ? $target : "$dir/$target") as $segment) {
                if ($segment === '' || $segment === '.') continue;
                if ($segment === '..') { if (!$parts) continue 2; array_pop($parts); }
                else $parts[] = $segment;
            }
            $name = implode('/',$parts);
            if (!str_starts_with($name,'ppt/') || $this->archive->locateName($name) === false) continue;
            $out[$r->getAttribute('Id')] = ['path'=>$name,'kind'=>basename($r->getAttribute('Type'))];
        }
        return $out;
    }

    private function color(DOMXPath $x, DOMElement $node, string $fill, string $fallback): string
    {
        $ink = $x->query($fill.'/*',$node)->item(0);
        if (!$ink instanceof DOMElement) return $fallback;
        $v = $ink->getAttribute('val');
        if ($ink->localName === 'schemeClr') $v = $this->colors[$v] ?? '';
        if ($ink->localName === 'sysClr') $v = $ink->getAttribute('lastClr');
        return preg_match('/^[0-9a-f]{6}$/iD',$v) ? '#'.strtoupper($v) : $fallback;
    }

    public function page(string $name, int $index, string $kind): array
    {
        $x = $this->part($name);
        $links = $this->links($name);
        $layout = null;
        foreach ($links as $link) if ($link['kind'] === 'slideLayout') { $layout = $link['path']; break; }
        $inherited = [];
        $layers = [];
        if ($layout) {
            foreach ($this->links($layout) as $m) if ($m['kind'] === 'slideMaster') { $layers[] = $m['path']; break; }
            $layers[] = $layout;
        }
        $scale = [1280/$this->width,720/$this->height,0,0];
        $elements = []; $assets = []; $background = '#FFFFFF';
        $origin = $x->query('/p:sld')->item(0);
        foreach ([...$layers,$name] as $part) {
            $own = $part === $name;
            $doc = $own ? $x : $this->part($part);
            $rels = $own ? $links : $this->links($part);
            $root = $doc->query('/*/p:cSld')->item(0);
            if (!$root) continue;
            $background = $this->color($doc,$root,'p:bg/p:bgPr/a:solidFill',$background);
            $tree = $doc->query('p:spTree',$root)->item(0);
            if (!$tree) continue;
            foreach ($doc->query('*',$tree) as $shape) {
                $ph = $doc->query('./*/p:nvPr/p:ph',$shape)->item(0);
                $idx = $ph ? $ph->getAttribute('idx') : '';
                $role = $ph ? $ph->getAttribute('type') : '';
                $fallback = $inherited['i'.$idx] ?? $inherited['t'.$role] ?? null;
                if (!$own && $ph) {
                    $geom = $doc->query('./p:spPr/a:xfrm',$shape)->item(0);
                    if ($geom) { if ($idx !== '') $inherited['i'.$idx] = $geom; if ($role !== '') $inherited['t'.$role] = $geom; }
                    continue;
                }
                if (!$own && $origin?->getAttribute('showMasterSp') === '0') continue;
                $this->shape($doc,$shape,$scale,$rels,$fallback,$elements,$assets,!$own);
            }
        }
        $counts = array_count_values(array_column($elements,'type'));
        $titleIndex = null;
        foreach ($elements as $i=>$e) {
            if ($e['type'] !== 'text' || !empty($e['decorative'])) continue;
            if ($titleIndex === null || $e['name'] === 'title') $titleIndex = $i;
            if ($e['name'] === 'title') break;
        }
        if ($titleIndex !== null) $elements[$titleIndex]['name'] = 'title';
        $id = 'imported_'.($index+1).'_'.$kind;
        $description = implode(', ',array_map(static fn($type,$count)=>"$count $type",array_keys($counts),$counts));
        return ['id'=>$id,'description'=>$description,'background'=>$background,'components'=>[
            ['id'=>'content','position'=>['x'=>0,'y'=>0],'elements'=>$elements],
        ],'figures'=>$assets];
    }

    private function shape(DOMXPath $x, DOMElement $s, array $map, array $links, ?DOMElement $fallback, array &$out, array &$assets, bool $decoration): void
    {
        $type = $s->localName;
        if (in_array($type,['nvGrpSpPr','grpSpPr','extLst'],true)) return;
        $g = $x->query('./p:spPr/a:xfrm | ./p:grpSpPr/a:xfrm | ./p:xfrm',$s)->item(0) ?? $fallback;
        if (!$g) { $this->warnings[$type] = true; return; }
        // Inherited placeholder geometry can belong to a layout or master DOMDocument.
        $v = static function (string $child, string $key, float $default = 0) use ($g): float {
            $node = $g->getElementsByTagNameNS(self::NS['a'],$child)->item(0);
            return $node && $node->hasAttribute($key) ? (float)$node->getAttribute($key) : $default;
        };
        [$sx,$sy,$dx,$dy] = $map;
        $px = $dx + $v('off','x')*$sx; $py = $dy + $v('off','y')*$sy;
        $w = $v('ext','cx')*$sx; $h = $v('ext','cy')*$sy;
        $base = ['position'=>['x'=>round($px,3),'y'=>round($py,3)],'size'=>['width'=>round($w,3),'height'=>round($h,3)],
            'rotation'=>(float)$g->getAttribute('rot')/60000,'decorative'=>$decoration];
        if ($type === 'grpSp') {
            $gx = $v('chExt','cx') ? $w/$v('chExt','cx') : $sx;
            $gy = $v('chExt','cy') ? $h/$v('chExt','cy') : $sy;
            $children = [];
            foreach ($x->query('*',$s) as $child) $this->shape($x,$child,[$gx,$gy,-$gx*$v('chOff','x'),-$gy*$v('chOff','y')],$links,null,$children,$assets,$decoration);
            // Flatten translated groups so each bound content leaf keeps its own template field.
            if (!$base['rotation']) {
                foreach ($children as $child) {
                    $child['position']['x'] += $px; $child['position']['y'] += $py;
                    foreach ($child['points'] ?? [] as $i=>$point) {
                        $child['points'][$i] = ['x'=>$point['x']+$px,'y'=>$point['y']+$py];
                    }
                    $out[] = $child;
                }
            } else $out[] = $base + ['type'=>'group','children'=>$children,'name'=>'object_group'];
            return;
        }
        if ($type === 'pic') {
            $blip = $x->query('p:blipFill/a:blip',$s)->item(0);
            $link = $links[$blip?->getAttributeNS(self::NS['r'],'embed') ?? ''] ?? [];
            if (($link['kind'] ?? '') !== 'image') { $this->warnings['linked picture'] = true; return; }
            $asset = $this->image($link['path']);
            if (!$asset) { $this->warnings['picture format'] = true; return; }
            $slot = 'import-picture-'.(count($assets)+1);
            $out[] = ['type'=>'image','asset_slot'=>$slot,'name'=>$slot,'fit'=>'fill','decorative'=>true] + $base;
            $assets[] = ['id'=>$slot,'heading'=>'','text'=>'','brief'=>'','asset'=>$asset];
            return;
        }
        if ($type === 'graphicFrame') {
            $table = $x->query('.//a:tbl',$s)->item(0);
            if ($table) {
                $rows = [];
                foreach ($x->query('a:tr',$table) as $row) {
                    $cells = [];
                    foreach ($x->query('a:tc',$row) as $cell) $cells[] = ['runs'=>$this->runs($x,$cell),
                        'color'=>['color'=>$this->color($x,$cell,'a:tcPr/a:solidFill','transparent')]];
                    $rows[] = $cells;
                }
                $widths = $heights = [];
                foreach ($x->query('a:tblGrid/a:gridCol',$table) as $col) $widths[] = round((float)$col->getAttribute('w')*$sx,3);
                foreach ($x->query('a:tr',$table) as $row) $heights[] = round((float)$row->getAttribute('h')*$sy,3);
                if ($rows) $out[] = $base + ['type'=>'table','name'=>'table_'.count($out),'columns'=>array_shift($rows),
                    'rows'=>$rows,'column_widths'=>$widths,'row_heights'=>$heights];
            } else {
                $chart = $x->query('.//c:chart',$s)->item(0);
                $link = $links[$chart?->getAttributeNS(self::NS['r'],'id') ?? ''] ?? [];
                if (($link['kind'] ?? '') === 'chart') $out[] = $base + $this->chart($link['path'],count($out));
                else $this->warnings['graphicFrame'] = true;
            }
            return;
        }
        if (!in_array($type,['sp','cxnSp'],true)) { $this->warnings[$type] = true; return; }
        $fill = $this->color($x,$s,'p:spPr/a:solidFill','transparent');
        $stroke = $this->color($x,$s,'p:spPr/a:ln/a:solidFill','transparent');
        if ($fill !== 'transparent' || $stroke !== 'transparent') {
            $shape = $x->evaluate('string(p:spPr/a:prstGeom/@prst)',$s);
            $style = ['fill'=>['color'=>$fill],'stroke'=>['color'=>$stroke,'width'=>(float)$x->evaluate('string(p:spPr/a:ln/@w)',$s)*$sx ?: 1]];
            if ($shape === 'ellipse' || $type === 'cxnSp' || $shape === 'line') {
                $out[] = ['type'=>'vector','name'=>'shape','shape'=>$shape === 'ellipse' ? 'ellipse' : 'polygon','closed'=>$shape === 'ellipse',
                    'points'=>[['x'=>$px,'y'=>$py],['x'=>$px+$w,'y'=>$py+$h]],'decorative'=>true]+$style+$base;
            } else {
                $out[] = ['type'=>'group','children'=>[],'name'=>'shape','decorative'=>true]+$style+$base;
                if ($shape !== '' && !in_array($shape,['rect','roundRect'],true)) $this->warnings[$shape] = true;
            }
        }
        $text = $x->query('p:txBody',$s)->item(0);
        if (!$text) return;
        $runs = $this->runs($x,$text);
        $role = $x->evaluate('string(./*/p:nvPr/p:ph/@type)',$s);
        if (!$runs && !$role) return;
        $font = $runs[0]['font'] ?? ['size'=>22];
        $align = $x->evaluate('string(.//a:pPr/@algn)',$text);
        $valign = $x->evaluate('string(a:bodyPr/@anchor)',$text);
        $out[] = $base + ['type'=>'text','name'=>in_array($role,['ctrTitle','title'],true) ? 'title' : 'text_'.count($out),
            'font'=>$font,'alignment'=>['horizontal'=>['ctr'=>'center','r'=>'right'][$align] ?? 'left','vertical'=>['ctr'=>'middle','b'=>'bottom'][$valign] ?? 'top'],
            'max_length'=>min(450,max(32,(int)($w*$h/max(20,$font['size']**2)*1.5))),
            'runs'=>$runs ?: [['text'=>'','font'=>$font]]];
    }

    private function runs(DOMXPath $x, DOMElement $node): array
    {
        $out = [];
        foreach ($x->query('.//a:p',$node) as $index=>$p) {
            $first = true;
            foreach ($x->query('./a:r|./a:fld|./a:br',$p) as $run) {
                $text = $run->localName === 'br' ? "\n" : $x->evaluate('string(a:t)',$run);
                if ($text === '') continue;
                $size = $x->evaluate('string(a:rPr/@sz)',$run) ?: $x->evaluate('string(a:pPr/a:defRPr/@sz)',$p);
                $family = $x->evaluate('string(a:rPr/a:latin/@typeface)',$run);
                $font = ['size'=>$size ? round((float)$size * 127 * 1280 / $this->width,2) : 22,
                    'color'=>$this->color($x,$run,'a:rPr/a:solidFill','#'.($this->colors['dk1'] ?? '111827')),
                    'bold'=>$x->evaluate('string(a:rPr/@b)',$run) === '1','italic'=>$x->evaluate('string(a:rPr/@i)',$run) === '1'];
                if ($family && preg_match('/^[\pL\pN ,._()-]{1,90}$/uD',$family)) $font['family'] = $family;
                $out[] = ['text'=>($index && $first ? "\n" : '').$text,'font'=>$font];
                $first = false;
            }
        }
        return $out;
    }

    private function chart(string $path, int $index): array
    {
        $x = $this->part($path);
        $plot = $x->query('//c:plotArea/*[c:ser]')->item(0);
        $kind = ['lineChart'=>'line','areaChart'=>'area','pieChart'=>'pie','doughnutChart'=>'donut','scatterChart'=>'scatter','radarChart'=>'radar','bubbleChart'=>'bubble'][$plot?->localName] ?? 'bar';
        if ($plot?->localName === 'barChart') {
            $horizontal = $x->evaluate('string(c:barDir/@val)',$plot) === 'bar';
            $stack = in_array($x->evaluate('string(c:grouping/@val)',$plot),['stacked','percentStacked'],true);
            $kind = $horizontal ? ($stack ? 'horizontal_stacked_bar' : 'horizontal_bar') : ($stack ? 'stacked_bar' : 'bar');
        }
        $series = $labels = $colors = [];
        foreach ($x->query('c:ser',$plot) as $s) {
            $read = static function ($query) use ($x,$s): array {
                $v = [];
                foreach ($x->query($query,$s) as $pt) {
                    $idx = (int)$pt->getAttribute('idx');
                    if ($idx >= 0 && $idx < 100) $v[$idx] = (string)$x->evaluate('string(c:v)',$pt);
                }
                return $v ? array_replace(array_fill(0,max(array_keys($v))+1,null),$v) : [];
            };
            if (!$labels) $labels = $read('c:cat//c:pt|c:xVal//c:pt');
            $vals = $read('c:val//c:pt|c:yVal//c:pt');
            $accent = $this->colors['accent'.(count($series)%6+1)] ?? '4F81BD';
            $colors[] = $this->color($x,$s,'c:spPr/a:solidFill',$this->color($x,$s,'c:spPr/a:ln/a:solidFill','#'.$accent));
            $series[] = ['name'=>$x->evaluate('string(c:tx//c:v)',$s),'values'=>array_map(static fn($v)=>is_numeric($v) ? (float)$v : null,$vals)];
        }
        return ['type'=>'chart','name'=>'chart_'.$index,'chart_type'=>$kind,'categories'=>$labels,'series'=>$series,'colors'=>$colors,
            'legend'=>(bool)$x->query('//c:legend')->length,'title'=>$x->evaluate('string(//c:chart/c:title//a:t)')];
    }

    private function image(string $path): ?array
    {
        if (array_key_exists($path,$this->media)) return $this->media[$path];
        $n = (int)($this->archive->statName($path)['size'] ?? 0);
        if ($n <= 0 || $n > 10485760 || ($this->mediaBytes += $n) > 33554432) throw new InvalidArgumentException('模板图片超过读取限制');
        $bytes = $this->archive->getFromName($path,$n);
        $info = is_string($bytes) ? @getimagesizefromstring($bytes) : null;
        $ext = [IMAGETYPE_PNG=>'png',IMAGETYPE_JPEG=>'jpg',IMAGETYPE_WEBP=>'webp'][$info[2] ?? 0] ?? null;
        if (!$ext || $info[0]*$info[1] > 20000000 || !$this->storeImage) return $this->media[$path] = null;
        return $this->media[$path] = ($this->storeImage)($bytes,$ext);
    }

    public function warnings(): array { return array_keys($this->warnings); }
}
