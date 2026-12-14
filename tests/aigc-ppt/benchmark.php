<?php
declare(strict_types=1);

use app\common\service\app\aigc_ppt\{DesignBenchmark,Projects,StudioCheck};
use think\facade\Db;

// Trusted local operator only. STDIN carries ownership and project ids. STDOUT contains metrics only.
if (PHP_SAPI!=='cli'||($argv[1]??'')!=='--local-read-only'||$argc>3) exit(2);
require dirname(__DIR__,2).'/runtime-loader.php';
(new AigcRuntimeApp(dirname(__DIR__,2)))->initialize();
if (!in_array(Db::connect()->getConfig('hostname'),['localhost','127.0.0.1','::1'],true)) exit(2);

function positive(mixed $n): int {
    if (!is_int($n)||$n<1) throw new InvalidArgumentException();
    return $n;
}
try {
    $input=json_decode(stream_get_contents(STDIN,65536),true,16,JSON_THROW_ON_ERROR);
    $t=positive($input['tenant_id']??null);
    $u=positive($input['user_id']??null);
    $cases=$input['cases']??null;
    if (!is_array($cases)||!$cases||count($cases)>100) throw new InvalidArgumentException();
    $baseline=[];
    if (isset($argv[2])) {
        if (!is_file($argv[2])||filesize($argv[2])>1048576) throw new InvalidArgumentException();
        $prior=json_decode(file_get_contents($argv[2]),true,16,JSON_THROW_ON_ERROR);
        $baseline=$prior['cases']??[];
        if (($prior['schema']??0)!==1||!$baseline||array_diff_key($baseline,$cases)||array_diff_key($cases,$baseline)) {
            throw new InvalidArgumentException();
        }
    }
    $report=['schema'=>1,'utc'=>gmdate('c'),'cases'=>[]];
    $failed=false;
    foreach ($cases as $name=>$spec) {
        if (!preg_match('/^[a-z][a-z0-9_-]{0,47}$/D',(string)$name)) throw new InvalidArgumentException();
        $id=positive($spec['project_id']??null);
        $pages=positive($spec['pages']??null);
        $images=$spec['image_pages']??0;
        $review=$spec['review']??true;
        if (!is_bool($review)||!is_int($images)||$images<0||$images>$pages) throw new InvalidArgumentException();
        $target=compact('pages','images','review');
        $b=Projects::book($t,$u,$id);
        $r=Projects::run($b);
        $c=$r['context']??[];
        $q=$c['quality']??[];
        $old=$baseline[$name]['metrics']??null;
        if ($baseline&&(!$old||($baseline[$name]['target']??null)!=$target||!empty($baseline[$name]['failures']))) {
            throw new InvalidArgumentException();
        }
        $current=($r['state']??'')==='done'&&($q['revision']??-1)==$b['revision']&&count($b['document']['slides'])===$pages;
        // Re-evaluate current structural rules in memory, keeping recorded review and browser results.
        if ($current) $c['quality']['issues']=StudioCheck::issues($b['document'],$q['slides'],$c['constraints']??[],$c['page_constraints']??[]);
        $metrics=$current?DesignBenchmark::evaluate($b['document'],$c):null;
        $failures=$metrics?DesignBenchmark::regressions($metrics,$old,$pages,$images,$review):['not_current'];
        $report['cases'][$name]=['target'=>$target,'metrics'=>$metrics,'failures'=>$failures];
        $failed=$failed||$failures;
    }
    echo json_encode($report,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),PHP_EOL;
    exit($failed?1:0);
} catch (Throwable $e) {
    fwrite(STDERR,"Check local ownership, case parameters and compatible passing baseline.\n");
    exit(2);
}
