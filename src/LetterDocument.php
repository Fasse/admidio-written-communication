<?php

namespace AdmidioPlugin\WrittenCommunication;

use Admidio\Infrastructure\Exception;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use HTMLPurifier;
use HTMLPurifier_Config;
use PhpOffice\PhpWord\Element\TextRun;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\Settings;
use PhpOffice\PhpWord\Shared\Html;
use PhpOffice\PhpWord\Style\Paragraph;
use Throwable;
use ZipArchive;

/**
 * Generates downloadable Word and OpenDocument letters from templates and editor content.
 */
final class LetterDocument
{
    private const WORD_NS = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    private const CONTENT_TYPES_NS = 'http://schemas.openxmlformats.org/package/2006/content-types';

    /**
     * Choose the document extension for a generated download.
     * @param string $template The path of the selected template.
     * @return string The extension without the leading dot (docx or odt).
     */
    public static function downloadExtension(string $template): string
    {
        return in_array(strtolower(pathinfo($template, PATHINFO_EXTENSION)), array('odt', 'ott'), true) ? 'odt' : 'docx';
    }

    /**
     * Generate a document in a temporary file. The caller must delete it after use.
     * @param string $template The absolute path of the selected Word or OpenDocument template.
     * @param string $html The letter body from the editor.
     * @param array<string,string> $common Placeholder values common to all letters.
     * @param list<array<string,string>> $recipients One placeholder map per letter, including Recipient_Street.
     * @return string The absolute path of the generated document.
     * @throws Throwable If the template cannot be filled or saved.
     */
    public static function create(string $template, string $html, array $common, array $recipients): string
    {
        $openDocument = self::downloadExtension($template) === 'odt';
        [$message, $styles] = self::convertMessage($html, $openDocument);
        $output = self::temporaryFile();
        try {
            if (!copy($template, $output)) {
                throw new Exception('PLG_WC_DOCUMENT_ERROR');
            }
            $archive = new ZipArchive();
            if ($archive->open($output) !== true) {
                throw new Exception('PLG_WC_DOCUMENT_ERROR');
            }
            try {
                if ($openDocument) {
                    OpenDocumentLetter::merge($archive, $message, self::parse((string)$styles), $common, $recipients);
                } else {
                    $listIds = $styles === false ? array()
                        : DocumentNumbering::merge($archive, $message, self::parse($styles), count($recipients));
                    $xml = $archive->getFromName('word/document.xml');
                    if ($xml === false || !$archive->addFromString('word/document.xml', self::merge($xml, $message, $common, $recipients, $listIds))) {
                        throw new Exception('PLG_WC_DOCUMENT_ERROR');
                    }
                    if (strtolower(pathinfo($template, PATHINFO_EXTENSION)) === 'dotx') {
                        self::setWordDocumentContentType($archive);
                    }
                }
            } finally {
                $saved = $archive->close();
            }
            if (!$saved) {
                throw new Exception('PLG_WC_DOCUMENT_ERROR');
            }
            return $output;
        } catch (Throwable $exception) {
            unlink($output);
            throw $exception;
        }
    }

    /**
     * Reserve a file in the system temporary directory.
     * @return string The absolute path of the new file.
     * @throws Exception If a temporary file cannot be created.
     */
    private static function temporaryFile(): string
    {
        $file = tempnam(sys_get_temp_dir(), 'admidio-letter-');
        if ($file === false) {
            throw new Exception('PLG_WC_DOCUMENT_ERROR');
        }
        return $file;
    }

    /**
     * Change the main Word part's content type from DOTX to DOCX.
     * @param ZipArchive $archive The open destination package copied from the Word template.
     * @throws Exception If the template content type is invalid or cannot be updated.
     */
    private static function setWordDocumentContentType(ZipArchive $archive): void
    {
        $types = self::parse((string)$archive->getFromName('[Content_Types].xml'));
        $xpath = new DOMXPath($types);
        $xpath->registerNamespace('ct', self::CONTENT_TYPES_NS);
        $entry = $xpath->query('/ct:Types/ct:Override[@PartName="/word/document.xml"]')->item(0);
        if (!$entry instanceof DOMElement
            || $entry->getAttribute('ContentType') !== 'application/vnd.openxmlformats-officedocument.wordprocessingml.template.main+xml') {
            throw new Exception('PLG_WC_DOCUMENT_ERROR');
        }
        $entry->setAttribute('ContentType', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml');
        if (!$archive->addFromString('[Content_Types].xml', $types->saveXML())) {
            throw new Exception('PLG_WC_DOCUMENT_ERROR');
        }
    }

    /**
     * Parse an XML package part without network access or document type declarations.
     * @param string $xml The serialized XML part.
     * @return DOMDocument The parsed XML document.
     * @throws Exception If the XML is empty, invalid, or contains a document type declaration.
     */
    private static function parse(string $xml): DOMDocument
    {
        $document = new DOMDocument();
        if ($xml === '' || !$document->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) || $document->doctype !== null) {
            throw new Exception('PLG_WC_DOCUMENT_ERROR');
        }
        return $document;
    }

