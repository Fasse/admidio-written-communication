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
            '<p style="text-align: center"><strong><span style="font-size: 32px; color: #0066cc">'
            . 'Message &amp; Grüße</span></strong></p><ol><li>Numbered</li></ol><ul><li>Bullet</li></ul>'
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
            self::assertStringNotContainsString('${Text_de}', $document->evaluate('string(/w:document/w:body)'));
            self::assertStringNotContainsString('${Text_en}', $document->evaluate('string(/w:document/w:body)'));
            self::assertSame(2, $document->query('//w:r[w:rPr/w:b]/w:t[text()="Message & Grüße"]')->length);
            self::assertSame(2, $document->query('//w:p[w:pPr/w:jc[@w:val="center"]]'
                . '/w:r[w:rPr/w:sz[@w:val="48"] and w:rPr/w:color[@w:val="0066cc"]]'
                . '/w:t[text()="Message & Grüße"]')->length);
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

    public function testPreservesLineBreaksWithoutExtraParagraphSpacing(): void
    {
        $output = LetterDocument::create(
            dirname(__DIR__, 2) . '/docx-templates/demo2_de.docx',
            '<p>First line</p><p>Second line<br>Third line</p><p><br></p><p>After the blank line</p>',
            array(),
            array(array('Recipient_Street' => 'First street'))
        );
        try {
            $archive = new ZipArchive();
            self::assertTrue($archive->open($output));
            $document = self::readXml($archive, 'word/document.xml');
            $archive->close();

            $first = '//w:p[w:r/w:t="First line"]';
            $second = $first . '/following-sibling::w:p[1][w:r/w:t="Second line" and w:r/w:t="Third line"]';
            $blank = $second . '/following-sibling::w:p[1][not(w:r/w:t or .//w:br)]';
            self::assertSame(1, $document->query($first . '/w:pPr/w:spacing[@w:before="0" and @w:after="0"]')->length);
            self::assertSame(1, $document->query($second . '/w:r/w:br')->length);
            self::assertSame(1, $document->query($blank . '/following-sibling::w:p[1][w:r/w:t="After the blank line"]')->length);
        } finally {
            unlink($output);
        }
    }

    public function testRendersConfiguredLegacyText(): void
    {
        $output = LetterDocument::create(
            dirname(__DIR__, 2) . '/docx-templates/demo_Textfeld_de.docx',
            '<p>Message</p>',
            array('Text_de' => 'Vereinsgruß & Kontakt'),
            array(array('Recipient_Street' => 'First street'))
        );
        try {
            $archive = new ZipArchive();
            self::assertTrue($archive->open($output));
            $document = self::readXml($archive, 'word/document.xml');
            $archive->close();

            self::assertSame(1, $document->query('//w:t[text()="Vereinsgruß & Kontakt"]')->length);
            self::assertStringNotContainsString('${Text_de}', $document->evaluate('string(/w:document/w:body)'));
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
