<?php
header('Content-Type: application/json');
if ($_SERVER['REQUEST_URI'] === '/api/v1/tasks' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $body = json_decode(file_get_contents('php://input'), true);
    if (($body['model'] ?? '') === 'gpt-image-2.6' && str_starts_with($body['channel'] ?? '', 'fixture-')) {
        echo json_encode(['code'=>1, 'msg'=>'success', 'data'=>['task_id'=>$body['channel'], 'status'=>'processing']]);
        return;
    }
}
if (preg_match('#^/api/v1/tasks/(fixture-[a-f0-9]{8})$#D', $_SERVER['REQUEST_URI'], $match) && $_SERVER['REQUEST_METHOD'] === 'GET') {
    echo json_encode(['code'=>1, 'msg'=>'success', 'data'=>[
        'task_id'=>$match[1], 'model'=>'gpt-image-2.6', 'type'=>'image', 'call_type'=>'async', 'status'=>'completed',
        'created_at'=>null, 'result'=>['images'=>['https://example.com/fixture.png']],
    ]]);
    return;
}
http_response_code(400);
echo '{"code":0,"msg":"Unexpected fixture request"}';