    /**
     * Create an XPath context for WordprocessingML.
     * @param DOMDocument $document The XML document to query.
     * @return DOMXPath The context with the Word namespace registered.
     */
    private static function xpath(DOMDocument $document): DOMXPath
    {
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('w', self::WORD_NS);
        return $xpath;
    }

    /**
     * Sanitize editor HTML and convert it into XML parts suitable for the target document format.
     * @param string $html The HTML from the letter editor.
     * @param bool $openDocument Whether to generate OpenDocument rather than Word content.
     * @return array{DOMDocument, string|false} The generated content and styles or numbering part. The second value is false when absent.
     * @throws Exception If the required libraries or generated package parts are unavailable.
     */
    private static function convertMessage(string $html, bool $openDocument): array
    {
        $autoload = dirname(__DIR__) . '/vendor/autoload.php';
        if (!is_file($autoload)) {
            throw new Exception('PLG_WC_DEPENDENCIES_MISSING');
        }
        require_once $autoload;

        // Restrict editor content to text formatting. PHPWord must never resolve media or links.
        $config = HTMLPurifier_Config::createDefault();
        $config->set('HTML.Allowed', 'p[style],div[style],span[style],br,b,strong,i,em,u,s,ul,ol,li,'
            . 'table,thead,tbody,tfoot,tr,td[colspan|rowspan],th[colspan|rowspan],h1,h2,h3');
        $config->set('CSS.AllowedProperties', array('color', 'background-color', 'text-align', 'font-weight',
            'font-style', 'font-size', 'text-decoration'));
        $config->set('Cache.DefinitionImpl', null);
        $html = (new HTMLPurifier($config))->purify($html);

        $word = new PhpWord();
        $section = $word->addSection();
        Html::addHtml($section, $html, false, false);

        // Quill's consecutive paragraphs have no vertical margins. Set them explicitly for Word templates.
        foreach ($section->getElements() as $element) {
            if ($element instanceof TextRun && ($style = $element->getParagraphStyle()) instanceof Paragraph) {
                $style->setSpaceBefore(0);
                $style->setSpaceAfter(0);
            }
        }

        $temporary = self::temporaryFile();
        try {
            $escaping = Settings::isOutputEscapingEnabled();
            Settings::setOutputEscapingEnabled(true);
            try {
                IOFactory::createWriter($word, $openDocument ? 'ODText' : 'Word2007')->save($temporary);
            } finally {
                Settings::setOutputEscapingEnabled($escaping);
            }
            $archive = new ZipArchive();
            if ($archive->open($temporary) !== true) {
                throw new Exception('PLG_WC_DOCUMENT_ERROR');
            }
            try {
                if ($openDocument) {
                    return array(self::parse((string)$archive->getFromName('content.xml')), $archive->getFromName('styles.xml'));
                }
                return array(
                    self::normalizeMessageBreaks(self::parse((string)$archive->getFromName('word/document.xml'))),
                    $archive->getFromName('word/numbering.xml')
                );
            } finally {
                $archive->close();
            }
        } finally {
            unlink($temporary);
        }
    }

    /**
     * Move inline breaks into Word runs and remove redundant breaks from empty paragraphs.
     * @param DOMDocument $message The generated Word document to update in place.
     * @return DOMDocument The updated document.
     */
    private static function normalizeMessageBreaks(DOMDocument $message): DOMDocument
    {
        $xpath = self::xpath($message);
        foreach ($xpath->query('//w:p/w:br') as $break) {
            $paragraph = $break->parentNode;
            if ($xpath->query('*[not(self::w:pPr)]', $paragraph)->length === 1) {
                // Quill's <p><br></p> represents an empty paragraph with no additional break.
                $paragraph->removeChild($break);
            } else {
                // PHPWord emits the break directly in the paragraph, but Word requires a run.
                $run = $message->createElementNS(self::WORD_NS, 'w:r');
                $paragraph->replaceChild($run, $break);
                $run->appendChild($break);
            }
        }
        return $message;
    }

