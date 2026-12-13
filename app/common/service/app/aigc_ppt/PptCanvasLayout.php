<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

use InvalidArgumentException;

/** Accept the editor's JSON scene, retaining trusted template metadata and user-owned image receipts. */
final class PptCanvasLayout
{
    private const EDITOR_FLAGS = ['__presenton_manual_position','__presenton_items_ungrouped','__presenton_ungrouped'];
    private const NODES = ['text','text-list','vector','image','chart','table','infographic','container','group','flex','grid','shape','line','math'];
    private const SEQUENCES = ['components','elements','children','points','runs','items','values','columns','rows','cells','categories','series','colors','stops','segments','column_widths','row_heights','dashes'];
    private const RECORDS = ['layout','border_radius','borders','top','bottom','left','right','start_marker','end_marker','curve','child','position','size','font','fill','stroke','alignment','padding','border','shadow','margin','inset'];
    private const COPY = ['component_slot','component_id','component_instance_id','component_description','text','name','id','description','label','heading','title','caption','detail','categories','unit','formula','latex','value','family'];
    private const FLAGS = ['x_axis','y_axis','x_axis_grid','y_axis_grid','show_label','bold','italic','underline','strikethrough','closed','flip_h','flip_v','decorative','is_icon','legend','data_labels','wrap','hidden','locked','bullet','display_mode'];
    private const NUMBERS = ['min_length','min_items','min_item_length','min_children','max_children','min_columns','max_columns','min_rows','max_rows','grow','shrink','basis','tl','tr','bl','br','offset_x','offset_y','tension','marker_gap','x','y','width','height','rotation','opacity','focus_x','focus_y','crop_scale','gap','letter_spacing','line_height','radius','corner_radius','top','bottom','left','right','offset','blur','row_gap','column_gap','max_length','max_items','max_item_length','weight','values','column_widths','row_heights'];
    private const TOKENS = ['line_cap','justify_items','marker','type','shape','chart_type','direction','align_items','justify_content','horizontal','vertical','fit','icon_type','style','align','data_label_position','legend_position','dash','variant','orientation','list_type','transform','weight','decoration','asset_slot'];

    private static function require(bool $condition): void
    {
        if (!$condition) throw new InvalidArgumentException('当前版式包含无法保存的元素，请检查画布修改');
    }

    public static function apply(array &$slide, string $previous, string $text, ?callable $receipt, array $selection = []): void
    {
        $base = $slide['presenton_layout'] ?? [];
        self::require(!empty($base) && empty($slide['object_edits']) && max(strlen($previous),strlen($text)) <= 800000);
        $before = json_decode($previous,true,48);
        if (!is_array($before) || json_encode($before) !== json_encode($base)) throw new InvalidArgumentException('模板版式已变化，请重新打开后编辑');
        $next = json_decode($text,true,48);
        self::require(is_array($next) && !array_is_list($next));
        $frozen = array_flip(['components','elements','background']);
        if (array_diff_key($next,$frozen) !== array_diff_key($before,$frozen)) throw new InvalidArgumentException('画布不能修改模板资源清单');
        $known = [];
        PptCatalogSlide::mapLayout($base,static function (array $node) use (&$known): array {
            if (($node['type'] ?? '') === 'image' && is_string($node['data'] ?? null)) $known[$node['data']] = true;
            return $node;
        });
        $remaining = 18000;
        // Do not load the component library for ordinary text/geometry edits.
        if ($selection && str_contains($text, 'template_catalog')) {
            $needsAssets = false;
            PptCatalogSlide::mapLayout($next, static function (array $node) use (&$needsAssets, $known): array {
                $url = $node['data'] ?? null;
                if ($node['type']==='image' && is_string($url) && !isset($known[$url]) && str_contains($url, 'template_catalog')) $needsAssets = true;
                return $node;
            });
            if ($needsAssets) $known += PptTemplateCatalog::componentAssets($selection);
        }
        foreach (array_intersect_key($next,$frozen) as $key=>$value) self::field($key,$value,$before[$key] ?? null,$known,$remaining);
        self::require(isset($next['components']) || isset($next['elements']));
        $figures = array_column($slide['figures'] ?? [],null,'id');
        $owned = PptFigures::owned([$slide]);
        $next = PptCatalogSlide::mapLayout($next,static function (array $node) use (&$figures,$owned,$receipt): array {
            if (($node['type'] ?? '') !== 'image' || !is_string($node['data'] ?? null) || !str_starts_with($node['data'],'ppt-upload:')) return $node;
            $key = substr($node['data'],11);
            self::require((bool)preg_match('/^[a-zA-Z0-9_-]{1,100}$/D',$key) && $receipt !== null);
            $slot = $node['asset_slot'] ?? 'uploaded-'.substr(hash('sha256',$key),0,16);
            self::require(is_string($slot) && (bool)preg_match('/^[a-z][a-z0-9_-]{0,35}$/D',$slot));
            $asset = $owned[$key] ?? $receipt($key);
            $figures[$slot] = array_replace($figures[$slot] ?? ['id'=>$slot,'heading'=>'','text'=>'','brief'=>''],['asset_key'=>$key,'asset'=>$asset]);
            $node['asset_slot'] = $slot;
            unset($node['data']);
            return $node;
        });
        $slide['figures'] = array_values($figures);
        $slide['presenton_layout'] = $next;
        $titlePath = PptCatalogSlide::profile($next)['title_path'];
        $newTitle = PptCatalogEdit::fields($slide)[$titlePath] ?? '';
        if (trim($newTitle) !== '') $slide['title'] = $newTitle;
        unset($slide['_exhibit_styles']);
    }

