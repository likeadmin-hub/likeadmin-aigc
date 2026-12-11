<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

use app\common\service\power\MarketTextModelRuntimeService;
use DOMDocument;
use DOMElement;
use InvalidArgumentException;

final class PptSmartHtmlAgent
{
    public const MAX_ROUNDS = 5;

    public static function run(array $project, array $options, array $slides, int $limit): array
    {
        $request = $options['agent_request'];
        $page = $request['page'];
        $target = $request['target'];
        $explicitScope = $target !== '';
        $selection = str_starts_with($target, 'html:') ? substr($target, 5) : '';
        $selectedHtml = $selection === '' ? '' : self::selection($slides[$page]['html'], $selection);
        $userText = "Current slide index: {$page}.\n".$request['message'];
        if ($explicitScope) $userText .= "\nThe user limited the edit to this slide.";
        if ($selectedHtml !== '') $userText .= "\nThe user selected this element. Change only it:\n".$selectedHtml;
        $system = file_get_contents(__DIR__.'/presenton/smart-agent.txt');
        $tools = json_decode(file_get_contents(__DIR__.'/presenton/smart-agent-tools.json'), true, 40, JSON_THROW_ON_ERROR);
        $system .= "The application's current page limit is {$limit}. Keep at least two slides. Assets must come from this deck or generateAssets. ";
        $system .= empty($request['image_model'])
            ? 'Image generation is unavailable for this tenant.'
            : 'Image generation is available through the tenant default marketplace product. Use generateAssets only when the user asks for new visual assets. A result is an owned placeholder URL; use it as the img src in saveSlide so the app can fill the approved slot after saving.';
        $messages = [];
        foreach (array_slice($options['agent_turns'] ?? [], -4) as $turn) {
            $messages[] = ['role'=>'user', 'content'=>$turn['user']];
            $messages[] = ['role'=>'assistant', 'content'=>$turn['assistant']];
        }
        $messages[] = ['role'=>'user', 'content'=>$userText];
        $original = $slides;
        $read = [];
        $asset = null;
        $executed = [];
        $reply = '';
        $mutationRequested = false;
        for ($round = 0; $round < self::MAX_ROUNDS; $round++) {
            $result = MarketTextModelRuntimeService::generate((int)$project['tenant_id'], (int)$project['user_id'], [
                'content'=>$userText, 'system_prompt'=>$system, 'messages'=>$messages, 'tools'=>$tools, 'tool_choice'=>'auto',
                '_agent_tool_history'=>true, '_disable_model_fallback'=>true, '_disable_transient_retry'=>true, '_disable_compatibility_retry'=>true,
                'model_selection'=>$project['model'], 'source_app_code'=>PptStudio::CODE, 'app_code'=>PptStudio::CODE,
                'business_table'=>PptStudio::TABLE, 'business_id'=>(int)$project['id'], 'action_code'=>'ppt_edit_agent',
            ]);
            $calls = $result['tool_calls'] ?? [];
            if (!$calls) {
                $reply = PptDeck::text($result['content'] ?? '', 800);
                break;
            }
            $assistant = ['role'=>'assistant','content'=>(string)($result['content'] ?? ''),'tool_calls'=>$calls];
            if (!empty($result['_responses_output'])) $assistant['_responses_output'] = $result['_responses_output'];
            $messages[] = $assistant;
            foreach ($calls as $call) {
                $name = (string)($call['function']['name'] ?? '');
                $mutationRequested = $mutationRequested || in_array($name, ['saveSlide','deleteSlide'], true);
                $arguments = $call['function']['arguments'] ?? '{}';
                $args = is_array($arguments) ? $arguments : json_decode($arguments, true, 40);
                try {
                    if (!is_array($args)) throw new InvalidArgumentException('The tool requires an object.');
                    $index = $args['index'] ?? -1;
                    if (!is_int($index)) throw new InvalidArgumentException('Use a zero-based integer slide index.');
                    $value = match ($name) {
                        'getSmartPresentationContext' => self::context($project, $slides, $args),
                        'readSourceDocuments' => self::source($project, $args),
                        'searchSlide' => self::search($slides, $args),
                        'getSlideAtIndex' => self::read($slides, $index, !empty($args['includeFullContent']), $read),
                        'generateAssets' => self::asset($args, !empty($request['image_model']), $asset),
                        'saveSlide' => self::save($slides, $read, $args, $index, $explicitScope ? $page : null, $selection, $limit, $options, $asset),
                        'deleteSlide' => self::delete($slides, $read, $index, $explicitScope),
                        default => throw new InvalidArgumentException('Choose an available Smart tool.'),
                    };
                    $answer = ['ok'=>true,'tool'=>$name,'result'=>$value];
                    $executed[] = $name;
                } catch (InvalidArgumentException $error) {
                    $answer = ['ok'=>false,'tool'=>$name,'error'=>$error->getMessage()];
                }
                $messages[] = ['role'=>'tool','tool_call_id'=>(string)$call['id'], 'content'=>json_encode($answer, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)];
            }
        }
        $changed = $slides !== $original;
        $job = null;
        if ($changed && $asset) {
            foreach ($slides as $index => $slide) {
                if (in_array($asset['slot'], array_column($slide['figures'] ?? [], 'id'), true)) {
                    $job = ['page'=>$index, 'figure'=>$asset['slot'], 'prompt'=>$asset['prompt']];
                    break;
                }
            }
        }
        if (!$changed && ($mutationRequested || $reply === '')) $reply = '此轮未修改演示文稿';
        return ['changed'=>$changed, 'slides'=>$slides, 'tools'=>$executed, 'message'=>$reply ?: '修改已应用', 'image_job'=>$job];
    }

