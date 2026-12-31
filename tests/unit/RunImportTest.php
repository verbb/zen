<?php
namespace verbb\zentests\unit;

use verbb\zen\Zen;
use verbb\zen\elements\User as ZenUser;
use verbb\zen\queue\jobs\RunImport;
use verbb\zen\services\Export;

use Craft;
use craft\elements\User;
use craft\enums\CmsEdition;
use craft\helpers\FileHelper;
use craft\helpers\Json;
use craft\queue\Queue;

use Codeception\Test\Unit;

use ZipArchive;

class RunImportTest extends Unit
{
    private Zen $plugin;
    private mixed $translations;

    protected function _before(): void
    {
        $this->plugin = Zen::$plugin;
        $this->translations = Craft::$app->getI18n()->translations['zen'];
    }

    protected function _after(): void
    {
        $this->enableZen();
    }

    public function testQueuedImportCanBeListedWhileZenIsDisabled(): void
    {
        $queue = Craft::$app->getQueue();
        $id = $queue->push(new RunImport(['taskId' => 'test']));

        $this->disableZen();

        self::assertContains('Importing content via Zen.', array_column($queue->getJobInfo(), 'description'));
        self::assertSame('Importing content via Zen.', $queue->getJobDetails($id)['description']);
    }

    public function testQueuedImportFailsWithoutStoppingTheQueueWhileZenIsDisabled(): void
    {
        $queue = Craft::$app->getQueue();
        $id = $queue->push(new RunImport(['taskId' => 'test']));

        $this->disableZen();

        self::assertTrue($queue->executeJob($id));
        self::assertTrue($queue->isFailed($id), 'The import is kept, so it can be retried once Zen is enabled.');
    }

    public function testProgressLabelsAreStoredAsFinishedText(): void
    {
        Craft::$app->setEdition(CmsEdition::Pro);

        $user = new User(['username' => 'zentest', 'email' => 'zentest@example.test', 'fullName' => 'Before Import', 'active' => true]);
        self::assertTrue(Craft::$app->getElements()->saveElement($user), Json::encode($user->getErrors()));

        $row = ['name' => 'After Import', 'fullName' => 'After Import'] + ZenUser::getSerializedElement($user);
        $filename = 'zen-import-' . gmdate('ymd_His') . '.zip';
        $path = Craft::$app->getPath()->getTempPath() . DIRECTORY_SEPARATOR . $filename;
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE);
        $zip->addFromString('content.json', Json::encode([ZenUser::class => ['modified' => [$row]]]));
        $zip->addFromString(Export::INFO_FILENAME, '{}');
        $zip->close();

        $queue = new class extends Queue {
            public array $labels = [];

            public function setProgress(int $progress, ?string $label = null): void
            {
                $this->labels[] = $label;
            }
        };

        try {
            (new RunImport(['taskId' => 'test', 'filename' => $filename]))->execute($queue);
        } finally {
            FileHelper::unlink($path);
            FileHelper::removeDirectory(substr($path, 0, -4));
        }

        // Craft translates anything stored with `Translation::prep()` each time it lists the queue, which fails without Zen
        self::assertSame(['Importing element 1 of 1', 'Running post-import tasks.', 'Successfully imported.'], $queue->labels);
        self::assertSame('After Import', User::find()->username('zentest')->one()->fullName);
    }

    // Craft doesn’t load a disabled plugin, so it has no instance or translations
    private function disableZen(): void
    {
        Zen::$plugin = null;
        unset(Craft::$app->getI18n()->translations['zen']);
    }

    private function enableZen(): void
    {
        Zen::$plugin = $this->plugin;
        Craft::$app->getI18n()->translations['zen'] = $this->translations;
    }
}
