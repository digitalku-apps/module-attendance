<?php

declare(strict_types=1);

namespace Digitalku\Modules\Attendance;

use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

/** Inline SVG QR code (same renderer core uses for the 2FA QR). */
final class QrCode
{
    public static function svg(string $text, int $size = 240): string
    {
        $svg = (new Writer(new ImageRenderer(new RendererStyle($size, 1), new SvgImageBackEnd)))->writeString($text);

        return trim(substr($svg, (int) strpos($svg, "\n") + 1)); // drop the XML declaration
    }
}
