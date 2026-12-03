<?php
header('Content-Type: application/json');
if ($_SERVER['REQUEST_URI'] === '/api/v1/tasks' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $body = json_decode(file_get_contents('php://input'), true);
    if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1','::1'], true)) {
        http_response_code(403);
        return;
    }
    if (in_array($body['model'] ?? '', ['minimax-h3-768-ms','minimax-h3-1080p-c1'], true)) {
        $types = array_column($body['content'] ?? [], 'type');
        $textOnly = $types === ['text'] && ($body['duration'] ?? null) === 6 && ($body['ratio'] ?? '') === '16:9';
        $mixed = $types === ['text','image_url','audio_url'] && ($body['duration'] ?? null) === 15 && ($body['ratio'] ?? '') === 'adaptive';
        $resolution = $body['model'] === 'minimax-h3-768-ms' ? '768P' : '1080P';
        if (($textOnly || $mixed) && ($body['channel'] ?? '') === 'moyin' && ($body['aigc_watermark'] ?? null) === false
            && ($body['resolution'] ?? '') === $resolution && !array_intersect_key($body, array_flip(['prompt','reference_assets','reference_image_urls','reference_audio_urls']))) {
            $task = $body['model'] . '-' . ($mixed ? 'mixed' : 'text');
            echo json_encode(['code'=>1, 'msg'=>'success', 'data'=>['task_id'=>$task, 'status'=>'processing']]);
            return;
        }
    }
    if (($body['model'] ?? '') === 'gpt-image-2.6' && str_starts_with($body['channel'] ?? '', 'fixture-')
        && ($body['image_urls'] ?? []) === ['https://example.com/fixture-reference.png']) {
        echo json_encode(['code'=>1, 'msg'=>'success', 'data'=>['task_id'=>$body['channel'], 'status'=>'processing']]);
        return;
    }
}
if (preg_match('#^/api/v1/tasks/((minimax-h3-(?:768-ms|1080p-c1))-(?:text|mixed))$#D', $_SERVER['REQUEST_URI'], $video) && $_SERVER['REQUEST_METHOD'] === 'GET') {
    echo json_encode(['code'=>1, 'msg'=>'success', 'data'=>[
        'task_id'=>$video[1], 'model'=>$video[2], 'type'=>'video', 'call_type'=>'async', 'status'=>'completed',
        'created_at'=>null, 'result'=>['video_url'=>'https://example.com/fixture.mp4'],
        'usage'=>['output_seconds'=>str_ends_with($video[1],'-mixed') ? 15 : 6],
    ]]);
    return;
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
