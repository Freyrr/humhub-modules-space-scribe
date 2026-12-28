<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\spaceScribe\models;

use humhub\modules\space\models\Membership;
use humhub\modules\space\models\Space;
use humhub\modules\user\models\User;
use Yii;
use yii\db\ActiveQuery;

/**
 * The spaces an administrator can choose from, a page at a time: a platform
 * can have thousands.
 */
final class SpaceList
{
    public const PAGE = 50;
    /** "Select all" shows them one by one up to this number. */
    public static int $most = 1000;

    /**
     * @param string $text part of the name
     * @param string[] $all the texts of BulkForm::$all
     * @return array{rows: array[], more: bool} rows as in ofIds(), and "all":
     *   whether one of those texts is in the name
     */
    public static function find(string $text = '', int $offset = 0, ?int $limit = self::PAGE, array $all = []): array
    {
        $spaces = self::with(trim($text) === '' ? [] : [trim($text)])
            ->orderBy(['name' => SORT_ASC, 'id' => SORT_ASC])
            ->offset(max(0, $offset))->limit($limit === null ? null : $limit + 1)->all();
        $more = $limit !== null && count($spaces) > $limit;

        $rows = self::rows($more ? array_slice($spaces, 0, $limit) : $spaces);
        $selected = $rows === [] || $all === [] ? []
            : array_flip(array_map('intval', self::with($all)->select('id')->andWhere(['id' => array_column($rows, 'id')])->column()));
        foreach ($rows as &$row) {
            $row['all'] = isset($selected[$row['id']]);
        }

        return ['rows' => $rows, 'more' => $more];
    }

    /**
     * @param int[] $ids
     * @return array[] id, name, publicOnly and all, in the order of the ids
     */
    public static function ofIds(array $ids): array
    {
        $spaces = $ids === [] ? [] : self::query()->andWhere(['id' => $ids])->indexBy('id')->all();

        return self::rows(array_values(array_filter(array_map(static fn($id) => $spaces[$id] ?? null, $ids))));
    }

    public static function count(string $text): int
    {
        return (int)self::with(trim($text) === '' ? [] : [trim($text)])->count();
    }

    /**
     * @param string[] $texts
     * @return int[] the spaces with one of these texts in their name, in the order of the names
     */
    public static function idsWith(array $texts): array
    {
        return array_map('intval', self::with($texts)->select('id')->orderBy(['name' => SORT_ASC, 'id' => SORT_ASC])->column());
    }

    /** @param string[] $texts parts of the name; none, or an empty one, for all the spaces */
    private static function with(array $texts): ActiveQuery
    {
        return in_array('', $texts, true) ? self::query() : self::query()->andFilterWhere(['or like', 'name', $texts]);
    }

    private static function query(): ActiveQuery
    {
        return Space::find()->select(['id', 'name'])->asArray();
    }

    private static function rows(array $spaces): array
    {
        $ids = array_map('intval', array_column($spaces, 'id'));
        $open = $ids === [] ? [] : array_flip(self::withPrivateContent($ids));

        return array_map(static fn($space) => [
            'id' => (int)$space['id'],
            'name' => (string)$space['name'],
            'publicOnly' => !isset($open[(int)$space['id']]),
            'all' => false,
        ], $spaces);
    }

    /**
     * As ConversationReader::seesEverything(), with one query for all.
     *
     * @param int[] $ids
     * @return int[]
     */
    private static function withPrivateContent(array $ids): array
    {
        /** @var User $user */
        $user = Yii::$app->user->getIdentity();
        if ($user->canManageAllContent()) {
            return $ids;
        }
        if (!Yii::$app->user->impersonation->canAccessPrivateContent()) {
            return [];
        }
        if (Yii::$app->getModule('space')->globalAdminCanAccessPrivateContent && $user->isSystemAdmin()) {
            return $ids;
        }

        return array_map('intval', Membership::find()->select('space_id')
            ->where(['user_id' => $user->id, 'status' => Membership::STATUS_MEMBER, 'space_id' => $ids])->column());
    }
}
