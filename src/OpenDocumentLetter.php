<?php

namespace AdmidioPlugin\WrittenCommunication;

use Admidio\Infrastructure\Exception;
use DOMDocument;
use DOMElement;
use DOMXPath;
use ZipArchive;

/** Fills an OpenDocument file while preserving its page styles and other package parts. */
final class OpenDocumentLetter
{
    private const OFFICE = 'urn:oasis:names:tc:opendocument:xmlns:office:1.0';
    private const TEXT = 'urn:oasis:names:tc:opendocument:xmlns:text:1.0';
    private const STYLE = 'urn:oasis:names:tc:opendocument:xmlns:style:1.0';
    private const FO = 'urn:oasis:names:tc:opendocument:xmlns:xsl-fo-compatible:1.0';
    private const MANIFEST = 'urn:oasis:names:tc:opendocument:xmlns:manifest:1.0';
    private const TEMPLATE_TYPE = 'application/vnd.oasis.opendocument.text-template';
    private const DOCUMENT_TYPE = 'application/vnd.oasis.opendocument.text';

    public static function merge(ZipArchive $archive, DOMDocument $message, DOMDocument $messageStyles,
        array $common, array $recipients): void
    {
        if (!in_array($archive->getFromName('mimetype'), array(self::TEMPLATE_TYPE, self::DOCUMENT_TYPE), true)) {
            throw new Exception('PLG_WC_DOCUMENT_ERROR');
        }
        $template = self::loadPart($archive, 'content.xml');
        $manifest = self::loadPart($archive, 'META-INF/manifest.xml');
        $entry = self::xpath($manifest)->query('/manifest:manifest/manifest:file-entry[@manifest:full-path="/"]')->item(0);
        $xpath = self::xpath($template);
        $body = $xpath->query('/office:document-content/office:body/office:text')->item(0);
        if (!$body instanceof DOMElement || !$entry instanceof DOMElement) {
            throw new Exception('PLG_WC_DOCUMENT_ERROR');
        }

        $automaticStyles = $xpath->query('/office:document-content/office:automatic-styles')->item(0);
        if ($automaticStyles === null) {
            $automaticStyles = $template->documentElement->insertBefore(
                $template->createElementNS(self::OFFICE, 'office:automatic-styles'), $body->parentNode);
        }
        $prefix = 'WC' . bin2hex(random_bytes(6)) . '_';
        $messageParts = self::importMessage($message, $messageStyles, $automaticStyles, $prefix);
        $messageText = implode("\n", array_map(static fn (DOMElement $part): string => $part->textContent, $messageParts));

        $letter = $template->createDocumentFragment();
        foreach ($xpath->query('./*[not(self::text:sequence-decls or self::text:user-field-decls or self::text:variable-decls'
            . ' or self::text:dde-connection-decls or self::text:tracked-changes or self::office:forms)]', $body) as $part) {
            $letter->appendChild($part);
        }

        $breakStyleName = $prefix . 'PageBreak';
        if (count($recipients) > 1) {
            $style = $automaticStyles->appendChild($template->createElementNS(self::STYLE, 'style:style'));
            $style->setAttributeNS(self::STYLE, 'style:name', $breakStyleName);
            $style->setAttributeNS(self::STYLE, 'style:family', 'paragraph');
            $properties = $style->appendChild($template->createElementNS(self::STYLE, 'style:paragraph-properties'));
            $properties->setAttributeNS(self::FO, 'fo:break-after', 'page');
            $properties->setAttributeNS(self::FO, 'fo:line-height', '1pt');
        }

        foreach ($recipients as $index => $recipient) {
            if ($index > 0) {
                $break = $body->appendChild($template->createElementNS(self::TEXT, 'text:p'));
                $break->setAttributeNS(self::TEXT, 'text:style-name', $breakStyleName);
            }
            $page = $letter->cloneNode(true);
            $values = array('Recipient_Address' => $recipient['Recipient_Street'], 'Communication' => $messageText)
                + $recipient + $common;

            foreach ($xpath->query('.//text:p | .//text:h', $page) as $paragraph) {
                if ($messageParts !== array() && trim($paragraph->textContent) === '${Communication}') {
                    foreach ($messageParts as $part) {
                        $paragraph->parentNode->insertBefore($part->cloneNode(true), $paragraph);
                    }
                    $paragraph->parentNode->removeChild($paragraph);
                } else {
                    self::replacePlaceholders($xpath, $paragraph, $values);
                }
            }
            $body->appendChild($page);
        }

        $entry->setAttributeNS(self::MANIFEST, 'manifest:media-type', self::DOCUMENT_TYPE);
        if (!$archive->addFromString('mimetype', self::DOCUMENT_TYPE)
            || !$archive->setCompressionName('mimetype', ZipArchive::CM_STORE)
            || !$archive->addFromString('content.xml', $template->saveXML())
            || !$archive->addFromString('META-INF/manifest.xml', $manifest->saveXML())) {
            throw new Exception('PLG_WC_DOCUMENT_ERROR');
        }
    }

