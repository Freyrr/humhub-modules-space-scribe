<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace spaceScribe\dev;

use humhub\modules\comment\models\Comment;
use humhub\modules\file\models\FileContent;
use humhub\modules\post\models\Post;
use humhub\modules\space\models\Space;
use humhub\modules\spaceScribe\models\ExportForm;
use humhub\modules\spaceScribe\services\Exporter;
use humhub\modules\user\models\Group;
use humhub\modules\user\models\Password;
use humhub\modules\user\models\User;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;
use yii\helpers\FileHelper;

/**
 * Demo data for the development HumHub of tests/docker-compose.yml, used by
 * the marketplace screenshots, and a large space to measure an export.
 * Registered only in that container by tests/bin/dev-setup.sh; never shipped
 * with the module.
 */
class DemoDataController extends Controller
{
    /**
     * Of marco, the owner of the space "Photo club", and giulia, a member
     * without a space. Local demo accounts only.
     */
    private const PASSWORD = 'Scribe-Demo-2026!';

    public function actionIndex(): int
    {
        if (Space::findOne(['name' => 'Website redesign']) !== null) {
            $this->stdout("Demo data already present (use dev-setup.sh --reset to start over).\n");

            return ExitCode::OK;
        }
        $admin = User::findOne(['id' => 1]);
        $admin->profile->firstname = 'Laura';
        $admin->profile->lastname = 'Conti';
        $admin->profile->save();
        $marco = $this->user('marco', 'Marco', 'Rossi');
        $giulia = $this->user('giulia', 'Giulia', 'Verdi');
        $this->as($admin);
        $space = $this->space('Website redesign', 'Goals, drafts and decisions of the new website');

        $kickOff = $this->post($space, $admin, 60, "# Kick-off meeting\n\nThank you all for coming! What we **decided**:\n\n1. The new website goes online in *spring*.\n2. Marco writes the first draft of the pages.\n3. Giulia takes care of the [accessibility rules](https://www.w3.org/WAI/).\n\n> A website is never finished, but this one will be on time.\n\nSee you next week :smile:");
        $first = $this->comment($kickOff, $marco, 59, 'The draft will be ready on Friday.');
        $this->comment($kickOff, $giulia, 59, 'Great, so I can test it with a screen reader on Monday.', $first);
        $this->comment($kickOff, $admin, 58, "Please remember the languages too:\n\n- Italian\n- English\n- 中文 and Ελληνικά, for our partners");

        $budget = $this->post($space, $giulia, 45, "Here is the budget we discussed:\n\n| Item | Hours | Cost |\n| --- | --- | --- |\n| Design | 40 | 2,400 € |\n| Pages and texts | 65 | 3,250 € |\n| Tests with users | 12 | 600 € |");
        $this->attach($budget, 'budget.txt', 'text/plain', "Design 2400\nTexts 3250\nTests 600\n");
        $this->comment($budget, $admin, 44, 'Approved. ~~Let us wait for the board.~~ The board said yes.');

        $draft = $this->post($space, $marco, 30, 'First draft of the home page. What do you think about the colours?');
        $this->attach($draft, 'home-page.png', 'image/png', $this->picture());
        $this->comment($draft, $giulia, 29, 'The contrast of the button is fine: 5.8:1.');

        $this->post($space, $marco, 12, "To show the news on another page, copy this line:\n\n```\n<div class=\"news\" data-limit=\"5\"></div>\n```\n\nThe attribute `data-limit` is optional.");
        $this->post($space, $admin, 2, 'The website is online! Thanks to @Marco and @Giulia :tada:');

        $news = $this->space('Announcements', 'News from the office');
        $closed = $this->post($news, $admin, 40, 'The office is closed on 24 December.');
        $this->comment($closed, $marco, 39, 'Thank you! Enjoy the holidays.');
        $this->post($news, $admin, 20, "New opening hours from January:\n\n- Monday to Thursday: 9:00 - 18:00\n- Friday: 9:00 - 16:00");
        $events = $this->space('Events', 'Conferences, workshops and parties');
        $this->post($events, $giulia, 33, 'The workshop on accessibility takes place in *room B*, all day.');
        // Laura is not a member of this one.
        $this->as($admin);
        $club = $this->space('Photo club', 'Pictures and walks');
        $club->addMember($marco->id);
        $club->setSpaceOwner($marco->id);
        $club->removeMember($admin->id);
        $this->post($club, $marco, 25, 'Walk along the river on Sunday, who is in?');
        $this->as($admin);
        $this->stdout("Demo data created.\n");

        return ExitCode::OK;
    }

