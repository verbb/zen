<?php

// Run only against a disposable Craft 5 site, where Zen is installed from this checkout:
// VERBB_ZEN_TEST_APP=/path/to/disposable/craft php tests/nested/nested-content-fixture.php
// Neo and Super Table are each covered when they’re installed. Database changes are rolled back.
use benf\neo\elements\Block as NeoBlock;
use benf\neo\Field as NeoField;
use benf\neo\helpers\Memoize;
use benf\neo\models\BlockType as NeoBlockType;
use craft\elements\Entry;
use craft\elements\User;
use craft\enums\CmsEdition;
use craft\fieldlayoutelements\CustomField;
use craft\fields\Entries;
use craft\fields\Matrix;
use craft\fields\PlainText;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use verbb\supertable\fields\SuperTableField;
use verbb\zen\elements\Entry as ZenEntry;
use verbb\zen\Zen;

require __DIR__ . '/bootstrap.php';

function section(array $fields): Section
{
    $siteId = Craft::$app->getSites()->getPrimarySite()->id;
    $section = new Section([
        'name' => 'Nested',
        'handle' => 'nested',
        'type' => Section::TYPE_CHANNEL,
        'entryTypes' => [entryType('nestedOwner', $fields)],
        'siteSettings' => [$siteId => new Section_SiteSettings(['siteId' => $siteId, 'enabledByDefault' => true])],
    ]);

    if (!Craft::$app->getEntries()->saveSection($section)) {
        throw new RuntimeException('Unable to save the section.');
    }

    return $section;
}

function owner(string $title, array $fieldValues = [], bool $enabled = true): Entry
{
    $section = Craft::$app->getEntries()->getSectionByHandle('nested');
    $entry = new Entry(['title' => $title, 'sectionId' => $section->id, 'typeId' => $section->getEntryTypes()[0]->id, 'enabled' => $enabled]);
    $entry->setFieldValues($fieldValues);

    return save($entry);
}

