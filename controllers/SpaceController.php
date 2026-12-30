<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\spaceScribe\controllers;

use humhub\components\access\ControllerAccess;
use humhub\modules\content\components\ContentContainerController;
use humhub\modules\space\models\Space;
use humhub\modules\spaceScribe\models\ExportForm;
use humhub\modules\spaceScribe\Module;
use humhub\modules\spaceScribe\services\BulkStore;
use humhub\modules\spaceScribe\services\RightToLeft;
use Throwable;
use Yii;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;

/**
 * The export page of a space.
 *
 * @property Module $module
 * @property Space $contentContainer
 */
class SpaceController extends ContentContainerController
{
    /** Tells the next page that its download is to start, also when the queue was faster than the page. */
    private const STARTED = 'space-scribe-started';

    /**
     * @inheritdoc
     */
    public $validContentContainerClasses = [Space::class];

    /**
     * @inheritdoc
     */
    protected function getAccessRules()
    {
        return [
            [ControllerAccess::RULE_LOGGED_IN_ONLY],
            [ControllerAccess::RULE_POST => ['check', 'export', 'delete']],
        ];
    }

    /**
     * @inheritdoc
     */
    public function beforeAction($action)
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        if (!$this->module->canExport($this->contentContainer)) {
            throw new ForbiddenHttpException(Yii::t('SpaceScribeModule.base', 'You are not allowed to export the conversation of this space.'));
        }

        return true;
    }

    public function actionIndex()
    {
        return $this->renderForm(new ExportForm($this->module, $this->contentContainer));
    }

    /** Asked by the page before a PDF export, see RightToLeft. */
    public function actionCheck()
    {
        $form = new ExportForm($this->module, $this->contentContainer);
        $valid = $form->load(Yii::$app->request->post()) && $form->validate();
        Yii::$app->session->close();

        return $this->asJson(RightToLeft::check($form, $valid ? [$this->contentContainer] : null));
    }

    public function actionExport()
    {
        $form = new ExportForm($this->module, $this->contentContainer);
        if (!$form->load(Yii::$app->request->post()) || !$form->validate()) {
            return $this->renderForm($form);
        }

        try {
            if (Yii::$app->user->impersonation->isActive()) {
                // The job could not know what the administrator behind may see.
                $form->addError('format', Yii::t('SpaceScribeModule.base', 'Not possible while you act as another user.'));
            } elseif (!$this->store()->start((int)Yii::$app->user->id, $form->options(), $form->entries(), (int)$this->contentContainer->id)) {
                $form->addError('format', Yii::t('SpaceScribeModule.base', 'Another export of yours is still running. Try again when it has ended.'));
            }
        } catch (Throwable $e) {
            Yii::error($e, 'space-scribe');
            $form->addError('format', Yii::t('SpaceScribeModule.base', 'The export failed. The administrators of the platform find the reason in the log.'));
        }

        if ($form->hasErrors()) {
            return $this->renderForm($form);
        }
        Yii::$app->session->setFlash(self::STARTED, true);

        return $this->redirect($this->contentContainer->createUrl('/space-scribe/space/index'));
    }

    public function actionDownload(string $token)
    {
        $state = $this->state($token);
        $path = $this->store()->directory($token) . '/' . basename((string)$state['file']);
        if ($state['status'] !== BulkStore::DONE || !is_file($path)) {
            throw new NotFoundHttpException();
        }
        Yii::$app->session->close();

        return Yii::$app->response->sendFile($path, $state['name']);
    }

    public function actionDelete(string $token)
    {
        $this->state($token);
        $this->store()->delete($token);

        return $this->redirect($this->contentContainer->createUrl('/space-scribe/space/index'));
    }

    private function store(): BulkStore
    {
        return new BulkStore($this->module);
    }

    /** Only the own exports, and of this space: beforeAction() checked the permission for it. */
    private function state(string $token): array
    {
        $state = $this->store()->find($token);
        if ($state === null || $state['userId'] !== (int)Yii::$app->user->id || $state['space'] !== (int)$this->contentContainer->id) {
            throw new NotFoundHttpException();
        }

        return $state;
    }

    private function renderForm(ExportForm $form)
    {
        $exports = [];
        try {
            $exports = array_filter($this->store()->findAll((int)Yii::$app->user->id), fn($export) => $export['space'] === (int)$this->contentContainer->id);
        } catch (Throwable $e) {
            Yii::error($e, 'space-scribe');
        }

        return $this->render('index', [
            'exports' => $exports,
            'started' => (bool)Yii::$app->session->getFlash(self::STARTED, false, true),
            'space' => $this->contentContainer,
            'model' => $form,
            'count' => $form->reader()->count(),
        ]);
    }
}
