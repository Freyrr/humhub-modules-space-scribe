<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\spaceScribe\models;

use humhub\modules\spaceScribe\Module;
use humhub\modules\spaceScribe\services\DocumentStyle;
use Yii;
use yii\base\Model;

/**
 * The global settings of the module.
 */
class ConfigureForm extends Model
{
    public $formats;
    public $maxEntries;
    public $maxParallel;
    public $includeImages;
    public $paperSize;
    public $orientation;
    public $margins;
    public $textSize;
    public $pageNumbers;
    public $cover;
    public $headerText;
    public $footerText;
    public $chapterBreak;
    public $index;
    public $description;
    public $separators;
    public $embedLimit;

    public function __construct(private readonly Module $module, $config = [])
    {
        parent::__construct($config);
    }

    public function init()
    {
        parent::init();
        $this->formats = $this->module->getFormats();
        $this->maxEntries = $this->module->getMaxEntries();
        $this->maxParallel = $this->module->getMaxParallel();
        $this->includeImages = $this->module->getIncludeImages();
        foreach (array_keys(DocumentStyle::DEFAULTS) as $name) {
            $this->$name = DocumentStyle::setting($this->module, $name);
        }
    }

    public function rules()
    {
        return [
            // No box ticked is sent as an empty string.
            ['formats', 'filter', 'filter' => static fn($value) => is_array($value) ? array_values(array_filter($value, 'is_string')) : []],
            ['formats', 'required', 'message' => Yii::t('SpaceScribeModule.base', 'Choose at least one format.')],
            ['formats', 'each', 'rule' => ['in', 'range' => Module::FORMATS]],
            // A forged request can send lists, which the form could not show again.
            [['maxEntries', 'maxParallel', 'includeImages', ...array_keys(DocumentStyle::DEFAULTS)], 'filter', 'filter' => static fn($value) => $value === null || is_scalar($value) ? $value : '?'],
            [['maxEntries', 'maxParallel', 'paperSize', 'orientation', 'margins', 'textSize', 'pageNumbers', 'embedLimit'], 'required'],
            ['maxEntries', 'integer', 'min' => 0, 'max' => 1000000],
            ['maxParallel', 'integer', 'min' => 0, 'max' => 100],
            [['includeImages', 'cover', 'chapterBreak', 'index', 'description', 'separators'], 'boolean'],
            ['paperSize', 'in', 'range' => array_keys(self::paperSizeOptions())],
            ['orientation', 'in', 'range' => array_keys(self::orientationOptions())],
            ['margins', 'in', 'range' => array_keys(self::marginOptions())],
            ['textSize', 'in', 'range' => array_keys(self::textSizeOptions())],
            ['pageNumbers', 'in', 'range' => array_keys(self::pageNumberOptions())],
            ['embedLimit', 'integer', 'min' => 1, 'max' => 50],
            [['headerText', 'footerText'], 'trim'],
            [['headerText', 'footerText'], 'string', 'max' => 200],
        ];
    }

    public function attributeLabels()
    {
        return [
            'formats' => Yii::t('SpaceScribeModule.base', 'Available formats'),
            'maxEntries' => Yii::t('SpaceScribeModule.base', 'Most content in one export'),
            'maxParallel' => Yii::t('SpaceScribeModule.base', 'Most exports at the same time'),
            'includeImages' => Yii::t('SpaceScribeModule.base', 'Allow images in the files'),
            'paperSize' => Yii::t('SpaceScribeModule.base', 'Paper size'),
            'orientation' => Yii::t('SpaceScribeModule.base', 'Orientation'),
            'margins' => Yii::t('SpaceScribeModule.base', 'Margins'),
            'textSize' => Yii::t('SpaceScribeModule.base', 'Size of the text'),
            'pageNumbers' => Yii::t('SpaceScribeModule.base', 'Page numbers'),
            'cover' => Yii::t('SpaceScribeModule.base', 'Cover page with the logo of the platform'),
            'headerText' => Yii::t('SpaceScribeModule.base', 'Text at the top of the pages'),
            'footerText' => Yii::t('SpaceScribeModule.base', 'Text at the bottom of the pages'),
            'chapterBreak' => Yii::t('SpaceScribeModule.base', 'Start each space on a new page'),
            'index' => Yii::t('SpaceScribeModule.base', 'Index of the spaces at the beginning, when a document holds several'),
            'description' => Yii::t('SpaceScribeModule.base', 'Description of the space below its name'),
            'separators' => Yii::t('SpaceScribeModule.base', 'Line between one content and the next'),
            'embedLimit' => Yii::t('SpaceScribeModule.base', 'Largest image in the file, in MB'),
        ];
    }

