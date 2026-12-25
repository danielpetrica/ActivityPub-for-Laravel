<?php

use DanielPetrica\LaravelActivityPub\Helpers\ActivityPubHelper;

it('keeps allowlisted formatting markup', function (): void {
    $html = '<p>Hello <strong>world</strong>, <em>again</em><br>next line</p><ul><li>one</li></ul><blockquote>quote</blockquote>';

    expect(ActivityPubHelper::sanitizeContent($html))
        ->toBe('<p>Hello <strong>world</strong>, <em>again</em><br>next line</p><ul><li>one</li></ul><blockquote>quote</blockquote>');
});

it('renders Mastodon microformat markup used in actor bios', function (): void {
    $html = '<p>Hi <span class="h-card" translate="no"><a href="https://phpc.social/@LaraPlugins" class="u-url mention">@<span>LaraPlugins</span></a></span> '
        .'<a href="https://infosec.exchange/tags/Php" class="mention hashtag" rel="tag">#<span>Php</span></a></p>';

    $sanitized = ActivityPubHelper::sanitizeContent($html);

    expect($sanitized)
        ->toContain('<span class="h-card" translate="no">')
        ->toContain('class="u-url mention"')
        ->toContain('class="mention hashtag"')
        ->toContain('href="https://phpc.social/@LaraPlugins"')
        ->toContain('href="https://infosec.exchange/tags/Php"')
        ->toContain('rel="tag noopener noreferrer"')
        ->not->toContain('&#');
});

it('drops scripting and embedded content together with its payload', function (string $payload): void {
    $sanitized = ActivityPubHelper::sanitizeContent($payload);

    expect($sanitized)
        ->not->toContain('<script')
        ->not->toContain('<style')
        ->not->toContain('<iframe')
        ->not->toContain('<svg')
        ->not->toContain('<math')
        ->not->toContain('<form')
        ->not->toContain('alert(');
})->with([
    'script' => ['<p>safe</p><script>alert(1)</script>'],
    'style' => ['<p>safe</p><style>body{display:none}</style>'],
    'iframe' => ['<p>safe</p><iframe src="https://evil.example"></iframe>'],
    'svg' => ['<p>safe</p><svg><script>alert(1)</script><text>hi</text></svg>'],
    'mathml' => ['<p>safe</p><math><mtext><img src=x onerror=alert(1)></mtext></math>'],
    'form' => ['<p>safe</p><form action="javascript:alert(1)"><input type="submit"></form>'],
    'template' => ['<p>safe</p><template><img src=x onerror=alert(1)></template>'],
]);

it('removes event handler and style attributes', function (): void {
    $sanitized = ActivityPubHelper::sanitizeContent(
        '<p style="background:url(javascript:alert(1))" onclick="alert(1)">text</p>'
        .'<a href="https://example.com" onmouseover="alert(1)">link</a>'
    );

    expect($sanitized)
        ->toContain('text')
        ->toContain('href="https://example.com"')
        ->not->toContain('style=')
        ->not->toContain('onclick')
        ->not->toContain('onmouseover');
});

it('rejects unsafe link schemes', function (string $href): void {
    $sanitized = ActivityPubHelper::sanitizeContent('<a href="'.$href.'">visible text</a>');

    expect($sanitized)
        ->toContain('visible text')
        ->not->toContain('<a')
        ->not->toContain('href');
})->with([
    'javascript' => ['javascript:alert(1)'],
    'javascript entity' => ['javascript&#58;alert(1)'],
    'vbscript' => ['vbscript:msgbox(1)'],
    'data' => ['data:text/html;base64,PHNjcmlwdD4='],
    'scheme relative' => ['//evil.example/path'],
    'userinfo' => ['https://user:pass@evil.example/path'],
    'whitespace padded' => ['https://exa mple.com'],
]);