    private static function field(string $key, mixed $value, mixed $old, array $known, int &$remaining, bool $item = false): void
    {
        try {
            self::validateField($key,$value,$old,$known,$remaining,$item);
        } catch (InvalidArgumentException $error) {
            if ($error->getPrevious()) throw $error;
            throw new InvalidArgumentException($error->getMessage().'（'.$key.'）',0,$error);
        }
    }

    private static function validateField(string $key, mixed $value, mixed $old, array $known, int &$remaining, bool $item): void
    {
        self::require(--$remaining >= 0);
        if ($value === $old) return;
        if (in_array($key,self::SEQUENCES,true) && !$item) {
            if (!is_array($value) || !array_is_list($value) || count($value)>512) throw new InvalidArgumentException('Invalid scene sequence');
            foreach ($value as $i=>$child) self::field($key,$child,is_array($old) ? ($old[$i] ?? null) : null,$known,$remaining,true);
            return;
        }
        if ($item && in_array($key,['components','elements','children','runs','points','series'],true)) {
            if (!is_array($value) || array_is_list($value)) throw new InvalidArgumentException('Expected an editor object');
            if ($key==='components') self::require(isset($value['elements']) && is_array($value['elements']));
            if (($key==='elements' || $key==='children') && !in_array($value['type'] ?? '',self::NODES,true)) throw new InvalidArgumentException('Unsupported scene node type');
            if ($key==='runs') self::require(is_string($value['text'] ?? null) || (($value['type'] ?? '')==='latex' && is_string($value['latex'] ?? null)));
        }
        if (is_array($value)) {
            $compound = in_array($key,self::RECORDS,true) || $item || in_array($key,['data','background'],true) || is_array($old);
            if (!$compound || count($value)>512) throw new InvalidArgumentException('Unexpected scene record');
            foreach ($value as $prop=>$entry) {
                if (is_int($prop)) {
                    self::require($item && in_array($key,['cells','rows','items','columns'],true));
                    self::field($key,$entry,is_array($old) ? ($old[$prop] ?? null) : null,$known,$remaining,true);
                } else {
                    if (in_array($prop,self::EDITOR_FLAGS,true)) {
                        self::require(is_bool($entry));
                        continue;
                    }
                    if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,63}$/D',$prop)) throw new InvalidArgumentException('Invalid scene property name');
                    self::field($prop,$entry,is_array($old) ? ($old[$prop] ?? null) : null,$known,$remaining);
                }
            }
            return;
        }
        self::require(!is_array($old) || ($key==='data' && is_string($value)));
        if (is_bool($value)) {self::require(is_bool($old) || in_array($key,self::FLAGS,true)); return;}
        if (is_int($value) || is_float($value)) {
            self::require(is_finite((float)$value) && (abs($value)<=100000 || $key==='values') && (is_numeric($old) || in_array($key,self::NUMBERS,true) || $key==='size'));
            return;
        }
        self::require(is_string($value) && mb_check_encoding($value,'UTF-8') && strlen($value)<=8000);
        if ($key==='data') {
            self::require(isset($known[$value]) || preg_match('/^ppt-upload:[a-zA-Z0-9_-]{1,100}$/D',$value)===1);
        } elseif (in_array($key,['clippath','clip_path','clipPath'],true)) {
            // Preset block masks use SVG path commands or simple CSS geometry, never URLs.
            self::require((bool)preg_match("~^(?:none|path\\('[MmZzLlHhVvCcSsQqTtAaEe0-9.,+\\s-]+'\\)|(?:inset|polygon|circle|ellipse)\\([0-9a-z%.,+\\s-]+\\))$~D",$value));
        } elseif (in_array($key,self::COPY,true) || ($item && in_array($key,['cells','rows','items','columns'],true))) {
            self::require(!preg_match('~[\x00-\x08\x0B\x0C\x0E-\x1F]|[<>]|(?:https?|data|javascript):\S+~iu',$value));
            if ($key==='family') self::require((bool)preg_match('/^[\pL\pN _.-]{1,100}$/uD',$value));
        } elseif (in_array($key,['color','colors','background','fill','stroke'],true) || str_ends_with($key,'_color')) {
            self::require((bool)preg_match('/^(?:#[0-9a-fA-F]{3,8}|transparent|none|[a-zA-Z]{1,20}|rgba?\([0-9., %]+\))$/D',$value));
        } else {
            self::require(in_array($key,self::TOKENS,true) && (bool)preg_match('/^[a-zA-Z0-9_-]{1,64}$/D',$value));
        }
    }
}
