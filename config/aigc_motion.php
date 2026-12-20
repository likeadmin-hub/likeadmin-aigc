<?php
declare(strict_types=1);

return [
    // Isolated Docker render worker endpoint (internal network only)
    'worker_url' => env('motion.worker_url', env('MOTION_WORKER_URL', 'http://127.0.0.1:4190')),
    'worker_token' => env('motion.worker_token', env('MOTION_WORKER_TOKEN', '')),
    'timeout_seconds' => (int)env('motion.worker_timeout', 300),
    'queue_name' => (string)env('motion.queue_name', 'aigc_motion_render'),
];
