<?php declare(strict_types=1);

namespace Coslon\SafeUnfurl;

/** Turns image data (JPEG, PNG, WebP, GIF) into a JPEG with at most the requested edge length using GD; smaller images are not enlarged. Needs ext-gd. */
final class GdImageResizer implements ImageResizer
{
    #[\Override]
    public function thumbnail(string $imageData, int $maxEdge, int $quality): ?string
    {
        $source = @imagecreatefromstring($imageData);
        if ($source === false) {
            return null;
        }

        $width = imagesx($source);
        $height = imagesy($source);
        $ratio = min(1.0, $maxEdge / max($width, $height));
        $newWidth = max(1, (int) round($width * $ratio));
        $newHeight = max(1, (int) round($height * $ratio));

        $canvas = imagecreatetruecolor($newWidth, $newHeight);
        // Put transparent PNGs on white, JPEG has no transparency.
        imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

        ob_start();
        imagejpeg($canvas, null, $quality);
        $jpeg = ob_get_clean();

        return $jpeg === false || $jpeg === '' ? null : $jpeg;
    }
}
