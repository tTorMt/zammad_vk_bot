<?php

declare(strict_types=1);

namespace ZammadVkBot\Zammad;

/**
 * Преобразует HTML-тело статьи Zammad в простой текст для сообщения VK.
 *
 * VK не понимает HTML, поэтому теги превращаются в переносы строк и маркеры списков,
 * ссылки сохраняются как «текст (url)», сущности раскрываются. Для plain-сообщений
 * текст возвращается без изменений.
 */
final class HtmlToVkTextConverter
{
    private const BLOCK_TAGS = [
        'address', 'article', 'aside', 'blockquote', 'div', 'dl', 'dt', 'dd',
        'fieldset', 'figcaption', 'figure', 'footer', 'form', 'h1', 'h2', 'h3',
        'h4', 'h5', 'h6', 'header', 'main', 'nav', 'ol', 'p', 'pre', 'section',
        'table', 'tr', 'ul',
    ];

    private const SKIP_TAGS = ['head', 'noscript', 'script', 'style', 'title'];

    public function convert(string $body, string $contentType = 'plain'): string
    {
        if (!str_contains(strtolower($contentType), 'html')) {
            return $body;
        }

        if (trim($body) === '') {
            return '';
        }

        $text = $this->htmlToText($body);

        return $this->normalize($text);
    }

    private function htmlToText(string $html): string
    {
        if (!class_exists(\DOMDocument::class)) {
            return $this->fallback($html);
        }

        $previous = libxml_use_internal_errors(true);
        try {
            $document = new \DOMDocument('1.0', 'UTF-8');
            $loaded = $document->loadHTML(
                '<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>' . $html . '</body></html>',
                LIBXML_NOERROR | LIBXML_NOWARNING,
            );
            if (!$loaded) {
                return $this->fallback($html);
            }

            $body = $document->getElementsByTagName('body')->item(0);

            return $body !== null ? $this->renderChildren($body) : $document->textContent;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private function renderChildren(\DOMNode $node): string
    {
        $result = '';
        foreach ($node->childNodes as $child) {
            $result .= $this->renderNode($child);
        }

        return $result;
    }

    private function renderNode(\DOMNode $node): string
    {
        if ($node->nodeType === XML_TEXT_NODE || $node->nodeType === XML_CDATA_SECTION_NODE) {
            return (string) $node->nodeValue;
        }

        if (!$node instanceof \DOMElement) {
            return $node->hasChildNodes() ? $this->renderChildren($node) : '';
        }

        $tag = strtolower($node->nodeName);
        if (in_array($tag, self::SKIP_TAGS, true)) {
            return '';
        }

        return match ($tag) {
            'br', 'hr' => "\n",
            'li' => '- ' . trim($this->renderChildren($node)) . "\n",
            'td', 'th' => $this->renderChildren($node) . ' ',
            'a' => $this->renderLink($node),
            'img' => $this->renderImage($node),
            default => $this->renderChildren($node) . (in_array($tag, self::BLOCK_TAGS, true) ? "\n" : ''),
        };
    }

    private function renderLink(\DOMElement $node): string
    {
        $label = trim($this->renderChildren($node));
        $href = trim($node->getAttribute('href'));

        if ($href === '') {
            return $label;
        }
        if ($label === '') {
            return $href;
        }
        if ($label === $href || str_contains($label, $href)) {
            return $label;
        }

        return $label . ' (' . $href . ')';
    }

    private function renderImage(\DOMElement $node): string
    {
        $alt = trim($node->getAttribute('alt'));
        $src = trim($node->getAttribute('src'));
        if (!preg_match('~^https?://~i', $src)) {
            // data:, cid: и относительные пути в VK бесполезны, а base64 может раздуть текст сверх лимита
            $src = '';
        }

        if ($alt !== '') {
            return $src !== '' && !str_contains($alt, $src) ? $alt . ' (' . $src . ')' : $alt;
        }

        return $src;
    }

    private function normalize(string $text): string
    {
        $text = str_replace(["\r\n", "\r", "\xC2\xA0"], ["\n", "\n", ' '], $text);
        $lines = explode("\n", $text);
        foreach ($lines as $i => $line) {
            $line = (string) preg_replace('/[ \t]+/u', ' ', $line);
            $lines[$i] = trim($line);
        }

        $text = implode("\n", $lines);
        $text = (string) preg_replace("/\n{3,}/u", "\n\n", $text);

        return trim($text);
    }

    private function fallback(string $html): string
    {
        $html = (string) preg_replace('~<(script|style|head|title)\b[^>]*>.*?</\1>~is', '', $html);
        $html = (string) preg_replace('~<br\s*/?>~i', "\n", $html);
        $html = (string) preg_replace('~<li\b[^>]*>~i', "- ", $html);
        $html = (string) preg_replace('~</?(?:p|div|li|tr|h[1-6]|blockquote|ul|ol|table|pre)\b[^>]*>~i', "\n", $html);
        $html = strip_tags($html);
        $html = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return $this->normalize($html);
    }
}
