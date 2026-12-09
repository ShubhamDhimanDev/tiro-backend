<?php

namespace App\Support;

/**
 * Text clean-up for catalogue content that arrives from supplier/WooCommerce
 * exports.
 */
final class CatalogText
{
    /**
     * Turns a raw product description into plain text, one paragraph per
     * line break, with paragraphs separated by a blank line ("\n\n").
     *
     * Supplier exports store line breaks as the two literal characters
     * backslash + `n` (not a real newline), and may carry HTML tags, HTML
     * entities, non-breaking spaces and runs of whitespace. All of those are
     * normalised here. Returns null when nothing readable is left.
     */
    public static function cleanDescription(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $text = str_replace(['\r\n', '\n', '\r'], "\n", $raw);
        $text = (string) preg_replace('~<\s*br\s*/?\s*>|</\s*(?:p|div|li|h[1-6])\s*>~i', "\n", $text);
        $text = strip_tags($text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5);
        $text = str_replace("\u{00A0}", ' ', $text);

        $paragraphs = [];
        foreach (preg_split('/\R+/u', $text) ?: [] as $line) {
            $line = trim((string) preg_replace('/\s+/u', ' ', $line));
            if ($line !== '') {
                $paragraphs[] = $line;
            }
        }

        return $paragraphs === [] ? null : implode("\n\n", $paragraphs);
    }
}
