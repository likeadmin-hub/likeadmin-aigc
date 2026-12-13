<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

use InvalidArgumentException;

/** Structural saves operate on project-local page identities. Only the server copies trusted metadata. */
final class PptPageEdits
{
    public static function identify(int $project, array $slides): array
    {
        foreach ($slides as $index => &$slide) {
            $slide['slide_id'] ??= 'page-'.substr(hash('sha256', $project.':'.$index), 0, 24);
        }
        return $slides;
    }

    public static function blank(): array
    {
        return ['id'=>'__blank_slide__', 'description'=>'Empty slide.', 'background'=>'#FFFFFF', 'components'=>[],
            'elements'=>[['type'=>'vector','shape'=>'polygon','points'=>[
                ['x'=>0,'y'=>0], ['x'=>1280,'y'=>0], ['x'=>1280,'y'=>720], ['x'=>0,'y'=>720],
            ],'closed'=>true,'fill'=>['color'=>'#FFFFFF'],'decorative'=>true]]];
    }

    private static function check(bool $ok, string $message = '页面或保存内容已变化，请重新打开后编辑'): void
    {
        if (!$ok) throw new InvalidArgumentException($message);
    }

    private static function key(mixed $id): string
    {
        self::check(is_string($id) && (bool)preg_match('/^[a-zA-Z0-9_.:-]{1,128}$/D', $id));
        return $id;
    }

