<?php

declare(strict_types=1);

namespace Fedijet\Html;

/**
 * Renders plain-text status content to HTML with automatic URL links,
 * so quoted status URLs (and any links) are clickable in clients and
 * federate properly.
 */
final class Content
{
    public static function render(string $content): string
    {
        $parts = preg_split('/(https?:\/\/[^\s<>"\']+)/u', $content, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$content];
        $html = '';
        foreach ($parts as $i => $part) {
            $html .= $i % 2 === 1 ? self::link($part) : htmlspecialchars($part, ENT_QUOTES, 'UTF-8');
        }

        return '<p>' . $html . '</p>';
    }

    private static function link(string $raw): string
    {
        // Trailing punctuation belongs to the sentence, not the URL.
        $url = rtrim($raw, ".,;:!?)]}\"'");
        $trailing = substr($raw, strlen($url));
        $esc = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');

        return '<a href="' . $esc . '" rel="nofollow noopener noreferrer" target="_blank">' . $esc . '</a>'
            . htmlspecialchars($trailing, ENT_QUOTES, 'UTF-8');
    }
}
