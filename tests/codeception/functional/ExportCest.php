<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace spaceScribe\functional;

use humhub\modules\content\components\ContentContainerModuleManager;
use humhub\modules\content\models\ContentContainerModuleState;
use humhub\modules\spaceScribe\models\SpaceList;
use humhub\modules\space\models\Space;
use humhub\modules\spaceScribe\jobs\BulkExportJob;
use humhub\modules\spaceScribe\services\BulkStore;
use humhub\modules\spaceScribe\services\Exporter;
use humhub\modules\spaceScribe\services\ExportSlots;
use spaceScribe\FunctionalTester;
use Yii;
use yii\db\Connection;
use yii\helpers\FileHelper;
use yii\mutex\MysqlMutex;

/**
 * Access to the pages, the entry in the menu of the space, the download.
 *
 * In the fixtures User1 is the administrator of space 2, and a member of
 * space 3, whose administrator is the one of the platform.
 */
class ExportCest
{
    public function _before(): void
    {
        $this->reset();
        foreach ([2, 3] as $id) {
            Space::findOne(['id' => $id])->moduleManager->enable('space-scribe');
        }
        Yii::$app->runtimeCache->flush();
    }

    public function _after(): void
    {
        $this->reset();
    }

    private function reset(): void
    {
        Yii::$app->db->createCommand()->delete('contentcontainer_module', ['module_id' => 'space-scribe'])->execute();
        Yii::$app->getModule('space-scribe')->settings->delete('formats');
        Yii::$app->runtimeCache->flush();
    }

    private function guid(int $id): string
    {
        return Space::findOne(['id' => $id])->guid;
    }

    public function testTheEntryIsRightBelowTheStream(FunctionalTester $I): void
    {
        $I->amUser1();
        // Not amOnSpace(): it loads the fixtures of the spaces again.
        $I->amOnRoute('/space/space', ['cguid' => $this->guid(2)]);
        $entries = $I->grabMultiple('#space-main-menu a', 'href');
        if (!str_contains($entries[0], 'space%2Fspace%2Fhome') || !str_contains($entries[1], 'space-scribe%2Fspace')) {
            throw new \RuntimeException('Wrong order: ' . implode(' ', $entries));
        }
        $I->click('Export conversation');
        $I->see('Downloads the conversation of this space');
    }

    public function testNoEntryWithoutThePermission(FunctionalTester $I): void
    {
        $I->amUser1();
        $I->amOnRoute('/space/space', ['cguid' => $this->guid(3)]);
        $I->seeResponseCodeIs(200);
        $I->dontSee('Export conversation');
        $I->amOnRoute('/space-scribe/space/index', ['cguid' => $this->guid(3)]);
        $I->seeResponseCodeIs(403);
        $I->sendAjaxPostRequest(Space::findOne(['id' => 3])->createUrl('/space-scribe/space/export'), ['ExportForm' => ['format' => 'md']]);
        $I->seeResponseCodeIs(403);
    }

    public function testNotWhereTheModuleIsDisabled(FunctionalTester $I): void
    {
        Space::findOne(['id' => 2])->moduleManager->disable('space-scribe');
        Yii::$app->runtimeCache->flush();
        $I->amUser1();
        $I->amOnRoute('/space/space', ['cguid' => $this->guid(2)]);
        $I->dontSee('Export conversation');
    }

    /** From the start, also in a space nobody has touched, for its owner. */
    public function testEverySpaceHasIt(FunctionalTester $I): void
    {
        ContentContainerModuleState::deleteAll(['module_id' => 'space-scribe']);
        $module = Yii::$app->getModule('space-scribe');
        $module->disable();
        Yii::$app->moduleManager->flushCache();
        $module->enable();
        $module->settings->reload();
        Yii::$app->runtimeCache->flush();
        $I->amUser1();
        $I->amOnRoute('/space/space', ['cguid' => $this->guid(2)]);
        $I->see('Export conversation');
        $I->amOnRoute('/space-scribe/space/index', ['cguid' => $this->guid(2)]);
        $I->seeResponseCodeIs(200);
        // Not for somebody who is only a member of it.
        $I->amUser2(true);
        $I->amOnRoute('/space/space', ['cguid' => $this->guid(2)]);
        $I->dontSee('Export conversation');
        // The administrators choose another default: it is not changed back.
        ContentContainerModuleManager::setDefaultState(Space::class, 'space-scribe', ContentContainerModuleState::STATE_DISABLED);
        $module->enable();
        if (ContentContainerModuleManager::getDefaultState(Space::class, 'space-scribe') !== ContentContainerModuleState::STATE_DISABLED) {
            throw new \RuntimeException('Default state changed');
        }
        ContentContainerModuleManager::setDefaultState(Space::class, 'space-scribe', ContentContainerModuleState::STATE_ENABLED);
    }