it('hardens external links and keeps microformat relations', function (): void {
    $sanitized = ActivityPubHelper::sanitizeContent(
        '<a href="https://example.com/post" target="_self" rel="opener">external</a>'
        .'<a href="https://example.com/@alice" class="u-url mention" rel="tag">mention</a>'
        .'<a href="#top" target="_blank">fragment</a>'
    );

    expect($sanitized)
        ->toContain('<a href="https://example.com/post" target="_blank" rel="nofollow noopener noreferrer">')
        ->toContain('rel="tag noopener noreferrer"')
        ->toContain('<a href="#top" rel="nofollow">')
        ->not->toContain('rel="opener"');
});

it('unwraps harmless unknown containers and keeps their text', function (): void {
    $sanitized = ActivityPubHelper::sanitizeContent('<div class="wrapper">kept <b>bold</b></div><table><tr><td>cell</td></tr></table>');

    expect($sanitized)
        ->toContain('kept <b>bold</b>')
        ->toContain('cell')
        ->not->toContain('<div')
        ->not->toContain('<table');
});

it('strips comments and declines to serialize them back', function (): void {
    $sanitized = ActivityPubHelper::sanitizeContent('<!-- <script>alert(1)</script> --><p>visible</p>');

    expect($sanitized)->toBe('<p>visible</p>');
});

it('refuses dashboard classes that could impersonate the interface', function (): void {
    $sanitized = ActivityPubHelper::sanitizeContent('<p class="card btn btn-primary">fake ui</p>');

    expect($sanitized)->toBe('<p>fake ui</p>');
});

it('keeps syntax highlighting classes on code blocks', function (): void {
    $sanitized = ActivityPubHelper::sanitizeContent('<pre><code class="language-php">echo 1;</code></pre>');

    expect($sanitized)->toBe('<pre><code class="language-php">echo 1;</code></pre>');
});

it('escapes text that looks like markup', function (): void {
    $sanitized = ActivityPubHelper::sanitizeContent('<p>I <3 PHP and 2 > 1</p>');

    expect($sanitized)
        ->toContain('I &lt;3 PHP and 2 &gt; 1')
        ->not->toContain('<3');
});

it('is idempotent', function (): void {
    $html = '<p>Hi <a href="https://example.com">there</a><script>alert(1)</script></p>';

    $once = ActivityPubHelper::sanitizeContent($html);

    expect(ActivityPubHelper::sanitizeContent($once))->toBe($once);
});

it('returns an empty string for non-string content', function (mixed $value): void {
    expect(ActivityPubHelper::sanitizeContent($value))->toBe('');
})->with([
    'null' => [null],
    'array' => [['<p>bio</p>']],
    'integer' => [42],
    'empty' => [''],
]);

it('extracts decoded plain text for previews', function (): void {
    expect(ActivityPubHelper::plainText('<p>Hello &amp; welcome</p><p>Second<br>line</p><script>evil()</script>'))
        ->toBe('Hello & welcome Second line');
});

it('returns an empty string for non-string plain text input', function (): void {
    expect(ActivityPubHelper::plainText(null))->toBe('');
});

it('accepts absolute http and https urls', function (): void {
    expect(ActivityPubHelper::safeUrl('https://example.com/path?a=1'))
        ->toBe('https://example.com/path?a=1')
        ->and(ActivityPubHelper::safeUrl('http://example.com'))
        ->toBe('http://example.com');
});

it('rejects urls that are not safe link targets', function (mixed $url): void {
    expect(ActivityPubHelper::safeUrl($url))->toBeNull();
})->with([
    'null' => [null],
    'javascript' => ['javascript:alert(1)'],
    'data' => ['data:text/html,<script>alert(1)</script>'],
    'protocol relative' => ['//evil.example'],
    'relative' => ['/posts/1'],
    'userinfo' => ['https://user:pass@evil.example'],
    'blank' => [''],
    'array' => [['https://example.com']],
]);

it('allows fragments only when asked', function (): void {
    expect(ActivityPubHelper::safeUrl('#section'))->toBe('#section')
        ->and(ActivityPubHelper::safeUrl('#section', false))->toBeNull();
});
