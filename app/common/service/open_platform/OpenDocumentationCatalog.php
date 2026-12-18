<?php
namespace app\common\service\open_platform;

use app\common\service\power\{MarketHealth,PowerMarketService,TenantPowerMarketService};

/** Live, read-only references. Discovery does not create contracts or authorize calls. */
final class OpenDocumentationCatalog
{
    public static function build(int $tenantId, ?array &$marketRows = null): array
    {
        $local=OpenStore::settings($tenantId);$global=OpenStore::settings(0);
        $published=OpenStore::filterModelContracts(OpenStore::table('contract')->where('status','published')->order('id','asc')->select()->toArray());
        $byProduct=[];$byTool=[];$marketRows=[];
        $marketPublished=array_values(array_filter($published,static fn($row)=>$row['kind']==='market'));
        foreach($published as $row){if($row['kind']==='market')$byProduct[(int)$row['product_id']][]=$row;else $byTool[$row['method'].' '.$row['path']]=$row;}
        $products=TenantPowerMarketService::documentationProducts($tenantId);
        if(OpenPolicy::MODEL_API_ONLY){
            $products=array_values(array_filter($products,static fn($product)=>($product['resource_type']??'')==='model'));
        }
        $modelCounts=[];
        $healthOptions = array_map(static fn(array $product): array => ['market_product_id' => (int)$product['id']], $products);
        $healthByProduct = array_column(MarketHealth::attachOptions($healthOptions), 'health_24h', 'market_product_id');
        foreach($products as $product)if($product['resource_type']==='model')$modelCounts[$product['upstream_model_code']]=($modelCounts[$product['upstream_model_code']]??0)+1;
        $entries=[];
        foreach($products as $product){
            $id=(int)$product['id'];$model=$product['resource_type']==='model';
            $category=$model?(['text'=>'文本生成','image'=>'图片生成','video'=>'视频生成'][$product['model_type']??'']??'其他模型'):(PowerMarketService::appCategory($product)['category_name']??'其他应用');
            $meta=OpenStore::json($product['source_payload']??[])['market_metadata']??[];
            $category=trim((string)$category)?:'其他应用';
            $group=$model?$category:(string)($meta['app_name']??$product['upstream_app_code']??'应用接口');
            $selected=in_array((string)$id,$local['models'],true)&&in_array((string)$id,$global['models'],true);
            $compiled=OpenMarketContractCompiler::compileProduct($product,[],[],($modelCounts[$product['upstream_model_code']??'']??0)>1);
            if ($selected && $local['enabled'] && $global['enabled']) {
                $generated = OpenMarketOperations::rows($compiled, $marketPublished);
                foreach ($generated as $row) {
                    $byProduct[$id][] = $row;
                    $marketRows[] = $row;
                }
            }
            $referenceRoutes=[];foreach($compiled['documentation_routes']??[] as $definition)$referenceRoutes[$definition['method'].' '.$definition['path']]=$definition;
            $routes=array_fill_keys(array_keys($referenceRoutes),[]);foreach($compiled['candidates'] as $candidate){$route=$candidate['method'].' '.$candidate['path'];$routes[$route][]=$candidate;}
            foreach($byProduct[$id]??[] as $row){$route=$row['method'].' '.$row['path'];if(!isset($routes[$route]))$routes[$route]=[];}
            if(!$routes)$routes['reference']=[];
            foreach($routes as $route=>$candidates){
                $variants=[];
                foreach($byProduct[$id]??[] as $row)if($row['method'].' '.$row['path']===$route){$operation=self::published($row);$liveSkuIds=array_map('intval',array_column(array_filter($product['skus'],static fn($sku)=>(int)$sku['sale_status']===1),'id'));$skuIds=array_map('intval',$operation['x-sku-ids']);$saleReady=empty($operation['x-billable'])||($skuIds&&!array_diff($skuIds,$liveSkuIds));$operation['x-callable']=$selected&&$global['enabled']&&$local['enabled']&&$saleReady;$variants[]=['code'=>$row['code'],'version'=>(int)$row['version'],'model'=>$compiled['model_code'],'operation'=>$operation];}
                $publishedSkus=[];foreach($variants as $variant)foreach($variant['operation']['x-sku-ids'] as $sku)$publishedSkus[$sku]=true;
                foreach($candidates as $candidate){if(isset($publishedSkus[$candidate['sku_id']]))continue;
                    $operation=self::reference($candidate['code'],(string)$product['name'],$candidate['input'],$candidate['example'],$candidate['responses']??[]);
                    $operation=self::transport($operation,$candidate['method'],$candidate['path']);$operation['x-billable']=true;$operation['method']=$candidate['method'];$operation['path']=$candidate['path'];$operation['x-published']=false;$operation['x-callable']=false;
                    $variants[]=['code'=>$candidate['code'],'version'=>null,'model'=>$compiled['model_code'],'operation'=>$operation];
                }
                $definition=$referenceRoutes[$route]??[];
                $first=$variants[0]['operation']??self::reference('documentation.market.'.$id.'.'.hash('crc32b',$route),(string)$product['name'],$definition['input']??$compiled['input'],$definition['example']??[],$definition['responses']??[]);
                [$method,$path]=array_pad(explode(' ',$route,2),2,'');if($route==='reference'){$method='';$path='';}
                $first=self::transport($first,$method,$path);$first['method']=$method;$first['path']=$path;$first['key']='market:'.$id.':'.hash('crc32b',$route);
                $first['summary']=(string)$product['name'];$first['description']=self::text((string)($product['description']??''));
                $first['protocol_label']=['openai_chat'=>'Chat Completions','openai_completions'=>'Completions','openai_responses'=>'Responses','anthropic_messages'=>'Messages','gemini_contents'=>'Gemini','model_task'=>'异步任务','application_api'=>'应用接口'][$definition['protocol']??'']??'';
                $first['section']=$model?'模型 API':'应用 API';$first['category']=$category;$first['group']=self::text($group);$first['model']=$compiled['model_code'];
                $first['x-catalog-entry']=true;$first['x-market-managed']=empty($first['x-contract-version']);$first['x-product-id']=$id;$first['x-api-selected']=$selected;
                if (isset($healthByProduct[$id])) $first['x-market-health-24h'] = $healthByProduct[$id];
                $first['x-contract-variants']=$variants;$first['x-prices']=array_map(static fn($sku)=>['sku_key'=>$sku['sku_key'],'title'=>(string)($sku['title']??''),'price'=>(float)$sku['sale_points'],'unit'=>$sku['usage_unit'],'unit_label'=>$model&&($product['model_type']??'')==='image'&&$sku['usage_unit']==='per_call'?'成功图片':'','unit_size'=>(float)$sku['usage_unit_size'],'sale_status'=>(int)$sku['sale_status']===1]+(isset($sku['token_rates']) ? ['effective_rate_config'=>$sku['token_rates']['sale']] : [])+OpenNativeImageItems::publicPrices($sku)+array_intersect_key($sku,array_flip(['billing_basis','bills_reference_images'])),$product['skus']);
                $entries[]=self::sanitize($first);
            }
        }
        if(!OpenPolicy::MODEL_API_ONLY){
            foreach(OpenToolRegistry::all() as $app=>$tool)foreach($tool['operations'] as $route=>$registered){
                if(!OpenToolRegistry::executable($registered))continue;
                [$method,$suffix]=explode(' ',$route,2);$path='/api/v1/tools/'.$app.'/'.$suffix;$row=$byTool[$method.' '.$path]??null;
                $op=$row?self::published($row):self::reference('documentation.tool.'.$app.'.'.$suffix,$tool['name'].' · '.($registered['description']??$suffix),$registered['input'],[],[]);
                $op['key']='tool:'.$method.' '.$path;$op['method']=$method;$op['path']=$path;$op['section']='工具 API';$op['category']=$tool['name'];$op['group']=$tool['name'];
                $op['description']=$op['description']??$registered['description']??'';$op['x-billable']=(bool)$registered['billable'];$op['x-published']=$row!==null;if(!$row&&$method==='GET'){unset($op['requestBody']);foreach($registered['input']['properties']??[] as $name=>$field)$op['parameters'][]=['name'=>$name,'in'=>'query','required'=>in_array($name,$registered['input']['required']??[],true),'schema'=>$field,'description'=>$field['description']??''];}preg_match_all('/\{([a-z_]+)\}/',$path,$captures);foreach($row?[]:$captures[1] as $name)$op['parameters'][]=['name'=>$name,'in'=>'path','required'=>true,'schema'=>['type'=>'string']];$op['x-api-selected']=in_array($app,$local['apps'],true)&&in_array($app,$global['apps'],true);
                $history=in_array($route,['GET tasks','GET tasks/{task_id}','GET results'],true);$op['x-builtin-history']=$history;$op['x-callable']=$history||($row!==null&&$op['x-api-selected']&&$local['enabled']&&$global['enabled']&&OpenToolRegistry::ready($app,$registered));if($history)$op['x-billing-description']='只读历史记录，不新增生成，不重复计费；只能读取当前用户的任务与结果。';
                $op['x-catalog-entry']=true;$entries[]=self::sanitize($op);
            }
        }
        return $entries;
    }

