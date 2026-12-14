<?php
declare(strict_types=1);

function median(array $xs): float
{
    sort($xs, SORT_NUMERIC);
    return round(($xs[intdiv(count($xs)-1,2)] + $xs[intdiv(count($xs),2)]) / 2, 4);
}

function dumpCsv(string $name,array $groups): void
{
    $file=fopen(__DIR__.'/data/'.$name.'.csv','wb');
    $keys=[];
    foreach ($groups as $rows) {
        $keys += $rows[0];
    }
    fputcsv($file,['series','arm','N','phase','samples',...array_keys($keys)],escape:'');
    foreach ($groups as $group=>$rows) {
        $result=[...explode(',',$group),count($rows)];
        foreach ($keys as $k=>$_) {
            $values=array_filter(array_column($rows,$k),is_numeric(...));
            $result[]=$values===[]?'':median($values);
        }
        fputcsv($file,$result,escape:'');
    }
    fclose($file);
}

function records(string $name): Generator
{
    $path=__DIR__.'/data/'.$name.'.jsonl';
    foreach (file($path,FILE_SKIP_EMPTY_LINES|FILE_IGNORE_NEW_LINES) as $line) {
        yield json_decode($line,true,flags:JSON_THROW_ON_ERROR);
    }
}
$groups=$gc=[];
foreach (['pilot','wiring','echo','http','auto','repeat','soak','census','stable','paired'] as $name) {
    if (!is_file(__DIR__.'/data/'.$name.'.jsonl')) continue;
    $sum=null;
    foreach (records($name) as $row) {
        $arm=str_replace('-probe','',$row['arm']);
        $phase=$row['phase'];
        $n=$row['n'];
        $series=$name==='repeat'?'auto':$name;
        $max=max([0,...array_column($row['events'],'us')]);
        $groups["$series,$arm,$n,$phase"][]=[
            'heap_B'=>$row['heap'],'rss_B'=>$row['rss'],'roots'=>$row['roots'],
            'forced_us'=>$row['forced']['us']??null,'runs'=>$row['runs'],'auto_us'=>$row['gc'],'peak_us'=>$max,
            'rps'=>$row['rps'],'p50_us'=>$row['median'],'p99_us'=>$row['p99'],'max_us'=>$row['max'],
            'cpu_us'=>$row['cpu'],'handler_us'=>$row['app'],
            'mapped_fibers'=>$row['census']['tasks']??null,'idle_workers'=>$row['census']['idle']??null,
            'parked_fibers'=>$row['census']['parked']??null,'callbacks'=>$row['census']['closures']??null,'generators'=>$row['census']['steps']??null,
        ];
        if ($series==='auto') {
            if ($phase==='open') {
                $sum=['heap_per_socket'=>$row['heap']/$n,'rss_per_socket'=>$row['rss']/$n,'runs'=>0,'collected'=>0,
                    'total_ms'=>0,'peak_ms'=>0,'overlap_ms'=>0];
            }
            $sum['runs']+=$row['runs'];
            $sum['collected']+=$row['cycles'];
            $sum['total_ms']+=$row['gc']/1000;
            foreach ($row['events'] as $event) {
                if ($event['us']/1000 > $sum['peak_ms']) {
                    $sum['peak_ms']=$event['us']/1000;
                    $sum['overlap_ms']=$event['overlap']/1000;
                }
            }
            if ($phase==='grow') {
                $gc["auto,$arm,$n,all"][]=$sum;
            }
        }
    }
}
dumpCsv('network',$groups);
dumpCsv('auto-gc',$gc);
$groups=[];
foreach (['mixed','final','pair','micro','extra-micro','pooled','extra-pooled'] as $name) {
    foreach (records($name) as $r) {
        $data=match($name) {
            'micro','extra-micro'=>['checkpoint_ns'=>$r['checkpoint'],'io_ns'=>$r['io'],'cancel_ns'=>$r['cancel'],'bytes'=>$r['bytes']],
            'pooled','extra-pooled'=>['enqueue_ns'=>$r['enqueue'],'run_ns'=>$r['complete'],'sum_ns'=>$r['sum']],
            'mixed','final','pair'=>['single_rps'=>$r['single']['rps'],'pipe_rps'=>$r['pipe']['rps'],
                'sum_rps'=>$r['single']['rps']+$r['pipe']['rps'],'single_p99_us'=>$r['single']['p99'],
                'batch_p99_us'=>$r['pipe']['p99'],'cpu_us'=>$r['cpu'],'app_us'=>$r['app']],
        };
        $groups[$name.','.$r['arm'].','.$r['n'].',all'][]=$data;
    }
}
dumpCsv('cpu',$groups);

$groups=[];
foreach (records('burst') as $r) {
    $groups['burst,'.$r['arm'].','.$r['n'].',all'][]=[
        'enqueue_ns'=>$r['enqueue'],'park_ns'=>$r['park'],'drain_ns'=>$r['drain'],
        'cancel_ns'=>$r['cancel'],'bytes'=>$r['bytes'],'roots'=>$r['pass']['roots'],'gc_us'=>$r['pass']['us'],
        'after_new_roots'=>$r['one']['roots'],'after_new_gc_us'=>$r['one']['us'],
    ];
}
dumpCsv('burst',$groups);

$groups=[];
if (is_file(__DIR__.'/data/stable.jsonl')) {
    foreach (records('stable') as $r) {
        if (!preg_match('/^round([0-9]+)$/',$r['phase'],$m) || (int)$m[1]<5) continue;
        $arm=str_replace('-probe','',$r['arm']);
        $groups['stable,'.$arm.',4000,rounds5-12'][]=[
            'rps'=>$r['rps'],'p99_us'=>$r['p99'],'runs'=>$r['runs'],'cpu_per_request_us'=>$r['cpu']/$r['size'],
            'handler_per_request_us'=>$r['app']/$r['size'],'roots'=>$r['roots'],'threshold'=>$r['threshold'],
        ];
    }
    dumpCsv('stable',$groups);
}
