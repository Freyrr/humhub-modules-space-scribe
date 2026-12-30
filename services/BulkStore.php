<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\spaceScribe\services;

use humhub\modules\spaceScribe\jobs\BulkExportJob;
use humhub\modules\spaceScribe\Module;
use RuntimeException;
use Throwable;
use Yii;
use yii\helpers\FileHelper;

/**
 * The exports, of a single space or of several: one directory each, with the finished file
 * and state.json, which tells the page how far the job is.
 *
 * They are files and not a table because they only live for some days, and
 * the file itself has to be there anyway.
 *
 * State: token, userId, space (the id, for an export from the page of a single
 * space; null for the others), createdAt, updatedAt, status (STATUS_*), options (the
 * attributes of the form), spaces (id, name, count, problem), current (how
 * many spaces are finished), file, name, size, error.
 */
class BulkStore
{
    public const WAITING = 'waiting';
    public const RUNNING = 'running';
    public const DONE = 'done';
    public const FAILED = 'failed';

    /**
     * Whether the queue knows the address of the platform, which it writes in
     * the links to the content: without a request it takes the one in the
     * settings of HumHub, or http://localhost.
     */
    public static function knowsAddress(): bool
    {
        $local = static fn(?string $host): bool => $host === null || $host === '' || $host === 'localhost' || $host === '[::1]' || str_starts_with($host, '127.');

        return !$local(parse_url((string)Yii::$app->settings->get('baseUrl'), PHP_URL_HOST) ?: '')
            || (Yii::$app->settings->get('baseUrl') && $local(Yii::$app->request->hostName));
    }

    private const TOKEN = '/^[A-Za-z0-9_-]{32}$/D';

    /** A job tells every few seconds that it runs: after this it is dead. */
    private const SILENCE = 1800;
    /** A job that never started, because the queue does not work. */
    private const NEVER_STARTED = 86400;

    public function __construct(private readonly Module $module)
    {
    }

    /** @return array the state of the new export */
    public function create(int $userId, array $options, array $spaces, ?int $space = null): array
    {
        $token = Yii::$app->security->generateRandomString(32);
        FileHelper::createDirectory($this->directory($token), 0700);
        $state = [
            'token' => $token, 'userId' => $userId, 'space' => $space, 'createdAt' => time(), 'updatedAt' => time(), 'status' => self::WAITING,
            'options' => $options, 'spaces' => $spaces, 'current' => 0, 'file' => null, 'name' => null, 'size' => 0, 'error' => null,
        ];
        $this->write($state);

        return $state;
    }

    /**
     * Gives an export to the queue. Each user has one at a time from the pages
     * of the spaces, and one of several spaces.
     *
     * @return bool false when another one is not finished yet
     */
    public function start(int $userId, array $options, array $spaces, ?int $space = null): bool
    {
        $lock = ExportSlots::name('user-' . $userId);
        if (!Yii::$app->mutex->acquire($lock, 5)) {
            return false;
        }
        $state = null;
        try {
            foreach ($this->findAll($userId) as $other) {
                if (isset($other['space']) === ($space !== null) && in_array($other['status'], [self::WAITING, self::RUNNING], true)) {
                    return false;
                }
            }
            $state = $this->create($userId, $options, $spaces, $space);
            Yii::$app->queue->push(new BulkExportJob(['token' => $state['token']]));

            return true;
        } catch (Throwable $e) {
            if ($state !== null) {
                $this->delete($state['token']);
            }
            throw $e;
        } finally {
            Yii::$app->mutex->release($lock);
        }
    }

    /** @return array|null null when it does not exist (any more) */
    public function find(string $token): ?array
    {
        if (!preg_match(self::TOKEN, $token)) {
            return null;
        }
        try {
            $path = $this->directory($token) . '/state.json';
            $state = is_file($path) ? json_decode((string)file_get_contents($path), true) : null;
        } catch (Throwable) {
            // Deleted just now.
            return null;
        }
        if (!is_array($state) || ($state['token'] ?? null) !== $token || !isset($state['userId'], $state['status'], $state['updatedAt'], $state['spaces'], $state['options'])) {
            return null;
        }
        // Version 1.0.0 had only those of several spaces.
        $state += ['space' => null];
        $silence = time() - $state['updatedAt'];
        if (($state['status'] === self::RUNNING && $silence > self::SILENCE) || ($state['status'] === self::WAITING && $silence > self::NEVER_STARTED)) {
            $state['status'] = self::FAILED;
            $state['error'] = 'interrupted';
        }

        return $state;
    }