    /** Documentation references use the same HTTP transport as published operations. */
    private static function transport(array $operation,string $method,string $path): array
    {
        if($method==='GET'&&isset($operation['requestBody'])){
            $content=reset($operation['requestBody']['content']);$input=$content['schema']??[];$example=(array)($content['example']??[]);
            unset($operation['requestBody']);
            foreach($input['properties']??[] as $name=>$field){
                $required=in_array($name,$input['required']??[],true);
                $parameter=['name'=>$name,'in'=>'query','required'=>$required,'schema'=>$field,'description'=>$field['description']??''];
                $value=$example[$name]??$field['example']??$field['default']??null;
                if($value===null&&$required)$value=match($field['type']??'string'){'integer','number'=>$field['minimum']??1,'boolean'=>false,default=>'<'.strtoupper($name).'>'};
                if($value!==null)$parameter['example']=$value;
                $operation['parameters'][]=$parameter;
            }
        }
        preg_match_all('/\{([a-z_]+)\}/',$path,$captures);
        foreach($captures[1] as $name)if(!array_filter($operation['parameters']??[],static fn($p)=>$p['name']===$name&&$p['in']==='path'))$operation['parameters'][]=['name'=>$name,'in'=>'path','required'=>true,'schema'=>['type'=>'string']];
        return $operation;
    }