    private static function context(array $project, array $slides, array $args): array
    {
        $limit = min(50000, max(0, (int)($args['maxHtmlCharsPerSlide'] ?? 0)));
        $pages = [];
        foreach ($slides as $index=>$slide) {
            $entry = ['index'=>$index, 'title'=>$slide['title'], 'slide_type'=>$slide['slide_type']];
            if (!empty($args['includeSlideHtml'])) $entry['html'] = $limit ? mb_substr($slide['html'], 0, $limit) : $slide['html'];
            $pages[] = $entry;
        }
        return ['title'=>$project['title'], 'fonts'=>PptSmartHtml::FONTS, 'size'=>[1280,720], 'slides'=>$pages];
    }

    private static function source(array $project, array $args): array
    {
        $text = (string)$project['source'];
        $limit = min(30000, max(1000, (int)($args['maxChars'] ?? 12000)));
        $query = PptDeck::text($args['query'] ?? '', 1000);
        $position = $query !== '' ? mb_stripos($text, $query) : false;
        $offset = $position === false ? 0 : max(0, $position - 500);
        return ['found'=>$text !== '', 'name'=>$project['file_name'], 'text'=>mb_substr($text, $offset, $limit)];
    }

    private static function search(array $slides, array $args): array
    {
        $query = PptDeck::text($args['query'] ?? '', 1000);
        if ($query === '') throw new InvalidArgumentException('Enter a slide search query.');
        $limit = min(10, max(1, (int)($args['limit'] ?? 5)));
        $results = [];
        foreach ($slides as $index=>$slide) {
            $text = html_entity_decode(strip_tags(preg_replace('~<script\b.*?</script>~is', '', $slide['html'])));
            $offset = mb_stripos($text, $query);
            if ($offset === false && mb_stripos($slide['title'], $query) === false) continue;
            $results[] = ['index'=>$index,'title'=>$slide['title'],'snippet'=>mb_substr($text, max(0,(int)$offset-80), 200)];
            if (count($results) === $limit) break;
        }
        return ['query'=>$query,'count'=>count($results),'results'=>$results];
    }

    private static function read(array $slides, int $index, bool $full, array &$read): array
    {
        if (!isset($slides[$index])) return ['found'=>false,'message'=>"No slide found at index {$index}."];
        $slide = $slides[$index];
        if ($full) $read[$index] = true;
        return ['found'=>true, 'slide'=>['index'=>$index,'title'=>$slide['title'],'slide_type'=>$slide['slide_type'],
            'html'=>$full ? $slide['html'] : mb_substr($slide['html'],0,1500)]];
    }

    private static function asset(array $args, bool $allowed, ?array &$asset): array
    {
        if (!$allowed || $asset || count((array)($args['assets'] ?? [])) !== 1 || ($args['assets'][0]['kind'] ?? '') !== 'image') {
            throw new InvalidArgumentException('The marketplace can generate one image when the user selected an image product for this turn.');
        }
        $prompt = PptDeck::text($args['assets'][0]['prompt'] ?? '', 400, true);
        $slot = 'asset-'.bin2hex(random_bytes(8));
        $asset = ['slot'=>$slot, 'url'=>'ppt-asset://'.$slot, 'prompt'=>$prompt];
        return ['count'=>1,'assets'=>[['index'=>0,'kind'=>'image','url'=>$asset['url'],'prompt'=>$prompt,'status'=>'pending']]];
    }