    /** @return array[] the exports of a user, the newest first */
    public function findAll(?int $userId = null): array
    {
        $states = [];
        foreach (glob($this->root() . '/*', GLOB_ONLYDIR) ?: [] as $directory) {
            $state = $this->find(basename($directory));
            if ($state !== null && ($userId === null || $state['userId'] === $userId)) {
                $states[] = $state;
            }
        }
        usort($states, static fn($a, $b) => $b['createdAt'] <=> $a['createdAt']);

        return $states;
    }

    /**
     * @throws ExportCancelledException when the user deleted it meanwhile
     */
    public function update(array &$state, array $changes): void
    {
        $state = array_merge($state, $changes, ['updatedAt' => time()]);
        $this->check($state['token']);
        $this->write($state);
    }

    /**
     * @throws ExportCancelledException when the user deleted it meanwhile
     */
    public function check(string $token): void
    {
        clearstatcache();
        if (!is_file($this->directory($token) . '/state.json')) {
            throw new ExportCancelledException('The export was deleted.');
        }
    }

    public function delete(string $token): void
    {
        if ($this->find($token) !== null) {
            // First what the job looks at.
            Exporter::remove($this->directory($token) . '/state.json');
            Exporter::remove($this->directory($token));
        }
    }

    /** All the exports of a user. */
    public function deleteAll(int $userId): void
    {
        foreach ($this->findAll($userId) as $state) {
            $this->delete($state['token']);
        }
    }

    /** @return int when it is certainly deleted: the clean-up runs once a day */
    public function deletedAt(array $state): int
    {
        return $state['updatedAt'] + ($this->days($state) + 1) * 86400;
    }

    private function days(?array $state): int
    {
        return isset($state['space']) ? $this->module->singleDays : $this->module->bulkDays;
    }

    /** Removes what is too old, also directories left without a state. */
    public function cleanUp(): void
    {
        foreach ($this->directories() as $path) {
            $state = $this->find(basename($path));
            if ($state !== null && in_array($state['status'], [self::WAITING, self::RUNNING], true)) {
                continue;
            }
            $since = $state['updatedAt'] ?? (int)@filemtime($path);
            if ($since < time() - $this->days($state) * 86400) {
                Exporter::remove($path);
            }
        }
    }

    /** All of them, when the module is disabled. */
    public function removeAll(): void
    {
        foreach ($this->directories() as $path) {
            Exporter::remove($path);
        }
        // Stays when something else is in it.
        @rmdir($this->root());
    }

    /**
     * What this module made: the administrators can choose a folder that
     * holds other things too, which are none of its business.
     *
     * @return string[]
     */
    private function directories(): array
    {
        return array_filter(glob($this->root() . '/*', GLOB_ONLYDIR) ?: [], static function (string $path): bool {
            return preg_match(self::TOKEN, basename($path)) === 1
                && preg_grep('/^(\.|\.\.|work|state\.json(\.new)?|export\.[a-z]+(\.\w+)?)$/', scandir($path) ?: ['?'], PREG_GREP_INVERT) === [];
        });
    }

    public function directory(string $token): string
    {
        return $this->root() . '/' . $token;
    }

    private function root(): string
    {
        return Yii::getAlias($this->module->bulkDirectory);
    }

    /** At once: the page never reads half a state. */
    private function write(array $state): void
    {
        $path = $this->directory($state['token']) . '/state.json';
        $data = json_encode($state, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        if (file_put_contents($path . '.new', $data) !== strlen($data) || !rename($path . '.new', $path)) {
            throw new RuntimeException('Cannot write ' . $path);
        }
    }
}