    /** The cookie that tells the page that the download has started. */
    public function testThePageLearnsOfTheDownload(FunctionalTester $I): void
    {
        $I->amUser1();
        foreach (['abcdef0123456789' => true, 'x' => false, "abcdefgh1234\r\nx" => false] as $download => $expected) {
            Yii::$app->response->cookies->removeAll();
            $I->amOnRoute('/space-scribe/space/index', ['cguid' => $this->guid(2)]);
            $I->sendAjaxPostRequest(Space::findOne(['id' => 2])->createUrl('/space-scribe/space/export'), ['ExportForm' => ['format' => 'md'], 'download' => $download]);
            $I->seeResponseCodeIs(200);
            if ($expected) {
                $I->seeCookie('space-scribe-download');
                $I->resetCookie('space-scribe-download');
            } else {
                $I->dontSeeCookie('space-scribe-download');
            }
        }
        $I->sendAjaxPostRequest(Space::findOne(['id' => 2])->createUrl('/space-scribe/space/export'), ['ExportForm' => ['format' => 'md'], 'download' => ['x' => 'y']]);
        $I->seeResponseCodeIs(200);
    }

    public function testDownload(FunctionalTester $I): void
    {
        $I->amUser1();
        foreach (['pdf' => '%PDF-', 'docx' => 'PK', 'md' => '# ['] as $format => $start) {
            $I->amOnRoute('/space-scribe/space/index', ['cguid' => $this->guid(2)]);
            $I->submitForm('#space-scribe-export', ['ExportForm[format]' => $format]);
            $I->seeResponseCodeIs(200);
            if (!str_starts_with($I->grabPageSource(), $start)) {
                throw new \RuntimeException($format . ' starts with ' . bin2hex(substr($I->grabPageSource(), 0, 40)));
            }
        }
    }

    /** What the page asks before a PDF export. */
    private function check(FunctionalTester $I, string $url, array $values, array $spaces): void
    {
        $I->sendAjaxPostRequest($url, $values);
        $I->seeResponseCodeIs(200);
        if (json_decode($I->grabPageSource(), true) !== ['found' => $spaces !== [], 'spaces' => $spaces, 'busy' => false]) {
            throw new \RuntimeException($I->grabPageSource());
        }
    }

    public function testTheCheckBeforeAPdf(FunctionalTester $I): void
    {
        $I->amUser1();
        $I->amOnRoute('/space-scribe/space/index', ['cguid' => $this->guid(2)]);
        $I->seeElement('#space-scribe-export[data-check]');
        $url = Space::findOne(['id' => 2])->createUrl('/space-scribe/space/check');
        $this->check($I, $url, ['ExportForm' => ['format' => 'pdf']], []);
        $this->check($I, $url, [], []);
        Space::updateAll(['description' => 'שלום'], ['id' => [2, 3]]);
        $this->check($I, $url, ['ExportForm' => ['format' => 'pdf']], ['Space 2']);
        // Nobody learns anything about the spaces they may not export.
        $I->sendAjaxPostRequest(Space::findOne(['id' => 3])->createUrl('/space-scribe/space/check'), ['ExportForm' => ['format' => 'pdf']]);
        $I->seeResponseCodeIs(403);
        $I->sendAjaxPostRequest('/index-test.php?r=space-scribe%2Fbulk%2Fcheck', ['BulkForm' => ['spaces' => ['3'], 'format' => 'pdf']]);
        $I->seeResponseCodeIs(403);
    }