    private static function published(array $row): array
    {
        $config=OpenContracts::decodeConfig($row['config']);$op=self::reference($row['code'],$config['title']??$row['code'],$config['input'],$config['example']??[],OpenDocuments::publicResponses($config));
        $type=OpenContracts::contentType($config);$body=reset($op['requestBody']['content']);$op['requestBody']['content']=[$type=>$body];$op['description']=$config['description']??'';$op['x-billable']=(bool)($config['billable']??false);$op['x-published']=true;$op['x-market-managed']=empty($row['id']) && empty($row['version']);$op['x-contract-version']=(int)$row['version'];$op['x-billing-description']=$config['billing_description']??'';$op['x-sku-ids']=array_column($config['billing']??[],'sku_id');
        if (!empty($row['sku_title'])) $op['x-sku-title'] = $row['sku_title'];
        if($row['method']==='GET'){unset($op['requestBody']);foreach($config['input']['properties']??[] as $name=>$field)$op['parameters'][]=['name'=>$name,'in'=>'query','required'=>in_array($name,$config['input']['required']??[],true),'schema'=>$field,'description'=>$field['description']??'','example'=>$config['example'][$name]??$field['example']??$field['default']??null];}
        preg_match_all('/\{([a-z_]+)\}/',$row['path'],$captures);foreach($captures[1] as $name)$op['parameters'][]=['name'=>$name,'in'=>'path','required'=>true,'schema'=>['type'=>'string']];
        return $op;
    }
    private static function reference(string $code,string $title,array $input,array|\stdClass $example,array $responses): array
    {
        $type=OpenContracts::contentType(['input'=>$input]);return ['operationId'=>$code,'summary'=>$title,'description'=>'','x-published'=>false,'x-callable'=>false,'responses'=>(object)$responses,'requestBody'=>['required'=>!empty($input['required']),'content'=>[$type=>['schema'=>$input,'example'=>(object)$example]]]];
    }
    private static function text(string $value): string
    {
        return preg_replace('#https?://[^\s<>"\x27]+#u','https://example.com/resource',$value)??$value;
    }
    public static function sanitize(array $data): array
    {
        $data=OpenPolicy::publicData($data);
        foreach($data as $key=>&$value){if(is_array($value))$value=self::sanitize($value);elseif($value instanceof \stdClass)$value=(object)self::sanitize((array)$value);elseif(is_string($value))$value=self::text($value);}
        unset($value);return $data;
    }
}
