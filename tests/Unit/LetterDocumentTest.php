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
require_once dirname(__DIR__, 2) . '/src/OpenDocumentLetter.php';

/**
 * Checks generated Word and OpenDocument package contents using the bundled examples.
 */
final class LetterDocumentTest extends TestCase
{
    /**
     * Verify that a Word template preserves editor formatting and separates each recipient's lists.
     * @param string $template The absolute path of a bundled Word template.
     * @dataProvider demoTemplates
     */
    public function testRendersRichTextForEachRecipient(string $template): void
    {
        self::assertSame('docx', LetterDocument::downloadExtension($template));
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
            self::assertStringContainsString('application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml',
                $archive->getFromName('[Content_Types].xml'));
            $document = self::readXml($archive, 'word/document.xml');
            $numbering = self::readXml($archive, 'word/numbering.xml');
            $archive->close();

            self::assertStringContainsString('One & Two', $document->evaluate('string(/w:document/w:body)'));
            self::assertStringContainsString('Three', $document->evaluate('string(/w:document/w:body)'));
            self::assertSame(2, $document->query('//w:t[text()="Subject & <test>"]')->length);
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

    /**
     * Verify that Word output keeps inline breaks and blank paragraphs with the expected spacing.
     */
    public function testPreservesLineBreaksWithoutExtraParagraphSpacing(): void
    {
        $output = LetterDocument::create(
            dirname(__DIR__, 2) . '/letter-templates/example-letter-de.dotx',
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

    /**
     * Verify that bookmarks, links, and field references remain local to each generated letter.
     */
    public function testWordBookmarksAndReferencesStayWithinEachRecipientLetter(): void
    {
        $temporary = tempnam(sys_get_temp_dir(), 'admidio-bookmarks-');
        $template = $temporary . '.dotx';
        rename($temporary, $template);
        $archive = new ZipArchive();
        try {
            copy(dirname(__DIR__, 2) . '/letter-templates/example-letter-en.dotx', $template);
            self::assertTrue($archive->open($template));
            $archive->addFromString('word/document.xml', <<<'XML'
                <w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">
                  <w:body>
                    <w:p>
                      <w:bookmarkStart w:id="7" w:name="LetterStart"/>
                      <w:r><w:t>Recipient</w:t></w:r>
                      <w:bookmarkEnd w:id="7"/>
                    </w:p>
                    <w:p>
                      <w:hyperlink w:anchor="LetterStart"><w:r><w:t>Go to recipient</w:t></w:r></w:hyperlink>
                      <w:fldSimple w:instr=' PAGEREF "LetterStart" \h '><w:r><w:t>1</w:t></w:r></w:fldSimple>
                      <w:r><w:fldChar w:fldCharType="begin"/></w:r>
                      <w:r><w:instrText xml:space="preserve"> REF Letter</w:instrText></w:r>
                      <w:r><w:instrText xml:space="preserve">Start \h </w:instrText></w:r>
                      <w:r><w:fldChar w:fldCharType="separate"/></w:r>
                      <w:r><w:t>Recipient</w:t></w:r>
                      <w:r><w:fldChar w:fldCharType="end"/></w:r>
                    </w:p>
                  </w:body>
                </w:document>
                XML);
            self::assertTrue($archive->close());
            $output = LetterDocument::create($template, '', array(), array_fill(0, 3, array('Recipient_Street' => '')));
            try {
                self::assertTrue($archive->open($output));
                $document = self::readXml($archive, 'word/document.xml');
                $archive->close();
                $starts = $document->query('//w:bookmarkStart');
                self::assertCount(3, $starts);
                $names = array();
                $ids = array();
                foreach ($starts as $start) {
                    $namespace = $start->namespaceURI;
                    $name = $start->getAttributeNS($namespace, 'name');
                    $id = $start->getAttributeNS($namespace, 'id');
                    $names[] = $name;
                    $ids[] = $id;
                    $paragraph = $start->parentNode;
                    self::assertSame($id, $document->evaluate('string(w:bookmarkEnd/@w:id)', $paragraph));
                    $references = $document->query('following-sibling::w:p[w:hyperlink][1]', $paragraph)->item(0);
                    self::assertSame($name, $document->evaluate('string(w:hyperlink/@w:anchor)', $references));
                    self::assertSame(' PAGEREF "' . $name . '" \h ', $document->evaluate('string(w:fldSimple/@w:instr)', $references));
                    $instruction = '';
                    foreach ($document->query('w:r/w:instrText', $references) as $part) {
                        $instruction .= $part->textContent;
                    }
                    self::assertSame(' REF ' . $name . ' \h ', $instruction);
                }
                self::assertCount(3, array_unique($names));
                self::assertCount(3, array_unique($ids));
            } finally {
                unlink($output);
            }
        } finally {
            unlink($template);
        }
    }

    /**
     * Verify that OpenDocument output preserves template styles and imports formatted editor content for each recipient.
     * @param string $template The absolute path of a bundled OpenDocument template.
     * @dataProvider openDocumentTemplates
     */
    public function testRendersOpenDocumentLetters(string $template): void
    {
        self::assertSame('odt', LetterDocument::downloadExtension($template));
        $original = new ZipArchive();
        self::assertTrue($original->open($template));
        $styles = $original->getFromName('styles.xml');
        $original->close();

        $output = LetterDocument::create($template,
            '<p><strong><span style="font-size: 32px">Message &amp; Grüße</span></strong><br>Second line</p>'
            . '<ol><li>First item</li><li>Second item</li></ol><table><tr><td>Cell text</td></tr></table>',
            array('Subject' => 'Subject & <test>'),
            array(
                array('Recipient_Street' => 'First street', 'Recipient_Name' => 'One & Two'),
                array('Recipient_Street' => 'Second street', 'Recipient_Name' => 'Three')
            ));
        try {
            $archive = new ZipArchive();
            self::assertTrue($archive->open($output, ZipArchive::CHECKCONS));
            self::assertSame('application/vnd.oasis.opendocument.text', $archive->getFromName('mimetype'));
            self::assertSame(ZipArchive::CM_STORE, $archive->statName('mimetype')['comp_method']);
            self::assertStringContainsString('manifest:media-type="application/vnd.oasis.opendocument.text"',
                $archive->getFromName('META-INF/manifest.xml'));
            self::assertSame($styles, $archive->getFromName('styles.xml'));
            $document = new DOMDocument();
            self::assertTrue($document->loadXML($archive->getFromName('content.xml'), LIBXML_NONET));
            $archive->close();

            $xpath = new DOMXPath($document);
            foreach (array('text' => 'text', 'style' => 'style', 'table' => 'table', 'fo' => 'xsl-fo-compatible') as $prefix => $namespace) {
                $xpath->registerNamespace($prefix, 'urn:oasis:names:tc:opendocument:xmlns:' . $namespace . ':1.0');
            }
            self::assertStringNotContainsString('${Communication}', $document->textContent);
            self::assertStringContainsString('One & Two', $document->textContent);
            self::assertStringContainsString('Three', $document->textContent);
            self::assertSame(2, $xpath->query('//text:span[text()="Subject & <test>"]')->length);
            self::assertSame(2, $xpath->query('//text:p[text:span="Message & Grüße"]/text:line-break')->length);
            self::assertSame(2, $xpath->query('//text:list[count(text:list-item)=2]')->length);
            self::assertSame(2, $xpath->query('//table:table//text:span[text()="Cell text"]')->length);
            self::assertSame(1, $xpath->query('//style:paragraph-properties[@fo:break-after="page"]')->length);
            $font = $xpath->evaluate('string((//text:span[text()="Message & Grüße"])[1]/@text:style-name)');
            self::assertSame(1, $xpath->query('//style:style[@style:name="' . $font . '"]'
                . '/style:text-properties[@fo:font-weight="bold" and @fo:font-size="24pt"]')->length);
        } finally {
            unlink($output);
        }
    }

    /**
     * Read a Word package part and register its namespace for assertions.
     * @param ZipArchive $archive The open generated document.
     * @param string $part The internal archive path of the XML part.
     * @return DOMXPath The XPath context for the parsed part.
     */
    private static function readXml(ZipArchive $archive, string $part): DOMXPath
    {
        $document = new DOMDocument();
        self::assertTrue($document->loadXML((string)$archive->getFromName($part), LIBXML_NONET));
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
        return $xpath;
    }

    /**
     * Provide the bundled Word templates for the document generation tests.
     * @return iterable<string,array{string}> Template filenames mapped to their path arguments.
     */
    public static function demoTemplates(): iterable
    {
        foreach (array('de', 'en') as $locale) {
            $template = dirname(__DIR__, 2) . '/letter-templates/example-letter-' . $locale . '.dotx';
            yield basename($template) => array($template);
        }
    }

    /**
     * Provide the bundled OpenDocument templates for the document generation tests.
     * @return iterable<string,array{string}> Locales mapped to their template path arguments.
     */
    public static function openDocumentTemplates(): iterable
    {
        foreach (array('de', 'en') as $locale) {
            yield $locale => array(dirname(__DIR__, 2) . '/letter-templates/example-letter-' . $locale . '.ott');
        }
    }
}
