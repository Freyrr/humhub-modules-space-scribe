<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace spaceScribe\unit;

use humhub\modules\spaceScribe\models\ConfigureForm;
use humhub\modules\spaceScribe\Module;
use humhub\modules\spaceScribe\services\DocumentStyle;
use humhub\modules\spaceScribe\services\Exporter;
use spaceScribe\ScribeTestCase;

/**
 * The settings, and the limits of an export.
 */
class FormsTest extends ScribeTestCase
{
    public function testSettings()
    {
        $this->assertSame(Module::FORMATS, $this->module()->getFormats());
        $form = new ConfigureForm($this->module());
        $form->setAttributes(['formats' => ['md', 'docx'], 'maxEntries' => '20', 'includeImages' => '0', 'paperSize' => 'letter']);
        $this->assertTrue($form->save());
        $this->assertSame(['docx', 'md'], $this->module()->getFormats());
        $this->assertSame(20, $this->module()->getMaxEntries());
        $this->assertFalse($this->module()->getIncludeImages());
        $this->assertSame(612.0, DocumentStyle::fromModule($this->module())->width);
    }

    public function testWrongSettings()
    {
        foreach ([['formats' => ''], ['formats' => ['exe']], ['maxEntries' => '-1'], ['paperSize' => 'a0'], ['orientation' => 'x'], ['margins' => ''], ['textSize' => 'huge'], ['pageNumbers' => 'x'], ['embedLimit' => 0], ['embedLimit' => 51], ['headerText' => str_repeat('x', 201)], ['cover' => 'x']] as $values) {
            $form = new ConfigureForm($this->module());
            $form->setAttributes($values);
            $this->assertFalse($form->save(), json_encode($values));
        }
    }

    public function testAFormatTheAdministratorsRemovedIsRefused()
    {
        $this->post('Text');
        $this->module()->settings->set('formats', 'md');
        $this->assertFalse($this->form(['format' => 'pdf'])->validate());
        $this->assertTrue($this->form(['format' => 'md'])->validate());
    }

    public function testATooLargeExportIsRefusedAndNotCut()
    {
        $this->post('One', '2026-01-01 10:00:00');
        $this->post('Two', '2026-02-01 10:00:00');
        $this->module()->settings->set('maxEntries', 1);
        $this->assertFalse($this->form()->validate());
        $this->assertTrue($this->form(['to' => '2026-01-15'])->validate());
        $this->module()->settings->set('maxEntries', 0);
        $this->assertTrue($this->form()->validate());
    }

    public function testPeriods()
    {
        $this->assertFalse($this->form()->validate(), 'Nothing to export');
        $this->post('One', '2026-01-01 10:00:00');
        $this->assertFalse($this->form(['from' => '2026-02-01', 'to' => '2026-01-01'])->validate());
        $this->assertFalse($this->form(['from' => "2026-01-01' OR 1"])->validate());
        $this->assertFalse($this->form(['from' => ['x']])->validate());
    }

    public function testFileName()
    {
        $form = $this->form(['format' => 'docx']);
        $form->space->name = 'Città / "Progetti"';
        $this->assertMatchesRegularExpression('/^citta-progetti-\d{4}-\d\d-\d\d_\d\d-\d\d-\d\d\.docx$/', (new Exporter($this->module(), $form))->getFileName());
    }

    public function testResetToTheDefaults()
    {
        $defaults = (new ConfigureForm($this->module()))->attributes;
        $form = new ConfigureForm($this->module());
        $form->setAttributes(['formats' => ['md'], 'maxEntries' => 7, 'maxParallel' => 9, 'includeImages' => 0, 'paperSize' => 'letter', 'orientation' => 'landscape',
            'margins' => 'wide', 'textSize' => 'large', 'pageNumbers' => 'none', 'cover' => 1, 'headerText' => 'x', 'footerText' => '', 'chapterBreak' => 0,
            'index' => 0, 'description' => 0, 'separators' => 0, 'embedLimit' => 9]);
        $this->assertTrue($form->save(), json_encode($form->errors));
        foreach ((new ConfigureForm($this->module()))->attributes as $name => $value) {
            $this->assertNotEquals($defaults[$name], $value, $name);
        }
        $form->reset();
        $this->assertEquals($defaults, $form->attributes);
        $this->assertEquals($defaults, (new ConfigureForm($this->module()))->attributes);
    }
}
