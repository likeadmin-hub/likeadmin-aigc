<?php
declare(strict_types=1);
use app\common\service\app\aigc_ppt\GoogleSlides;

require_once __DIR__.'/../../app/common/service/app/aigc_ppt/GoogleSlides.php';

$id='123456-pptdemo.apps.googleusercontent.com';
$origins='https://author.example, https://second.example:4040/, http://localhost:3000';
foreach (['https://author.example','https://second.example:4040','http://localhost:3000'] as $origin) {
    if (GoogleSlides::settings($origin,$id,$origins)!==['google_slides_client_id'=>$id]) {
        throw new RuntimeException('configured origin unavailable');
    }
}
echo "PASS configured origins return just the public web client identifier\n";
foreach ([null,'',[],false,'*','http://author.example','https://second.example','https://author.example.other',
    'https://author.example:4040','https://author.example/secret','https://user@author.example','https://*.example'] as $origin) {
    if (GoogleSlides::settings($origin,$id,$origins)) throw new RuntimeException('unconfigured origin');
}
foreach ([null,[],true,'*','http://author.example','https://*.example',''] as $invalid) {
    if (GoogleSlides::settings('https://author.example',$id,$invalid)||
        GoogleSlides::settings('https://author.example',$invalid,$origins)) throw new RuntimeException('bad config');
}
echo "PASS missing and malformed settings, wildcards and other tenants do not enable export\n";
