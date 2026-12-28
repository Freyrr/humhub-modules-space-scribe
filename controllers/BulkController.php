<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\spaceScribe\controllers;

use humhub\components\access\ControllerAccess;
use humhub\modules\admin\components\Controller;
use humhub\modules\space\models\Space;
use humhub\modules\spaceScribe\jobs\BulkExportJob;
use humhub\modules\spaceScribe\models\BulkForm;
use humhub\modules\spaceScribe\models\SpaceList;
use humhub\modules\spaceScribe\Module;
use humhub\modules\spaceScribe\services\BulkStore;
use humhub\modules\spaceScribe\services\ExportSlots;
use humhub\modules\spaceScribe\services\RightToLeft;
use Throwable;
use Yii;
use yii\web\NotFoundHttpException;

/**
 * Export of several spaces, for the administrators of the platform. Each one
 * sees only the exports they asked for: they hold what that person can see.
 *
 * @property Module $module
 */
class BulkController extends Controller
{
    /**
     * @inheritdoc
     */
    protected function getAccessRules()
    {
        return [
            [ControllerAccess::RULE_ADMIN_ONLY],
            [ControllerAccess::RULE_POST => ['check', 'create', 'delete']],
        ];
    }

    public function actionIndex()
    {
        return $this->renderPage(new BulkForm($this->module));
    }

    /**
     * More rows for the list of the page.
     *
     * @param string $all whether all that match are wanted, for "Select all"
     * @param string $selected see BulkForm::$all
     */
    public function actionSpaces(string $text = '', string $offset = '0', string $all = '', string $selected = '')
    {
        Yii::$app->session->close();
        if ($all === '1' && SpaceList::count($text) > SpaceList::$most) {
            return $this->asJson(['many' => true]);
        }
        $spaces = SpaceList::find($text, (int)$offset, $all === '1' ? SpaceList::$most : SpaceList::PAGE, BulkForm::texts($selected));

        return $this->asJson([
            'html' => $this->renderPartial('_rows', ['rows' => $spaces['rows'], 'chosen' => false]),
            'more' => $spaces['more'],
        ]);
    }

    /** Asked by the page before a PDF export, see RightToLeft. */
    public function actionCheck()
    {
        $form = new BulkForm($this->module);
        $valid = $form->load(Yii::$app->request->post()) && $form->validate();
        Yii::$app->session->close();

        return $this->asJson(RightToLeft::check($form, $valid ? self::inOrder($form->spaces) : null));
    }

    /**
     * @param int[] $ids
     * @return iterable<Space> loaded some at a time
     */
    private static function inOrder(array $ids): iterable
    {
        foreach (array_chunk($ids, 100) as $some) {
            $spaces = Space::find()->where(['id' => $some])->indexBy('id')->all();
            foreach ($some as $id) {
                if (isset($spaces[$id])) {
                    yield $spaces[$id];
                }
            }
        }
    }

    public function actionCreate()
    {
        $form = new BulkForm($this->module);
        if (!$form->load(Yii::$app->request->post()) || !$form->validate()) {
            return $this->renderPage($form);
        }
        if (Yii::$app->user->impersonation->isActive()) {
            // The job could not know what the administrator behind may see.
            $form->addError('spaces', Yii::t('SpaceScribeModule.base', 'Not possible while you act as another user.'));

            return $this->renderPage($form);
        }

        $store = new BulkStore($this->module);
        $lock = ExportSlots::name('bulk-' . Yii::$app->user->id);
        $locked = false;
        $state = null;
        try {
            $locked = Yii::$app->mutex->acquire($lock, 5);
            foreach ($locked ? $store->findAll((int)Yii::$app->user->id) : [] as $other) {
                $locked = $locked && !in_array($other['status'], [BulkStore::WAITING, BulkStore::RUNNING], true);
            }
            if (!$locked) {
                $form->addError('spaces', Yii::t('SpaceScribeModule.base', 'Another export of yours is still running. Try again when it has ended.'));

                return $this->renderPage($form);
            }
            $state = $store->create((int)Yii::$app->user->id, $form->options(), $form->entries());
            Yii::$app->queue->push(new BulkExportJob(['token' => $state['token']]));
        } catch (Throwable $e) {
            Yii::error($e, 'space-scribe');
            if ($state !== null) {
                $store->delete($state['token']);
            }
            $form->addError('spaces', Yii::t('SpaceScribeModule.base', 'The export failed. The administrators of the platform find the reason in the log.'));

            return $this->renderPage($form);
        } finally {
            Yii::$app->mutex->release($lock);
        }

        return $this->redirect(['index']);
    }

    public function actionDownload(string $token)
    {
        $state = $this->state($token);
        $path = (new BulkStore($this->module))->directory($token) . '/' . basename((string)$state['file']);
        if ($state['status'] !== BulkStore::DONE || !is_file($path)) {
            throw new NotFoundHttpException();
        }
        Yii::$app->session->close();

        return Yii::$app->response->sendFile($path, $state['name']);
    }

    public function actionDelete(string $token)
    {
        $this->state($token);
        (new BulkStore($this->module))->delete($token);

        return $this->redirect(['index']);
    }

    private function state(string $token): array
    {
        $state = (new BulkStore($this->module))->find($token);
        if ($state === null || $state['userId'] !== (int)Yii::$app->user->id) {
            throw new NotFoundHttpException();
        }

        return $state;
    }

    private function renderPage(BulkForm $form)
    {
        $exports = [];
        try {
            $exports = (new BulkStore($this->module))->findAll((int)Yii::$app->user->id);
        } catch (Throwable $e) {
            Yii::error($e, 'space-scribe');
        }
        $chosen = SpaceList::ofIds($form->chosen);
        $spaces = SpaceList::find(all: is_array($form->all) ? $form->all : []);
        $ids = array_column($chosen, 'id');
        $spaces['rows'] = array_filter($spaces['rows'], static fn($space) => !in_array($space['id'], $ids, true));

        return $this->render('index', ['model' => $form, 'spaces' => $spaces, 'chosen' => $chosen, 'exports' => $exports]);
    }
}
