<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_ppt;

use app\common\service\storage\{Driver, ManagedStorageReader, StorageConfigService};
use InvalidArgumentException;
use RuntimeException;
use think\facade\Db;

/** Only server-created template packs can reach the generator. Projects retain the selected version. */
final class PptImportedTemplate
{
    public static function upload(int $tenant, int $user, $file): array
    {
        $template = PptInput::template($file, static fn($bytes,$ext)=>self::store($tenant,$user,$bytes,$ext));
        $pages = array_values(array_filter($template['native_pages'], static fn($page)=>PptCatalogSlide::profile($page)['fields'] !== []));
        if (!$pages) throw new InvalidArgumentException('此模板没有可替换的文字、图表或表格');
        if (count($pages) < count($template['native_pages'])) $template['import_warnings'][] = '已略过没有可替换内容的页面';
        unset($template['native_pages']);
        if ($pages) {
            $json = json_encode($pages,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
            if (strlen($json) > 12*1024*1024) throw new InvalidArgumentException('模板对象过多，请拆分后上传');
            $template['native_pack'] = self::store($tenant,$user,$json,'json');
            $template['native_count'] = count($pages);
        }
        return self::summary(PptWorkflow::remember($tenant,$user,$template));
    }

    private static function store(int $tenant, int $user, string $bytes, string $ext): array
    {
        $directory = sys_get_temp_dir().'/ppt-template-'.bin2hex(random_bytes(12));
        if (!mkdir($directory, 0700)) throw new RuntimeException('模板暂存失败');
        $tmp = $directory.'/content.'.$ext;
        try {
            if (file_put_contents($tmp,$bytes) !== strlen($bytes)) throw new RuntimeException('模板暂存失败');
            $sha = hash('sha256',$bytes);
            $config = StorageConfigService::getEffectiveConfig($tenant);
            $driver = new Driver($config);
            $name = "$sha.$ext";
            $dir = "uploads/aigc_ppt/templates/$tenant/$user";
            $driver->setUploadFileByReal($tmp,$name);
            if (!$driver->uploadManaged($dir,$sha,strlen($bytes))) throw new RuntimeException('模板素材保存失败');
            return ['uri'=>$dir.'/'.$driver->getFileName(),'storage_scope'=>$config['scope'] ?? 'tenant','storage_engine'=>$config['default'] ?? 'local',
                'storage_domain'=>StorageConfigService::getEffectiveDomain($tenant),'checksum'=>$sha];
        } finally { if (is_file($tmp)) unlink($tmp); rmdir($directory); }
    }

    public static function summary(array $template): array
    {
        unset($template['native_pack'], $template['layout_metadata']);
        return $template;
    }

    public static function selection(int $tenant, int $user, mixed $input, array $current = []): array
    {
        if (!is_array($input) || empty($input['id'])) return PptWorkflow::template($input);
        $id = (int)$input['id'];
        if ($id === ($current['id'] ?? 0)) return $current;
        $json = Db::name('aigc_ppt_template')->where(['id'=>$id,'tenant_id'=>$tenant,'user_id'=>$user])->value('definition');
        if (!$json) throw new InvalidArgumentException('未找到自定义模板');
        return json_decode($json,true,512,JSON_THROW_ON_ERROR)+['id'=>$id];
    }

    /** Keep the verified pack immutable. The client can only change the labels of existing layouts. */
    public static function saveVersion(int $tenant, int $user, array $input): array
    {
        $id = filter_var($input['source_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$id || $id < 1) throw new InvalidArgumentException('请选择个人模板');
        $template = self::selection($tenant,$user,['id'=>$id]);
        if (empty($template['native_pack'])) throw new InvalidArgumentException('此模板没有可编辑的版式');
        $pages = self::pages($template,$tenant);
        $metadata = self::layoutMetadata($pages, $input['layouts'] ?? null);
        $name = PptDeck::text($input['name'] ?? null,80,true);
        unset($template['id']);
        $template['name'] = $name;
        $template['source_id'] = $id;
        $template['layout_metadata'] = $metadata;
        return self::summary(PptWorkflow::remember($tenant,$user,$template));
    }

    public static function layoutMetadata(array $pages, mixed $rows): array
    {
        if (!is_array($rows) || !array_is_list($rows) || !$pages || count($rows) !== count($pages)) {
            throw new InvalidArgumentException('版式数量已变化，请重新打开模板');
        }
        $result = [];
        $original = array_keys($pages);
        foreach ($rows as $i=>$row) {
            if (!is_array($row) || ($row['original_id'] ?? null) !== $original[$i]) {
                throw new InvalidArgumentException('版式与原模板不一致，请重新打开模板');
            }
            $id = is_string($row['id'] ?? null) ? trim($row['id']) : '';
            if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_-]{0,79}$/D',$id) || isset($result[$id])) {
                throw new InvalidArgumentException('版式编号须以英文字母开头，只能含字母、数字、横线或下划线，且不能重复');
            }
            $result[$id] = ['id'=>$id,'description'=>PptDeck::text($row['description'] ?? '',300)];
        }
        return array_values($result);
    }

    public static function pages(array $template, int $tenant): array
    {
        $receipt = $template['native_pack'];
        $limit = 12*1024*1024;
        if ($receipt['storage_engine'] === 'local') {
            $root = realpath(public_path().'uploads/aigc_ppt/templates/'.$tenant);
            $file = realpath(public_path().$receipt['uri']);
            if (!$root || !$file || !str_starts_with($file,$root.DIRECTORY_SEPARATOR) || filesize($file)>$limit) throw new RuntimeException('模板文件不可读取');
            $json = file_get_contents($file);
        } else $json = ManagedStorageReader::readCloud($receipt,$tenant,$limit,20);
        if (!is_string($json) || !hash_equals($receipt['checksum'],hash('sha256',$json))) throw new RuntimeException('模板内容校验失败');
        $pages = json_decode($json,true,512,JSON_THROW_ON_ERROR);
        if (isset($template['layout_metadata'])) {
            if (count($template['layout_metadata']) !== count($pages)) throw new RuntimeException('模板版式校验失败');
            foreach ($template['layout_metadata'] as $index=>$metadata) {
                $pages[$index]['id'] = $metadata['id'];
                $pages[$index]['description'] = $metadata['description'];
            }
        }
        return array_column($pages,null,'id');
    }

    public static function preview(int $tenant, int $user, int $id, int $index=0): array
    {
        $template = self::selection($tenant,$user,['id'=>$id]);
        if (empty($template['native_pack'])) return [];
        $pages = self::pages($template,$tenant);
        $page = array_values($pages)[$index] ?? throw new \InvalidArgumentException('模板版式不存在');
        $figures = $page['figures'];
        unset($page['figures']);
        foreach ($figures as &$figure) {
            $figure['asset_url'] = PptExport::url($figure['asset'],$tenant);
            unset($figure['asset']);
        }
        return ['presenton_layout'=>$page,'figures'=>$figures,'title'=>$template['name']];
    }

    public static function contract(array $layout): array
    {
        $str = ['type'=>'string'];
        $list = static fn(array $items)=>['type'=>'array','items'=>$items];
        $obj = static fn(array $properties)=>['type'=>'object','additionalProperties'=>false,'properties'=>$properties,'required'=>array_keys($properties)];
        $fields = [];
        foreach (PptCatalogSlide::profile($layout)['fields'] as $id=>$field) {
            $fields[$id] = match ($field['type']) {
                'table'=>$obj(['columns'=>$list($str),'rows'=>$list($list($str))]),
                'chart'=>$obj(['categories'=>$list($str),'series'=>$list($obj(['name'=>$str,'values'=>$list(['type'=>'number'])]))]),
                default=>$str,
            };
            $fields[$id]['description'] = $field['name'].' ('.$field['type'].')';
        }
        return ['schema'=>$obj($fields)];
    }
}
