<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\spaceScribe\models;

use DateTimeImmutable;
use DateTimeZone;
use humhub\modules\space\models\Space;
use humhub\modules\spaceScribe\Module;
use humhub\modules\spaceScribe\services\ConversationReader;
use Yii;
use yii\base\Model;

/**
 * What every export asks: the format, the period and the parts of the
 * conversation.
 */
abstract class BaseExportForm extends Model
{
    public $format;
    /** @var string|null first day, Y-m-d, in the time zone of the user */
    public $from;
    /** @var string|null last day, included */
    public $to;
    public $comments = true;
    public $images = true;

    public function __construct(public readonly Module $module, $config = [])
    {
        parent::__construct($config);
    }

    public function init()
    {
        parent::init();
        $this->format = $this->module->getFormats()[0];
        $this->images = $this->module->getIncludeImages();
    }

    public function rules()
    {
        return [
            // A forged request can send lists, which the form could not show again.
            [['format', 'from', 'to', 'comments', 'images'], 'filter', 'filter' => static fn($value) => $value === null || is_scalar($value) ? $value : '?'],
            ['format', 'required'],
            ['format', 'in', 'range' => $this->module->getFormats()],
            [['from', 'to'], 'date', 'format' => 'php:Y-m-d', 'min' => '1970-01-01', 'max' => '2999-12-31'],
            ['to', 'compare', 'compareAttribute' => 'from', 'operator' => '>=', 'when' => fn() => !empty($this->from),
                'message' => Yii::t('SpaceScribeModule.base', 'The last day is before the first one.')],
            [['comments', 'images'], 'boolean'],
        ];
    }

    public function attributeLabels()
    {
        return [
            'format' => Yii::t('SpaceScribeModule.base', 'Format'),
            'from' => Yii::t('SpaceScribeModule.base', 'From'),
            'to' => Yii::t('SpaceScribeModule.base', 'To'),
            'comments' => Yii::t('SpaceScribeModule.base', 'Include the comments'),
            'images' => Yii::t('SpaceScribeModule.base', 'Include the images'),
        ];
    }

    public function attributeHints()
    {
        return [
            'images' => Yii::t('SpaceScribeModule.base', 'In PDF, Word, JSON and XML files. Markdown and text files hold links to the images.'),
        ];
    }

    public function withImages(): bool
    {
        return (bool)$this->images && $this->module->getIncludeImages() && in_array($this->format, Module::FORMATS_WITH_IMAGES, true);
    }

    public function readerFor(Space $space): ConversationReader
    {
        return new ConversationReader(
            $this->module,
            $space,
            $this->hasErrors() ? null : $this->boundary($this->from),
            $this->hasErrors() ? null : $this->boundary($this->to, 1),
            (bool)$this->comments,
        );
    }

    /**
     * Midnight of a day in the time zone of the user, as the database stores
     * it (the time zone of the application).
     */
    private function boundary(?string $day, int $daysLater = 0): ?string
    {
        if ($day === null || $day === '') {
            return null;
        }

        return (new DateTimeImmutable($day . ' 00:00:00', new DateTimeZone(Yii::$app->formatter->timeZone)))
            ->modify('+' . $daysLater . ' day')
            ->setTimezone(new DateTimeZone(Yii::$app->timeZone))
            ->format('Y-m-d H:i:s');
    }
}
