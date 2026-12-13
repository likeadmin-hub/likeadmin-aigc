<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

use InvalidArgumentException;

/** Stage structural and media operations until a complete, settled assistant turn. */
final class PptCatalogActions
{
    public ?array $batch=null;
    public ?array $image=null;
    public PptCatalogComponents $components;
    private bool $structural=false;

    public function __construct()
    {
        $this->components=new PptCatalogComponents();
    }

    public static function tools(array $request,string|array|null $selection): array
    {
        $message=$request['message'];
        $tools=[];
        if (is_string($selection)) return [];
        if (preg_match('/(?:不要|不能|不许|别|禁止|不用|无需|不必|勿|不准|do not|don.t|without)[^，。！？\n]{0,14}(?:删除|删掉|移除|去掉|增加|新增|添加|插入|替换|更换|改变|换|改|移到|移动|复制|组合|置顶|置底|add|remove|delete|replace|copy|move|group)/iu',$message)) return [];
        if ($selection===null && preg_match('/(?:新建|插入|新增|添加|增加|加).{0,6}空白(?:幻灯片|页)|(?:add|insert|new).{0,12}blank slide/iu',$message)) return ['addNewSlide'];
        $component=preg_match('/组件|区块|内容块|卡片|component|\bblock\b/iu',$message);
        if (!empty($request['image_model']) && !preg_match('/(?:新建|插入|新增|添加|增加|加).{0,3}(?:页|幻灯片)/u',$message) && PptEditScope::requestsImage($message,is_array($selection)
            && count(array_filter($selection,static fn($v)=>is_array($v) && $v['type']==='image'))===1)) return ['generateAssets'];
        if ($selection===null) {
            if (preg_match('/(?:新建|增加|新增|添加|插入|加)\s*(?:一|新)?(?:页|张幻灯片)|(?:add|insert|new)\s+(?:a\s+)?(?:new\s+)?slide\b/iu',$message)) $tools[]='addNewSlideLayout';
            if (preg_match('/(?:替换|更换|换成|改用|切换|重新排版|调整|修改|replace|change|switch).{0,14}(?:版式|布局|layout)|(?:版式|布局).{0,4}(?:改成|改为|换成|换为)/iu',$message)) $tools[]='updateSlide';
            if (preg_match('/(?:删除|移除|删掉|去掉)\s*(?:整个?|这|该|当前|第\s*[\d一二三四五六七八九十两]+)?\s*(?:张幻灯片|页)(?=$|[，。！？\s])|\b(?:remove|delete)\s+(?:this\s+|the\s+)?slide(?:\s+\d+)?[.!]?\s*$/iu',$message)) $tools[]='deleteSlide';
            if (preg_match('/(?:新增|添加|插入|加上|增加|add|insert).{0,15}(?:文本框|文字框|形状|矩形|text box|rectangle)/iu',$message)) $tools[]='addElement';
        }
        if (!$tools && $component) {
            if (preg_match('/(?:删除|移除|删掉|delete|remove).{0,12}(?:组件|区块|内容块|卡片|component|block)(?=$|[，。！？\s])/iu',$message)) return ['deleteComponent'];
            if ($selection===null && preg_match('/添加|增加|插入|新增|复用|重用|reuse|add|insert/iu',$message)) return ['addComponent','createComponent'];
        }
        if (!$tools && ($component || is_array($selection)) && preg_match('/位置|移动|移到|平移|左移|右移|上移|下移|复制|复刻|组合|编组|合并|解组|拆分|置顶|置底|最上层|顶层|最下层|底层|一层|move|position|duplicate|copy|group|front|back|forward/iu',$message)
            && ($selection===null || preg_match('/^catalog-scope:components\.\d+(?:,components\.\d+)*$/D',$request['target']))) return ['updateComponent'];
        if (!$tools && preg_match('/(?:删除|移除|去掉|删掉|remove|delete).{0,18}(?:对象|元素|组件|文本框|文字框|图表|表格|形状|element|chart|table|shape)/iu',$message)) $tools[]='deleteElement';
        return $tools;
    }

