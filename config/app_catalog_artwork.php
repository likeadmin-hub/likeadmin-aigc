<?php

use app\common\service\app\AppCatalogArtwork;

return [
    'aigc_copywriting' => '/resource/image/copywriting/smart_write.webp',
    'aigc_short_drama' => '/resource/image/apps/aigc_short_drama/style-covers/historical.webp',
] + AppCatalogArtwork::factoryCovers();
