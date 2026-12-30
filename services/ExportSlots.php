<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\spaceScribe\services;

use Yii;

/**
 * The searches of RightToLeft that run in the web server at the same time: one
 * for each user, and a few on the whole platform, as each keeps a process of
 * PHP busy. The exports run in the queue, which has its own number.
 *
 * The locks belong to the connection to the database: they end with it, also
 * when PHP is stopped half way.
 */
final class ExportSlots
{
    private const PLACES = 2;

    /** @var string[] */
    private array $locks = [];

    /** @return bool whether it is possible now */
    public function take(int $userId): bool
    {
        if (!$this->lock('search-user-' . $userId)) {
            return false;
        }
        for ($i = 1; $i <= self::PLACES; $i++) {
            if ($this->lock('search-place-' . $i)) {
                return true;
            }
        }
        $this->release();

        return false;
    }

    public function release(): void
    {
        foreach ($this->locks as $name) {
            Yii::$app->mutex->release($name);
        }
        $this->locks = [];
    }

    private function lock(string $name): bool
    {
        $name = self::name($name);
        if (!Yii::$app->mutex->acquire($name)) {
            return false;
        }
        $this->locks[] = $name;

        return true;
    }

    /** The names are common to all the databases of a server. */
    public static function name(string $name): string
    {
        return 'space-scribe-' . substr(sha1(Yii::$app->db->dsn . Yii::$app->db->tablePrefix), 0, 12) . '-' . $name;
    }
}