    private static function check(bool $ok): void
    {
        if (!$ok) throw new InvalidArgumentException('请先读取目标页和所选元素，每轮只允许一次明确指定的结构或配图操作');
    }

    private static function content(string $json): array
    {
        $data=json_decode($json,true,16);
        self::check(is_array($data) && !array_is_list($data));
        return $data;
    }

    public function execute(string $tool,array $args,array $project,array $options,array &$slides,array $editable,
        array &$read,array $inspected,?array $layouts,array $schemas,string|array|null $selection): array
    {
        self::check(!$this->structural && in_array($tool,self::tools($options['agent_request'],$selection),true));
        $request=$options['agent_request'];
        $page=$request['page'];
        $index=$args['index'] ?? ($tool==='addNewSlide' ? count($slides) : $page);
        if ($tool==='addNewSlide') $args['index']=$index;
        if ($tool==='addNewSlideLayout' || $tool==='addNewSlide') {
            self::check(isset($inspected[$page]) && $editable && $index<=count($slides));
        } else {
            self::check(in_array($index,$editable,true) && isset($inspected[$index]));
        }
        if (str_ends_with($tool,'Component')) {
            $this->components->apply($tool,$args,$slides,$read,$request);
        } elseif ($tool==='generateAssets') {
            $targets=[];
            foreach (PptCatalogObjects::fields($slides[$page]) as $path=>$entry) {
                if (is_array($entry) && $entry['type']==='image' && ($selection===null || isset($selection[$path]))) $targets[]=$path;
            }
            self::check(count($targets)===1 && isset($read[$page][$targets[0]]) && !empty($request['image_model']));
            $node=&$slides[$page]['presenton_layout'];
            foreach (explode('.',$targets[0]) as $key) $node=&$node[$key];
            self::check(empty($node['is_icon']));
            $id=$node['asset_slot'] ?? 'image-'.bin2hex(random_bytes(8));
            $node['asset_slot']=$id;
            unset($node['data']);
            $prompt=PptDeck::text($args['assets'][0]['prompt'],400,true);
            $figures=array_column($slides[$page]['figures'] ?? [],null,'id');
            $figures[$id]=array_replace($figures[$id] ?? ['id'=>$id,'heading'=>'','text'=>''],['brief'=>$prompt]);
            $slides[$page]['figures']=array_values($figures);
            $this->image=['page'=>$page,'figure'=>$id,'prompt'=>$prompt];
        } elseif ($tool==='deleteElement' || $tool==='addElement') {
            $layout=$slides[$index]['presenton_layout'];
            if ($tool==='deleteElement') {
                $path=$args['elementPath'];
                self::check(is_array($read[$index][$path] ?? null) && ($selection===null || isset($selection[$path]))
                    && preg_match('/\.(?:children|elements)\.\d+$|^elements\.\d+$/D',$path)===1);
                $kind=$read[$index][$path]['type'];
                $requested=match ($kind) {
                    'chart'=>'图表|chart', 'table'=>'表格|table', 'text'=>'文本框|文字框|text box',
                    'vector','shape'=>'矩形|形状|shape|rectangle', default=>'(?!)',
                };
                self::check($kind!=='image' && preg_match('/(?:'.$requested.'|对象|元素|组件|element)/iu',$request['message'])===1);
                $parts=explode('.',$path);
                $at=(int)array_pop($parts);
                $parent=&$layout;
                foreach ($parts as $key) $parent=&$parent[$key];
                self::check(isset($parent[$at]) && empty($parent[$at]['decorative']));
                array_splice($parent,$at,1);
                // Removing a sibling shifts its address, so no old read path remains valid.
                $slides[$index]['presenton_layout']=$layout;
                unset($slides[$index]['_exhibit_styles']);
            } else {
                $data=self::content($args['element']);
                self::check(!array_diff(array_keys($data),['type','x','y','width','height','text','color']));
                foreach (['x','y','width','height'] as $field) self::check(is_int($data[$field] ?? null) && $data[$field]>=0);
                self::check($data['width']>0 && $data['height']>0 && $data['x']+$data['width']<=1280 && $data['y']+$data['height']<=720);
                $color=$data['color'] ?? '#233652';
                self::check(is_string($color) && preg_match('/^#[a-f0-9]{6}$/iD',$color)===1);
                $node=['position'=>['x'=>$data['x'],'y'=>$data['y']],'size'=>['width'=>$data['width'],'height'=>$data['height']]];
                if (($data['type'] ?? '')==='text') {
                    $text=PptDeck::text($data['text'] ?? '',240,true);
                    self::check(str_contains($project['source']."\n".$request['message'],$text));
                    $node+=['type'=>'text','runs'=>[['text'=>$text,'font'=>['size'=>22,'color'=>$color]]]];
                } else {
                    self::check(($data['type'] ?? '')==='rectangle');
                    $node+=['type'=>'vector','shape'=>'polygon','closed'=>true,'fill'=>['color'=>$color],
                        'points'=>[['x'=>0,'y'=>0],['x'=>$data['width'],'y'=>0],['x'=>$data['width'],'y'=>$data['height']],['x'=>0,'y'=>$data['height']]]];
                }
                $layout['elements']??=[];
                $at=$args['insertIndex'] ?? count($layout['elements']);
                self::check($at===count($layout['elements']));
                $layout['elements'][]=$node;
                PptCanvasLayout::apply($slides[$index],json_encode($slides[$index]['presenton_layout'],JSON_THROW_ON_ERROR),
                    json_encode($layout,JSON_THROW_ON_ERROR),null);
            }
        } else {
            self::check($selection===null);
            $this->batch=self::page($tool,$args,$project,$options,$slides,$layouts,$schemas);
            $slides=$this->batch['slides'];
        }
        $read=[];
        $this->structural=true;
        return ['updated'=>true,'index'=>$index,'pageCount'=>count($slides),'imageStatus'=>$this->image?'pending':null];
    }

