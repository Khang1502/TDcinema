<?php

namespace App\Support;

use SimpleSoftwareIO\QrCode\Facades\QrCode;

class FoodPickupQr
{
    public static function dataUri(?string $code, int $size = 200): ?string
    {
        if (! $code) {
            return null;
        }

        $svg = QrCode::format('svg')->encoding('UTF-8')->size($size)->margin(1)->generate($code);

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }
}
