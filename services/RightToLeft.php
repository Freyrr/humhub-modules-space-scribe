<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\spaceScribe\services;

use humhub\modules\space\models\Space;
use humhub\modules\spaceScribe\models\BaseExportForm;
use humhub\modules\spaceScribe\Module;
use Throwable;
use Yii;

/**
 * Finds the languages written from right to left before an export: the PDF
 * files of this module do not join their letters nor turn their lines, so the
 * user is told and can take Word instead.
 */
final class RightToLeft
{
    /** Hebrew, Arabic, Syriac, Thaana, N'Ko and their presentation forms. */
    private const LETTERS = '/[\x{0590}-\x{08FF}\x{FB1D}-\x{FDFF}\x{FE70}-\x{FEFC}]/u';

    /** Seconds a search may take: the export must not wait for a notice. */
    public static int $maxSeconds = 20;

    public static function in(string $text): bool
    {
        // Most texts have none of the first bytes of these letters.
        return preg_match('/[\xD6-\xDF\xE0\xEF]/', $text) === 1 && preg_match(self::LETTERS, mb_scrub($text, 'UTF-8')) === 1;
    }

    /**
     * What the page asks before it sends the form of an export.
     *
     * @param iterable<Space>|null $spaces null when the form is not valid
     * @return array{found: bool, spaces: string[], busy: bool} the names of
     *   the spaces with such text; none when only the texts around the
     *   conversation have it, which follow the language of the user. busy: as
     *   many searches as allowed are running, the page asks again
     */
    public static function check(BaseExportForm $form, ?iterable $spaces): array
    {
        $result = ['found' => false, 'spaces' => [], 'busy' => false];
        if ($spaces === null || $form->format !== Module::FORMAT_PDF) {
            return $result;
        }
        $end = microtime(true) + self::$maxSeconds;
        $slots = new ExportSlots($form->module, 'search-');
        try {
            if ($slots->take((int)Yii::$app->user->id) !== null) {
                $result['busy'] = true;

                return $result;
            }
            $result['found'] = self::in(Yii::t('SpaceScribeModule.base', 'Period') . Yii::$app->formatter->asDatetime(time()) . Yii::$app->name);
            foreach ($spaces as $space) {
                if ($form->readerFor($space)->hasRightToLeft($end)) {
                    $result['found'] = true;
                    $result['spaces'][] = (string)$space->name;
                }
            }
        } catch (ExportTooLargeException) {
            // Usual in a very large space; what was found counts.
            Yii::info('Search of texts from right to left ended before the last one.', 'space-scribe');
        } catch (Throwable $e) {
            // Only a notice is missing: the export goes on.
            Yii::warning('Search of texts from right to left stopped: ' . $e->getMessage(), 'space-scribe');
        } finally {
            $slots->release();
        }

        return $result;
    }
}
