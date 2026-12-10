<?php

use app\common\service\app\AppCatalogArtwork;

return [
    'aigc_copywriting' => 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/1b55ab33030628c91893c84f23d2511c61280e9efc622718d25c2c23eb5a8bec.webp',
    'aigc_short_drama' => 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/8bc0abae6ee7024ab0d8f6e936c16f548fc21e1a4fd06ca406a17af03c9f7f8d.webp',
] + AppCatalogArtwork::factoryCovers();