    /** A space with many posts, to measure the time and the memory. */
    public function actionLarge(int $posts = 5000): int
    {
        $admin = User::findOne(['id' => 1]);
        $this->as($admin);
        $space = $this->space('Large space', 'For measuring an export');
        $space->moduleManager->enable('space-scribe');
        $text = "Some **text** of a usual length, with a [link](https://example.org/) and è à ù.\n\n- one\n- two\n\n"
            . str_repeat('Lorem ipsum dolor sit amet, consectetur adipiscing elit, sed do eiusmod tempor. ', 5);
        $pattern = $this->post($space, $admin, 1, $text);
        $this->comment($pattern, $admin, 1, 'A comment, also of a usual length: yes, I agree with this.');
        // Copied in the database: saving each one would take an hour.
        $db = Yii::$app->db;
        $copy = static function (string $table, array $changed, string $where) use ($db): void {
            $columns = array_diff($db->getTableSchema($table)->columnNames, ['id']);
            $values = array_map(static fn($name) => $changed[$name] ?? "t.$name", $columns);
            $db->createCommand("INSERT INTO `$table` (`" . implode('`,`', $columns) . '`) SELECT ' . implode(',', $values) . " FROM `$table` t $where")->execute();
        };
        $n = "(WITH RECURSIVE s AS (SELECT 1 n UNION ALL SELECT n + 1 FROM s WHERE n < $posts) SELECT n FROM s) numbers";
        $db->createCommand("SET SESSION max_recursive_iterations = 1000000")->execute();
        $before = (int)$db->createCommand('SELECT MAX(id) FROM post')->queryScalar();
        $copy('post', [], "JOIN $n WHERE t.id = {$pattern->id}");
        $copy('content', ['object_id' => 'p.id', 'guid' => 'UUID()'], "JOIN post p ON p.id > $before WHERE t.id = {$pattern->content->id}");
        $id = $pattern->content->id;
        $copy('comment', ['content_id' => 'c.id'], "JOIN content c ON c.id > $id AND c.contentcontainer_id = {$space->contentcontainer_id} WHERE t.content_id = $id");
        $this->stdout("$posts posts, " . $space->guid . "\n");

        return ExitCode::OK;
    }

    /** Exports the large space in this process, once per format. */
    public function actionMeasure(string $format = ''): int
    {
        if ($format === '') {
            foreach (['md', 'docx', 'pdf'] as $format) {
                passthru(PHP_BINARY . ' ' . escapeshellarg($_SERVER['argv'][0]) . ' space-scribe-demo/measure ' . $format . ' --interactive=0');
            }

            return ExitCode::OK;
        }
        $this->as(User::findOne(['id' => 1]));
        $module = Yii::$app->getModule('space-scribe');
        $form = new ExportForm($module, Space::findOne(['name' => 'Large space']));
        $form->format = $format;
        $form->validate();
        $this->stdout(json_encode($form->getErrors()) . "\n");
        $form->clearErrors();
        memory_reset_peak_usage();
        $start = microtime(true);
        $directory = sys_get_temp_dir() . '/scribe-measure';
        FileHelper::createDirectory($directory, 0700);
        $path = (new Exporter($module, $form))->run($directory, static fn() => null);
        $this->stdout(sprintf("%-5s %6.1f s, peak %4d MB, file %5.1f MB, limit %s\n", $format, microtime(true) - $start, memory_get_peak_usage(true) >> 20, filesize($path) / 1048576, ini_get('memory_limit')));
        Exporter::remove($directory);

        return ExitCode::OK;
    }

