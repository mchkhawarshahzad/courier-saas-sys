<?php

namespace App\Modules\Shipments;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use Picqer\Barcode\Renderers\SvgRenderer;
use Picqer\Barcode\Types\TypeCode128;

/** Barcodes and QR codes as SVG, so they stay sharp at any printer resolution. */
class Codes
{
    public static function barcode(string $text): string
    {
        $barcode = (new TypeCode128)->getBarcode($text);
        $renderer = (new SvgRenderer)->setSvgType(SvgRenderer::TYPE_SVG_INLINE);
        $svg = $renderer->render($barcode, $barcode->getWidth(), 40);

        // Stretch to the space on the label; the white border around it is set by the label itself.
        return str_replace(['<svg ', ' id="bars"'], ['<svg class="barcode" role="img" aria-label="'.e($text).'" preserveAspectRatio="none" ', ''], $svg);
    }

    public static function qr(string $text): string
    {
        $matrix = Encoder::encode($text, ErrorCorrectionLevel::M())->getMatrix();
        $size = $matrix->getWidth();
        $path = '';

        for ($y = 0; $y < $size; $y++) {
            for ($x = 0; $x < $size; $x++) {
                $path .= $matrix->get($x, $y) === 1 ? "M{$x} {$y}h1v1h-1z" : '';
            }
        }

        $box = $size + 4;

        return '<svg class="qr" role="img" aria-label="'.e($text).'" xmlns="http://www.w3.org/2000/svg" viewBox="-2 -2 '.$box.' '.$box.'" shape-rendering="crispEdges"><path fill="#fff" d="M-2-2h'.$box.'v'.$box.'h-'.$box.'z"/><path d="'.$path.'"/></svg>';
    }
}
