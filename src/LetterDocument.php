<?php

namespace AdmidioPlugin\WrittenCommunication;

use Admidio\Infrastructure\Exception;
use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPWord;
use PHPWord_IOFactory;
use simple_html_dom;
use Throwable;
use ZipArchive;

final class LetterDocument
{
    private const WORD_NS = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    /** Builds a download in a private temporary file. The caller removes it after streaming it. */
    public static function create(string $template, string $html, array $common, array $recipients): string
    {
        // The bundled converter emits PHP deprecation notices on newer PHP versions.
        $errorReporting = error_reporting();
        error_reporting($errorReporting & ~E_DEPRECATED);
        try {
            $message = self::convertMessage($html);
        } finally {
            error_reporting($errorReporting);
        }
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
                $xml = $archive->getFromName('word/document.xml');
                if ($xml === false || !$archive->addFromString('word/document.xml', self::merge($xml, $message, $common, $recipients))) {
                    throw new Exception('PLG_WC_DOCUMENT_ERROR');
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

    private static function convertMessage(string $html): DOMDocument
    {
        $classes = dirname(__DIR__) . '/classes/';
        require_once $classes . 'PHPWord.php';
        require_once $classes . 'simplehtmldom/simple_html_dom.php';
        require_once $classes . 'htmltodocx_converter/h2d_htmlconverter.php';
        require_once $classes . 'styles.inc';

        $word = new PHPWord();
        $section = $word->createSection();
        $styles = readStyleArray();
        // The text editor accepts formatted text. Media cannot be fetched by the converter.
        $html = strip_tags($html, '<p><div><span><br><b><strong><i><em><u><s><ul><ol><li><table><tr><td><th><h1><h2><h3>');
        $html = preg_replace_callback('/<span style="color:\s*#([0-9a-f]{6});?">/i', static function (array $match) use (&$styles): string {
            $class = 'color-' . $match[1];
            $styles['classes'][$class] = array('color' => strtoupper($match[1]));
            return '<span class="' . $class . '">';
        }, $html);

        $dom = new simple_html_dom();
        $dom->load('<body>' . $html . '</body>');
        $state = array(
            'phpwordObject' => &$word,
            'current_style' => array('size' => '11'),
            'parents' => array('body'),
            'list_depth' => 0,
            'context' => 'section',
            'pseudo_list' => true,
            'pseudo_list_indicator_font_name' => 'Wingdings',
            'pseudo_list_indicator_font_size' => '7',
            'pseudo_list_indicator_character' => 'l ',
            'table_allowed' => true,
            'treat_div_as_paragraph' => true,
            'style_sheet' => $styles
        );
        try {
            htmltodocx_insert_html($section, $dom->find('body', 0)->nodes ?? array(), $state);
        } finally {
            $dom->clear();
        }

        $temporary = self::temporaryFile();
        try {
            PHPWord_IOFactory::createWriter($word, 'Word2007')->save($temporary);
            $archive = new ZipArchive();
            if ($archive->open($temporary) !== true) {
                throw new Exception('PLG_WC_DOCUMENT_ERROR');
            }
            try {
                return self::parse((string)$archive->getFromName('word/document.xml'));
            } finally {
                $archive->close();
            }
        } finally {
            unlink($temporary);
        }
    }

    private static function merge(string $xml, DOMDocument $message, array $common, array $recipients): string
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
            $values = array('Recipient_Address' => $recipient['Recipient_Street'], 'Communication' => $messageText) + $recipient + $common;
            if ($messageParts->length > 0) {
                foreach ($xpath->query('.//w:p[normalize-space(.) = "${Communication}"]', $page) as $paragraph) {
                    foreach ($messageParts as $part) {
                        $paragraph->parentNode->insertBefore($template->importNode($part, true), $paragraph);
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
