<?php

declare(strict_types=1);

namespace ERCHub;

/** Shared allowlisted rich text for notices and selection-based text editors. */
final class FormattedText
{
    public static function html(string $rawHtml, bool $allowSizing = true, bool $allowLinks = true): string
    {
        $document = new \DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        try {
            if (!$document->loadHTML('<!DOCTYPE html><html><head><meta charset="utf-8"></head><body><div id="formatted-text-root">'
                . $rawHtml . '</div></body></html>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET)) return '';
            $root = $document->getElementById('formatted-text-root');
            if (!$root) return '';
            self::cleanNode($root, $allowSizing, $allowLinks);
            $html = '';
            foreach ($root->childNodes as $child) $html .= $document->saveHTML($child);
            return trim($html);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private static function cleanNode(\DOMNode $parent, bool $sizing, bool $links): void
    {
        $allowed = ['p', 'div', 'br', 'strong', 'b', 'em', 'i', 'u', 'ul', 'ol', 'li', 'blockquote', 'span', 'font'];
        if ($sizing) $allowed = [...$allowed, 'h3', 'h4'];
        if ($links) $allowed[] = 'a';
        $discard = ['script', 'style', 'iframe', 'object', 'embed', 'svg', 'math', 'template'];
        foreach (iterator_to_array($parent->childNodes) as $child) {
            if ($child->nodeType === XML_TEXT_NODE) continue;
            if (!$child instanceof \DOMElement || in_array(strtolower($child->tagName), $discard, true)) {
                $parent->removeChild($child);
                continue;
            }
            $tag = strtolower($child->tagName);
            if (!in_array($tag, $allowed, true)) {
                self::cleanNode($child, $sizing, $links);
                while ($child->firstChild) $parent->insertBefore($child->firstChild, $child);
                $parent->removeChild($child);
                continue;
            }
            $href = $child->getAttribute('href');
            $style = $child->getAttribute('style');
            $align = strtolower(trim($child->getAttribute('align')));
            $colour = $child->getAttribute('color');
            $fontSize = $child->getAttribute('size');
            while ($child->attributes->length) $child->removeAttributeNode($child->attributes->item(0));
            if (in_array($align, ['left', 'center', 'right'], true)) $style .= ';text-align:' . $align;
            $allowTextStyles = in_array($tag, ['p', 'div', 'h3', 'h4', 'blockquote', 'li', 'span'], true);
            $safeStyle = self::style($style, $sizing, $allowTextStyles);
            if ($safeStyle !== '') {
                $child->setAttribute('style', $safeStyle);
            }
            if ($tag === 'font') {
                if (preg_match('/^#[0-9a-f]{6}$/iD', $colour)) $child->setAttribute('color', strtolower($colour));
                if ($sizing && in_array($fontSize, ['2', '3', '4', '5'], true)) $child->setAttribute('size', $fontSize);
            }
            if ($tag === 'a') {
                $href = trim(html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                if (preg_match('#^(https?://|mailto:)#i', $href)) {
                    $child->setAttribute('href', $href);
                    $child->setAttribute('rel', 'noopener noreferrer');
                    if (preg_match('#^https?://#i', $href)) $child->setAttribute('target', '_blank');
                }
            }
            self::cleanNode($child, $sizing, $links);
        }
    }

    private static function style(string $style, bool $sizing, bool $allowTextStyles): string
    {
        $safe = [];
        foreach (explode(';', $style) as $declaration) {
            [$property, $value] = array_pad(explode(':', $declaration, 2), 2, '');
            $property = strtolower(trim($property));
            $value = strtolower(trim($value));
            // The browser can move a neighbouring colour onto a bold, italic or linked run.
            if (!$allowTextStyles && $property !== 'color') continue;
            if ($property === 'color' && ($colour = self::colour($value)) !== null) $safe['color'] = $colour;
            elseif ($property === 'text-align' && in_array($value, ['left', 'center', 'right'], true)) $safe['text-align'] = $value;
            elseif ($property === 'font-weight' && in_array($value, ['bold', '700', '800'], true)) $safe['font-weight'] = 'bold';
            elseif (!$sizing && $property === 'font-weight' && in_array($value, ['normal', '400'], true)) $safe['font-weight'] = 'normal';
            elseif ($property === 'font-style' && ($value === 'italic' || (!$sizing && $value === 'normal'))) $safe['font-style'] = $value;
            elseif (in_array($property, ['text-decoration', 'text-decoration-line'], true)
                && ($value === 'underline' || (!$sizing && $value === 'none'))) $safe['text-decoration'] = $value;
            elseif ($sizing && $property === 'font-size' && preg_match('/^(1[2-9]|2[0-4])px$/D', $value)) $safe['font-size'] = $value;
        }
        return implode(';', array_map(static fn (string $name, string $value): string => $name . ':' . $value, array_keys($safe), array_values($safe)));
    }

    private static function colour(string $value): ?string
    {
        if (preg_match('/^#[0-9a-f]{6}$/D', $value)) return $value;
        // Splitting a colour selection can convert the surrounding colours to RGB.
        if (!preg_match('/^rgb\(\s*(\d{1,3})\s*,\s*(\d{1,3})\s*,\s*(\d{1,3})\s*\)$/D', $value, $match)) return null;
        [$red, $green, $blue] = array_map('intval', array_slice($match, 1));
        return max($red, $green, $blue) <= 255 ? sprintf('#%02x%02x%02x', $red, $green, $blue) : null;
    }

    public static function text(string $html): string
    {
        $html = preg_replace('#<(?:br\s*/?|/(?:p|div|h3|h4|li|blockquote))\s*>#i', "\n", $html);
        $text = html_entity_decode(strip_tags((string) $html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace("\u{00A0}", ' ', $text);
        $text = (string) preg_replace("/[ \t]+\n/", "\n", $text);
        return trim((string) preg_replace("/\n{3,}/", "\n\n", $text));
    }

    public static function plainHtml(string $text): string
    {
        $text = trim((string) preg_replace("/\r\n?/", "\n", $text));
        return implode('', array_map(static fn (string $part): string => '<p>'
            . nl2br(htmlspecialchars(trim($part), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), false) . '</p>', preg_split('/\n{2,}/', $text) ?: [$text]));
    }
}
