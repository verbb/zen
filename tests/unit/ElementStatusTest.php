<?php
namespace verbb\zentests\unit;

use verbb\zen\Zen;
use verbb\zen\base\Element as ZenElement;
use verbb\zen\elements\Entry as ZenEntry;
use verbb\zen\services\Elements;

use Craft;
use craft\elements\Entry;
use craft\enums\CmsEdition;
use craft\enums\PropagationMethod;
use craft\fieldlayoutelements\CustomField;
use craft\fieldlayoutelements\entries\EntryTitleField;
use craft\fields\Matrix;
use craft\helpers\Json;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\models\Site;

use Codeception\Test\Unit;

use DateTime;
use ReflectionProperty;
use UnitTester;

class ElementStatusTest extends Unit
{
    protected UnitTester $tester;

    private Section $section;
    private Matrix $blocks;
    private Site $secondSite;

    protected function _before(): void
    {
        Craft::$app->setEdition(CmsEdition::Pro);
        $primarySite = Craft::$app->getSites()->getPrimarySite();

        $this->secondSite = new Site([
            'groupId' => $primarySite->groupId,
            'name' => 'Second',
            'handle' => 'statusSecond',
            'language' => 'en-US',
            'hasUrls' => false,
        ]);
        self::assertTrue(Craft::$app->getSites()->saveSite($this->secondSite));

        // Craft remembers that there was only one site, and would leave the site out of element queries
        Craft::$app->getIsMultiSite(true);
        Craft::$app->getIsMultiSite(true, true);

        $blockType = $this->createEntryType('statusBlock');
        $this->blocks = new Matrix(['name' => 'Status Blocks', 'handle' => 'statusBlocks', 'entryTypes' => [$blockType]]);
        self::assertTrue(Craft::$app->getFields()->saveField($this->blocks));

        $this->section = new Section([
            'name' => 'Status Section',
            'handle' => 'statusSection',
            'type' => Section::TYPE_STRUCTURE,
            'propagationMethod' => PropagationMethod::All,
            'entryTypes' => [$this->createEntryType('statusType', [$this->blocks])],
            'siteSettings' => array_map(fn($siteId) => new Section_SiteSettings(['siteId' => $siteId, 'enabledByDefault' => true]), [
                $primarySite->id => $primarySite->id,
                $this->secondSite->id => $this->secondSite->id,
            ]),
        ]);
        self::assertTrue(Craft::$app->getEntries()->saveSection($this->section), Json::encode($this->section->getErrors()));
    }

    public function testDisabledEntryIsExportedAndImported(): void
    {
        $entry = $this->createEntry('Disabled');
        $this->setEnabled($entry, false);

        self::assertSame(2, $this->exportCount(), 'The entry is counted for each of its sites.');
        $export = $this->export();
        self::assertSame([false, false], array_column($export[ZenEntry::class]['modified'], 'enabled'));

        $this->setEnabled($entry, true);
        $this->import($export);

        self::assertFalse($this->entry($entry->uid)->enabled);
        self::assertSame([], $this->importRows($export), 'Nothing is left to import.');
    }

    public function testEnabledEntryIsImportedOverDisabledEntry(): void
    {
        $entry = $this->createEntry('Enabled');
        $export = $this->export();

        $this->setEnabled($entry, false);
        $this->import($export);

        self::assertTrue($this->entry($entry->uid)->enabled);
    }

    public function testDisabledEntryIsCreatedDisabled(): void
    {
        $entry = $this->createEntry('New and Disabled');
        $this->setEnabled($entry, false);
        $export = $this->export();

        Craft::$app->getElements()->deleteElement($entry, true);
        $this->import($export);

        self::assertFalse($this->entry($entry->uid)->enabled);
    }

