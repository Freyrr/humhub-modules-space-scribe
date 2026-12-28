<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace spaceScribe\unit;

use DOMDocument;
use DOMXPath;
use humhub\modules\file\models\File;
use humhub\modules\spaceScribe\Module;
use spaceScribe\ScribeTestCase;
use ZipArchive;

/**
 * The exported files.
 */
class WritersTest extends ScribeTestCase
{
    // The database of the core's test suite has no 4 byte characters: a short code.
    private const TEXT = "# Plan\n\nWe **agree** on à è ì €, 中文, Привет :smile: and <this> & [a link](https://example.org/a_(b)).\n\n1. first\n2. second\n\n> quoted\n\n```\nx = 1\n```\n\n| A | B |\n| --- | --- |\n| 1 | 2 |";

    private function conversation(): void
    {
        $post = $this->post(self::TEXT);
        $this->attach($post, 'photo.png', 'image/png', $this->png());
        $this->attach($post, 'notes.txt', 'text/plain', 'Notes');
        $answer = $this->comment($post, 'A comment');
        $this->comment($post, 'An answer', $answer);
        $this->post('Last words', '2026-03-05 10:00:00');
    }

    public function testMarkdown()
    {
        $this->conversation();
        $text = $this->export(['format' => Module::FORMAT_MD]);
        $this->assertStringStartsWith('# [Space 2](http', $text);
        $this->assertStringContainsString("**Plan**\n\nWe **agree** on à è ì €, 中文, Привет 😄 and \\<this> & [a link](https://example.org/a_%28b%29).\n", $text);
        $this->assertStringContainsString("1. first\n2. second\n", $text);
        $this->assertStringContainsString("> quoted\n", $text);
        $this->assertStringContainsString("```\nx = 1\n```\n", $text);
        $this->assertStringContainsString("| A | B |\n| --- | --- |\n| 1 | 2 |\n", $text);
        $this->assertMatchesRegularExpression('/^!\[photo\.png\]\(http/m', $text);
        $this->assertStringContainsString('[notes.txt](http', $text);
        $this->assertStringContainsString("> A comment\n", $text);
        $this->assertStringContainsString("> > An answer\n", $text);
        $this->assertGreaterThan(strpos($text, 'An answer'), strpos($text, 'Last words'));
    }

    public function testMarkdownMarksInTheTextStayText()
    {
        $this->post("1\\. no list \\* no \\_mark\\_ \\# \\[x\\]\n\n\\- no item\n\nhttps://example.org/a_b_c");
        $text = $this->export(['format' => Module::FORMAT_MD]);
        $this->assertStringContainsString('1\\. no list \\* no \\_mark\\_', $text);
        $this->assertStringContainsString('\\- no item', $text);
        $this->assertStringContainsString('https://example.org/a_b_c', $text);
    }

