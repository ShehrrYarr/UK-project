<?php

namespace App\Support;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;

/** A QR code made here, so its contents never go to an outside service. */
final class QrCode
{
    /** An SVG with the white edge of four modules that scanners need. */
    public static function svg(string $text, string $label): string
    {
        $code = Encoder::encode($text, ErrorCorrectionLevel::M())->getMatrix();
        $path = '';
        for ($y = 0; $y < $code->getHeight(); $y++) {
            for ($x = 0; $x < $code->getWidth(); $x++) {
                if ($code->get($x, $y) === 1) {
                    $path .= 'M'.($x + 4).' '.($y + 4).'h1v1h-1z';
                }
            }
        }
        $size = $code->getWidth() + 8;

        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 '."{$size} {$size}".'" role="img" aria-label="'.e($label).'" shape-rendering="crispEdges"><rect width="100%" height="100%" fill="#fff"/><path d="'.$path.'" fill="#000"/></svg>';
    }
}