    /** @return list<DOMElement> */
    private static function importMessage(DOMDocument $message, DOMDocument $messageStyles,
        DOMElement $automaticStyles, string $prefix): array
    {
        $xpath = self::xpath($message);
        $section = $xpath->query('/office:document-content/office:body/office:text/text:section')->item(0);
        if (!$section instanceof DOMElement) {
            throw new Exception('PLG_WC_DOCUMENT_ERROR');
        }

        $styles = array_merge(iterator_to_array($xpath->query('/office:document-content/office:automatic-styles'
            . '/*[@style:name and not(@style:name="PB" or @style:name="SB1")]')),
            iterator_to_array(self::xpath($messageStyles)->query('/office:document-styles/office:styles/text:list-style')));
        $names = array();
        foreach ($styles as $style) {
            $name = $style->getAttributeNS(self::STYLE, 'name');
            $names[$name] = $prefix . $name;
            $style->setAttributeNS(self::STYLE, 'style:name', $names[$name]);
        }

        // PHPWord writes an HTML break as an empty paragraph inside its containing paragraph.
        foreach ($xpath->query('.//text:p/text:p[not(node())]', $section) as $break) {
            $paragraph = $break->parentNode;
            if ($paragraph->childNodes->length === 1) {
                $paragraph->removeChild($break);
            } else {
                $paragraph->replaceChild($message->createElementNS(self::TEXT, 'text:line-break'), $break);
            }
        }

        $parts = iterator_to_array($xpath->query('./*[not(self::text:p[@text:style-name="SB1"])]', $section));
        $document = $automaticStyles->ownerDocument;
        foreach ($styles as $style) {
            self::renameStyleReferences(self::xpath($style->ownerDocument), $style, $names);
            $automaticStyles->appendChild($document->importNode($style, true));
        }

        $imported = array();
        foreach ($parts as $part) {
            self::renameStyleReferences($xpath, $part, $names);
            $previous = end($imported);
            if ($part->localName === 'list' && $previous instanceof DOMElement && $previous->localName === 'list'
                && $part->getAttributeNS(self::TEXT, 'style-name') === $previous->getAttributeNS(self::TEXT, 'style-name')) {
                // PHPWord writes each item as a separate list. Keep adjacent items in one list.
                foreach ($xpath->query('./text:list-item', $part) as $item) {
                    $previous->appendChild($document->importNode($item, true));
                }
            } else {
                $imported[] = $document->importNode($part, true);
            }
        }
        return $imported;
    }

    private static function renameStyleReferences(DOMXPath $xpath, DOMElement $element, array $names): void
    {
        foreach ($xpath->query('descendant-or-self::*/@*', $element) as $attribute) {
            if (str_ends_with($attribute->localName, 'style-name') && isset($names[$attribute->value])) {
                $attribute->value = $names[$attribute->value];
            }
        }
    }

    private static function replacePlaceholders(DOMXPath $xpath, DOMElement $paragraph, array $values): void
    {
        // Use the original text offsets so a placeholder split over a styled span can still be replaced.
        $text = '';
        $nodes = array();
        foreach ($xpath->query('.//text()', $paragraph) as $node) {
            $nodes[] = array($node, strlen($text), strlen($node->data));
            $text .= $node->data;
        }
        preg_match_all('/\$\{([^{}]+)\}/', $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach (array_reverse($matches) as [[$marker, $start], [$name]]) {
            if (!isset($values[$name])) {
                continue;
            }
            $end = $start + strlen($marker);
            foreach ($nodes as [$node, $offset, $length]) {
                if ($offset >= $end || $offset + $length <= $start) {
                    continue;
                }
                $from = max(0, $start - $offset);
                $to = min($length, $end - $offset);
                $replacement = $offset <= $start ? (string)$values[$name] : '';
                $node->data = substr_replace($node->data, $replacement, $from, $to - $from);
            }
        }
    }

    private static function loadPart(ZipArchive $archive, string $part): DOMDocument
    {
        $xml = $archive->getFromName($part);
        $document = new DOMDocument();
        if ($xml === false || $xml === '' || !$document->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)
            || $document->doctype !== null) {
            throw new Exception('PLG_WC_DOCUMENT_ERROR');
        }
        return $document;
    }

    private static function xpath(DOMDocument $document): DOMXPath
    {
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('office', self::OFFICE);
        $xpath->registerNamespace('text', self::TEXT);
        $xpath->registerNamespace('style', self::STYLE);
        $xpath->registerNamespace('manifest', self::MANIFEST);
        return $xpath;
    }
}
