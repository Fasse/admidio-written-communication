<?php

namespace AdmidioPlugin\WrittenCommunication\Tests;

use AdmidioPlugin\WrittenCommunication\DocumentNumbering;
use AdmidioPlugin\WrittenCommunication\LetterDocument;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use ZipArchive;

require_once dirname(__DIR__, 2) . '/src/DocumentNumbering.php';
require_once dirname(__DIR__, 2) . '/src/LetterDocument.php';

final class LetterDocumentTest extends TestCase
{
    /** @dataProvider demoTemplates */
    public function testRendersRichTextForEachRecipient(string $template): void
    {
        $output = LetterDocument::create(
            $template,
            '<p><strong>Message &amp; Grüße</strong></p><ol><li>Numbered</li></ol><ul><li>Bullet</li></ul>'
            . '<table><tr><td>Table text</td></tr></table>',
            array('Subject' => 'Subject & <test>'),
            array(
                array('Recipient_Street' => 'First street', 'Recipient_Name' => 'One & Two'),
                array('Recipient_Street' => 'Second street', 'Recipient_Name' => 'Three')
            )
        );
        try {
            $archive = new ZipArchive();
            self::assertTrue($archive->open($output));
            $document = self::readXml($archive, 'word/document.xml');
            $numbering = self::readXml($archive, 'word/numbering.xml');
            $archive->close();

            self::assertStringContainsString('One & Two', $document->evaluate('string(/w:document/w:body)'));
            self::assertStringContainsString('Three', $document->evaluate('string(/w:document/w:body)'));
            self::assertSame(2, $document->query('//w:r[w:rPr/w:b]/w:t[text()="Message & Grüße"]')->length);
            self::assertSame(2, $document->query('//w:tbl//w:t[text()="Table text"]')->length);
            self::assertGreaterThanOrEqual(1, $document->query('//w:br[@w:type="page"]')->length);

            foreach (array('Numbered' => 'decimal', 'Bullet' => 'bullet') as $text => $format) {
                $listIds = array();
                foreach ($document->query('//w:p[w:r/w:t[text()="' . $text . '"]]/w:pPr/w:numPr/w:numId') as $numberId) {
                    $id = (int)$numberId->getAttribute('w:val');
                    $listIds[] = $id;
                    $abstractId = (int)$numbering->evaluate('string(//w:num[@w:numId="' . $id . '"]/w:abstractNumId/@w:val)');
                    self::assertSame($format, $numbering->evaluate(
                        'string(//w:abstractNum[@w:abstractNumId="' . $abstractId . '"]/w:lvl[@w:ilvl="0"]/w:numFmt/@w:val)'
                    ));
                }
                self::assertCount(2, array_unique($listIds), 'Each recipient must get a separate list instance.');
            }
        } finally {
            unlink($output);
        }
    }

    private static function readXml(ZipArchive $archive, string $part): DOMXPath
    {
        $document = new DOMDocument();
        self::assertTrue($document->loadXML((string)$archive->getFromName($part), LIBXML_NONET));
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
        return $xpath;
    }

    public static function demoTemplates(): iterable
    {
        foreach (glob(dirname(__DIR__, 2) . '/docx-templates/demo*.docx') as $template) {
            yield basename($template) => array($template);
        }
    }
}