    /**
     * Give a cloned letter unique bookmarks and update references within that letter.
     * @param DOMXPath $xpath The XPath context for the Word template.
     * @param DOMNode $page The cloned letter to update in place.
     * @param array<int|string,bool> $usedIds The bookmark IDs already reserved in the output.
     * @param array<string,bool> $usedNames The lowercase bookmark names already reserved in the output.
     * @param int $nextBookmark The running counter for new IDs, advanced when a bookmark is allocated.
     */
    private static function renumberBookmarks(DOMXPath $xpath, DOMNode $page, array &$usedIds, array &$usedNames,
        int &$nextBookmark): void
    {
        $ids = array();
        $names = array();
        foreach ($xpath->query('.//w:bookmarkStart', $page) as $start) {
            $oldId = $start->getAttributeNS(self::WORD_NS, 'id');
            $oldName = $start->getAttributeNS(self::WORD_NS, 'name');
            do {
                $id = (string)++$nextBookmark;
                $name = (str_starts_with($oldName, '_') ? '_' : '') . 'WCBookmark' . $id;
            } while (isset($usedIds[$id]) || isset($usedNames[strtolower($name)]));

            $ids[$oldId] = $id;
            $names[strtolower($oldName)] = $name;
            $usedIds[$id] = $usedNames[strtolower($name)] = true;
            $start->setAttributeNS(self::WORD_NS, 'w:id', $id);
            $start->setAttributeNS(self::WORD_NS, 'w:name', $name);
        }
        if ($ids === array()) {
            return;
        }

        foreach ($xpath->query('.//w:bookmarkEnd', $page) as $end) {
            $oldId = $end->getAttributeNS(self::WORD_NS, 'id');
            if (isset($ids[$oldId])) {
                $end->setAttributeNS(self::WORD_NS, 'w:id', $ids[$oldId]);
            }
        }
        foreach ($xpath->query('.//w:hyperlink[@w:anchor]', $page) as $link) {
            $anchor = strtolower($link->getAttributeNS(self::WORD_NS, 'anchor'));
            if (isset($names[$anchor])) {
                $link->setAttributeNS(self::WORD_NS, 'w:anchor', $names[$anchor]);
            }
        }
        foreach ($xpath->query('.//w:fldSimple[@w:instr]', $page) as $field) {
            $field->setAttributeNS(self::WORD_NS, 'w:instr',
                self::renameBookmarkInInstruction($field->getAttributeNS(self::WORD_NS, 'instr'), $names));
        }

        // A complex field can split its instruction across multiple runs or contain nested fields.
        $fields = array();
        foreach ($xpath->query('.//w:fldChar | .//w:instrText', $page) as $node) {
            $type = $node->getAttributeNS(self::WORD_NS, 'fldCharType');
            if ($type === 'begin') {
                $fields[] = array();
            } elseif ($fields !== array()) {
                $fieldIndex = array_key_last($fields);
                if ($type === 'separate' || $type === 'end') {
                    $parts = $fields[$fieldIndex] ?? array();
                    if ($parts !== array()) {
                        $instruction = implode('', array_map(static fn (DOMElement $part): string => $part->textContent, $parts));
                        $updated = self::renameBookmarkInInstruction($instruction, $names);
                        if ($instruction !== $updated) {
                            foreach ($parts as $index => $part) {
                                $part->textContent = $index === 0 ? $updated : '';
                            }
                            $parts[0]->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:space', 'preserve');
                        }
                    }
                    if ($type === 'separate') {
                        $fields[$fieldIndex] = null;
                    } else {
                        array_pop($fields);
                    }
                } elseif ($node->localName === 'instrText' && $fields[$fieldIndex] !== null) {
                    $fields[$fieldIndex][] = $node;
                }
            }
        }
    }

    /**
     * Rewrite the bookmark target of a supported Word field instruction.
     * @param string $instruction The complete field instruction, including its switches.
     * @param array<string,string> $names Lowercase original bookmark names mapped to new names.
     * @return string The field instruction with its target updated when applicable.
     */
    private static function renameBookmarkInInstruction(string $instruction, array $names): string
    {
        return preg_replace_callback(
            '/^(\s*(?:REF|PAGEREF|NOTEREF)\s+|\s*HYPERLINK\s+\\\\l\s+)("([^"]+)"|[^\s\\\\"]+)/i',
            static function (array $match) use ($names): string {
                $name = $names[strtolower($match[3] ?? $match[2])] ?? null;
                return $name === null ? $match[0] : $match[1] . (isset($match[3]) ? '"' . $name . '"' : $name);
            },
            $instruction
        );
    }