    private function user(string $username, string $firstname, string $lastname): User
    {
        $user = new User();
        $user->username = $username;
        $user->email = $username . '@example.com';
        $user->status = User::STATUS_ENABLED;
        $user->language = '';
        $user->save();
        $user->profile->firstname = $firstname;
        $user->profile->lastname = $lastname;
        $user->profile->save();
        Group::findOne(['is_default_group' => 1])?->addUser($user);
        $password = new Password(['user_id' => $user->id]);
        $password->setPassword(self::PASSWORD);
        $password->save();

        return $user;
    }

    private function space(string $name, string $description): Space
    {
        $space = new Space(['name' => $name, 'description' => $description, 'visibility' => Space::VISIBILITY_REGISTERED_ONLY, 'join_policy' => Space::JOIN_POLICY_FREE]);
        $space->scenario = Space::SCENARIO_CREATE;
        if (!$space->save()) {
            throw new \RuntimeException(json_encode($space->getErrors()));
        }

        return $space;
    }

    private function post(Space $space, User $author, int $daysAgo, string $message): Post
    {
        $this->as($author);
        $post = new Post($space, ['message' => $message]);
        if (!$post->save()) {
            throw new \RuntimeException(json_encode($post->getErrors()));
        }
        $date = $this->date($daysAgo);
        $post->updateAttributes(['created_at' => $date, 'updated_at' => $date]);
        $post->content->updateAttributes(['created_at' => $date, 'updated_at' => $date, 'stream_sort_date' => $date]);

        return $post;
    }

    private function comment(Post $post, User $author, int $daysAgo, string $message, ?Comment $parent = null): Comment
    {
        $this->as($author);
        $comment = new Comment(['message' => $message, 'content_id' => $post->content->id, 'parent_comment_id' => $parent?->id]);
        if (!$comment->save()) {
            throw new \RuntimeException(json_encode($comment->getErrors()));
        }
        $comment->updateAttributes(['created_at' => $this->date($daysAgo), 'updated_at' => $this->date($daysAgo)]);

        return $comment;
    }

    private function attach(Post $post, string $name, string $type, string $data): void
    {
        $file = new FileContent(['file_name' => $name, 'mime_type' => $type, 'size' => strlen($data), 'newFileContent' => $data]);
        $file->save();
        $post->fileManager->attach($file);
    }

    /** A drawing of a home page. */
    private function picture(): string
    {
        $image = imagecreatetruecolor(960, 540);
        $box = static fn($x, $y, $w, $h, $r, $g, $b) => imagefilledrectangle($image, $x, $y, $x + $w, $y + $h, imagecolorallocate($image, $r, $g, $b));
        $box(0, 0, 960, 540, 247, 248, 250);
        $box(0, 0, 960, 64, 32, 94, 166);
        $box(60, 120, 420, 34, 45, 55, 72);
        foreach ([180, 206, 232] as $y) {
            $box(60, $y, 380, 12, 190, 198, 210);
        }
        $box(60, 280, 160, 44, 232, 93, 93);
        $box(540, 120, 360, 204, 160, 196, 232);
        foreach ([60, 350, 640] as $x) {
            $box($x, 380, 260, 120, 226, 232, 240);
        }
        ob_start();
        imagepng($image);

        return ob_get_clean();
    }

    private function date(int $daysAgo): string
    {
        return date('Y-m-d H:i:s', time() - $daysAgo * 86400);
    }

    private function as(User $user): void
    {
        Yii::$app->user->setIdentity($user);
    }
}
