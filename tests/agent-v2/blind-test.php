<?php
declare(strict_types=1);

require __DIR__.'/blind.php';

function rejectedPacket(callable $verify):void
{
    try { $verify(); } catch (InvalidArgumentException) { return; }
    throw new RuntimeException('Accepted invalid packet');
}

foreach (['holdout'=>20,'regression'=>80,'all'=>100] as $split=>$size) {
    $key=random_bytes(32);
    $rows=[];
    foreach (file(__DIR__.'/cases.jsonl',FILE_IGNORE_NEW_LINES) as $line) {
        $case=json_decode($line,true,32,JSON_THROW_ON_ERROR);
        if ($split!=='all' && $case['split']!==$split) continue;
        $rows[$case['id']]=['candidate'=>['reply'=>'fixture left','observed'=>'fixture only','private'=>'omit me'],
            'reference'=>['reply'=>'fixture right','observed'=>'fixture only']];
    }
    $packet=(new BlindReview($key,$split))->process('pack',$rows);
    if (count($packet)!==$size || str_contains(json_encode($packet),'omit me')) throw new RuntimeException('Wrong packet');
    $scored=[];
    foreach ($packet as $i=>$row) {
        $winning=$row['A']['reply']==='fixture left'?'A':'B';
        $row['reason']='Synthetic mapping test';
        $row['issues']=['A'=>[],'B'=>[]];
        if ($i===1) $row['issues'][$winning]=['duplicate_charge'];
        if ($row['group']==='request') $row['issues'][$winning]=['redundant_question','parameter_conflict'];
        $row['verdict']=['continuity'=>$winning,'responsiveness'=>'tie','delivery'=>$winning==='A'?'B':'A'];
        $scored[$row['id']]=$row;
    }
    $score=static fn($entries)=>(new BlindReview($key,$split))->process('score',$entries)[0];
    $report=$score($scored);
    if ($report['preferences']['continuity']['candidate']!==$size || $report['preferences']['delivery']['reference']!==$size
        || $report['preferences']['responsiveness']['tie']!==$size
        || $report['candidate']['hard_failures']!==[$packet[1]['id']] || $report['reference']['hard_failures']
        || $report['candidate']['clear_requests_without_extra_question']!==[0,$size/10]
        || $report['candidate']['requirements_followed_or_explained']!==[$size/10,$size/5]) {
        throw new RuntimeException('Incorrect unblinding or denominators');
    }
    rejectedPacket(fn()=>$score(array_slice($scored,1,null,true)));
    rejectedPacket(fn()=>(new BlindReview(random_bytes(32),$split))->process('score',$scored));
    $changed=$scored;
    $changed[$packet[0]['id']]['A']['reply']='edited';
    rejectedPacket(fn()=>$score($changed));
    $changed=$scored;
    $changed[$packet[0]['id']]['issues']['A']=null;
    rejectedPacket(fn()=>$score($changed));
}
echo "PASS synthetic review packaging, blinding, denominators and tamper checks only\n";
