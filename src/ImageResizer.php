<?php declare(strict_types=1);

namespace Coslon\SafeUnfurl;

/** Turns image data into a JPEG thumbnail. The default implementation (GdImageResizer) uses GD; bring your own for Imagick or an image service. */
interface ImageResizer
{
    /** @return string|null the JPEG bytes with an edge length of at most $maxEdge pixels; null if the data is not a readable image */
    public function thumbnail(string $imageData, int $maxEdge, int $quality): ?string;
}
