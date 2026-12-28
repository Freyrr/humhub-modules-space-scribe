<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace spaceScribe\unit;

use humhub\modules\content\models\Content;
use humhub\modules\space\models\Space;
use humhub\modules\spaceScribe\Module;
use humhub\modules\spaceScribe\services\RightToLeft;
use humhub\modules\user\models\Profile;
use spaceScribe\ScribeTestCase;
use Yii;

/**
 * The notice before a PDF export with text in Arabic or Hebrew.
 */
class RightToLeftTest extends ScribeTestCase
{
    private function found(array $values = []): bool
    {
        $form = $this->form($values + ['format' => Module::FORMAT_PDF]);
        $this->assertTrue($form->validate(), json_encode($form->getErrors()));
        $result = RightToLeft::check($form, [$this->space()]);
        $this->assertSame($result['found'] ? ['Space 2'] : [], $result['spaces']);

        return $result['found'];
    }

    public function testLetters()
    {
        foreach (['שלום', 'مرحبا', 'سلام دنیا', 'abc ܫ', "x\u{FEFB}"] as $text) {
            $this->assertTrue(RightToLeft::in($text), $text);
        }
        // Their first bytes are near, their direction is not.
        foreach (['', 'è € 漢字 Ελληνικά Привет Հայերեն नमस्ते ไทย한국어', '😄 “x” … →', "\u{FEFF}a", 'ﬁ ｆｕｌｌ'] as $text) {
            $this->assertFalse(RightToLeft::in($text), $text);
        }
    }

    public function testPostsAndComments()
    {
        $post = $this->post('Hello');
        $this->assertFalse($this->found());
        $this->comment($post, 'Hi', $this->comment($post, 'مرحبا'));
        $this->assertTrue($this->found());
        // Only what the export would hold.
        $this->assertFalse($this->found(['comments' => 0]));
        $this->assertFalse($this->found(['format' => Module::FORMAT_DOCX]));
        $this->post('שלום', '2026-05-05 10:00:00');
        $this->assertTrue($this->found(['comments' => 0]));
        $this->assertFalse($this->found(['comments' => 0, 'to' => '2026-05-01']));
    }

    public function testOnlyWhatTheUserCanSee()
    {
        $this->post('Hello', '2026-03-01 10:00:00', ['visibility' => Content::VISIBILITY_PUBLIC]);
        $this->post('שלום', '2026-03-01 10:00:00', ['visibility' => Content::VISIBILITY_PRIVATE]);
        $this->assertTrue($this->found());
        $this->becomeUser('User3');
        $this->assertFalse($this->found());
    }

    public function testNamesOfSpacesAndAuthors()
    {
        $this->post('Hello');
        Space::updateAll(['description' => 'שלום'], ['id' => 2]);
        $this->assertTrue($this->found());
        Space::updateAll(['description' => ''], ['id' => 2]);
        $this->assertFalse($this->found());
        Profile::updateAll(['lastname' => 'كريم'], ['user_id' => Yii::$app->user->id]);
        // HumHub keeps the names for the time of a request.
        Yii::$app->runtimeCache->flush();
        $this->assertTrue($this->found());
    }

    public function testTheLanguageOfTheUser()
    {
        $this->post('Hello');
        $language = Yii::$app->language;
        try {
            Yii::$app->language = 'ar';
            $result = RightToLeft::check($this->form(['format' => Module::FORMAT_PDF]), [$this->space()]);
            $this->assertSame(['found' => true, 'spaces' => [], 'busy' => false], $result);
        } finally {
            Yii::$app->language = $language;
        }
    }
}