// Each kind of nested content provides how to create an owner with items, and how to read and change them.
// Items are given and returned as `['First' => true, 'Hidden' => false]`, in order.
function checkNestedContent(string $name, array $kind): void
{
    echo "-- $name\n";

    ['create' => $create, 'owner' => $owner, 'items' => $items, 'export' => $export] = $kind;
    $statuses = fn(string $uid) => array_map(fn($item) => $item->enabled, $items($owner($uid)));
    $uids = fn(string $uid) => array_map(fn($item) => $item->uid, $items($owner($uid)));
    $mixed = ['First' => true, 'Hidden' => false, 'Last' => true];

    scenario("$name: disabled items are exported and created", function(string $label) use ($create, $owner, $statuses, $export, $mixed) {
        $uid = $create('Owner', $mixed)->uid;
        $file = $export();
        Craft::$app->getElements()->deleteElement($owner($uid), true);
        import($file);
        check($statuses($uid) === $mixed, $label);
        check(importRows($file) === [], "$label, and importing again has nothing to do");
    });

    scenario("$name: importing again has nothing to do", function(string $label) use ($create, $export, $mixed) {
        $create('Owner', $mixed);
        check(importRows($export()) === [], $label);
    });

    scenario("$name: an owner with only disabled items keeps them", function(string $label) use ($create, $owner, $statuses, $export) {
        $uid = $create('Owner', ['Hidden' => false])->uid;
        $file = $export();
        Craft::$app->getElements()->deleteElement($owner($uid), true);
        import($file);
        check($statuses($uid) === ['Hidden' => false], $label);
    });

    foreach (['disabled' => false, 'enabled' => true] as $state => $enabled) {
        scenario("$name: an item is $state when it was $state on the other install", function(string $label) use ($create, $owner, $items, $statuses, $uids, $export, $enabled) {
            $uid = $create('Owner', ['First' => true, 'Second' => $enabled, 'Last' => true])->uid;
            $before = $uids($uid);
            $file = $export();

            $item = $items($owner($uid))['Second'];
            $item->enabled = !$enabled;
            save($item);
            check($statuses($uid)['Second'] === !$enabled, "$label (the test changed it)");

            import($file);
            check($statuses($uid) === ['First' => true, 'Second' => $enabled, 'Last' => true], $label);
            check($uids($uid) === $before, "$label, as the same item");
        });
    }

    scenario("$name: importing another change keeps disabled items", function(string $label) use ($create, $owner, $statuses, $uids, $export, $mixed) {
        $uid = $create('Owner', $mixed)->uid;
        $before = $uids($uid);
        $file = $export();

        $element = $owner($uid);
        $element->title = 'Changed';
        save($element);

        import($file);
        check($owner($uid)->title === 'Owner' && $statuses($uid) === $mixed && $uids($uid) === $before, $label);
    });

    scenario("$name: missing items are added in the same order", function(string $label) use ($create, $owner, $items, $statuses, $uids, $export, $mixed) {
        $uid = $create('Owner', $mixed)->uid;
        $before = $uids($uid);
        $file = $export();

        Craft::$app->getElements()->deleteElement($items($owner($uid))['First'], true);
        import($file);
        check($statuses($uid) === $mixed, $label);
        check($uids($uid)['Hidden'] === $before['Hidden'] && $uids($uid)['Last'] === $before['Last'], "$label, without replacing the others");
    });

    scenario("$name: an item removed on the other install is removed", function(string $label) use ($create, $owner, $items, $statuses, $export, $mixed) {
        $uid = $create('Owner', $mixed)->uid;
        $first = $items($owner($uid))['First'];
        $file = $export();

        foreach ($file as $type => $states) {
            $file[$type]['modified'][0] = removeItem($file[$type]['modified'][0], $first->uid);
        }

        import($file);
        check($statuses($uid) === ['Hidden' => false, 'Last' => true], $label);
    });

    if ($name !== 'Matrix') {
        scenario("$name: an older export file without disabled items", function(string $label) use ($name, $create, $owner, $items, $statuses, $export, $mixed) {
            $uid = $create('Owner', $mixed)->uid;
            Zen::$plugin->getFields()->setIsOlderExport(true);
            $hidden = $items($owner($uid))['Hidden'];
            $file = $export();

            foreach ($file as $type => $states) {
                $file[$type]['modified'][0] = olderFormat(removeItem($file[$type]['modified'][0], $hidden->uid));
            }

            check(importRows(importFile($file, true)) === [], "$label has nothing to do when nothing else changed");
            check($statuses($uid) === $mixed, "$label leaves them alone");

            // Older files don’t have the titles that new rows need
            if ($name !== 'Super Table with titles') {
                Craft::$app->getElements()->deleteElement($owner($uid), true);
                import(importFile($file, true));
                check($statuses($uid) === ['First' => true, 'Last' => true], "$label still creates the others");
            }
        });

        scenario("$name: a current export file without disabled items removes them", function(string $label) use ($create, $owner, $items, $statuses, $export, $mixed) {
            $uid = $create('Owner', $mixed)->uid;
            $hidden = $items($owner($uid))['Hidden'];
            $file = $export();

            foreach ($file as $type => $states) {
                $file[$type]['modified'][0] = removeItem($file[$type]['modified'][0], $hidden->uid);
            }

            import(importFile($file, false));
            check($statuses($uid) === ['First' => true, 'Last' => true], $label);
        });
    }

    scenario("$name: the review shows disabled items", function(string $label) use ($create, $owner, $export, $mixed) {
        $uid = $create('Owner', $mixed)->uid;
        $file = $export();
        $element = $owner($uid);
        $element->title = 'Changed';
        save($element);
        resetCaches();
        $preview = Zen::$plugin->getImport()->getImportPreview($uid . ':' . $element->getSite()->uid, $file);
        check(str_contains((string)$preview['new'], 'Hidden'), $label);
    });
}