    public function testSiteStatusIsExportedAndImported(): void
    {
        $entry = $this->createEntry('Disabled for a Site');
        $this->setEnabledForSite($entry, $this->secondSite->id, false);
        $export = $this->export();
        self::assertCount(2, $export[ZenEntry::class]['modified']);

        $this->setEnabledForSite($entry, $this->secondSite->id, true);

        $this->resetCaches();
        $preview = Zen::$plugin->getImport()->getImportPreview($entry->uid . ':' . $this->secondSite->uid, $export);
        self::assertStringContainsString('id="enabledForSite-status"', $preview['new'], 'The review marks the site status as changed.');

        $this->import($export);
        self::assertSame([true, false], $this->siteStatuses($entry->uid));

        // A new entry would otherwise use the section’s default status for the site
        Craft::$app->getElements()->deleteElement($this->entry($entry->uid), true);
        $this->import($export);
        self::assertSame([true, false], $this->siteStatuses($entry->uid));

        $this->setEnabledForSite($this->entry($entry->uid), $this->secondSite->id, true);
        $enabled = $this->export();
        $this->setEnabledForSite($this->entry($entry->uid), $this->secondSite->id, false);
        $this->import($enabled);
        self::assertSame([true, true], $this->siteStatuses($entry->uid));
    }

    public function testExportWithoutSiteStatusStillImports(): void
    {
        $entry = $this->createEntry('Older Export');
        $export = $this->export();

        foreach ($export[ZenEntry::class]['modified'] as $item) {
            self::assertArrayNotHasKey('enabledForSite', $item, 'An entry enabled for its site exports as it did before.');
        }

        self::assertSame([], $this->importRows($export));
        self::assertSame([true, true], $this->siteStatuses($entry->uid));
    }

    public function testScheduledAndExpiredEntriesAreExported(): void
    {
        $scheduled = $this->createEntry('Scheduled', ['postDate' => new DateTime('+1 month')]);
        $expired = $this->createEntry('Expired', ['postDate' => new DateTime('-2 months'), 'expiryDate' => new DateTime('-1 month')]);
        $export = $this->export();

        Craft::$app->getElements()->deleteElement($scheduled, true);
        Craft::$app->getElements()->deleteElement($expired, true);
        $this->import($export);

        self::assertSame(Entry::STATUS_PENDING, $this->entry($scheduled->uid)->getStatus());
        self::assertSame(Entry::STATUS_EXPIRED, $this->entry($expired->uid)->getStatus());
    }

    public function testDisabledMatrixBlockStaysDisabled(): void
    {
        $entry = $this->createEntry('Blocks', ['fieldValues' => ['statusBlocks' => [
            'new1' => ['type' => 'statusBlock', 'title' => 'Shown', 'enabled' => true],
            'new2' => ['type' => 'statusBlock', 'title' => 'Hidden', 'enabled' => false],
        ]]]);
        self::assertSame(['Shown' => true, 'Hidden' => false], $this->blockStatuses($entry->uid));
        $export = $this->export();

        Craft::$app->getElements()->deleteElement($entry, true);
        $this->import($export);

        self::assertSame(['Shown' => true, 'Hidden' => false], $this->blockStatuses($entry->uid));
    }

    public function testDisabledParentKeepsItsChild(): void
    {
        $parent = $this->createEntry('Parent');
        $child = $this->createEntry('Child', ['parentId' => $parent->id]);
        $this->setEnabled($parent, false);
        $export = $this->export();

        Craft::$app->getElements()->deleteElement($this->entry($child->uid), true);
        Craft::$app->getElements()->deleteElement($this->entry($parent->uid), true);
        $this->import($export);

        self::assertFalse($this->entry($parent->uid)->enabled);
        self::assertTrue($this->entry($child->uid)->enabled);
        self::assertSame($parent->uid, $this->entry($child->uid)->getParent()?->uid);
    }

