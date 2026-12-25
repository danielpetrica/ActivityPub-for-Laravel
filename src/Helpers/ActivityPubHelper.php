<?php

namespace DanielPetrica\LaravelActivityPub\Helpers;

use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;
use Dom\Text;

/**
 * Builds safe, renderable HTML out of untrusted ActivityPub markup.
 *
 * Remote actors control the HTML in activity `content` and actor `summary`
 * fields. That markup is parsed with the HTML5 parser, rebuilt from an explicit
 * allowlist of elements and attributes, and every URL is validated before it is
 * allowed into a link or image sink. Unknown-but-harmless containers are
 * unwrapped so their text survives, while scripting/embedded/form content is
 * removed together with its subtree.
 *
 * The dashboard views output the result with `{!! !!}` (or the `@sanitize`
 * directive), which is only safe because of the guarantees made here.
 */
final class ActivityPubHelper
{
    /**
     * Elements that are kept, mapped to the attributes allowed on them.
     *
     * Any other element is either unwrapped (harmless containers such as
     * `div`) or dropped with its contents (see DROPPED_ELEMENTS).
     *
     * @var array<string, list<string>>
     */
    private const ALLOWED_ELEMENTS = [
        'p' => ['class'],
        'br' => [],
        'a' => ['href', 'class', 'title'],
        'span' => ['class', 'translate'],
        'b' => [],
        'strong' => [],
        'i' => [],
        'em' => [],
        'u' => [],
        'del' => [],
        's' => [],
        'blockquote' => ['class'],
        'pre' => ['class'],
        'code' => ['class'],
        'ul' => [],
        'ol' => ['start', 'reversed', 'class'],
        'li' => ['value', 'class'],
        'h1' => [],
        'h2' => [],
        'h3' => [],
        'h4' => [],
        'h5' => [],
        'h6' => [],
    ];

    /**
     * Elements removed together with everything inside them.
     *
     * These either execute code, load remote resources, inject navigation or
     * alter document metadata, so keeping their text would not be meaningful
     * (and "unwrapping" would leak script/WASM payloads into the page).
     *
     * @var list<string>
     */
    private const DROPPED_ELEMENTS = [
        'applet',
        'area',
        'audio',
        'base',
        'basefont',
        'bgsound',
        'body',
        'button',
        'canvas',
        'datalist',
        'dialog',
        'embed',
        'form',
        'frame',
        'frameset',
        'head',
        'html',
        'iframe',
        'img',
        'input',
        'keygen',
        'link',
        'listing',
        'map',
        'math',
        'marquee',
        'meta',
        'noembed',
        'noframes',
        'noscript',
        'object',
        'optgroup',
        'option',
        'output',
        'param',
        'picture',
        'plaintext',
        'portal',
        'script',
        'select',
        'slot',
        'source',
        'style',
        'svg',
        'template',
        'textarea',
        'title',
        'track',
        'video',
        'xmp',
    ];

    /**
     * Microformat class names shared between Mastodon and the dashboard CSS.
     *
     * @var list<string>
     */
    private const ALLOWED_CLASSES = [
        'custom-emoji',
        'ellipsis',
        'emoji',
        'h-card',
        'hashtag',
        'invisible',
        'mention',
        'quote-inline',
        'u-url',
    ];

    /**
     * Additional class names worth keeping (syntax highlighting).
     *
     * @var list<string>
     */
    private const ALLOWED_CLASS_PATTERNS = [
        '/^language-[\w#+.-]+$/',
        '/^highlight(?:-[\w-]+)?$/',
    ];

    private const XHTML_NAMESPACE = 'http://www.w3.org/1999/xhtml';

    private const LINK_REL = 'nofollow noopener noreferrer';

