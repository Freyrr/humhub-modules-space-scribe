<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\spaceScribe\services;

use humhub\modules\spaceScribe\Module;
use Yii;

/**
 * How the documents look: the settings of the module, as the writers need
 * them. A setting with an unknown value counts as its default.
 */
final class DocumentStyle
{
    public const LANDSCAPE = 'landscape';
    public const PORTRAIT = 'portrait';

    public const PAGES_NONE = 'none';
    public const PAGES_NUMBER = 'number';
    public const PAGES_TOTAL = 'total';

    /** Points. */
    public const MARGINS = ['narrow' => 36.0, 'normal' => 56.0, 'wide' => 85.0];
    /** Points of the text. */
    public const SIZES = ['small' => 9.0, 'normal' => 10.0, 'large' => 12.0];

    /** Setting => default. */
    public const DEFAULTS = [
        'paperSize' => Module::PAPER_A4,
        'orientation' => self::PORTRAIT,
        'margins' => 'normal',
        'textSize' => 'normal',
        'pageNumbers' => self::PAGES_TOTAL,
        'cover' => 0,
        'headerText' => '',
        'footerText' => '{title}',
        'chapterBreak' => 1,
        'index' => 1,
        'description' => 1,
        'separators' => 1,
        'embedLimit' => 5,
    ];

    public function __construct(
        /** Width and height of the paper, in points. */
        public readonly float $width = 595.28,
        public readonly float $height = 841.89,
        public readonly bool $landscape = false,
        public readonly float $margin = 56.0,
        public readonly float $textSize = 10.0,
        public readonly string $pageNumbers = self::PAGES_TOTAL,
        /** A first page of its own, with the logo of the platform. */
        public readonly bool $cover = false,
        public readonly string $headerText = '',
        public readonly string $footerText = '{title}',
        /** Each space of a document on a new page. */
        public readonly bool $chapterBreak = true,
        /** The list of the spaces, in a document that holds several. */
        public readonly bool $index = true,
        /** A line between the content, in Markdown and text files. */
        public readonly bool $separators = true,
    ) {
    }

    public static function fromModule(Module $module): self
    {
        $value = static fn(string $name) => self::setting($module, $name);
        [$width, $height] = $value('paperSize') === Module::PAPER_LETTER ? [612.0, 792.0] : [595.28, 841.89];
        $landscape = $value('orientation') === self::LANDSCAPE;

        return new self(
            $landscape ? $height : $width,
            $landscape ? $width : $height,
            $landscape,
            self::MARGINS[$value('margins')] ?? self::MARGINS['normal'],
            self::SIZES[$value('textSize')] ?? self::SIZES['normal'],
            in_array($value('pageNumbers'), [self::PAGES_NONE, self::PAGES_NUMBER], true) ? $value('pageNumbers') : self::PAGES_TOTAL,
            (bool)$value('cover'),
            (string)$value('headerText'),
            (string)$value('footerText'),
            (bool)$value('chapterBreak'),
            (bool)$value('index'),
            (bool)$value('separators'),
        );
    }

    /** The stored value of a setting, or its default. */
    public static function setting(Module $module, string $name): mixed
    {
        return $module->settings->get($name, self::DEFAULTS[$name]);
    }

    /**
     * The text of the header or footer of a page.
     *
     * @param string $title the space on this page
     */
    public static function fill(string $text, string $title): string
    {
        return trim(strtr($text, [
            '{title}' => $title,
            '{site}' => (string)Yii::$app->name,
            '{date}' => Yii::$app->formatter->asDate(time(), 'medium'),
        ]));
    }
}
