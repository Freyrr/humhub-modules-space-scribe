<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\spaceScribe\permissions;

use humhub\libs\BasePermission;
use humhub\modules\space\models\Space;
use Yii;

/**
 * Export the conversation of a space. By default its owner and its
 * administrators; the other roles of the space can be allowed in its
 * permissions. An export holds only what the user can read in the space.
 */
class ExportConversation extends BasePermission
{
    /**
     * @inheritdoc
     */
    protected $moduleId = 'space-scribe';

    /**
     * @inheritdoc
     */
    public $defaultAllowedGroups = [
        Space::USERGROUP_OWNER,
        Space::USERGROUP_ADMIN,
    ];

    /**
     * People who are not in the space can never export it.
     *
     * @inheritdoc
     */
    protected $fixedGroups = [
        Space::USERGROUP_OWNER,
        Space::USERGROUP_ADMIN,
        Space::USERGROUP_USER,
        Space::USERGROUP_GUEST,
    ];

    /**
     * @inheritdoc
     */
    public function getTitle()
    {
        return Yii::t('SpaceScribeModule.base', 'Export the conversation');
    }

    /**
     * @inheritdoc
     */
    public function getDescription()
    {
        return Yii::t('SpaceScribeModule.base', 'Allows the user to download the conversation of the space as a file.');
    }
}
