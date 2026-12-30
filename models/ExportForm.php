<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\spaceScribe\models;

use humhub\modules\space\models\Space;
use humhub\modules\spaceScribe\Module;
use humhub\modules\spaceScribe\services\ConversationReader;
use Yii;

/**
 * The export of one space.
 */
class ExportForm extends BaseExportForm
{
    public function __construct(Module $module, public readonly Space $space, $config = [])
    {
        parent::__construct($module, $config);
    }

    /**
     * An export is complete or it is not made: nothing is ever left out
     * because the space is too large.
     */
    public function afterValidate()
    {
        parent::afterValidate();
        if ($this->hasErrors()) {
            return;
        }
        $count = $this->reader()->count();
        $max = $this->module->getMaxEntries();
        if ($count === 0) {
            $this->addError('from', Yii::t('SpaceScribeModule.base', 'There is nothing to export in this period.'));
        } elseif ($max > 0 && $count > $max) {
            $this->addError('from', Yii::t('SpaceScribeModule.base', 'This export would hold {count} items; at most {max} are allowed. Choose a shorter period.', ['count' => $count, 'max' => $max]));
        }
    }

    /** What the job needs to do this export, see BulkStore. */
    public function options(): array
    {
        return $this->getAttributes(['format', 'from', 'to', 'comments', 'images']);
    }

    /** @return array[] as BulkForm::entries() */
    public function entries(): array
    {
        return [['id' => (int)$this->space->id, 'name' => (string)$this->space->name, 'count' => 0, 'problem' => null]];
    }

    public function reader(): ConversationReader
    {
        return $this->readerFor($this->space);
    }
}
