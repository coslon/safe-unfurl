<?php declare(strict_types=1);

namespace Coslon\SafeUnfurl\Tests;

use Coslon\SafeUnfurl\LinkMetadata;
use PHPUnit\Framework\TestCase;

/** Title, description, site name and image from the HTML of a page. */
final class LinkMetadataTest extends TestCase
{
    public function testReadsOpenGraph(): void
    {
        $html = '<html><head><title>Alt</title>
            <meta property="og:title" content="Der Titel">
            <meta property="og:description" content="Eine  Beschreibung
            über mehrere Zeilen.">
            <meta property="og:site_name" content="Beispiel">
            <meta property="og:image" content="/bilder/a.jpg">
            </head><body></body></html>';

        $meta = LinkMetadata::fromHtml($html, 'text/html; charset=utf-8', 'https://example.org/artikel/1');

        self::assertSame('Der Titel', $meta->title);
        self::assertSame('Eine Beschreibung über mehrere Zeilen.', $meta->description);
        self::assertSame('Beispiel', $meta->siteName);
        self::assertSame('https://example.org/bilder/a.jpg', $meta->imageUrl);
    }

    public function testFallsBackToTitleDescriptionAndHost(): void
    {
        $html = '<head><title> Nur der Titel </title><meta name="description" content="Kurz."></head>';

        $meta = LinkMetadata::fromHtml($html, 'text/html', 'https://example.org/x');

        self::assertSame('Nur der Titel', $meta->title);
        self::assertSame('Kurz.', $meta->description);
        self::assertSame('example.org', $meta->siteName);
        self::assertNull($meta->imageUrl);
    }

    public function testConvertsOtherEncodings(): void
    {
        $html = mb_convert_encoding('<head><meta charset="iso-8859-1"><title>Käse für Bücher</title></head>', 'ISO-8859-1', 'UTF-8');

        self::assertSame('Käse für Bücher', LinkMetadata::fromHtml($html, 'text/html', 'https://example.org/')->title);
        self::assertSame('Käse für Bücher', LinkMetadata::fromHtml($html, 'text/html; charset=ISO-8859-1', 'https://example.org/')->title);
    }

    public function testTrimsLongTexts(): void
    {
        $html = '<head><meta property="og:title" content="' . str_repeat('ä', 500) . '"><meta property="og:description" content="' . str_repeat('b ', 500) . '"></head>';

        $meta = LinkMetadata::fromHtml($html, 'text/html', 'https://example.org/');

        self::assertLessThanOrEqual(LinkMetadata::MAX_TITLE, mb_strlen($meta->title));
        self::assertStringEndsWith('…', $meta->title);
        self::assertLessThanOrEqual(LinkMetadata::MAX_DESCRIPTION, mb_strlen($meta->description));
    }

    public function testTagsInContentStayText(): void
    {
        $html = '<head><meta property="og:title" content="&lt;script&gt;alert(1)&lt;/script&gt; Titel"></head>';

        self::assertSame('<script>alert(1)</script> Titel', LinkMetadata::fromHtml($html, 'text/html', 'https://example.org/')->title);
    }

    public function testOnlyHttpImagesAreKept(): void
    {
        $html = '<head><meta property="og:image" content="data:image/png;base64,AAAA"></head>';
        self::assertNull(LinkMetadata::fromHtml($html, 'text/html', 'https://example.org/')->imageUrl);

        $html = '<head><meta property="og:image" content="javascript:alert(1)"></head>';
        self::assertNull(LinkMetadata::fromHtml($html, 'text/html', 'https://example.org/')->imageUrl);
    }

    public function testGarbageHtmlGivesEmptyMetadata(): void
    {
        $meta = LinkMetadata::fromHtml("\x00\x01 <<<>>> <meta", 'text/html', 'https://example.org/');

        self::assertSame('', $meta->title);
        self::assertSame('', $meta->description);
        self::assertNull($meta->imageUrl);
    }
}