    public function testDocx()
    {
        $this->conversation();
        $this->post("Not allowed in XML: \x07\x0B end");
        $path = tempnam(sys_get_temp_dir(), 'scribe');
        file_put_contents($path, $this->export(['format' => Module::FORMAT_DOCX]));
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($path));
        $parts = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (preg_match('/\.(xml|rels)$/', $name)) {
                $parts[$name] = new DOMDocument();
                $this->assertTrue($parts[$name]->loadXML($zip->getFromIndex($i)), $name . ' is well formed');
            }
        }
        $document = $parts['word/document.xml'];
        $this->assertStringContainsString('à è ì €, 中文, Привет 😄 and <this> & ', $document->textContent);
        $this->assertStringContainsString('An answer', $document->textContent);

        // Every relation the document uses exists, and so does its image.
        $relations = [];
        foreach ($parts['word/_rels/document.xml.rels']->getElementsByTagName('Relationship') as $relation) {
            $relations[$relation->getAttribute('Id')] = $relation->getAttribute('Target');
        }
        $xpath = new DOMXPath($document);
        $used = $xpath->query('//@*[namespace-uri()="http://schemas.openxmlformats.org/officeDocument/2006/relationships"]');
        $this->assertGreaterThan(3, $used->length);
        foreach ($used as $attribute) {
            $this->assertArrayHasKey($attribute->value, $relations);
        }
        $this->assertContains('https://example.org/a_(b)', $relations);
        $image = array_values(array_filter($relations, static fn($target) => str_starts_with($target, 'media/')));
        $this->assertCount(1, $image);
        $this->assertSame("\xFF\xD8", substr($zip->getFromName('word/' . $image[0]), 0, 2));
        $zip->close();
        unlink($path);
    }

    public function testPdf()
    {
        $this->conversation();
        $pdf = $this->export(['format' => Module::FORMAT_PDF]);
        $this->assertStringStartsWith('%PDF-1.7', $pdf);
        $this->assertStringEndsWith("%%EOF\n", $pdf);
        $this->assertStringContainsString('/DCTDecode', $pdf);
        $this->assertStringContainsString('/URI (https://example.org/a_\(b\))', $pdf);

        // The table of the objects tells where each one is.
        preg_match('/startxref\n(\d+)\n/', $pdf, $start);
        $table = substr($pdf, (int)$start[1]);
        $this->assertStringStartsWith('xref', $table);
        preg_match_all('/^(\d{10}) 00000 n /m', $table, $positions);
        foreach ($positions[1] as $i => $position) {
            $this->assertStringStartsWith(($i + 1) . " 0 obj\n", substr($pdf, (int)$position, 20));
        }
        preg_match('/\/Size (\d+)/', $table, $size);
        $this->assertCount($size[1] - 1, $positions[1]);
    }

    public function testPdfOfUnusualTexts()
    {
        $this->post(str_repeat('verylongword', 60));
        $this->post(str_repeat('漢字', 400));
        $this->post("| A |\n| --- |\n| " . str_repeat('long cell ', 1500) . " |\n");
        $this->post("```\n" . str_repeat("line\n", 200) . "```");
        $this->post(str_repeat('> ', 30) . 'deep');
        $this->post('عربي עברית :family: :thumbsup: :it:');
        $this->post(str_repeat("- item\n", 200));
        $this->assertStringEndsWith("%%EOF\n", $this->export(['format' => Module::FORMAT_PDF]));
        $this->module()->settings->set('paperSize', Module::PAPER_LETTER);
        $this->assertStringContainsString('/MediaBox[0 0 612 792]', $this->export(['format' => Module::FORMAT_PDF]));
    }

    public function testImagesCanBeLeftOut()
    {
        $this->conversation();
        $this->assertStringNotContainsString('/DCTDecode', $this->export(['format' => Module::FORMAT_PDF, 'images' => 0]));
        $this->module()->settings->set('includeImages', 0);
        $this->assertStringNotContainsString('/DCTDecode', $this->export(['format' => Module::FORMAT_PDF, 'images' => 1]));
    }

    public function testABrokenImageIsALink()
    {
        $post = $this->post('Look');
        $this->attach($post, 'broken.png', 'image/png', 'this is no image');
        $pdf = $this->export(['format' => Module::FORMAT_PDF]);
        $this->assertStringNotContainsString('/DCTDecode', $pdf);
        $this->assertStringEndsWith("%%EOF\n", $pdf);
    }

    /** The size in the database is only what somebody once wrote there. */
    public function testTheRealSizeOfAnImageCounts()
    {
        $post = $this->post('With a picture');
        $file = $this->attach($post, 'large.png', 'image/png', $this->png());
        File::updateAll(['size' => 1], ['id' => $file->id]);
        $max = $this->module()->maxImageBytes;
        try {
            $this->assertStringContainsString('/Subtype/Image', $this->export(['format' => Module::FORMAT_PDF]));
            $this->module()->maxImageBytes = 50;
            $this->assertStringNotContainsString('/Subtype/Image', $this->export(['format' => Module::FORMAT_PDF]));
        } finally {
            $this->module()->maxImageBytes = $max;
        }
    }
}