    /** Move the user's current data and pictures, including edits newer than the source file. */
    private static function retainObjects(array &$slide,array $previous): void
    {
        $pending=['chart'=>[], 'table'=>[], 'image'=>[]];
        $owned=array_column($previous['figures'] ?? [],null,'id');
        PptCatalogSlide::mapLayout($previous['presenton_layout'],static function (array $node) use (&$pending,$owned) {
            if (!empty($node['hidden']) || !empty($node['decorative'])) return $node;
            $type=$node['type'];
            if (($type==='chart' && !empty($node['series'])) || ($type==='table' && !empty($node['rows']))) {
                $pending[$type][]=$node;
            } elseif ($type==='image' && isset($owned[$node['asset_slot'] ?? '']['asset']) && empty($node['is_icon'])) {
                $pending[$type][]=$owned[$node['asset_slot']];
            }
            return $node;
        });
        $figures=array_column($slide['figures'],null,'id');
        $slide['presenton_layout']=PptCatalogSlide::mapLayout($slide['presenton_layout'],
            static function (array $node) use (&$pending,&$figures) {
                $type=$node['type'];
                if (empty($pending[$type]) || !empty($node['hidden']) || !empty($node['decorative'])) return $node;
                if ($type==='image') {
                    if (!empty($node['is_icon'])) return $node;
                    $image=array_shift($pending[$type]);
                    $id=$node['asset_slot'] ?? $image['id'];
                    unset($node['data']);
                    $node['asset_slot']=$id;
                    $figures[$id]=['id'=>$id]+$image;
                    return $node;
                }
                $old=array_shift($pending[$type]);
                if ($type==='chart') {
                    foreach (['categories','series','chart_type','title','legend','x_axis_title','y_axis_title'] as $key) {
                        if (isset($old[$key])) $node[$key]=$old[$key];
                    }
                    if (count($old['series'])>1) $node['legend']=true;
                } else {
                    // Keep the cells and their styles together. Discard widths for a different grid.
                    unset($node['column_widths'],$node['row_heights']);
                    $node['columns']=$old['columns'];
                    $node['rows']=$old['rows'];
                }
                return $node;
            });
        if (array_filter($pending)) throw new InvalidArgumentException('所选版式无法保留当前页的图表、表格或图片，请更换版式');
        $slide['figures']=array_values($figures);
    }