// Older files have no titles for Super Table rows
function olderFormat(array $data): array
{
    foreach ($data['fields'] ?? [] as $key => $value) {
        if (str_starts_with($key, 'nestedTitledTable:')) {
            foreach (array_keys($value) as $index) {
                unset($data['fields'][$key][$index]['title']);
            }
        }
    }

    return $data;
}

$plugins = Craft::$app->getPlugins();
Craft::$app->edition = CmsEdition::Pro;
Craft::$app->getProjectConfig()->writeYamlAutomatically = false;
$transaction = Craft::$app->getDb()->beginTransaction();

try {
    // Some fields only show to a signed-in user
    Craft::$app->getUser()->setIdentity(User::find()->admin()->status(null)->one());

    $fields = [];
    $text = saveField(new PlainText(['name' => 'Nested Text', 'handle' => 'nestedText']));
    $related = $fields[] = saveField(new Entries(['name' => 'Nested Related', 'handle' => 'nestedRelated', 'sources' => '*']));
    $fields[] = saveField(new Matrix(['name' => 'Nested Matrix', 'handle' => 'nestedMatrix', 'entryTypes' => [entryType('nestedMatrixBlock', [$related])]]));

    if ($plugins->isPluginEnabled('super-table')) {
        $fields[] = saveField(new SuperTableField(['name' => 'Nested Table', 'handle' => 'nestedTable', 'entryTypes' => [entryType('nestedTableBlock', [$text], false)]]));
        $fields[] = saveField(new SuperTableField(['name' => 'Nested Titled Table', 'handle' => 'nestedTitledTable', 'entryTypes' => [entryType('nestedTitledTableBlock', [$text])]]));
    }

    if ($plugins->isPluginEnabled('neo')) {
        $blockType = new NeoBlockType(['name' => 'Nested Neo Block', 'handle' => 'nestedNeoBlock', 'enabled' => true, 'topLevel' => true, 'sortOrder' => 1]);
        $blockType->setFieldLayout(fieldLayout(NeoBlock::class, [new CustomField($text), new CustomField($related)]));
        $neo = new NeoField(['name' => 'Nested Neo', 'handle' => 'nestedNeo']);
        $neo->setBlockTypes([$blockType]);
        $fields[] = saveField($neo);

        // Neo keeps the block type as it was before it was saved
        Memoize::$blockTypesById = Memoize::$blockTypesByFieldId = [];
    }

    section($fields);

    $entry = fn(string $uid) => Entry::find()->uid($uid)->status(null)->one();
    $exportEntries = fn() => export(ZenEntry::class, ['section' => 'nested']);
    $blockKind = fn(string $handle, callable $block, callable $label) => [
        'create' => function(string $title, array $items) use ($handle, $block) {
            $value = [];

            foreach ($items as $name => $enabled) {
                $value['new' . (count($value) + 1)] = ['enabled' => $enabled] + $block($name);
            }

            return owner($title, [$handle => $value]);
        },
        'owner' => $entry,
        'items' => function(Entry $owner) use ($handle, $label) {
            $items = [];

            foreach ($owner->getFieldValue($handle)->status(null)->all() as $item) {
                $items[$label($item)] = $item;
            }

            return $items;
        },
        'export' => $exportEntries,
    ];

    checkNestedContent('Matrix', $blockKind('nestedMatrix', fn($name) => ['type' => 'nestedMatrixBlock', 'title' => $name], fn($item) => $item->title));

    if ($plugins->isPluginEnabled('super-table')) {
        checkNestedContent('Super Table', $blockKind('nestedTable', fn($name) => ['type' => 'nestedTableBlock', 'fields' => ['nestedText' => $name]], fn($item) => $item->getFieldValue('nestedText')));
        checkNestedContent('Super Table with titles', $blockKind('nestedTitledTable', fn($name) => ['type' => 'nestedTitledTableBlock', 'title' => $name], fn($item) => $item->title));
    }

    if ($plugins->isPluginEnabled('neo')) {
        checkNestedContent('Neo', $blockKind('nestedNeo', fn($name) => ['type' => 'nestedNeoBlock', 'level' => 0, 'fields' => ['nestedText' => $name]], fn($item) => $item->getFieldValue('nestedText')));
    }

    echo "-- Relations\n";

    $places = [
        'on an entry' => [null, true],
        'in a Matrix block' => ['nestedMatrix', true],
        'in a disabled Matrix block' => ['nestedMatrix', false],
        'in a Neo block' => ['nestedNeo', true],
        'in a disabled Neo block' => ['nestedNeo', false],
    ];

    foreach ($places as $where => [$handle, $blockEnabled]) {
        if ($handle === 'nestedNeo' && !$plugins->isPluginEnabled('neo')) {
            continue;
        }

        $relatedTitles = function(Entry $owner) use ($handle) {
            $element = $handle ? $owner->getFieldValue($handle)->status(null)->one() : $owner;

            return array_map(fn($entry) => $entry->title, $element->getFieldValue('nestedRelated')->status(null)->all());
        };

        scenario("a related entry that’s disabled stays related $where", function(string $label) use ($handle, $blockEnabled, $entry, $exportEntries, $relatedTitles) {
            $ids = [owner('Live')->id, owner('Disabled', [], false)->id];
            $values = ['nestedRelated' => $ids];

            if ($handle) {
                $values = [$handle => ['new1' => ['type' => $handle . 'Block', 'title' => 'Block', 'enabled' => $blockEnabled, 'level' => 0, 'fields' => $values]]];
            }

            $uid = owner('Owner', $values)->uid;
            check($relatedTitles($entry($uid)) === ['Live', 'Disabled'], "$label (before)");
            $file = $exportEntries();

            $element = $entry($uid);
            $element->title = 'Changed';
            save($element);
            import($file);
            check($entry($uid)->title === 'Owner' && $relatedTitles($entry($uid)) === ['Live', 'Disabled'], "$label when the owner exists");

            Craft::$app->getElements()->deleteElement($entry($uid), true);
            import($file);
            check($relatedTitles($entry($uid)) === ['Live', 'Disabled'], "$label when the owner is new");
            check(importRows($file) === [], "$label, and importing again has nothing to do");

            Craft::$app->getElements()->deleteElement($entry($uid), true);
            Craft::$app->getElements()->deleteElementById($ids[1], null, null, true);
            import([ZenEntry::class => ['modified' => array_values(array_filter($file[ZenEntry::class]['modified'], fn($item) => $item['uid'] === $uid))]]);
            check($relatedTitles($entry($uid)) === ['Live', 'Disabled'], "$label when the related entry is new too");
        });

        scenario("an older export file leaves a related entry that’s disabled alone $where", function(string $label) use ($handle, $entry, $exportEntries, $relatedTitles) {
            $values = ['nestedRelated' => [owner('Live')->id, ($disabled = owner('Disabled', [], false))->id]];

            if ($handle) {
                $values = [$handle => ['new1' => ['type' => $handle . 'Block', 'title' => 'Block', 'enabled' => true, 'level' => 0, 'fields' => $values]]];
            }

            $uid = owner('Owner', $values)->uid;
            $file = $exportEntries();

            foreach ($file[ZenEntry::class]['modified'] as $key => $item) {
                $file[ZenEntry::class]['modified'][$key] = removeItem($item, $disabled->uid);
            }

            check(importRows(importFile($file, true)) === [] && $relatedTitles($entry($uid)) === ['Live', 'Disabled'], $label);
        });
    }
} finally {
    $transaction->rollBack();
}

echo $failures ? "\n$failures failed\n" : "Zen nested content fixture passed.\n";
exit($failures ? 1 : 0);
