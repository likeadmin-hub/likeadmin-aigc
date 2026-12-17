<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_ppt;

/** Optional web export capability. The browser's origin here controls only
 * visibility. Google verifies the authorized JavaScript origin and user. */
final class GoogleSlides
{
    public static function settings(mixed $origin,mixed $clientId,mixed $origins): array
    {
        if (!is_string($origin)||!is_string($clientId)||!is_string($origins)) return [];
        $id=trim($clientId);
        if (!preg_match('/^[0-9]{1,24}-[A-Za-z0-9_-]{1,100}\.apps\.googleusercontent\.com$/D',$id)) return [];
        if (!preg_match('~^(https://[a-z0-9.-]+|http://(?:localhost|127\.0\.0\.1))(?::\d{1,5})?$~D',$origin)) return [];
        foreach (explode(',',$origins) as $entry) {
            if ($origin===rtrim(strtolower(trim($entry)),'/')) return ['google_slides_client_id'=>$id];
        }
        return [];
    }
}
