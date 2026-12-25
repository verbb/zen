<?php

// Run only against a disposable Craft 5 site, where Zen is installed from this checkout:
// VERBB_ZEN_TEST_APP=/path/to/disposable/craft php tests/nested/export-criteria-fixture.php
// Database changes are rolled back.
use craft\elements\Entry;
use craft\enums\PropagationMethod;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use verbb\zen\elements\Entry as ZenEntry;
use verbb\zen\Zen;

require __DIR__ . '/bootstrap.php';

$transaction = Craft::$app->getDb()->beginTransaction();

try {
    // `export()` covers today, so keep what counts as today the same for the export and the query
    Craft::$app->setTimeZone('UTC');

    $sites = array_map(fn($site) => new Section_SiteSettings(['siteId' => $site->id]), Craft::$app->getSites()->getAllSites());
    $section = new Section(['name' => 'Zen Export', 'handle' => 'zenExport', 'type' => Section::TYPE_CHANNEL, 'propagationMethod' => PropagationMethod::All, 'siteSettings' => $sites]);
    $section->setEntryTypes([entryType('zenExport')]);

    if (!Craft::$app->getEntries()->saveSection($section)) {
        throw new RuntimeException('Unable to save the section.');
    }

    save(new Entry(['sectionId' => $section->id, 'typeId' => $section->getEntryTypes()[0]->id, 'title' => 'Exported']));

    $titles = fn(array $criteria) => array_unique(array_column(export(ZenEntry::class, $criteria)[ZenEntry::class]['modified'] ?? [], 'title'));

    scenario('an export option exports its entries', function(string $label) use ($titles) {
        $options = ZenEntry::getExportOptions(Entry::find()->status(null)->siteId('*'));
        $option = current(array_filter($options, fn($option) => ($option['criteria']['section'] ?? null) === 'zenExport'));

        check($titles($option['criteria']) === ['Exported'], $label);
    });

    scenario('criteria can still narrow down elements', function(string $label) use ($titles) {
        check($titles(['section' => 'zenExport', 'title' => 'Exported']) === ['Exported'], "$label (matching)");
        check($titles(['section' => 'zenExport', 'title' => ['not', 'Exported']]) === [], "$label (not matching)");

        $query = Entry::find();
        ZenEntry::getExportData($query, ['search' => 'title:Exported']);
        check($query->search === 'title:Exported', "$label (search)");
    });

    scenario('query parts in criteria are ignored', function(string $label) {
        $query = Entry::find()->with(['author']);
        $criteria = ['status' => null, 'title' => ['not', 'Other']];
        $queryParts = ['where' => '1=0', 'with' => ['parent'], 'search' => ['query' => 'nothing'], 'on beforePrepare' => 'nothing', 'as nothing' => 'nothing'];

        // Nested criteria go to another element query
        ZenEntry::getExportData($query, $criteria + ['relatedTo' => ['targetElement' => 1] + $queryParts] + $queryParts);

        check($query->with === ['author'] && $query->search === null && $query->where === null, "$label (top level)");
        check($query->relatedTo === ['targetElement' => 1], "$label (nested)");
        check($query->title === ['not', 'Other'], "$label (element params are kept)");
    });
} finally {
    $transaction->rollBack();
}

echo $failures ? "\n$failures failed\n" : "Zen export criteria fixture passed.\n";
exit($failures ? 1 : 0);
