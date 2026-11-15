<?php declare(strict_types=1);

namespace Coslon\SafeUnfurl\Tests;

use Coslon\SafeUnfurl\GdImageResizer;
use PHPUnit\Framework\TestCase;

/** The thumbnail: at most the requested edge length, never enlarged, always JPEG, transparency becomes white. */
final class GdImageResizerTest extends TestCase
{
    private function png(int $width, int $height, bool $transparent = false): string
    {
        $image = imagecreatetruecolor($width, $height);
        if ($transparent) {
            imagesavealpha($image, true);
            imagefill($image, 0, 0, (int) imagecolorallocatealpha($image, 0, 0, 0, 127));
        } else {
            imagefill($image, 0, 0, (int) imagecolorallocate($image, 200, 30, 30));
        }
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    public function testShrinksALandscapeImageToTheMaximumEdge(): void
    {
        $jpeg = (new GdImageResizer())->thumbnail($this->png(1200, 600), 360, 80);

        self::assertNotNull($jpeg);
        $size = getimagesizefromstring($jpeg);
        self::assertSame('image/jpeg', $size['mime']);
        self::assertSame([360, 180], [$size[0], $size[1]]);
    }

    public function testShrinksAPortraitImageToTheMaximumEdge(): void
    {
        $jpeg = (new GdImageResizer())->thumbnail($this->png(300, 1200), 360, 80);

        self::assertNotNull($jpeg);
        $size = getimagesizefromstring($jpeg);
        self::assertSame([90, 360], [$size[0], $size[1]]);
    }

    public function testNeverEnlarges(): void
    {
        $jpeg = (new GdImageResizer())->thumbnail($this->png(100, 50), 360, 80);

        self::assertNotNull($jpeg);
        $size = getimagesizefromstring($jpeg);
        self::assertSame([100, 50], [$size[0], $size[1]]);
    }

    public function testTransparencyBecomesWhite(): void
    {
        $jpeg = (new GdImageResizer())->thumbnail($this->png(20, 20, true), 360, 90);

        self::assertNotNull($jpeg);
        $image = imagecreatefromstring($jpeg);
        $rgb = imagecolorat($image, 10, 10);
        self::assertTrue(($rgb >> 16 & 0xFF) > 240 && ($rgb >> 8 & 0xFF) > 240 && ($rgb & 0xFF) > 240);
    }

    public function testReturnsNullForDataThatIsNotAnImage(): void
    {
        self::assertNull((new GdImageResizer())->thumbnail('das ist kein Bild', 360, 80));
        self::assertNull((new GdImageResizer())->thumbnail('', 360, 80));
    }
}
