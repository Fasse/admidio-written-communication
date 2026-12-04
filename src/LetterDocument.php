<?php

namespace AdmidioPlugin\WrittenCommunication;

use Admidio\Infrastructure\Exception;
use DOMDocument;
use DOMElement;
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

final class LetterDocument
{
    private const WORD_NS = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    private const CONTENT_TYPES_NS = 'http://schemas.openxmlformats.org/package/2006/content-types';

    public static function downloadExtension(string $template): string
    {
        return in_array(strtolower(pathinfo($template, PATHINFO_EXTENSION)), array('odt', 'ott'), true) ? 'odt' : 'docx';
    }

    /** Builds a download in a private temporary file. The caller removes it after streaming it. */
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

    private static function temporaryFile(): string
    {
        $file = tempnam(sys_get_temp_dir(), 'admidio-letter-');
        if ($file === false) {
            throw new Exception('PLG_WC_DOCUMENT_ERROR');
        }
        return $file;
    }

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

    private static function parse(string $xml): DOMDocument
    {
        $document = new DOMDocument();
        if ($xml === '' || !$document->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) || $document->doctype !== null) {
            throw new Exception('PLG_WC_DOCUMENT_ERROR');
        }
        return $document;
    }

    private static function xpath(DOMDocument $document): DOMXPath
    {
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('w', self::WORD_NS);
        return $xpath;
    }

    /** @return array{DOMDocument, string|false} */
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
        foreach ($recipients as $index => $recipient) {
            if ($index > 0) {
                $paragraph = $template->createElementNS(self::WORD_NS, 'w:p');
                $run = $paragraph->appendChild($template->createElementNS(self::WORD_NS, 'w:r'));
                $break = $run->appendChild($template->createElementNS(self::WORD_NS, 'w:br'));
                $break->setAttributeNS(self::WORD_NS, 'w:type', 'page');
                $body->appendChild($paragraph);
            }

            $page = $letter->cloneNode(true);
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
