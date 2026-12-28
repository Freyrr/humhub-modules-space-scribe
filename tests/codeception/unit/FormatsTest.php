<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace spaceScribe\unit;

use DOMDocument;
use humhub\modules\file\models\File;
use humhub\modules\space\models\Space;
use humhub\modules\spaceScribe\Module;
use humhub\modules\spaceScribe\services\DocumentStyle;
use spaceScribe\ScribeTestCase;
use Yii;
use ZipArchive;

/**
 * The formats for programs, plain text, and the settings of the documents.
 */
class FormatsTest extends ScribeTestCase
{
    private function conversation(): void
    {
        Space::updateAll(['description' => 'What we talk about'], ['id' => 2]);
        $post = $this->post("Hello **you**, see [the page](https://example.org/x)\n\n- one\n- two");
        $this->attach($post, 'photo.png', 'image/png', $this->png());
        $this->attach($post, 'film.mp4', 'video/mp4', 'not really a film');
        $inText = $this->attach($post, 'inside.png', 'image/png', $this->png(20, 20), false);
        $post->updateAttributes(['message' => $post->message . "\n\n![inside](file-guid:" . $inText->guid . ')']);
        $this->comment($post, 'An answer', $this->comment($post, 'A comment'));
        $this->post('Last words', '2026-03-05 10:00:00');
    }

    private function set(array $settings): void
    {
        foreach ($settings as $name => $value) {
            $this->module()->settings->set($name, $value);
        }
    }

