<?php declare(strict_types=1);

namespace Coslon\SafeUnfurl;

/** Title, description, site name and image address of a page, read from the Open Graph tags with fallback to title and description. */
final class LinkMetadata
{
    public const MAX_TITLE = 160;
    public const MAX_DESCRIPTION = 300;
    public const MAX_SITE_NAME = 80;

    private function __construct(
        public readonly string $title,
        public readonly string $description,
        public readonly string $siteName,
        public readonly ?string $imageUrl,
    ) {
    }

    /** @param string $contentType value of the Content-Type header, for the character encoding; @param string $pageUrl address of the page, so relative image addresses can be resolved */
    public static function fromHtml(string $html, string $contentType, string $pageUrl): self
    {
        // After the conversion no meta element may claim another encoding, libxml would follow it otherwise.
        $html = preg_replace('/<meta[^>]+charset=[^>]*>/i', '', self::toUtf8($html, $contentType)) ?? '';

        $previous = libxml_use_internal_errors(true);
        $document = new \DOMDocument();
        $document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $meta = [];
        foreach ($document->getElementsByTagName('meta') as $element) {
            $key = strtolower(trim($element->getAttribute('property') ?: $element->getAttribute('name')));
            $value = trim($element->getAttribute('content'));
            if ($key !== '' && $value !== '' && !isset($meta[$key])) {
                $meta[$key] = $value;
            }
        }
        $titleElement = $document->getElementsByTagName('title')->item(0);
        $host = (string) (parse_url($pageUrl, PHP_URL_HOST) ?? '');

        $image = self::absoluteImage($pageUrl, $meta['og:image'] ?? $meta['og:image:url'] ?? $meta['twitter:image'] ?? '');

        return new self(
            self::clean($meta['og:title'] ?? $meta['twitter:title'] ?? ($titleElement?->textContent ?? ''), self::MAX_TITLE),
            self::clean($meta['og:description'] ?? $meta['twitter:description'] ?? $meta['description'] ?? '', self::MAX_DESCRIPTION),
            self::clean($meta['og:site_name'] ?? $host, self::MAX_SITE_NAME),
            $image,
        );
    }

    private static function absoluteImage(string $pageUrl, string $reference): ?string
    {
        $absolute = PublicUrl::absolute($pageUrl, $reference);

        return preg_match('#^https?://#i', $absolute) === 1 ? $absolute : null;
    }

    /** The page as UTF-8: encoding from Content-Type, else from the meta element, else UTF-8. */
    private static function toUtf8(string $html, string $contentType): string
    {
        $charset = preg_match('/charset=["\']?([\w-]+)/i', $contentType, $m) === 1 ? $m[1]
            : (preg_match('/<meta[^>]+charset=["\']?([\w-]+)/i', substr($html, 0, 4096), $m) === 1 ? $m[1] : 'UTF-8');
        $html = preg_replace('/^\xEF\xBB\xBF/', '', $html) ?? $html;
        if (strcasecmp($charset, 'utf-8') === 0 || strcasecmp($charset, 'utf8') === 0) {
            return $html;
        }
        try {
            return mb_convert_encoding($html, 'UTF-8', $charset);
        } catch (\ValueError) {
            return $html; // unknown encoding
        }
    }

    /** Collapse whitespace and cut to $max characters. */
    private static function clean(string $text, int $max): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');

        return mb_strlen($text) > $max ? rtrim(mb_substr($text, 0, $max - 1)) . '…' : $text;
    }
}