    public function testTheCheckOfSeveralSpaces(FunctionalTester $I): void
    {
        Space::updateAll(['description' => ''], ['id' => 1]);
        Space::updateAll(['description' => 'שלום'], ['id' => 3]);
        $I->amAdmin();
        $I->amOnRoute('/space-scribe/bulk');
        $I->seeElement('#space-scribe-bulk[data-check]');
        $url = '/index-test.php?r=space-scribe%2Fbulk%2Fcheck';
        $form = ['spaces' => ['1', '3'], 'layout' => 'zip', 'format' => 'pdf'];
        $this->check($I, $url, ['BulkForm' => $form], ['Space 3']);
        $this->check($I, $url, ['BulkForm' => ['format' => 'docx'] + $form], []);
        $this->check($I, $url, ['BulkForm' => ['spaces' => ['x' => ['y']]] + $form], []);
    }

    public function testMoreSpacesForTheList(FunctionalTester $I): void
    {
        $url = '/index-test.php?r=space-scribe%2Fbulk%2Fspaces';
        $I->amAdmin();
        $I->sendAjaxGetRequest($url . '&text=space%203');
        $I->seeResponseCodeIs(200);
        $result = json_decode($I->grabPageSource(), true);
        if (substr_count($result['html'], '<li') !== 1 || !str_contains($result['html'], 'data-id="3"') || $result['more'] !== false) {
            throw new \RuntimeException($I->grabPageSource());
        }
        $I->sendAjaxGetRequest($url . '&text[]=x&offset[]=1');
        $I->seeResponseCodeIs(400);
        foreach (['&offset=-5', '&offset=99999999999999999999', '&all=1&text=%25'] as $odd) {
            $I->sendAjaxGetRequest($url . $odd);
            $I->seeResponseCodeIs(200);
        }
    }

    public function testMoreSpacesOnlyForAdministrators(FunctionalTester $I): void
    {
        $I->amUser1();
        $I->sendAjaxGetRequest('/index-test.php?r=space-scribe%2Fbulk%2Fspaces');
        $I->seeResponseCodeIs(403);
    }

    /** The page asks again while others are searching; an export is not kept waiting. */
    public function testTheSearchHasPlacesOfItsOwn(FunctionalTester $I): void
    {
        $I->amUser1();
        $I->amOnRoute('/space-scribe/space/index', ['cguid' => $this->guid(2)]);
        $url = Space::findOne(['id' => 2])->createUrl('/space-scribe/space/check');
        // Locks belong to a connection: others hold theirs with another one.
        $other = new Connection(['dsn' => Yii::$app->db->dsn, 'username' => Yii::$app->db->username, 'password' => Yii::$app->db->password]);
        $other->open();
        $mutex = new MysqlMutex(['db' => $other]);
        try {
            foreach ([['place-1', 'place-2'], ['search-place-1']] as $names) {
                foreach ($names as $name) {
                    $mutex->acquire(ExportSlots::name($name));
                }
                $this->check($I, $url, ['ExportForm' => ['format' => 'pdf']], []);
            }
            $mutex->acquire(ExportSlots::name('search-place-2'));
            $I->sendAjaxPostRequest($url, ['ExportForm' => ['format' => 'pdf']]);
            $I->seeResponseCodeIs(200);
            if (json_decode($I->grabPageSource(), true) !== ['found' => false, 'spaces' => [], 'busy' => true]) {
                throw new \RuntimeException($I->grabPageSource());
            }
            $mutex->release(ExportSlots::name('search-place-2'));
        } finally {
            $other->close();
        }
        $this->check($I, $url, ['ExportForm' => ['format' => 'pdf']], []);
    }

    public function testSelectAllOfVeryManySpaces(FunctionalTester $I): void
    {
        $I->amAdmin();
        // What was selected is still there after an error.
        $I->amOnRoute('/space-scribe/bulk');
        $I->submitForm('#space-scribe-bulk', ['BulkForm[all]' => '["Space"]', 'BulkForm[except]' => '3', 'BulkForm[from]' => 'x']);
        $I->seeResponseCodeIs(200);
        $I->seeElement('#space-scribe-selected[value=\'["Space"]\']');
        $I->seeElement('#space-scribe-list li[data-id="3"][data-all="1"]:not(.of-all)');
        $I->seeElement('#space-scribe-list li.of-all');

        $url = '/index-test.php?r=space-scribe%2Fbulk%2Fspaces&all=1';
        $most = SpaceList::$most;
        try {
            SpaceList::$most = 1;
            $I->amOnPage($url);
            $I->seeResponseCodeIs(200);
            $I->see('{"many":true}');
            $I->amOnPage($url . '&text=Space+3');
            $I->dontSee('many');
        } finally {
            SpaceList::$most = $most;
        }
        $I->amOnPage('/index-test.php?r=space-scribe%2Fbulk%2Fspaces&selected=' . urlencode('["Space 3"]'));
        if (substr_count(json_decode($I->grabPageSource(), true)['html'], ' checked') !== 1) {
            throw new \RuntimeException($I->grabPageSource());
        }
    }