    public function attributeHints()
    {
        return [
            'maxEntries' => Yii::t('SpaceScribeModule.base', 'Comments are not counted. Larger spaces are exported one period at a time. 0: no limit.'),
            'maxParallel' => Yii::t('SpaceScribeModule.base', 'Of single spaces, on the whole platform. Those who come later are asked to try again after a few minutes. 0: no limit.'),
            'includeImages' => Yii::t('SpaceScribeModule.base', 'In PDF, Word, JSON and XML files. Without them the files are smaller and ready sooner; the images are listed as links.'),
            'headerText' => Yii::t('SpaceScribeModule.base', '{title} is the name of the space, {site} the one of the platform, {date} the day of the export. Empty: nothing.'),
            'footerText' => Yii::t('SpaceScribeModule.base', '{title} is the name of the space, {site} the one of the platform, {date} the day of the export. Empty: nothing.'),
            'embedLimit' => Yii::t('SpaceScribeModule.base', 'Images are stored in the file as Base64, which makes them a third larger. Larger images, videos and other files are listed with their link.'),
        ];
    }

    /** @return array<string, string> */
    public static function formatOptions(): array
    {
        return [
            Module::FORMAT_PDF => 'PDF',
            Module::FORMAT_DOCX => 'Word (DOCX)',
            Module::FORMAT_MD => 'Markdown (MD)',
            Module::FORMAT_TXT => Yii::t('SpaceScribeModule.base', 'Text (TXT)'),
            Module::FORMAT_JSON => 'JSON',
            Module::FORMAT_XML => 'XML',
        ];
    }

    /** @return array<string, string> */
    public static function paperSizeOptions(): array
    {
        return [
            Module::PAPER_A4 => 'A4',
            Module::PAPER_LETTER => 'Letter',
        ];
    }

    /** @return array<string, string> */
    public static function orientationOptions(): array
    {
        return [
            DocumentStyle::PORTRAIT => Yii::t('SpaceScribeModule.base', 'Portrait'),
            DocumentStyle::LANDSCAPE => Yii::t('SpaceScribeModule.base', 'Landscape'),
        ];
    }

    /** @return array<string, string> */
    public static function marginOptions(): array
    {
        return [
            'narrow' => Yii::t('SpaceScribeModule.base', 'Narrow'),
            'normal' => Yii::t('SpaceScribeModule.base', 'Normal'),
            'wide' => Yii::t('SpaceScribeModule.base', 'Wide'),
        ];
    }

    /** @return array<string, string> */
    public static function textSizeOptions(): array
    {
        return [
            'small' => Yii::t('SpaceScribeModule.base', 'Small'),
            'normal' => Yii::t('SpaceScribeModule.base', 'Normal'),
            'large' => Yii::t('SpaceScribeModule.base', 'Large'),
        ];
    }

    /** @return array<string, string> */
    public static function pageNumberOptions(): array
    {
        return [
            DocumentStyle::PAGES_TOTAL => Yii::t('SpaceScribeModule.base', 'Page and total (3 / 12)'),
            DocumentStyle::PAGES_NUMBER => Yii::t('SpaceScribeModule.base', 'Page only (3)'),
            DocumentStyle::PAGES_NONE => Yii::t('SpaceScribeModule.base', 'None'),
        ];
    }

    /** Nothing stored: the defaults count, also those of a later version. */
    public function reset(): void
    {
        foreach (['formats', 'maxEntries', 'maxParallel', 'includeImages', ...array_keys(DocumentStyle::DEFAULTS)] as $name) {
            $this->module->settings->delete($name);
        }
        $this->init();
    }

    public function save(): bool
    {
        if (!$this->validate()) {
            return false;
        }
        $settings = $this->module->settings;
        $settings->set('formats', implode(',', $this->formats));
        $settings->set('maxEntries', (int)$this->maxEntries);
        $settings->set('maxParallel', (int)$this->maxParallel);
        $settings->set('includeImages', $this->includeImages ? 1 : 0);
        foreach (DocumentStyle::DEFAULTS as $name => $default) {
            $settings->set($name, is_int($default) ? (int)$this->$name : (string)$this->$name);
        }

        return true;
    }
}
