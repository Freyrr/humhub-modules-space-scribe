<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\spaceScribe;

use humhub\modules\admin\permissions\ManageModules;
use humhub\modules\content\components\ContentContainerActiveRecord;
use humhub\modules\content\components\ContentContainerModule;
use humhub\modules\content\components\ContentContainerModuleManager;
use humhub\modules\content\models\ContentContainerModuleState;
use humhub\modules\content\models\ContentContainerPermission;
use humhub\modules\space\models\Space;
use humhub\modules\spaceScribe\permissions\ExportConversation;
use humhub\modules\spaceScribe\services\BulkStore;
use humhub\modules\spaceScribe\services\DocumentStyle;
use humhub\modules\spaceScribe\services\Exporter;
use Throwable;
use Yii;
use yii\helpers\FileHelper;
use yii\helpers\Url;

/**
 * Space Scribe: a space module that exports the conversation of the space
 * (content of the stream and comments) as PDF, DOCX, Markdown, text, JSON or
 * XML.
 *
 * Global settings, stored with the module settings:
 * - formats: comma-separated FORMAT_* constants the spaces may use
 * - maxEntries: most content in one export, 0 = no limit
 * - maxParallel: exports of single spaces that may run together, 0 = no limit
 * - includeImages: whether images may be put in the files
 * - how the documents look: see services\DocumentStyle
 */
class Module extends ContentContainerModule
{
    public const FORMAT_PDF = 'pdf';
    public const FORMAT_DOCX = 'docx';
    public const FORMAT_MD = 'md';
    public const FORMAT_TXT = 'txt';
    public const FORMAT_JSON = 'json';
    public const FORMAT_XML = 'xml';
    public const FORMATS = [self::FORMAT_PDF, self::FORMAT_DOCX, self::FORMAT_MD, self::FORMAT_TXT, self::FORMAT_JSON, self::FORMAT_XML];
    /** Formats that can hold the images themselves. */
    public const FORMATS_WITH_IMAGES = [self::FORMAT_PDF, self::FORMAT_DOCX, self::FORMAT_JSON, self::FORMAT_XML];

    public const PAPER_A4 = 'a4';
    public const PAPER_LETTER = 'letter';

    public const DEFAULT_MAX_ENTRIES = 5000;
    public const DEFAULT_MAX_PARALLEL = 2;

    /** An export is stopped, with a message to the user, after this many seconds. */
    public int $maxSeconds = 900;

    /**
     * The same for an export of several spaces. Less than the hour HumHub
     * gives to a job of its queue.
     */
    public int $bulkMaxSeconds = 3300;

    /** Exports of several spaces are deleted after this many days. */
    public int $bulkDays = 7;

    /**
     * Where they are kept. The web server and the queue must share it, and
     * nobody may reach it with a browser.
     */
    public string $bulkDirectory = '@runtime/space-scribe-bulk';

    /** Images are reduced to this width or height, in pixels. */
    public int $maxImagePixels = 1200;

    /**
     * Memory one image may take while it is reduced, in bytes. ImageMagick
     * takes it outside the limit of PHP. Larger images are listed, not shown.
     */
    public int $maxImageMemory = 314572800;

    /** Image files larger than this many bytes are listed, not shown. */
    public int $maxImageBytes = 26214400;

    /**
     * Attributes searched for the text of a content that is not a post, in
     * this order: other modules have no common way to give their text.
     *
     * @var string[]
     */
    public array $textAttributes = ['message', 'description', 'text', 'body'];

    /** @return string[] the formats the administrators allow, never empty */
    public function getFormats(): array
    {
        $formats = array_values(array_intersect(self::FORMATS, explode(',', (string)$this->settings->get('formats'))));

        return $formats === [] ? self::FORMATS : $formats;
    }

    public function getMaxEntries(): int
    {
        return max(0, (int)$this->settings->get('maxEntries', self::DEFAULT_MAX_ENTRIES));
    }

    public function getMaxParallel(): int
    {
        return max(0, min(100, (int)$this->settings->get('maxParallel', self::DEFAULT_MAX_PARALLEL)));
    }

    public function getIncludeImages(): bool
    {
        return (bool)$this->settings->get('includeImages', true);
    }

    /** Largest image put in JSON and XML files, in bytes. */
    public function getEmbedLimit(): int
    {
        return max(1, min(50, (int)DocumentStyle::setting($this, 'embedLimit'))) * 1048576;
    }

    /**
     * Whether the current user may export the conversation of the space.
     */
    public function canExport(Space $space): bool
    {
        return !Yii::$app->user->isGuest
            && $space->moduleManager->isEnabled($this->id)
            && $space->getPermissionManager()->can(ExportConversation::class);
    }

    /**
     * Every space has the module from the start, new ones too. A space can
     * deactivate it, and the administrators can choose another default state
     * in the list of modules: that one is kept.
     *
     * @inheritdoc
     */
    public function enable()
    {
        $result = parent::enable();
        if ($result !== false && ContentContainerModuleManager::getDefaultState(Space::class, $this->id) === null) {
            ContentContainerModuleManager::setDefaultState(Space::class, $this->id, ContentContainerModuleState::STATE_ENABLED);
        }

        return $result;
    }

    /**
     * The module has no tables. HumHub removes its settings; the permissions
     * set in the spaces and the files of the exports are removed here.
     *
     * @inheritdoc
     */
    public function disable()
    {
        try {
            ContentContainerPermission::deleteAll(['module_id' => $this->id]);
            FileHelper::removeDirectory(Yii::getAlias(Exporter::DIRECTORY));
            (new BulkStore($this))->removeAll();
        } catch (Throwable $e) {
            Yii::error($e, 'space-scribe');
        }

        return parent::disable();
    }

    /**
     * @inheritdoc
     */
    public function getContentContainerTypes()
    {
        return [Space::class];
    }

    /**
     * @inheritdoc
     */
    public function getPermissions($contentContainer = null)
    {
        return $contentContainer instanceof Space ? [new ExportConversation()] : [];
    }

    /**
     * @inheritdoc
     */
    public function getContentContainerName(ContentContainerActiveRecord $container)
    {
        return Yii::t('SpaceScribeModule.base', 'Space Scribe');
    }

    /**
     * @inheritdoc
     */
    public function getContentContainerDescription(ContentContainerActiveRecord $container)
    {
        return $this->getDescription();
    }

    /**
     * @inheritdoc
     */
    public function getDescription()
    {
        return Yii::t('SpaceScribeModule.base', 'Exports the whole conversation of a space as PDF, Word (DOCX), Markdown, text, JSON or XML.');
    }

    /**
     * Empty for those who cannot open the settings.
     *
     * @inheritdoc
     */
    public function getConfigUrl()
    {
        return Yii::$app->user->can(ManageModules::class) ? Url::to(['/space-scribe/admin']) : '';
    }
}
