<?php
declare(strict_types=1);

use app\common\service\app\aigc_llm\agent\{AgentCapabilityCatalog as Fake, AgentMediaReader as Reader};
use think\facade\Db;

// Loaded only by the CLI sequence test inside its rollback transaction.
// The ordinary provider double emits metadata. This variant also materializes
// each unique result and exercises the actual worker read-back path.
return static function (Closure $exercise): void {
    $folder='uploads/agent-local-journey-'.bin2hex(random_bytes(12));
    $path=public_path().$folder;
    if (!mkdir($path,0700,true)) throw new RuntimeException('Missing fixture directory');
    $outputs=[];
    try {
        Fake::$render=static function(string $code,int $id) use ($path,$folder,&$outputs): array {
            $key=$code.'-'.$id;
            if (isset($outputs[$key])) return $outputs[$key];
            $step=count($outputs);
            check($step<3 && $code===($step===2?'aigc_video':'aigc_image'),'unexpected provider output');
            $row=['tenant_id'=>1,'user_id'=>1,'task_id'=>$id,'storage_scope'=>'platform',
                'storage_engine'=>'local','storage_domain'=>'','create_time'=>time(),'delete_time'=>0];
            if ($step===2) {
                // Use the poster as the first and every following frame.
                Reader::command(['/usr/bin/ffmpeg','-v','error','-nostdin','-loop','1','-framerate','12',
                    '-i',$path.'/poster.png','-t','15','-an','-c:v','mpeg4','-pix_fmt','yuv420p',
                    '-threads','1','-q:v','6',$path.'/clip.mp4']);
                $row['video_uri']=$folder.'/clip.mp4';
            } else {
                $file=$step===0?'mark.png':'poster.png';
                $image=imagecreatetruecolor($step===0?320:360,$step===0?320:640);
                if ($step===0) {
                    imagefill($image,0,0,0x146253);
                    imagefilledellipse($image,160,160,160,160,0xffeaca);
                } else {
                    imagefill($image,0,0,0xffeaca);
                    $mark=imagecreatefrompng($path.'/mark.png');
                    imagecopy($image,$mark,20,160,0,0,320,320);
                }
                check(imagepng($image,$path.'/'.$file),'missing PNG');
                $row['image_uri']=$folder.'/'.$file;
            }
            $row['id']=Db::name($code.'_result')->insertGetId($row);
            $row['mime']=$step===2?'video/mp4':'image/png';
            return $outputs[$key]=$row;
        };
        $exercise();
        check(count($outputs)===3,'duplicate or missing files after retry');
        $decoded=Reader::command(['/usr/bin/ffmpeg','-v','error','-nostdin','-xerror','-i',$path.'/clip.mp4',
            '-an','-threads','1','-f','framemd5','pipe:1']);
        check(preg_match_all('/^0,\s*\d+/m',$decoded)===180,'video did not decode completely');
        echo "PASS full decode of 180 frames after video-only retry with the preserved poster\n";
    } finally {
        Fake::$render=null;
        foreach (['mark.png','poster.png','clip.mp4'] as $file) if (is_file($path.'/'.$file)) unlink($path.'/'.$file);
        rmdir($path);
    }
};