    /**
     * Sanitize untrusted ActivityPub HTML for direct rendering.
     *
     * @param  mixed  $html  Raw `content`/`summary` value from a remote actor.
     */
    public static function sanitizeContent(mixed $html): string
    {
        if (! is_string($html)) {
            return '';
        }

        $html = trim($html);

        if ($html === '') {
            return '';
        }

        if (! class_exists(HTMLDocument::class)) {
            return self::escapePlainText($html);
        }

        $body = self::parseFragment($html);

        if (! $body instanceof Element) {
            return self::escapePlainText($html);
        }

        self::sanitizeChildren($body);

        return trim($body->innerHTML);
    }

    /**
     * Strip markup from untrusted HTML and return decoded plain text.
     *
     * Intended for escaped (`{{ }}`) previews of remote content: entity
     * decoding happens here so the browser is not shown double-escaped text.
     *
     * @param  mixed  $html  Raw `content`/`name` value from a remote actor.
     */
    public static function plainText(mixed $html): string
    {
        if (! is_string($html)) {
            return '';
        }

        $text = preg_replace('#<(script|style)\b[^>]*>.*?</\1\s*>#is', ' ', $html) ?? $html;
        $text = preg_replace('#<(?:br|/p|/div|/li|/blockquote|/h[1-6]|/pre|/td|/tr)\b[^>]*>#i', ' ', $text) ?? $text;
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;

        return trim($text);
    }

