<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\spaceScribe\services;

use humhub\modules\spaceScribe\Module;
use Yii;

/**
 * The exports that run in the web server at the same time: one for each user,
 * and a few on the whole platform, as each keeps a process of PHP busy. The
 * searches of RightToLeft have as many places of their own.
 * Exports of several spaces run in the queue, which has its own number.
 *
 * The locks belong to the connection to the database: they end with it, also
 * when PHP is stopped half way.
 */
final class ExportSlots
{
    /** The user has another export running. */
    public const BUSY_USER = 'user';
    /** The platform has no place left. */
    public const BUSY_PLATFORM = 'platform';

    /** @var string[] */
    private array $locks = [];

    /** @param string $kind each kind has places of its own */
    public function __construct(private readonly Module $module, private readonly string $kind = '')
    {
    }

    /** @return string|null why it is not possible now; null when it is */
    public function take(int $userId): ?string
    {
        if (!$this->lock('user-' . $userId)) {
            return self::BUSY_USER;
        }
        $places = $this->module->getMaxParallel();
        for ($i = 1; $i <= $places; $i++) {
            if ($this->lock('place-' . $i)) {
                return null;
            }
        }
        if ($places === 0) {
            return null;
        }
        $this->release();

        return self::BUSY_PLATFORM;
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
        $name = self::name($this->kind . $name);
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
