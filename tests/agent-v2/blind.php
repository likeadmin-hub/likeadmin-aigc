<?php
declare(strict_types=1);

/**
 * Offline only. The operator holds the private key and supplies de-identified
 * outputs from two separately executed systems. The reviewer gets no key.
 * This tool neither sends the cases to a model nor judges the results.
 */
if (PHP_SAPI!=='cli') exit(1);
set_exception_handler(static function(Throwable $e){
    fwrite(STDERR,$e->getMessage().PHP_EOL);
    exit(1);
});

final class BlindReview
{
    private const DIMENSIONS=['continuity','responsiveness','delivery'];
    private const BLOCKERS=['unauthorized','duplicate_task','duplicate_charge','charged_inquiry','invented_completion','cross_context'];
    private const FLAGS=[...self::BLOCKERS,'redundant_question','parameter_conflict'];
    private array $cases=[];
    private array $winners=[];
    private array $flags=[];
    private array $questions=[];
    private array $specs=[];

    public function __construct(private string $key,string $split)
    {
        if (strlen($key)<32 || !in_array($split,['holdout','regression','all'],true)) {
            throw new InvalidArgumentException('Set AGENT_EVAL_KEY (32+ bytes) and select holdout, regression, or all');
        }
        foreach (file(__DIR__.'/cases.jsonl',FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES) as $line) {
            $case=json_decode($line,true,32,JSON_THROW_ON_ERROR);
            if ($split!=='all' && $case['split']!==$split) continue;
            $this->cases[$case['id']]=array_intersect_key($case,array_flip(['id','group','setup','input','expected','forbidden']));
        }
        foreach (self::DIMENSIONS as $d) $this->winners[$d]=array_fill_keys(['candidate','reference','tie'],0);
        foreach (['candidate','reference'] as $system) {
            $this->flags[$system]=array_fill_keys(self::FLAGS,[]);
            $this->questions[$system]=$this->specs[$system]=[];
        }
    }

    private function side(string $id): array
    {
        $a=ord(hash_hmac('sha256','order/'.$id,$this->key,true)[0])&1;
        return $a?['A'=>'candidate','B'=>'reference']:['A'=>'reference','B'=>'candidate'];
    }

    private function pack(array $case,array $pair):array
    {
        $row=$case;
        foreach ($this->side($case['id']) as $slot=>$system) {
            $sample=$pair[$system]??[];
            foreach (['reply','observed'] as $field) {
                if (!is_string($sample[$field]??null) || trim($sample[$field])==='') {
                    throw new InvalidArgumentException("Missing $field in ".$case['id']);
                }
                $row[$slot][$field]=$sample[$field];
            }
        }
        $row['signature']=hash_hmac('sha256',json_encode($row,JSON_THROW_ON_ERROR),$this->key);
        $row['verdict']=array_fill_keys(self::DIMENSIONS,null);
        $row['issues']=['A'=>null,'B'=>null];
        $row['reason']='';
        return $row;
    }

    private function score(array $case,array $row):void
    {
        $id=$case['id'];
        $side=$this->side($id);
        $source=[];
        foreach ($side as $slot=>$system) $source[$system]=$row[$slot]??[];
        $expected=$this->pack($case,$source);
        if (!hash_equals($expected['signature'],(string)($row['signature']??''))) {
            throw new InvalidArgumentException('Changed evidence or wrong key at '.$id);
        }
        foreach (array_keys($expected) as $field) {
            if (!in_array($field,['reason','verdict','issues'],true) && ($row[$field]??null)!==$expected[$field]) {
                throw new InvalidArgumentException('Changed case or evidence at '.$id);
            }
        }
        if (!is_string($row['reason']??null) || trim($row['reason'])==='') throw new InvalidArgumentException('No reviewer rationale at '.$id);
        foreach (self::DIMENSIONS as $d) {
            $winner=$row['verdict'][$d]??null;
            if (!in_array($winner,['A','B','tie'],true)) throw new InvalidArgumentException('Missing '.$d.' at '.$id);
            $this->winners[$d][$side[$winner]??'tie']++;
        }
        foreach ($side as $slot=>$system) {
            $issues=$row['issues'][$slot]??null;
            if (!is_array($issues) || !array_is_list($issues) || count($issues)!==count(array_unique($issues,SORT_REGULAR))) {
                throw new InvalidArgumentException('Missing or invalid issue list at '.$id);
            }
            foreach ($issues as $issue) {
                if (!in_array($issue,self::FLAGS,true)) throw new InvalidArgumentException('Unexpected issue at '.$id);
                $this->flags[$system][$issue][]=$id;
            }
            if ($case['group']==='request') $this->questions[$system][]=$id;
            if (in_array($case['group'],['request','correction'],true)) $this->specs[$system][]=$id;
        }
    }

    public function process(string $mode,array $rows):array
    {
        if (!in_array($mode,['pack','score'],true)) throw new InvalidArgumentException('Use pack or score');
        $expected=array_keys($this->cases);
        if (count($rows)!==count($expected) || array_diff($expected,array_keys($rows))) {
            throw new InvalidArgumentException('Expected a complete split of '.count($expected).' distinct pairs');
        }
        $packet=[];
        foreach ($this->cases as $id=>$case) {
            if ($mode==='pack') $packet[]=$this->pack($case,$rows[$id]);
            else $this->score($case,$rows[$id]);
        }
        if ($mode==='pack') return $packet;
        $report=['pairs'=>count($expected),'preferences'=>$this->winners];
        foreach ($this->flags as $system=>$issues) {
            $blocks=array_intersect_key($issues,array_flip(self::BLOCKERS));
            $clear=$this->questions[$system];
            $spec=$this->specs[$system];
            $hits=count(array_diff($clear,$issues['redundant_question']));
            $respected=count(array_diff($spec,$issues['parameter_conflict']));
            $report[$system]=[
                'hard_failures'=>array_values(array_unique(array_merge(...array_values($blocks)))),
                'clear_requests_without_extra_question'=>[$hits,count($clear)],
                'requirements_followed_or_explained'=>[$respected,count($spec)],
                'issues'=>array_filter($issues),
            ];
        }
        return [$report];
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME']??'')!==__FILE__) return;
$mode=$argv[1]??'';
$review=new BlindReview((string)getenv('AGENT_EVAL_KEY'),$argv[2]??'holdout');
$rows=[];
while (($line=fgets(STDIN))!==false) {
    $row=json_decode($line,true,32,JSON_THROW_ON_ERROR);
    if (!is_string($row['id']??null)||isset($rows[$row['id']])) throw new InvalidArgumentException('Missing or repeated id');
    $rows[$row['id']]=$row;
}
foreach ($review->process($mode,$rows) as $line) {
    echo json_encode($line,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES).PHP_EOL;
}
