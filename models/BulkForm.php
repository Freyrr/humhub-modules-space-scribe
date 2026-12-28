<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\spaceScribe\models;

use humhub\modules\space\models\Space;
use Yii;

/**
 * The export of several spaces, for the administrators of the platform.
 */
class BulkForm extends BaseExportForm
{
    /** One file for each space, numbered in the order chosen. */
    public const LAYOUT_ZIP = 'zip';
    /** One document, with an index and a chapter for each space. */
    public const LAYOUT_DOCUMENT = 'document';

    /** @var int[] in the order of the export */
    public $spaces = [];
    /** @var int[] those chosen one by one, which come first */
    public array $chosen = [];
    /**
     * "Select all" when they are too many for the page: it sends the texts
     * that were searched, and the server finds the spaces.
     *
     * @var string[] parts of the names, '' for all; sent as JSON
     */
    public $all = [];
    /** @var int[] left out of those */
    public $except = [];
    public $layout = self::LAYOUT_ZIP;

    public function rules()
    {
        return array_merge(parent::rules(), [
            ['layout', 'filter', 'filter' => static fn($value) => is_string($value) ? $value : ''],
            ['layout', 'required'],
            ['layout', 'in', 'range' => array_keys(self::layoutOptions())],
            ['all', 'filter', 'filter' => self::texts(...)],
            ['except', 'filter', 'filter' => self::ids(...)],
            ['spaces', 'filter', 'filter' => function ($value) {
                $this->chosen = self::ids($value);
                // Those deleted meanwhile are left out here, as they are not in the page any more.
                $ids = $this->chosen === [] ? []
                    : array_values(array_intersect($this->chosen, array_map('intval', Space::find()->select('id')->where(['id' => $this->chosen])->column())));

                return $this->all === [] ? $ids
                    : array_keys(array_flip($ids) + array_diff_key(array_flip(SpaceList::idsWith($this->all)), array_flip($this->except)));
            }],
            ['spaces', 'required', 'message' => Yii::t('SpaceScribeModule.base', 'Choose at least one space.')],
        ]);
    }

    /** @return int[] the page sends them in one field, separated by commas */
    private static function ids(mixed $value): array
    {
        $value = is_string($value) ? explode(',', $value) : $value;

        return is_array($value)
            ? array_values(array_unique(array_map('intval', array_filter($value, static fn($id) => is_scalar($id) && ctype_digit((string)$id) && strlen((string)$id) < 11)))) : [];
    }

    /** @return string[] */
    public static function texts(mixed $value): array
    {
        $texts = is_string($value) ? json_decode($value, true, 3) : $value;
        $texts = is_array($texts) ? array_map(static fn($text) => trim(mb_substr($text, 0, 100)), array_filter($texts, 'is_string')) : [];

        return array_slice(array_values(array_unique($texts)), 0, 50);
    }

    public function attributeLabels()
    {
        return array_merge(parent::attributeLabels(), [
            'spaces' => Yii::t('SpaceScribeModule.base', 'Spaces'),
            'layout' => Yii::t('SpaceScribeModule.base', 'Result'),
        ]);
    }

    /** @return array<string, string> */
    public static function layoutOptions(): array
    {
        return [
            self::LAYOUT_ZIP => Yii::t('SpaceScribeModule.base', 'One file for each space, numbered in this order, in a ZIP file'),
            self::LAYOUT_DOCUMENT => Yii::t('SpaceScribeModule.base', 'One document with an index and the spaces one after the other'),
        ];
    }

    /**
     * What the job needs to do this export.
     */
    public function options(): array
    {
        return $this->getAttributes(['format', 'layout', 'from', 'to', 'comments', 'images']);
    }

    /** @return array[] id, name, count and problem of the spaces, in their order */
    public function entries(): array
    {
        $names = Space::find()->select(['name', 'id'])->where(['id' => $this->spaces])->indexBy('id')->column();

        return array_map(static fn($id) => ['id' => $id, 'name' => (string)$names[$id], 'count' => 0, 'problem' => null], $this->spaces);
    }
}
