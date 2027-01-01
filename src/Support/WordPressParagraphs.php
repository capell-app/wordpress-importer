<?php

declare(strict_types=1);

namespace Capell\WordPressImporter\Support;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;

/**
 * The classic editor stores a text without paragraphs: a blank line starts a new one, and WordPress adds the tags when it
 * shows the page. An export holds the text as it was stored, so the tags are added here.
 */
final class WordPressParagraphs
{
    /** Elements that stand between paragraphs and never inside one. */
    private const array BLOCKS = [
        'address', 'article', 'aside', 'audio', 'blockquote', 'center', 'details', 'div', 'dl', 'embed', 'fieldset',
        'figure', 'footer', 'form', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header', 'hr', 'iframe', 'main', 'nav',
        'noscript', 'object', 'ol', 'p', 'pre', 'script', 'section', 'style', 'table', 'ul', 'video',
    ];

    /** Blocks that hold paragraphs of their own. */
    private const array CONTAINERS = ['article', 'aside', 'blockquote', 'center', 'div', 'main', 'section'];

    public static function add(string $html): string
    {
        $html = str_replace(["\r\n", "\r"], "\n", $html);

        if (! str_contains($html, "\n")) {
            return $html;
        }

        $document = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML(
            '<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body>' . $html . '</body></html>',
            LIBXML_HTML_NODEFDTD | LIBXML_NONET,
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $body = $document->getElementsByTagName('body')->item(0);

        if (! $body instanceof DOMElement) {
            return $html;
        }

        self::addIn($body);
        $result = '';

        foreach ($body->childNodes as $node) {
            $result .= (string) $document->saveHTML($node);
        }

        return trim($result);
    }

    private static function addIn(DOMElement $parent): void
    {
        $paragraph = null;

        foreach (iterator_to_array($parent->childNodes) as $node) {
            if (self::isBlock($node)) {
                $paragraph = null;

                if ($node instanceof DOMElement && in_array(strtolower($node->tagName), self::CONTAINERS, true) && self::hasBlankLine($node)) {
                    self::addIn($node);
                }

                continue;
            }

            if (! $node instanceof DOMText) {
                $paragraph ??= self::openBefore($parent, $node);
                $paragraph->appendChild($node);

                continue;
            }

            $endsHere = ! $node->nextSibling instanceof DOMNode || self::isBlock($node->nextSibling);
            $text = $endsHere ? rtrim($node->data) : $node->data;

            foreach (preg_split('/[ \t]*\n[ \t]*\n\s*/', $text) ?: [] as $index => $part) {
                if ($index > 0) {
                    $paragraph = null;
                }

                if (! $paragraph instanceof DOMElement) {
                    $part = ltrim($part);

                    if ($part === '') {
                        continue;
                    }

                    $paragraph = self::openBefore($parent, $node);
                }

                self::appendLines($paragraph, $part);
            }

            $parent->removeChild($node);
        }
    }

    private static function openBefore(DOMElement $parent, DOMNode $node): DOMElement
    {
        $paragraph = new DOMElement('p');
        $parent->insertBefore($paragraph, $node);

        return $paragraph;
    }

    private static function appendLines(DOMElement $paragraph, string $text): void
    {
        foreach (explode("\n", $text) as $index => $line) {
            if ($index > 0) {
                $paragraph->appendChild(new DOMElement('br'));
            }

            if ($line !== '') {
                $paragraph->appendChild(new DOMText($line));
            }
        }
    }

    private static function isBlock(DOMNode $node): bool
    {
        return $node instanceof DOMElement && in_array(strtolower($node->tagName), self::BLOCKS, true);
    }

    private static function hasBlankLine(DOMElement $element): bool
    {
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMText && preg_match('/\n[ \t]*\n/', $child->data) === 1) {
                return true;
            }
        }

        return false;
    }
}
