<?php

namespace App\Services;

use Illuminate\Support\Facades\Storage;

class WriterAnniversaryCardDesigner
{
    public function __construct(private readonly KnowledgeIngestionService $ingestion) {}

    public function render(array $writer): string
    {
        $hash = hash('sha256', json_encode([
            $writer['wikidata_id'], $writer['writer_name'], $writer['birth_year'], $writer['death_year'], $writer['image_url'], 'v2',
        ]));
        $path = 'social-media/'.$hash.'.jpg';
        if (Storage::disk('public')->exists($path)) {
            return route('social-media.image', ['filename' => $hash.'.jpg']);
        }
        if (! extension_loaded('gd')) {
            throw new \RuntimeException('GD is required to create the writer anniversary card.');
        }

        $portrait = $this->portrait($writer['image_url'] ?? null);
        $canvas = imagecreatetruecolor(1080, 1080);
        imageantialias($canvas, true);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 239, 235, 224));

        if ($portrait) {
            $this->cover($canvas, $portrait, 0, 0, 1080, 800);
            imagedestroy($portrait);
        } else {
            $this->drawLiteraryFallback($canvas);
        }

        $green = imagecolorallocate($canvas, 21, 60, 48);
        $lime = imagecolorallocate($canvas, 190, 255, 73);
        $white = imagecolorallocate($canvas, 255, 255, 255);
        imagefilledrectangle($canvas, 0, 800, 1080, 1080, $green);
        imagefilledrectangle($canvas, 0, 800, 1080, 812, $lime);
        $years = (string) $writer['birth_year'].' - '.($writer['death_year'] ?? '');
        $font = public_path('fonts/bpg_boxo-boxo.ttf');
        if (is_file($font) && function_exists('imagettftext')) {
            imagettftext($canvas, 28, 0, 54, 860, $lime, $font, 'დღის იუბილარი');
            $this->fittedText($canvas, (string) $writer['writer_name'], $font, 46, 28, 54, 935, 972, $white);
            imagettftext($canvas, 26, 0, 54, 1035, $lime, $font, $years);
        } else {
            imagestring($canvas, 5, 54, 850, 'WRITER ANNIVERSARY', $white);
            imagestring($canvas, 5, 54, 930, mb_substr((string) $writer['writer_name'], 0, 40), $white);
            imagestring($canvas, 4, 54, 1000, $years, $lime);
        }

        ob_start();
        imagejpeg($canvas, null, 92);
        $jpeg = (string) ob_get_clean();
        imagedestroy($canvas);
        Storage::disk('public')->put($path, $jpeg);

        return route('social-media.image', ['filename' => $hash.'.jpg']);
    }

    private function portrait(?string $url): \GdImage|false
    {
        if (blank($url)) {
            return false;
        }
        try {
            $response = $this->ingestion->fetchPublicUrl($url, ['Accept' => 'image/*'], 20, 1);
            if (! $response->successful() || strlen($response->body()) > 12_000_000) {
                return false;
            }

            return @imagecreatefromstring($response->body());
        } catch (\Throwable) {
            return false;
        }
    }

    private function cover(\GdImage $canvas, \GdImage $source, int $x, int $y, int $width, int $height): void
    {
        $sourceWidth = imagesx($source);
        $sourceHeight = imagesy($source);
        $scale = max($width / max(1, $sourceWidth), $height / max(1, $sourceHeight));
        $cropWidth = (int) round($width / $scale);
        $cropHeight = (int) round($height / $scale);
        $sourceX = max(0, (int) (($sourceWidth - $cropWidth) / 2));
        $sourceY = max(0, (int) (($sourceHeight - $cropHeight) / 3));
        imagecopyresampled($canvas, $source, $x, $y, $sourceX, $sourceY, $width, $height, $cropWidth, $cropHeight);
    }

    private function drawLiteraryFallback(\GdImage $canvas): void
    {
        $green = imagecolorallocate($canvas, 21, 60, 48);
        $muted = imagecolorallocate($canvas, 188, 178, 153);
        imagefilledellipse($canvas, 540, 390, 520, 520, $muted);
        imagefilledpolygon($canvas, [210, 420, 520, 500, 520, 760, 210, 680], $green);
        imagefilledpolygon($canvas, [870, 420, 560, 500, 560, 760, 870, 680], $green);
        imageline($canvas, 540, 500, 540, 760, imagecolorallocate($canvas, 255, 255, 255));
    }

    private function fittedText(\GdImage $canvas, string $text, string $font, int $startSize, int $minimumSize, int $x, int $baseline, int $maximumWidth, int $color): void
    {
        $size = $startSize;
        while ($size > $minimumSize) {
            $box = imagettfbbox($size, 0, $font, $text);
            if ($box !== false && abs($box[2] - $box[0]) <= $maximumWidth) {
                break;
            }
            $size -= 2;
        }
        imagettftext($canvas, $size, 0, $x, $baseline, $color, $font, $text);
    }
}