    public function testJson()
    {
        $this->conversation();
        $data = json_decode($this->export(['format' => Module::FORMAT_JSON]), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(1, $data['formatVersion']);
        $this->assertCount(1, $data['spaces']);
        $space = $data['spaces'][0];
        $this->assertSame(['Space 2', 'What we talk about', 2], [$space['name'], $space['description'], $space['contentCount']]);
        $post = $space['content'][0];
        $this->assertSame('post', $post['type']);
        $this->assertStringContainsString('**you**', $post['text']);
        $this->assertStringContainsString("Hello you, see the page\none\ntwo", $post['plainText']);
        $this->assertStringStartsWith('2026-03-01T10:00:00', $post['created']);
        $this->assertNotEmpty($post['author']['id']);
        $this->assertSame('An answer', $post['comments'][0]['comments'][0]['text']);

        $files = array_column($post['files'], null, 'name');
        $this->assertSame($this->png(), base64_decode($files['photo.png']['data'], true));
        $this->assertSame($this->png(20, 20), base64_decode($files['inside.png']['data'], true));
        $this->assertTrue($files['inside.png']['inText']);
        // A video is only mentioned.
        $this->assertArrayNotHasKey('data', $files['film.mp4']);
        $this->assertStringStartsWith('http', $files['film.mp4']['url']);
        $this->assertSame('video/mp4', $files['film.mp4']['mimeType']);
    }

    public function testXmlHoldsTheSame()
    {
        $this->conversation();
        $dom = new DOMDocument();
        $this->assertTrue($dom->loadXML($this->export(['format' => Module::FORMAT_XML])));
        $xml = simplexml_import_dom($dom);
        $space = $xml->spaces->space;
        $this->assertSame('Space 2', (string)$space->name);
        $this->assertCount(2, $space->contents->content);
        $post = $space->contents->content[0];
        $this->assertStringContainsString('**you**', (string)$post->text);
        $this->assertSame('An answer', (string)$post->comments->comment->comments->comment->text);
        $this->assertCount(3, $post->files->file);
        $this->assertSame($this->png(), base64_decode((string)$post->files->file[0]->data, true));
        $this->assertSame('base64', (string)$post->files->file[0]->data['encoding']);
    }

    public function testImagesNotEmbedded()
    {
        $post = $this->post('Images');
        $file = $this->attach($post, 'photo.png', 'image/png', $this->png());
        foreach ([Module::FORMAT_JSON, Module::FORMAT_XML] as $format) {
            $this->assertStringContainsString(base64_encode($this->png()), $this->export(['format' => $format]));
            $this->assertStringNotContainsString(base64_encode($this->png()), $this->export(['format' => $format, 'images' => 0]));
        }
        // Larger than the limit.
        $file->store->setContent($this->png() . str_repeat('x', 1048576));
        $this->set(['embedLimit' => 1]);
        $json = json_decode($this->export(['format' => Module::FORMAT_JSON]), true);
        $this->assertArrayNotHasKey('data', $json['spaces'][0]['content'][0]['files'][0]);
        // Not a multiple of the parts that are encoded together.
        $this->set(['embedLimit' => 2]);
        $json = json_decode($this->export(['format' => Module::FORMAT_JSON]), true);
        $this->assertSame($file->store->getContent(), base64_decode($json['spaces'][0]['content'][0]['files'][0]['data'], true));
        // The file is lost.
        File::findOne(['id' => $file->id])->store->delete();
        $json = json_decode($this->export(['format' => Module::FORMAT_JSON]), true);
        $this->assertSame('photo.png', $json['spaces'][0]['content'][0]['files'][0]['name']);
    }

    public function testText()
    {
        $this->conversation();
        $text = $this->export(['format' => Module::FORMAT_TXT]);
        $this->assertStringStartsWith("Space 2\n=======\n\nWhat we talk about\n", $text);
        $this->assertStringContainsString("Hello you, see the page (https://example.org/x)\n\n- one\n- two\n", $text);
        $this->assertStringContainsString("\n    A comment\n", $text);
        $this->assertStringContainsString("\n        An answer\n", $text);
        $this->assertStringContainsString('film.mp4 (17 B) http', $text);
        $this->assertStringContainsString("\n" . str_repeat('-', 72) . "\n", $text);
        $this->set(['separators' => 0, 'description' => 0]);
        $text = $this->export(['format' => Module::FORMAT_TXT]);
        $this->assertStringNotContainsString(str_repeat('-', 72), $text);
        $this->assertStringNotContainsString('What we talk about', $text);
        $this->assertStringNotContainsString("\n---\n", $this->export(['format' => Module::FORMAT_MD]));
    }

    private function pdfText(string $pdf): int
    {
        preg_match('#/Count (\d+)/Kids#', $pdf, $match);

        return (int)$match[1];
    }

    public function testTheLookOfDocuments()
    {
        $this->conversation();
        $logo = tempnam(sys_get_temp_dir(), 'logo');
        file_put_contents($logo, $this->png(300, 80));
        foreach ([false, true] as $withLogo) {
            if ($withLogo) {
                Yii::$app->img->logo->setByFile($logo);
            }
            foreach (['narrow', 'normal', 'wide'] as $margins) {
                foreach ([
                    ['orientation' => 'landscape', 'cover' => 1, 'pageNumbers' => 'none', 'textSize' => 'large', 'headerText' => '{site} & {title} <{date}>', 'footerText' => ''],
                    ['orientation' => 'portrait', 'cover' => 0, 'pageNumbers' => 'number', 'textSize' => 'small', 'headerText' => '', 'footerText' => str_repeat('long ', 40)],
                    ['cover' => 1, 'pageNumbers' => 'total', 'headerText' => 'H', 'footerText' => 'F'],
                ] as $i => $look) {
                    $this->set(['margins' => $margins] + $look);
                    $pdf = $this->export(['format' => Module::FORMAT_PDF]);
                    $this->assertStringContainsString($i === 0 ? '/MediaBox[0 0 841.89 595.28]' : '/MediaBox[0 0 595.28 841.89]', $pdf);
                    $this->assertSame($i === 1 ? 1 : 2, $this->pdfText($pdf));
                    file_put_contents(self::sample("look-$i.pdf"), $pdf);

                    $path = self::sample("look-$i.docx");
                    file_put_contents($path, $this->export(['format' => Module::FORMAT_DOCX]));
                    $zip = new ZipArchive();
                    $this->assertTrue($zip->open($path));
                    foreach (['document', 'header', 'footer', 'styles'] as $part) {
                        $this->assertTrue((new DOMDocument())->loadXML($zip->getFromName('word/' . $part . '.xml')), $part);
                    }
                    $this->assertSame($i === 0, str_contains($zip->getFromName('word/document.xml'), 'w:orient="landscape"'));
                    $this->assertSame($i === 2, str_contains($zip->getFromName('word/footer.xml'), 'NUMPAGES'));
                    $this->assertSame($i !== 1, str_contains($zip->getFromName('word/document.xml'), 'w:titlePg'));
                    $zip->close();
                }
            }
        }
        Yii::$app->img->logo->delete();
        unlink($logo);
    }

    public function testStoredNonsenseCountsAsTheDefault()
    {
        $this->set(['paperSize' => 'x', 'orientation' => 'x', 'margins' => 'x', 'textSize' => 'x', 'pageNumbers' => 'x', 'embedLimit' => 'x', 'maxEntries' => 'x']);
        $this->assertEquals(new DocumentStyle(), DocumentStyle::fromModule($this->module()));
        $this->assertSame(1048576, $this->module()->getEmbedLimit());
    }
}