    public function testAnEmptyPeriodIsExplained(FunctionalTester $I): void
    {
        $I->amUser1();
        $I->amOnRoute('/space-scribe/space/index', ['cguid' => $this->guid(2)]);
        $I->submitForm('#space-scribe-export', ['ExportForm[from]' => '1999-01-01', 'ExportForm[to]' => '1999-01-02']);
        $I->see('There is nothing to export in this period.');
    }

    public function testAFailureIsAMessage(FunctionalTester $I): void
    {
        $I->amUser1();
        // A file where the module needs its directory: nothing can be written.
        $root = Yii::getAlias(Exporter::DIRECTORY);
        FileHelper::removeDirectory($root);
        touch($root);
        try {
            $I->amOnRoute('/space-scribe/space/index', ['cguid' => $this->guid(2)]);
            $I->submitForm('#space-scribe-export', ['ExportForm[format]' => 'pdf']);
            $I->seeResponseCodeIs(200);
            $I->see('The export failed.');
        } finally {
            unlink($root);
        }
    }

    public function testOneExportAtATime(FunctionalTester $I): void
    {
        $I->amUser1();
        $db = Yii::$app->db;
        $other = new Connection(['dsn' => $db->dsn, 'username' => $db->username, 'password' => $db->password]);
        $mutex = new MysqlMutex(['db' => $other]);
        $I->amOnRoute('/space-scribe/space/index', ['cguid' => $this->guid(2)]);
        $user = ExportSlots::name('user-2');
        if (!$mutex->acquire($user)) {
            throw new \RuntimeException('No lock');
        }
        $I->submitForm('#space-scribe-export', ['ExportForm[format]' => 'md']);
        $I->see('Another export of yours is still running.');
        $mutex->release($user);

        // Those of others: two places, unless the administrators say otherwise.
        $places = [ExportSlots::name('place-1'), ExportSlots::name('place-2')];
        $mutex->acquire($places[0]);
        $I->submitForm('#space-scribe-export', ['ExportForm[format]' => 'md']);
        $I->dontSee('still running.');
        $I->dontSee('Too many exports');
        $mutex->acquire($places[1]);
        $I->amOnRoute('/space-scribe/space/index', ['cguid' => $this->guid(2)]);
        $I->submitForm('#space-scribe-export', ['ExportForm[format]' => 'md']);
        $I->see('Too many exports are running now.');
        // The refused one keeps nothing: the lock of the user is free again.
        $mutex->release($places[1]);
        $I->submitForm('#space-scribe-export', ['ExportForm[format]' => 'md']);
        $I->dontSee('still running.');
        $I->dontSee('Too many exports');
        foreach ([ExportSlots::name('place-2'), $user] as $name) {
            if (!$mutex->acquire($name)) {
                throw new \RuntimeException($name . ' is still taken');
            }
            $mutex->release($name);
        }
        $mutex->release($places[0]);
    }

    public function testForgedRequests(FunctionalTester $I): void
    {
        $I->amAdmin();
        $lists = [['x' => ['y']], ['x']];
        foreach ($lists as $list) {
            $I->sendAjaxPostRequest(Space::findOne(['id' => 3])->createUrl('/space-scribe/space/export'), ['ExportForm' => ['format' => $list, 'from' => $list, 'to' => $list, 'comments' => $list, 'images' => $list]]);
            $I->seeResponseCodeIs(200);
            $I->sendAjaxPostRequest('/index-test.php?r=space-scribe%2Fadmin', ['ConfigureForm' => ['formats' => $list, 'maxEntries' => $list, 'includeImages' => $list, 'paperSize' => $list]]);
            $I->seeResponseCodeIs(200);
            $I->sendAjaxPostRequest(Space::findOne(['id' => 3])->createUrl('/space-scribe/space/export'), ['ExportForm' => 'x']);
            $I->seeResponseCodeIs(200);
        }
        // Downloads start only from the form.
        $I->amOnRoute('/space-scribe/space/export', ['cguid' => $this->guid(3)]);
        $I->seeResponseCodeIs(405);
    }

