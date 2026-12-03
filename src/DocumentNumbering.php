<?php

namespace AdmidioPlugin\WrittenCommunication;

use Admidio\Infrastructure\Exception;
use DOMDocument;
use DOMXPath;
use ZipArchive;

/** Import the list definitions used by the message without changing the template's numbering. */
final class DocumentNumbering
{
    private const WORD_NS = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    private const REL_NS = 'http://schemas.openxmlformats.org/package/2006/relationships';
    private const TYPES_NS = 'http://schemas.openxmlformats.org/package/2006/content-types';
    private const NUMBERING_REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/numbering';
    private const REL_PART = 'word/_rels/document.xml.rels';

    public static function merge(
        ZipArchive $archive,
        DOMDocument $message,
        DOMDocument $source,
        int $recipientCount
    ): array
    {
        $numberIds = self::xpath($message)->query('//w:numPr/w:numId');
        if ($numberIds->length === 0) {
            return array();
        }

        $relationships = self::readPart($archive, self::REL_PART, self::REL_NS, 'Relationships');
        $xpath = new DOMXPath($relationships);
        $xpath->registerNamespace('r', self::REL_NS);
        $relation = $xpath->query('/r:Relationships/r:Relationship[@Type="' . self::NUMBERING_REL . '"]')->item(0);
        if ($relation === null) {
            $id = 'rIdWrittenCommunicationNumbering';
            while ($xpath->query('/r:Relationships/r:Relationship[@Id="' . $id . '"]')->length > 0) {
                $id .= '_';
            }
            $relation = $relationships->createElementNS(self::REL_NS, 'Relationship');
            $relation->setAttribute('Id', $id);
            $relation->setAttribute('Type', self::NUMBERING_REL);
            $relation->setAttribute('Target', 'numbering.xml');
            $relationships->documentElement->appendChild($relation);
            self::writePart($archive, self::REL_PART, $relationships);
        }

        $target = $relation->getAttribute('Target');
        $path = str_starts_with($target, '/') ? substr($target, 1) : 'word/' . $target;
        if ($relation->getAttribute('TargetMode') === 'External'
            || !preg_match('~^[a-zA-Z0-9_/-]+\.xml$~D', $path)) {
            throw new Exception('PLG_WC_DOCUMENT_ERROR');
        }

        $numbering = self::readPart($archive, $path, self::WORD_NS, 'w:numbering');
        $sourceXPath = self::xpath($source);
        $targetXPath = self::xpath($numbering);
        $nextAbstractId = self::nextId($targetXPath, '//w:abstractNum', 'abstractNumId');
        $nextNumberId = self::nextId($targetXPath, '//w:num', 'numId');
        $firstNumber = $targetXPath->query('/w:numbering/w:num')->item(0);
        $abstractIds = array();

        foreach ($sourceXPath->query('/w:numbering/w:abstractNum') as $definition) {
            $copy = $numbering->importNode($definition, true);
            $abstractIds[$definition->getAttributeNS(self::WORD_NS, 'abstractNumId')] = $nextAbstractId;
            $copy->setAttributeNS(self::WORD_NS, 'w:abstractNumId', (string)$nextAbstractId++);
            $numbering->documentElement->insertBefore($copy, $firstNumber);
        }

        $recipientIds = array();
        $sourceNumbers = $sourceXPath->query('/w:numbering/w:num');
        for ($recipient = 0; $recipient < $recipientCount; $recipient++) {
            // A fresh instance restarts ordered lists in each letter.
            foreach ($sourceNumbers as $definition) {
                $copy = $numbering->importNode($definition, true);
                $abstractId = $copy->getElementsByTagNameNS(self::WORD_NS, 'abstractNumId')->item(0);
                $recipientIds[$recipient][$definition->getAttributeNS(self::WORD_NS, 'numId')] = $nextNumberId;
                $copy->setAttributeNS(self::WORD_NS, 'w:numId', (string)$nextNumberId++);
                $newAbstractId = $abstractIds[$abstractId->getAttributeNS(self::WORD_NS, 'val')];
                $abstractId->setAttributeNS(self::WORD_NS, 'w:val', (string)$newAbstractId);
                $numbering->documentElement->appendChild($copy);
            }
        }
        self::writePart($archive, $path, $numbering);

        $types = self::readPart($archive, '[Content_Types].xml', self::TYPES_NS, 'Types');
        $xpath = new DOMXPath($types);
        $xpath->registerNamespace('t', self::TYPES_NS);
        if ($xpath->query('/t:Types/t:Override[@PartName="/' . $path . '"]')->length === 0) {
            $override = $types->createElementNS(self::TYPES_NS, 'Override');
            $override->setAttribute('PartName', '/' . $path);
            $override->setAttribute('ContentType', 'application/vnd.openxmlformats-officedocument.wordprocessingml.numbering+xml');
            $types->documentElement->appendChild($override);
            self::writePart($archive, '[Content_Types].xml', $types);
        }
        return $recipientIds;
    }

    private static function xpath(DOMDocument $document): DOMXPath
    {
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('w', self::WORD_NS);
        return $xpath;
    }

    private static function nextId(DOMXPath $xpath, string $query, string $attribute): int
    {
        $next = 1;
        foreach ($xpath->query($query) as $element) {
            $next = max($next, (int)$element->getAttributeNS(self::WORD_NS, $attribute) + 1);
        }
        return $next;
    }

    private static function readPart(ZipArchive $archive, string $path, string $namespace, string $root): DOMDocument
    {
        $document = new DOMDocument();
        $xml = $archive->getFromName($path);
        if ($xml === false) {
            $document->appendChild($document->createElementNS($namespace, $root));
        } elseif ($xml === '' || !$document->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)
            || $document->doctype !== null) {
            throw new Exception('PLG_WC_DOCUMENT_ERROR');
        }
        return $document;
    }

    private static function writePart(ZipArchive $archive, string $path, DOMDocument $document): void
    {
        if (!$archive->addFromString($path, $document->saveXML())) {
            throw new Exception('PLG_WC_DOCUMENT_ERROR');
        }
    }
}