    private function createEntryType(string $handle, array $fields = []): EntryType
    {
        $layout = new FieldLayout(['type' => Entry::class]);
        $tab = new FieldLayoutTab(['name' => 'Content', 'layout' => $layout]);
        $tab->setElements([new EntryTitleField(), ...array_map(fn($field) => new CustomField($field), $fields)]);
        $layout->setTabs([$tab]);
        $entryType = new EntryType(['name' => $handle, 'handle' => $handle, 'hasTitleField' => true]);
        $entryType->setFieldLayout($layout);
        self::assertTrue(Craft::$app->getEntries()->saveEntryType($entryType), Json::encode($entryType->getErrors()));

        return $entryType;
    }

    private function createEntry(string $title, array $config = []): Entry
    {
        $fieldValues = $config['fieldValues'] ?? [];
        $parentId = $config['parentId'] ?? null;
        unset($config['fieldValues'], $config['parentId']);

        $entry = new Entry(['title' => $title, 'sectionId' => $this->section->id, 'typeId' => $this->section->getEntryTypes()[0]->id] + $config);
        $entry->setFieldValues($fieldValues);

        if ($parentId) {
            $entry->setParentId($parentId);
        }

        self::assertTrue(Craft::$app->getElements()->saveElement($entry), Json::encode($entry->getErrors()));

        return $entry;
    }

    private function entry(string $uid, ?int $siteId = null): ?Entry
    {
        return Entry::find()->uid($uid)->siteId($siteId)->status(null)->one();
    }

    private function setEnabled(Entry $entry, bool $enabled): void
    {
        $entry = $this->entry($entry->uid);
        $entry->enabled = $enabled;
        self::assertTrue(Craft::$app->getElements()->saveElement($entry));
    }

    private function setEnabledForSite(Entry $entry, int $siteId, bool $enabled): void
    {
        $entry = $this->entry($entry->uid, $siteId);
        $entry->setEnabledForSite($enabled);
        self::assertTrue(Craft::$app->getElements()->saveElement($entry));
    }

    private function siteStatuses(string $uid): array
    {
        $primarySiteId = Craft::$app->getSites()->getPrimarySite()->id;

        return array_map(fn($siteId) => $this->entry($uid, $siteId)->getEnabledForSite(), [$primarySiteId, $this->secondSite->id]);
    }

    private function blockStatuses(string $uid): array
    {
        $statuses = [];

        foreach ($this->entry($uid)->getFieldValue('statusBlocks')->status(null)->all() as $block) {
            $statuses[$block->title] = $block->enabled;
        }

        return $statuses;
    }

    private function exportCount(): int
    {
        foreach (Zen::$plugin->getExport()->getExportOptions(new DateTime(), new DateTime())[0]['children'] as $option) {
            foreach ($option['children'] as $child) {
                if ($child['value'] === Json::encode([ZenEntry::exportKey() => ['section' => $this->section->handle]])) {
                    return $child['count'];
                }
            }
        }

        self::fail('The section isn’t available to export.');
    }

    private function export(): array
    {
        $this->resetCaches();
        $criteria = Json::encode([ZenEntry::exportKey() => ['section' => $this->section->handle]]);

        // Exports are saved and read as JSON
        return Json::decode(Json::encode(Zen::$plugin->getExport()->getExportData([$criteria], new DateTime(), new DateTime())));
    }

    private function importRows(array $export): array
    {
        $this->resetCaches();

        return Zen::$plugin->getImport()->getImportConfiguration($export, true)[0]['rows'] ?? [];
    }

    private function import(array $export): void
    {
        foreach ($this->importRows($export) as $action) {
            self::assertTrue(Zen::$plugin->getImport()->runElementAction($action), Json::encode($action->element->getErrors()));
        }
    }

    private function resetCaches(): void
    {
        // Exports and imports normally run in their own requests
        Zen::$plugin->set('elements', new Elements());
        (new ReflectionProperty(ZenElement::class, 'processedElements'))->setValue(null, []);
        Craft::$app->getElements()->invalidateAllCaches();
    }
}
