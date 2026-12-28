<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace spaceScribe\unit;

use humhub\modules\spaceScribe\services\RichTextParser;
use humhub\modules\user\models\User;
use spaceScribe\ScribeTestCase;

/**
 * Rich text of HumHub to blocks.
 */
class RichTextParserTest extends ScribeTestCase
{
    private function parse(string $text): array
    {
        return (new RichTextParser())->parse($text);
    }

    public function testBlocks()
    {
        $blocks = $this->parse("# Title\n\nSome **bold** and *slanted* and ~~old~~ `code`\n\n- one\n- two\n\n3. three\n4. four\n\n> said\n\n```\na < b\n```\n\n| A | B |\n| --- | --- |\n| 1 | 2 |\n\n---");
        $this->assertSame(['h', 'p', 'list', 'list', 'quote', 'code', 'table', 'hr'], array_column($blocks, 'type'));
        $this->assertSame(1, $blocks[0]['level']);
        $looks = [];
        foreach ($blocks[1]['runs'] as $run) {
            $looks[trim($run['t'])] = ($run['b'] ? 'b' : '') . ($run['i'] ? 'i' : '') . ($run['s'] ? 's' : '') . ($run['c'] ? 'c' : '');
        }
        unset($looks['']);
        $this->assertSame(['Some' => '', 'bold' => 'b', 'and' => '', 'slanted' => 'i', 'old' => 's', 'code' => 'c'], $looks);
        $this->assertFalse($blocks[2]['ordered']);
        $this->assertCount(2, $blocks[2]['items']);
        $this->assertSame(3, $blocks[3]['start']);
        $this->assertSame('a < b', $blocks[5]['text']);
        $this->assertTrue($blocks[6]['rows'][0][0]['header']);
        $this->assertSame('2', $blocks[6]['rows'][1][1]['runs'][0]['t']);
    }

    public function testHtmlIsText()
    {
        $text = implode('', array_column($this->parse('Use <script>alert(1)</script> & <b>this</b>')[0]['runs'], 't'));
        $this->assertSame('Use <script>alert(1)</script> & <b>this</b>', $text);
    }

    public function testMentionsAndEmoji()
    {
        $user = User::findOne(['id' => 2]);
        $runs = $this->parse('Hello [x](mention:' . $user->guid . ' "/u/x") :smile:')[0]['runs'];
        $this->assertSame('@' . $user->getDisplayName(), $runs[1]['t']);
        $this->assertStringStartsWith('http', $runs[1]['u']);
        $this->assertStringContainsString('😄', $runs[2]['t']);
    }

    public function testOnlyWebAddressesAreLinks()
    {
        $this->assertSame('https://example.org/', $this->parse('[a](https://example.org/)')[0]['runs'][0]['u']);
        $this->assertSame('', $this->parse('[a](javascript:alert(1))')[0]['runs'][0]['u']);
        $this->assertSame('', $this->parse('[a](file:///etc/passwd)')[0]['runs'][0]['u']);
    }

    public function testImages()
    {
        $post = $this->post('x');
        $file = $this->attach($post, 'photo.png', 'image/png', $this->png(), false);
        $blocks = $this->parse('Before ![photo.png](file-guid:' . $file->guid . ' "photo.png") after');
        $this->assertSame(['p', 'image', 'p'], array_column($blocks, 'type'));
        $this->assertSame($file->guid, $blocks[1]['file']->guid);

        // An image of another site is never opened: only its address is kept.
        $blocks = $this->parse('![pic](https://example.org/a.png)');
        $this->assertNull($blocks[0]['file']);
        $this->assertSame('https://example.org/a.png', $blocks[0]['url']);
    }

    public function testDeepNestingEnds()
    {
        $this->assertNotSame([], $this->parse(str_repeat('> ', 60) . 'deep'));
    }
}
