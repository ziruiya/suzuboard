<?php

namespace App\Services;

use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

final class CustomHtmlSanitizer
{
    private HtmlSanitizer $sanitizer;

    /**
     * F-P-17-34: bounded input. The previous -1 (unlimited) let an
     * arbitrarily large stored/attacker-supplied announcement eat
     * unbounded memory in sanitize(); 1 MiB is orders of magnitude
     * above any real announcement while keeping the parse bounded.
     * Input beyond the cap is truncated by the library, as with
     * its own default limit — just at a deliberate bound.
     */
    private const MAX_INPUT_LENGTH = 1048576;

    public function __construct()
    {
        $config = (new HtmlSanitizerConfig())
            // Keep the full stored announcement instead of truncating at the library's default limit.
            ->withMaxInputLength(self::MAX_INPUT_LENGTH)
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