    private static function page(string $tool,array $args,array $project,array $options,array $slides,?array $layouts,array $schemas): array
    {
        $index=$args['index'];
        $slides=PptPageEdits::identify((int)$project['id'],$slides);
        $project['slides']=json_encode($slides,JSON_THROW_ON_ERROR);
        $order=array_column($slides,'slide_id');
        $ops=[];
        if ($tool!=='addNewSlideLayout' && $tool!=='addNewSlide') {
            self::check(isset($order[$index]) && ($tool!=='deleteSlide' || count($slides)>1));
            $ops[]=['op'=>'delete','slide_id'=>$order[$index]];
            array_splice($order,$index,1);
        }
        if ($tool==='addNewSlide') {
            $key='page-'.bin2hex(random_bytes(12));
            $ops[]=['op'=>'insert','layout'=>'__blank_slide__','slide_id'=>$key];
            array_splice($order,$index,0,[$key]);
        } elseif ($tool!=='deleteSlide') {
            $id=$args['layoutId'];
            self::check(isset($layouts[$id],$schemas[$id]) && isset($options['template']));
            $content=self::content($args['content']);
            self::check(!array_diff(array_keys($content),['title','summary','values']));
            $page=PptDeck::outlinePage($content);
            $evidence=$project['source']."\n".$options['agent_request']['message'];
            if ($tool==='updateSlide') {
                $evidence.="\n".$slides[$index]['title']."\n".implode("\n",PptCatalogEdit::fields($slides[$index]));
                $page['title']=$slides[$index]['title'];
                // A layout change must not let the model replace the reviewed source matrix.
                $previous=json_decode($project['outline'],true,512,JSON_THROW_ON_ERROR)[$index] ?? [];
                if (!empty($previous['summary'])) $page['summary']=$previous['summary'];
            }
            self::check(PptStandardCopy::line($page['title'],$evidence,100)===$page['title']);
            $values=$content['values'] ?? [];
            self::check(is_array($values) && !array_diff_key($values,$layouts[$id]['fields']));
            $key='page-'.bin2hex(random_bytes(12));
            $ops[]=['op'=>'insert','layout'=>$id,'slide_id'=>$key];
            array_splice($order,$index,0,[$key]);
        }
        $batch=['operations'=>$ops,'slide_order'=>$order,'revision'=>(int)$project['attempt'],'operation_id'=>'assistant-'.bin2hex(random_bytes(12))];
        $result=PptPageEdits::apply($project,$options,$batch,(int)($options['agent_request']['page_limit'] ?? count($slides)),
            static fn()=>throw new InvalidArgumentException('请从画布上传素材'),true);
        if ($tool!=='deleteSlide' && $tool!=='addNewSlide') {
            $inserted=$result['slides'][$index];
            $layout=$inserted['presenton_layout'];
            $profile=PptCatalogSlide::profile($layout);
            $page['layout']=$profile['layout'];
            $page['summary']=PptStandardCopy::line($page['summary'],$evidence,500);
            $slide=PptCatalogSlide::fill($layout,$profile,$page,['values'=>$values],$evidence,0);
            $instructions=$options['agent_request']['message'];
            if ($tool==='updateSlide') $instructions=($options['instructions'] ?? '')."\n".$instructions;
            $pair=PptSourceExhibits::pair($page,$project['source'],$instructions);
            $next=PptSourceExhibits::bind($slide['presenton_layout'],$pair);
            $next=PptCatalogNarrative::finish($next,$page,$evidence,PptSourcePassages::collect($options,$project['source']));
            $slide['presenton_layout']=PptSourceExhibits::standard($next,$project['source'],$instructions);
            $slide['figures']=$inserted['figures'] ?? [];
            if ($tool==='updateSlide') {
                $slide['notes']=$slides[$index]['notes'] ?? '';
                self::retainObjects($slide,$slides[$index]);
            }
            $page['title']=$slide['title'];
            $result['slides'][$index]=$slide+['slide_id'=>$key,'layout_id'=>$id];
            $result['rows'][$index]=$page;
        }
        return $result;
    }
}