    public static function apply(array $project, array $options, array $batch, int $limit, callable $lookup, bool $fromAgent = false): ?array
    {
        $opId = self::key($batch['operation_id'] ?? null);
        $ops = $batch['operations'] ?? null;
        $order = $batch['slide_order'] ?? null;
        $revision = $batch['revision'] ?? null;
        self::check(is_array($ops) && array_is_list($ops) && count($ops)<=300 && is_int($revision));
        self::check(is_array($order) && array_is_list($order) && count($order)>0 && count($order)<=PptDeck::MAX_PAGES);
        $encoded = json_encode([$revision,$ops,$order], JSON_THROW_ON_ERROR);
        self::check(strlen($encoded)<=8000000, '一次修改过大，请分批保存');
        $digest = hash('sha256', $encoded);
        if (isset($options['edit_receipts'][$opId])) {
            self::check(hash_equals($options['edit_receipts'][$opId], $digest), '保存请求编号已使用');
            return null;
        }
        self::check($revision === (int)$project['attempt'], '项目已更新，请重新打开后编辑');
        // The worker holds the pre-claim snapshot. Publication still requires the matching agent_run lock.
        $ready = $fromAgent ? $project['status']==='pending' && ($project['phase'] ?? '')==='agent' : $project['status']==='success';
        self::check($ready && $project['stage']==='render', '请等待当前任务完成');
        self::check(count($order)<=max($limit,(int)$project['page_count']), '超过当前允许的最大页数');
        $pages = self::identify((int)$project['id'],json_decode($project['slides'],true,512,JSON_THROW_ON_ERROR));
        $outlines = json_decode($project['outline'],true,512,JSON_THROW_ON_ERROR);
        $smart = isset($pages[0]['html']);
        $index = $byId = $outline = [];
        foreach ($pages as $i=>$page) {
            self::check($smart ? isset($page['html']) : isset($page['presenton_layout']) && empty($page['object_edits']));
            $id = $page['slide_id'];
            $index[$id] = $i;
            $byId[$id] = $page;
            $outline[$id] = $outlines[$i] ?? PptDeck::outlinePage($page);
        }
        $title = $project['title'];
        $owned = PptFigures::owned($pages) + ($options['html_assets'] ?? []);
        foreach ($ops as $op) {
            self::check(is_array($op));
            $type = $op['op'] ?? '';
            if ($type==='title') {
                self::check(is_string($op['value'] ?? null) && mb_strlen($op['value'])<=92);
                $title = PptDeck::text($op['value'],92,true);
                continue;
            }
            $id = self::key($op['slide_id'] ?? $op['new_id'] ?? null);
            if (in_array($type,['insert','duplicate','restore'],true)) {
                self::check(!isset($byId[$id]) && count($byId)<2*PptDeck::MAX_PAGES);
                if ($type==='duplicate') {
                    $from = self::key($op['source'] ?? null);
                    self::check(isset($byId[$from]));
                    $byId[$id] = $byId[$from];
                    $outline[$id] = $outline[$from];
                    unset($byId[$id]['asset_slots']);
                } elseif ($type==='restore') {
                    self::check(isset($options['removed_pages'][$id]), '该页面已超出可撤销范围');
                    [$byId[$id],$outline[$id]] = $options['removed_pages'][$id];
                    $owned += PptFigures::owned([$byId[$id]]);
                    unset($options['removed_pages'][$id]);
                } else {
                    self::check(!$smart);
                    $layoutId = self::key($op['layout'] ?? null);
                    $template=$options['template'] ?? [];
                    if ($layoutId==='__blank_slide__') $layout=self::blank();
                    elseif (!empty($template['native_pack'])) {
                        $layout=PptImportedTemplate::pages($template,(int)$project['tenant_id'])[$layoutId] ??
                            throw new InvalidArgumentException('模板版式不存在');
                    } else $layout=PptTemplateCatalog::layout($template['catalog_key'] ?? '',$layoutId);
                    $figures=$layout['figures'] ?? [];
                    unset($layout['figures']);
                    $byId[$id] = self::newPage($layout) + ['figures'=>$figures];
                    $outline[$id] = PptDeck::outlinePage($byId[$id]);
                }
                $byId[$id]['slide_id']=$id;
                continue;
            }
            self::check(isset($byId[$id]));
            if ($type==='delete') {
                $options['removed_pages'][$id]=[$byId[$id],$outline[$id]];
                unset($byId[$id],$outline[$id]);
                continue;
            }
            $page = $byId[$id];
            if ($type==='layout') {
                self::check(!$smart && is_array($op['value'] ?? null));
                PptCanvasLayout::apply($page,json_encode($page['presenton_layout'],JSON_THROW_ON_ERROR),
                    json_encode($op['value'],JSON_THROW_ON_ERROR),$lookup,$options['template'] ?? []);
            } elseif ($type==='notes') {
                self::check(is_string($op['value'] ?? null) && mb_strlen($op['value'])<=960, '备注最多 960 字');
                $page['notes'] = PptDeck::text($op['value'],960);
            } elseif ($type==='html') {
                self::check($smart && is_string($op['value'] ?? null));
                $parsed = PptSmartHtml::editedSlide($op['value'], $page, $options);
                $figures = array_column($page['figures'] ?? [], null, 'id');
                foreach ($parsed['figures'] ?? [] as $i=>$fig) {
                    $ref = $figures[$fig['id']] ?? [];
                    $key = $op['assets'][$fig['id']] ?? null;
                    if (is_string($key)) $ref = ['asset_key'=>$key];
                    PptFigures::attach($parsed['figures'][$i],$ref,$owned,$lookup);
                }
                $parsed['notes'] = $page['notes'] ?? '';
                $parsed['slide_id'] = $id;
                $page = $parsed;
            } else {
                throw new InvalidArgumentException('不支持的页面操作');
            }
            $byId[$id]=$page;
            $outline[$id]['title']=$page['title'];
        }
        $slides = $rows = $seen = $remap = [];
        foreach ($order as $i=>$key) {
            $id = self::key($key);
            self::check(isset($byId[$id]) && !isset($seen[$id]));
            $seen[$id]=true;
            if (isset($index[$id])) $remap[$index[$id]]=$i;
            $slides[]=$byId[$id];
            $rows[]=$outline[$id];
        }
        self::check(count($seen)===count($byId));
        foreach (['standard_failed_assets','smart_failed_assets'] as $key) {
            if (!isset($options[$key])) continue;
            $next=[];
            foreach ($options[$key] as $page=>$slots) if (isset($remap[$page])) $next[$remap[$page]]=$slots;
            $options[$key]=$next;
        }
        foreach (['standard_run','smart_run'] as $key) {
            if (empty($options[$key]['assets'])) continue;
            foreach ($options[$key]['assets'] as &$asset) {
                $asset['page']=$remap[$asset['page']] ?? -1;
                if ($asset['page']<0) $asset['skip_on_completion']=true;
            }
            unset($asset);
        }
        // Preserve replaced receipts for undo. A generated asset has no user upload ID to look up.
        if ($smart) {
            $replaced = array_diff_key($owned, PptFigures::owned($slides));
            $options['html_assets'] = array_slice($replaced, 0, 96, true);
        }
        $options['edit_receipts'][$opId]=$digest;
        $options['edit_receipts']=array_slice($options['edit_receipts'],-64,null,true);
        $options['removed_pages']=array_slice($options['removed_pages'] ?? [],-30,null,true);
        while (strlen(json_encode($options['removed_pages']))>3000000) unset($options['removed_pages'][array_key_first($options['removed_pages'])]);
        return compact('slides','rows','title','options');
    }

    public static function newPage(array $layout): array
    {
        return ['title'=>'未命名页面','layout'=>'list','subtitle'=>'','notes'=>'','rows'=>[],'chart'=>[],
            'points'=>[],'layout_id'=>$layout['id'],'presenton_layout'=>$layout];
    }
}