    /**
     * Fill the Word document body and append one copy of the letter per recipient.
     * @param string $xml The serialized Word template body part.
     * @param DOMDocument $message The converted editor content.
     * @param array<string,string> $common Placeholder values common to all letters.
     * @param list<array<string,string>> $recipients Placeholder values for each recipient.
     * @param array<int,array<int,int>> $listIds Per-recipient maps of message numbering IDs.
     * @return string The serialized Word document part for the output package.
     * @throws Exception If the Word template part is invalid or does not contain a body.
     */
    private static function merge(string $xml, DOMDocument $message, array $common, array $recipients, array $listIds): string
    {
        // Word can distribute a placeholder across several text runs in the same paragraph.
        $xml = preg_replace_callback('/\$((?:<[^>]+>)*\{)(?:(?!<\/w:p>).)*?\}/s',
            static fn (array $match): string => strip_tags($match[0]), $xml);
        $template = self::parse($xml);
        $xpath = self::xpath($template);
        $body = $xpath->query('/w:document/w:body')->item(0);
        if (!$body instanceof DOMElement) {
            throw new Exception('PLG_WC_DOCUMENT_ERROR');
        }

        $letter = $body->cloneNode(true);
        $section = $xpath->query('w:sectPr', $letter)->item(0);
        if ($section !== null) {
            $letter->removeChild($section);
        }
        while ($body->firstChild !== null) {
            $body->removeChild($body->firstChild);
        }

        $messageParts = self::xpath($message)->query('/w:document/w:body/*[not(self::w:sectPr)]');
        $messageText = implode("\n", array_map(static fn (DOMElement $part): string => $part->textContent,
            iterator_to_array($messageParts)));
        $bookmarkIds = array();
        $bookmarkNames = array();
        foreach ($xpath->query('.//w:bookmarkStart | .//w:bookmarkEnd', $letter) as $bookmark) {
            $bookmarkIds[$bookmark->getAttributeNS(self::WORD_NS, 'id')] = true;
            $bookmarkNames[strtolower($bookmark->getAttributeNS(self::WORD_NS, 'name'))] = true;
        }
        $nextBookmark = 0;
        foreach ($recipients as $index => $recipient) {
            if ($index > 0) {
                $paragraph = $template->createElementNS(self::WORD_NS, 'w:p');
                $run = $paragraph->appendChild($template->createElementNS(self::WORD_NS, 'w:r'));
                $break = $run->appendChild($template->createElementNS(self::WORD_NS, 'w:br'));
                $break->setAttributeNS(self::WORD_NS, 'w:type', 'page');
                $body->appendChild($paragraph);
            }

            $page = $letter->cloneNode(true);
            if ($index > 0) {
                self::renumberBookmarks($xpath, $page, $bookmarkIds, $bookmarkNames, $nextBookmark);
            }
            $values = array('Recipient_Address' => $recipient['Recipient_Street'], 'Communication' => $messageText)
                + $recipient + $common;
            if ($messageParts->length > 0) {
                foreach ($xpath->query('.//w:p[normalize-space(.) = "${Communication}"]', $page) as $paragraph) {
                    foreach ($messageParts as $part) {
                        $copy = $template->importNode($part, true);
                        foreach ($copy->getElementsByTagNameNS(self::WORD_NS, 'numId') as $numberId) {
                            $oldId = $numberId->getAttributeNS(self::WORD_NS, 'val');
                            $numberId->setAttributeNS(self::WORD_NS, 'w:val', (string)$listIds[$index][$oldId]);
                        }
                        $paragraph->parentNode->insertBefore($copy, $paragraph);
                    }
                    $paragraph->parentNode->removeChild($paragraph);
                }
            }
            foreach ($xpath->query('.//w:t[contains(., "$")]', $page) as $text) {
                $text->textContent = preg_replace_callback('/\$\{([^{}]+)\}/',
                    static fn (array $match): string => (string)($values[$match[1]] ?? $match[0]),
                    $text->textContent);
            }
            while ($page->firstChild !== null) {
                $body->appendChild($page->firstChild);
            }
        }
        if ($section !== null) {
            $body->appendChild($section);
        }
        return $template->saveXML();
    }
}
