<?php

declare(strict_types=1);

namespace Fedijet\Html;

/**
 * Renders status content to HTML. Plain text keeps its historical shape
 * (a paragraph with auto-linked URLs); a practical Markdown subset is also
 * supported: **bold**, *italic*, __bold__, _italic_, ~~strike~~, `code`,
 * fenced ``` code blocks, [links](https://…), bullet/numbered lists and
 * > blockquotes. Everything is HTML-escaped first, so raw markup is never
 * interpreted; #hashtags are left alone (headings are intentionally not
 * supported to keep them intact).
 */
final class Content
{
    /** Placeholder token protecting already-rendered fragments. */
    private const TOKEN = "\x01";

    public static function render(string $content): string
    {
        $content = str_replace(["\r\n", "\r"], "\n", $content);

        // Fenced code blocks come out first and stay verbatim.
        $segments = preg_split('/```(?:[A-Za-z0-9_\\-]*)\\n(.*?)```/s', $content, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$content];
        $html = '';
        $protected = [];
        $protect = static function (string $rendered) use (&$protected): string {
            $protected[] = $rendered;

            return self::TOKEN . (count($protected) - 1) . self::TOKEN;
        };
        foreach ($segments as $i => $segment) {
            if ($i % 2 === 1) {
                $html .= $protect('<pre><code>' . htmlspecialchars($segment, ENT_QUOTES, 'UTF-8') . '</code></pre>');
                continue;
            }
            foreach (preg_split('/\\n{2,}/u', $segment) ?: [$segment] as $chunk) {
                if (trim($chunk) === '') {
                    continue;
                }
                $html .= self::block($chunk, $protect);
            }
        }
        $html = $html === '' ? '<p></p>' : $html;

        return str_replace(
            array_map(static fn (int $i): string => self::TOKEN . $i . self::TOKEN, array_keys($protected)),
            $protected,
            $html
        );
    }

    /**
     * @param \Closure(string): string $protect
     */
    private static function block(string $chunk, \Closure $protect): string
    {
        $chunk = trim($chunk);
        if ($chunk === '') {
            return '';
        }
        $lines = explode("\n", $chunk);
        if (self::allMatch('/^\\s*[-*]\\s+/u', $lines)) {
            $items = '';
            foreach ($lines as $line) {
                $items .= '<li>' . self::inline(preg_replace('/^\\s*[-*]\\s+/u', '', $line) ?? $line) . '</li>';
            }

            return "<ul>{$items}</ul>";
        }
        if (self::allMatch('/^\\s*\\d+[.)]\\s+/u', $lines)) {
            $items = '';
            foreach ($lines as $line) {
                $items .= '<li>' . self::inline(preg_replace('/^\\s*\\d+[.)]\\s+/u', '', $line) ?? $line) . '</li>';
            }

            return "<ol>{$items}</ol>";
        }
        if (self::allMatch('/^\\s*>\\s?/u', $lines)) {
            $quote = implode("\n", array_map(
                static fn (string $line): string => (string) preg_replace('/^\\s*>\\s?/u', '', $line),
                $lines
            ));

            return '<blockquote>' . self::inline($quote) . '</blockquote>';
        }

        // A plain paragraph; single newlines become <br> like Mastodon does.
        return '<p>' . self::inline($chunk) . '</p>';
    }

    /** @param array<int, string> $lines */
    private static function allMatch(string $pattern, array $lines): bool
    {
        foreach ($lines as $line) {
            if (preg_match($pattern, $line) !== 1) {
                return false;
            }
        }

        return $lines !== [];
    }

    private static function inline(string $text): string
    {
        $html = htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
        $protected = [];
        $protect = static function (string $rendered) use (&$protected): string {
            $protected[] = $rendered;

            return self::TOKEN . (count($protected) - 1) . self::TOKEN;
        };

        // Code spans first, untouched by the rest.
        $html = preg_replace_callback('/`([^`\\n]+)`/', static function (array $m) use ($protect): string {
            return $protect('<code>' . $m[1] . '</code>');
        }, $html) ?? $html;

        // Markdown links render to real anchors before auto-linking runs,
        // so their URLs are not double-processed.
        $html = preg_replace_callback(
            '/\\[([^\\]\\n]+)\\]\\((https?:\\/\\/[^\\s)]+)\\)/',
            static function (array $m) use ($protect): string {
                return $protect('<a href="' . $m[2] . '" rel="nofollow noopener noreferrer" target="_blank">' . $m[1] . '</a>');
            },
            $html
        ) ?? $html;

        // Auto-link the remaining bare URLs (historical behaviour).
        $html = preg_replace_callback('/https?:\\/\\/[^\\s<>\\x01]+/u', static function (array $m): string {
            return self::link($m[0]);
        }, $html) ?? $html;

        // Emphasis, applied after links so URL parts are untouched.
        $html = preg_replace('/\\*\\*(.+?)\\*\\*/su', '<strong>$1</strong>', $html) ?? $html;
        $html = preg_replace('/(?<![\\w*])\\*(?!\\s)([^*\\n]+?)(?<!\\s)\\*(?![\\w*])/u', '<em>$1</em>', $html) ?? $html;
        $html = preg_replace('/(?<![\\w])__(?!_)(.+?)(?<!\\s)__(?![\\w])/su', '<strong>$1</strong>', $html) ?? $html;
        $html = preg_replace('/(?<![\\w_])_(?!\\s)([^_\\n]+?)(?<!\\s)_(?![\\w_])/u', '<em>$1</em>', $html) ?? $html;
        $html = preg_replace('/~~(.+?)~~/su', '<del>$1</del>', $html) ?? $html;

        // Newlines inside a paragraph become breaks.
        $html = str_replace("\n", '<br>', $html);

        return str_replace(
            array_map(static fn (int $i): string => self::TOKEN . $i . self::TOKEN, array_keys($protected)),
            $protected,
            $html
        );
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
