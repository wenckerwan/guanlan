<?php
declare(strict_types=1);
require __DIR__.'/../src/Support/KnowledgeSearch.php';
use App\Support\KnowledgeSearch;
function check($ok,$message){if(!$ok)throw new RuntimeException($message);}
$history=['events'=>[
    ['id'=>'published','publication'=>'original','title'=>'遵义会议','content'=>'会议内容','note'=>'独立自主'],
    ['id'=>'secret','publication'=>'pending','title'=>'秘密','content'=>'秘密'],
    ['id'=>'archive','isGroup'=>true,'publication'=>'original','title'=>'档案','content'=>'档案'],
]];
$items=KnowledgeSearch::project($history);
check(count($items)===1,'only published history events are projected');
check($items[0]['url']==='/history/?event=published','stable history route');
$result=KnowledgeSearch::select(array_merge($items,[['type'=>'question','title'=>'其他','snippet'=>'遵义会议','url'=>'/q','meta'=>'']]),'遵义会议','',1);
check($result['items'][0]['title']==='遵义会议','exact title outranks summary');
check($result['total']===2 && $result['returned']===1 && $result['truncated']===true,'truthful counts');
check($result['items'][0]['matchLocation']==='title','match metadata');
check($items[0]['type']==='history','decommissioned mayuan concepts are no longer projected');
check(KnowledgeSearch::select($items,'独立自主')['items'][0]['matchLocation']==='body','body match searchable');
check(KnowledgeSearch::select($items,'遵义会议')['items'][0]['subject']==='史纲','subject metadata');
check(KnowledgeSearch::select($items,'不存在')['total']===0,'no phantom matches');
echo "KnowledgeSearchTest: PASS\n";


// Repository release fixtures are used only as regression input, never a runtime fallback.
$root=dirname(__DIR__,3);
$history=json_decode(file_get_contents(__DIR__.'/../storage/history/history.v1.json'),true,512,JSON_THROW_ON_ERROR);
$started=hrtime(true);$catalog=KnowledgeSearch::project($history);
foreach (['遵义会议'=>'/history/?event=p4-r055-e01','虎门销烟'=>'/history/?event=p1-r001-e01','五四运动'=>'/history/?event=p2-r038-e01'] as $keyword=>$url) {
    $found=KnowledgeSearch::select($catalog,$keyword);
    check($found['items'][0]['url']===$url,'release fixture rank: '.$keyword);
}
$many=array_fill(0,31,['type'=>'question','title'=>'重复题目','snippet'=>'关键词','url'=>'/papers/test','meta'=>'史纲']);
$bounded=KnowledgeSearch::select($many,'关键词','question',5);
check($bounded['total']===31 && $bounded['groups']['question']===31 && $bounded['returned']===5,'counts do not cap at old per-type limit');
printf("Release fixture: %d projected records, 3 queries in %.2f ms (pure in-memory, excludes DB)\n",count($catalog),(hrtime(true)-$started)/1e6);