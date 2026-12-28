<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\spaceScribe\controllers;

use humhub\modules\admin\components\Controller;
use humhub\modules\admin\permissions\ManageModules;
use humhub\modules\spaceScribe\models\ConfigureForm;
use humhub\modules\spaceScribe\Module;
use Yii;

/**
 * The settings of the module, for those who manage the modules.
 *
 * @property Module $module
 */
class AdminController extends Controller
{
    /**
     * @inheritdoc
     */
    protected function getAccessRules()
    {
        return [
            ['permissions' => [ManageModules::class]],
        ];
    }

    public function actionIndex()
    {
        $form = new ConfigureForm($this->module);
        if ($form->load(Yii::$app->request->post()) && $form->save()) {
            $this->view->saved();

            return $this->redirect(['index']);
        }

        return $this->render('index', ['model' => $form]);
    }

    /** Back to the default settings; exports and permissions stay. */
    public function actionReset()
    {
        $this->forcePostRequest();
        (new ConfigureForm($this->module))->reset();
        $this->view->success(Yii::t('SpaceScribeModule.base', 'The default settings are back.'));

        return $this->redirect(['index']);
    }
}
