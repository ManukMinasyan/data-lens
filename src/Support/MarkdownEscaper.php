<?php

declare(strict_types=1);

namespace Padmission\DataLens\Support;

class MarkdownEscaper
{
    /**
     * Escape HTML and Markdown control characters for inline/single-line contexts
     * (e.g. headings, report names, recipient names) and collapse line breaks so
     * user-controlled text cannot inject Markdown links, images, or block elements.
     */
    public static function escapeInline(?string $text): string
    {
        if ($text === null || $text === '') {
            return '';
        }

        $singleLine = preg_replace('/[\r\n]+/', ' ', $text) ?? $text;

        return self::escapeText($singleLine);
    }

    /**
     * Escape HTML and Markdown control characters for multi-line plain-text body
     * content, preserving line breaks as <br /> without allowing Markdown injection.
     */
    public static function escapeBody(?string $text): string
    {
        if ($text === null || $text === '') {
            return '';
        }

        $escaped = self::escapeText($text);
        $normalized = str_replace(["\r\n", "\r"], "\n", $escaped);

        return str_replace("\n", "<br />\n", $normalized);
    }

    private static function escapeText(string $text): string
    {
        // Escape Markdown syntax characters first, then HTML entities so neither
        // raw HTML nor CommonMark links/images/formatting can be injected.
        $escapedMarkdown = str_replace(
            ['\\', '[', ']', '(', ')', '*', '_', '`', '#', '~', '!'],
            ['\\\\', '\\[', '\\]', '\\(', '\\)', '\\*', '\\_', '\\`', '\\#', '\\~', '\\!'],
            $text,
        );

        return e($escapedMarkdown);
    }
}
