<?php

namespace App\Services;

use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

final class CustomHtmlSanitizer
{
    private HtmlSanitizer $sanitizer;

    public function __construct()
    {
        $config = (new HtmlSanitizerConfig())
            // Keep the full stored announcement instead of truncating at the library's default limit.
            ->withMaxInputLength(-1)
            ->allowElement('a', ['href', 'title'])
            ->allowElement('img', ['src', 'alt', 'title', 'width', 'height'])
            ->allowLinkSchemes(['http', 'https', 'mailto'])
            ->allowMediaSchemes(['http', 'https'])
            ->allowRelativeLinks()
            ->allowRelativeMedias();

        foreach ([
            'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'p', 'br', 'hr',
            'strong', 'em', 'b', 'i', 'u', 's', 'small', 'sub', 'sup',
            'ul', 'ol', 'li', 'blockquote', 'pre', 'code', 'div', 'span',
        ] as $element) {
            $config = $config->allowElement($element);
        }

        $this->sanitizer = new HtmlSanitizer($config);
    }

    public function sanitize(mixed $html): string
    {
        return $this->sanitizer->sanitize(is_string($html) ? $html : '');
    }
}
