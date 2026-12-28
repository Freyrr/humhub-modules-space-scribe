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
use humhub\modules\spaceScribe\services\Exporter;
use humhub\modules\spaceScribe\services\ExportSlots;
use humhub\modules\spaceScribe\services\RightToLeft;
use Throwable;
use Yii;
use yii\web\Cookie;
use yii\web\ForbiddenHttpException;
use yii\web\Response;

/**
 * The export page of a space.
 *
 * @property Module $module
 * @property Space $contentContainer
 */
class SpaceController extends ContentContainerController
{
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
            [ControllerAccess::RULE_POST => ['check', 'export']],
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

        $slots = new ExportSlots($this->module);
        try {
            $busy = $slots->take((int)Yii::$app->user->id);
            if ($busy !== null) {
                $form->addError('format', $busy === ExportSlots::BUSY_USER
                    ? Yii::t('SpaceScribeModule.base', 'Another export of yours is still running. Try again when it has ended.')
                    : Yii::t('SpaceScribeModule.base', 'Too many exports are running now. Try again in a few minutes.'));

                return $this->renderForm($form);
            }
            // The other pages of the user would wait for the end of the export.
            Yii::$app->session->close();
            $exporter = new Exporter($this->module, $form);
            $path = $exporter->run();
        } catch (Throwable $e) {
            Exporter::log($e);
            $form->addError('format', Exporter::isTooLarge($e)
                ? Yii::t('SpaceScribeModule.base', 'This export is too large for the server. Choose a shorter period, or leave out the images.')
                : Yii::t('SpaceScribeModule.base', 'The export failed. The administrators of the platform find the reason in the log.'));

            return $this->renderForm($form);
        } finally {
            $slots->release();
        }

        // It holds the conversation: removed as soon as it is sent, and also
        // when the user stops the download.
        $remove = static fn() => Exporter::discard($path);
        Yii::$app->response->on(Response::EVENT_AFTER_SEND, $remove);
        register_shutdown_function($remove);

        // The page waits for this cookie to offer the next export.
        $download = Yii::$app->request->post('download');
        if (is_string($download) && preg_match('/^[a-z0-9]{8,40}$/D', $download)) {
            Yii::$app->response->cookies->add(new Cookie([
                'name' => 'space-scribe-download',
                'value' => $download,
                'expire' => time() + 60,
                'httpOnly' => false,
                'secure' => Yii::$app->request->isSecureConnection,
                'sameSite' => Cookie::SAME_SITE_LAX,
            ]));
        }

        return Yii::$app->response->sendFile($path, $exporter->getFileName(), ['mimeType' => $exporter->getMimeType()]);
    }

    private function renderForm(ExportForm $form)
    {
        return $this->render('index', [
            'space' => $this->contentContainer,
            'model' => $form,
            'count' => $form->reader()->count(),
        ]);
    }
}
