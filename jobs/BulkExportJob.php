<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\spaceScribe\jobs;

use humhub\modules\queue\LongRunningActiveJob;
use humhub\modules\spaceScribe\Module;
use humhub\modules\spaceScribe\services\BulkExporter;
use Throwable;
use Yii;

/**
 * Writes an export, of a single space or of several.
 */
class BulkExportJob extends LongRunningActiveJob
{
    /** @var string the export, see BulkStore */
    public $token;

    /**
     * An error must not reach the queue, which could run the job again.
     *
     * @inheritdoc
     */
    public function run()
    {
        try {
            $module = Yii::$app->getModule('space-scribe');
            if ($module instanceof Module) {
                (new BulkExporter($module))->run((string)$this->token);
            }
        } catch (Throwable $e) {
            Yii::error($e, 'space-scribe');
        }
    }
}