    /**
     * Validate a remote-controlled URL before it reaches an `href`/`src` sink.
     *
     * Only absolute `http`/`https` URLs are accepted. `#fragment` references are
     * optionally allowed for in-document links; scheme-relative URLs, userinfo
     * (`user:pass@host`) and anything the browser would have to guess at (raw
     * whitespace/control characters) are rejected.
     *
     * @param  mixed  $url  Raw URL value from a remote actor.
     */
    public static function safeUrl(mixed $url, bool $allowFragment = true): ?string
    {
        if (! is_string($url)) {
            return null;
        }

        $url = trim($url);

        if ($url === '') {
            return null;
        }

        if ($allowFragment && str_starts_with($url, '#')) {
            return $url;
        }

        // Browsers strip ASCII whitespace/control characters inside URLs. Rather
        // than reproducing their parsing rules, refuse anything ambiguous.
        if (preg_match('/[\x00-\x20\x7f]/', $url) === 1) {
            return null;
        }

        $parts = parse_url($url);

        if (! is_array($parts)) {
            return null;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = (string) ($parts['host'] ?? '');

        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            return null;
        }

        // Reject userinfo so a link cannot disguise where it actually points.
        if (isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        return $url;
    }

    /**
     * Parse an HTML fragment and return the document body containing it.
     */
    private static function parseFragment(string $html): ?Element
    {
        try {
            $document = HTMLDocument::createFromString(
                '<!DOCTYPE html><html><body></body></html>',
                LIBXML_NOERROR | LIBXML_COMPACT,
                'UTF-8',
            );
        } catch (\ValueError) {
            return null;
        }

        $body = $document->body;

        if ($body === null) {
            return null;
        }

        try {
            $body->innerHTML = $html;
        } catch (\Throwable) {
            return null;
        }

        return $body;
    }

    private static function sanitizeChildren(Node $parent): void
    {
        $child = $parent->firstChild;

        while ($child !== null) {
            $next = $child->nextSibling;

            self::sanitizeNode($child);

            $child = $next;
        }
    }

    private static function sanitizeNode(Node $node): void
    {
        if ($node instanceof Element) {
            self::sanitizeElement($node);

            return;
        }

        if ($node instanceof Text) {
            return;
        }

        // Comments, processing instructions and other node types cannot be
        // rendered safely; drop them instead of serialising them back out.
        $parent = $node->parentNode;

        if ($parent !== null) {
            $parent->removeChild($node);
        }
    }

    private static function sanitizeElement(Element $element): void
    {
        $parent = $element->parentNode;

        if ($parent === null) {
            return;
        }

        $tag = strtolower((string) $element->localName);

        // Foreign content (SVG/MathML) has its own scripting rules and no place
        // in a text note; remove it whole.
        if ($element->namespaceURI !== self::XHTML_NAMESPACE) {
            $parent->removeChild($element);

            return;
        }

        if (in_array($tag, self::DROPPED_ELEMENTS, true)) {
            $parent->removeChild($element);

            return;
        }

        if (! array_key_exists($tag, self::ALLOWED_ELEMENTS)) {
            // Harmless container (div, section, table, ...): keep the text, drop
            // the wrapper, then sanitize whatever moved up.
            self::unwrap($element);

            return;
        }

        self::sanitizeAttributes($element, $tag);

        if ($tag === 'a') {
            if (! $element->hasAttribute('href')) {
                // The link target was unsafe; keep the visible text instead of a
                // dead or dangerous anchor.
                self::unwrap($element);

                return;
            }

            self::hardenAnchor($element);
        }

        self::sanitizeChildren($element);
    }

    private static function sanitizeAttributes(Element $element, string $allowedKey): void
    {
        $allowed = self::ALLOWED_ELEMENTS[$allowedKey] ?? [];

        foreach ($element->getAttributeNames() as $name) {
            $normalizedName = strtolower($name);
            $value = $element->getAttribute($name) ?? '';

            if (! in_array($normalizedName, $allowed, true)) {
                $element->removeAttribute($name);

                continue;
            }

            if ($normalizedName === 'class') {
                $classes = self::filterClasses($value);

                if ($classes === '') {
                    $element->removeAttribute($name);
                } else {
                    $element->setAttribute('class', $classes);
                }

                continue;
            }

            if ($normalizedName === 'translate') {
                if (! in_array(strtolower(trim($value)), ['yes', 'no'], true)) {
                    $element->removeAttribute($name);
                }

                continue;
            }

            if ($normalizedName === 'href') {
                $safeUrl = self::safeUrl($value);

                if ($safeUrl === null) {
                    $element->removeAttribute($name);
                } else {
                    $element->setAttribute('href', $safeUrl);
                }

                continue;
            }

            if (in_array($normalizedName, ['start', 'value'], true)) {
                if (preg_match('/^-?\d{1,9}$/', trim($value)) !== 1) {
                    $element->removeAttribute($name);
                } else {
                    $element->setAttribute($normalizedName, trim($value));
                }
            }
        }
    }

    private static function hardenAnchor(Element $element): void
    {
        $href = $element->getAttribute('href') ?? '';
        $class = $element->getAttribute('class') ?? '';
        $isMicroformat = preg_match('/(?:^|\s)(?:mention|hashtag)(?:\s|$)/', $class) === 1;

        if (str_starts_with($href, '#')) {
            $element->removeAttribute('target');
            $element->setAttribute('rel', 'nofollow');

            return;
        }

        $element->setAttribute('target', '_blank');
        $element->setAttribute('rel', $isMicroformat ? 'tag noopener noreferrer' : self::LINK_REL);
    }

    private static function unwrap(Element $element): void
    {
        $parent = $element->parentNode;

        if ($parent === null) {
            return;
        }

        $next = $element->nextSibling;
        $children = [];

        $child = $element->firstChild;

        while ($child !== null) {
            $children[] = $child;
            $child = $child->nextSibling;
        }

        $parent->removeChild($element);

        foreach ($children as $child) {
            $parent->insertBefore($child, $next);
        }

        foreach ($children as $child) {
            self::sanitizeNode($child);
        }
    }

    private static function filterClasses(string $class): string
    {
        $tokens = preg_split('/\s+/', trim($class)) ?: [];
        $kept = [];

        foreach ($tokens as $token) {
            if ($token === '') {
                continue;
            }

            if (in_array($token, self::ALLOWED_CLASSES, true)) {
                $kept[] = $token;

                continue;
            }

            foreach (self::ALLOWED_CLASS_PATTERNS as $pattern) {
                if (preg_match($pattern, $token) === 1) {
                    $kept[] = $token;

                    break;
                }
            }
        }

        return implode(' ', array_values(array_unique($kept)));
    }

    private static function escapePlainText(string $html): string
    {
        return htmlspecialchars(strip_tags($html), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