    public function testSeveralSpaces(FunctionalTester $I): void
    {
        $store = new BulkStore(Yii::$app->getModule('space-scribe'));
        FileHelper::removeDirectory(Yii::getAlias('@runtime/space-scribe-bulk'));
        $I->amUser1();
        $I->amOnRoute('/space-scribe/bulk');
        $I->seeResponseCodeIs(403);

        $I->amAdmin(true);
        $I->amOnRoute('/space-scribe/admin');
        $I->click('Export spaces');
        $I->see('Space 3');
        $I->submitForm('#space-scribe-bulk', []);
        $I->see('Choose at least one space.');
        $I->submitForm('#space-scribe-bulk', ['BulkForm[spaces]' => '3,1']);
        $I->seeResponseCodeIs(200);
        $states = $store->findAll(1);
        if (count($states) !== 1 || array_column($states[0]['spaces'], 'id') !== [3, 1]) {
            throw new \RuntimeException(json_encode($states));
        }
        $token = $states[0]['token'];
        // The tests run a job when it is pushed, or never.
        (new BulkExportJob(['token' => $token]))->run();
        $I->amAdmin(true);
        $I->amOnRoute('/space-scribe/bulk');
        $I->see('Ready (');
        $I->amOnRoute('/space-scribe/bulk/download', ['token' => $token]);
        $I->seeResponseCodeIs(200);
        if (!str_starts_with($I->grabPageSource(), 'PK')) {
            throw new \RuntimeException('No ZIP');
        }
        foreach (['x', '../../config', str_repeat('a', 32)] as $wrong) {
            $I->amOnRoute('/space-scribe/bulk/download', ['token' => $wrong]);
            $I->seeResponseCodeIs(404);
        }
        // Not the export of another administrator.
        $file = $store->directory($token) . '/state.json';
        $own = file_get_contents($file);
        file_put_contents($file, json_encode(['userId' => 2] + json_decode($own, true)));
        $I->amOnRoute('/space-scribe/bulk/download', ['token' => $token]);
        $I->seeResponseCodeIs(404);
        file_put_contents($file, $own);
        $I->amOnRoute('/space-scribe/bulk/delete', ['token' => $token]);
        $I->seeResponseCodeIs(405);

        $list = [['x' => ['y']]];
        $I->sendAjaxPostRequest('/index-test.php?r=space-scribe%2Fbulk%2Fcreate', ['BulkForm' => ['spaces' => $list, 'layout' => $list, 'format' => $list, 'from' => $list]]);
        $I->seeResponseCodeIs(200);

        $I->amOnRoute('/space-scribe/bulk');
        $I->click('Delete');
        if ($store->findAll() !== []) {
            throw new \RuntimeException('Not deleted');
        }
    }

    public function testSettings(FunctionalTester $I): void
    {
        $I->amUser1();
        $I->amOnRoute('/space-scribe/admin');
        $I->seeResponseCodeIs(403);

        $I->amAdmin(true);
        $I->amOnRoute('/space-scribe/admin');
        $I->see('Available formats');
        $I->uncheckOption('input[value=pdf]');
        $I->click('Save');
        $I->amOnRoute('/space-scribe/space/index', ['cguid' => $this->guid(3)]);
        $I->see('Markdown');
        $I->dontSeeElement('input[value=pdf]');

        $settings = Yii::$app->getModule('space-scribe')->settings;
        $settings->set('footerText', 'Mine');
        $I->amOnRoute('/space-scribe/admin');
        $I->see('Reset to defaults');
        $I->amOnRoute('/space-scribe/admin/reset');
        $I->seeResponseCodeIs(405);
        $reset = '/index-test.php?r=space-scribe%2Fadmin%2Freset';
        $I->sendAjaxPostRequest($reset);
        $settings->reload();
        foreach (['formats', 'maxEntries', 'footerText'] as $name) {
            if ($settings->get($name) !== null) {
                throw new \RuntimeException($name);
            }
        }
        $I->amUser1(true);
        $settings->set('footerText', 'Mine');
        $I->sendAjaxPostRequest($reset);
        $I->seeResponseCodeIs(403);
        $settings->reload();
        if ($settings->get('footerText') !== 'Mine') {
            throw new \RuntimeException('Reset without the permission');
        }
    }
}
