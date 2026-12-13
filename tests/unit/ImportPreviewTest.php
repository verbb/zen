<?php
namespace verbb\zentests\unit;

use verbb\zentests\fixtures\EntryTypesFixture;
use verbb\zentests\fixtures\SectionsFixture;

use verbb\zen\Zen;
use verbb\zen\elements\Entry as ZenEntry;

use Craft;

use Codeception\Test\Unit;

use UnitTester;

class ImportPreviewTest extends Unit
{
    protected UnitTester $tester;

    public function _fixtures(): array
    {
        return [
            'sections' => ['class' => SectionsFixture::class],
            'entry-types' => ['class' => EntryTypesFixture::class],
        ];
    }

    public function testNewEntryPreview(): void
    {
        $siteUid = Craft::$app->getSites()->getPrimarySite()->uid;
        $preview = Zen::$plugin->getImport()->getImportPreview('test-entry-2000------------------uid:' . $siteUid, [
            ZenEntry::class => [
                'modified' => [[
                    'type' => 'craft\\elements\\Entry',
                    'title' => 'Previewed Entry',
                    'slug' => 'previewed-entry',
                    'uid' => 'test-entry-2000------------------uid',
                    'enabled' => true,
                    'dateCreated' => '2023-01-30 23:01:04',
                    'siteUid' => $siteUid,
                    'fields' => [],
                    'postDate' => '2023-02-14 19:35:00',
                    'sectionUid' => 'section-1000---------------------uid',
                    'typeUid' => 'entry-type-1000------------------uid',
                ]],
            ],
        ]);

        self::assertStringContainsString('Element does not exist.', $preview['old']);
        self::assertStringContainsString('value="previewed-entry"', $preview['new'], 'The entry’s attributes are shown.');
    }
}