    private static function save(array &$slides, array &$read, array $args, int $index, ?int $onlyPage, string $selection, int $limit, array $options, ?array $asset): array
    {
        $replace = $args['replaceOldSlideAtIndex'] ?? null;
        if (!is_bool($replace) || !is_string($args['html'] ?? null) || $index < 0 || $index > count($slides)) {
            throw new InvalidArgumentException('Supply the full slide HTML, index and replacement flag.');
        }
        if ($onlyPage !== null && (!$replace || $index !== $onlyPage)) throw new InvalidArgumentException('The user selected a different edit scope.');
        if ($replace && (!isset($slides[$index]) || empty($read[$index]))) throw new InvalidArgumentException('Read the current slide with includeFullContent=true before replacing it.');
        if (!$replace && count($slides) >= $limit) throw new InvalidArgumentException('The presentation has reached its maximum page count.');
        if (!$replace && $index < (int)$options['include_title'] + (int)$options['include_toc']) {
            throw new InvalidArgumentException('Insert after the existing cover and table of contents.');
        }
        $html = $args['html'];
        if ($asset) {
            $pattern = '~(<img\b[^>]*?)\ssrc\s*=\s*(["\'])'.preg_quote($asset['url'],'~').'\2~i';
            $html = preg_replace_callback($pattern, static function (array $tag) use ($asset): string {
                $before = preg_replace('~\sdata-ppt-(?:image|prompt)\s*=\s*(?:"[^"]*"|\'[^\']*\')~i','',$tag[1]);
                return $before.' data-ppt-image="'.$asset['slot'].'" data-ppt-prompt="'.htmlspecialchars($asset['prompt'], ENT_QUOTES | ENT_HTML5, 'UTF-8').'"';
            }, $html, 1);
        }
        $new = PptSmartHtml::slide($html, $index, $options);
        if ($selection !== '' && self::selection($slides[$index]['html'], $selection, true) !== self::selection($new['html'], $selection, true)) {
            throw new InvalidArgumentException('Keep all content and markup outside the selected element unchanged.');
        }
        $new['notes'] = PptDeck::text($args['speakerNote'] ?? ($slides[$index]['notes'] ?? ''), 960);
        $prior = array_column($slides[$index]['figures'] ?? [], null, 'id');
        foreach ($new['figures'] ?? [] as $key=>$figure) {
            if (!empty($prior[$figure['id']]['asset'])) {
                $new['figures'][$key] += array_intersect_key($prior[$figure['id']], array_flip(['asset','asset_key']));
            }
        }
        array_splice($slides,$index,$replace ? 1 : 0,[$new]);
        if (!$replace) $read = [];
        return ['saved'=>true,'index'=>$index,'title'=>$new['title']];
    }

    private static function delete(array &$slides, array &$read, int $index, bool $scoped): array
    {
        if ($scoped || count($slides) <= 2 || !isset($slides[$index])) throw new InvalidArgumentException('The selected scope does not permit deleting this slide.');
        if (in_array($slides[$index]['slide_type'],['title','toc','table_of_contents'],true)) throw new InvalidArgumentException('Keep the title and TOC selected for this deck.');
        array_splice($slides,$index,1);
        $read = [];
        return ['deleted'=>true,'index'=>$index];
    }

    public static function selection(string $html, string $path, bool $masked = false): string
    {
        if (!preg_match('~^\d{1,3}(?:\.\d{1,3}){0,18}$~D', $path)) throw new InvalidArgumentException('所选元素已变化，请重新选择');
        $dom = new DOMDocument();
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $root = $dom->getElementsByTagName('section')->item(0);
        if (!$root instanceof DOMElement) throw new InvalidArgumentException('所选元素已变化，请重新选择');
        $node = $root;
        foreach (explode('.', $path) as $index) {
            $children = [];
            foreach ($node->childNodes as $child) if ($child instanceof DOMElement) $children[] = $child;
            $node = $children[(int)$index] ?? null;
            if (!$node) throw new InvalidArgumentException('所选元素已变化，请重新选择');
        }
        if (!$masked) return $dom->saveHTML($node);
        $node->parentNode->replaceChild($dom->createComment('selected-element'), $node);
        return $dom->saveHTML($root);
    }
}
