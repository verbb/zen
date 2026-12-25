<?php

// Run only against a disposable Craft 5 site, where Zen is installed from this checkout:
// VERBB_ZEN_TEST_APP=/path/to/disposable/craft php tests/nested/export-date-range-fixture.php
// Database changes are rolled back.
use craft\db\Table;
use craft\elements\Entry;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use verbb\zen\elements\Entry as ZenEntry;
use verbb\zen\Zen;

require __DIR__ . '/bootstrap.php';

const INSIDE = ['00:30', '12:00', '23:30'];
const OUTSIDE = ['the day before at 23:30', 'the day after at 00:30'];

$timezones = ['Australia/Melbourne', 'Pacific/Auckland', 'America/Los_Angeles', 'Europe/London', 'UTC'];
$transaction = Craft::$app->getDb()->beginTransaction();

try {
    $siteId = Craft::$app->getSites()->getPrimarySite()->id;
    $section = new Section(['name' => 'Zen Dates', 'handle' => 'zenDates', 'type' => Section::TYPE_CHANNEL, 'entryTypes' => [entryType('zenDates')]]);
    $section->setSiteSettings([$siteId => new Section_SiteSettings(['siteId' => $siteId, 'hasUrls' => false])]);

    if (!Craft::$app->getEntries()->saveSection($section)) {
        throw new RuntimeException('Unable to save the section.');
    }

    foreach ($timezones as $timezone) {
        scenario("an export for one day has that day’s changes in $timezone", function(string $label) use ($section, $siteId, $timezone) {
            Craft::$app->setTimeZone($timezone);

            $times = array_combine([...INSIDE, ...OUTSIDE], ['2026-07-20 00:30', '2026-07-20 12:00', '2026-07-20 23:30', '2026-07-19 23:30', '2026-07-21 00:30']);

            foreach ($times as $title => $time) {
                $entry = save(new Entry(['sectionId' => $section->id, 'typeId' => $section->getEntryTypes()[0]->id, 'title' => $title, 'siteId' => $siteId]));
                Db::update(Table::ELEMENTS, ['dateUpdated' => Db::prepareDateForDb(new DateTime($time, new DateTimeZone($timezone)))], ['id' => $entry->id], [], false);
            }

            resetCaches();

            // What the export form sends
            $date = fn() => DateTimeHelper::toDateTime(['date' => '2026-07-20', 'timezone' => $timezone]);

            $criteria = null;

            foreach (Zen::$plugin->getExport()->getExportOptions($date(), $date())[0]['children'] as $type) {
                foreach ($type['label'] === Entry::pluralDisplayName() ? $type['children'] : [] as $option) {
                    if ($option['label'] === $section->name) {
                        $criteria = $option['value'];
                        check((int)$option['count'] === count(INSIDE), "$label (listed)");
                    }
                }
            }

            $export = Zen::$plugin->getExport()->getExportData([$criteria], $date(), $date());
            $titles = array_column($export[ZenEntry::class]['modified'] ?? [], 'title');
            sort($titles);

            check($titles === INSIDE, "$label (exported " . Json::encode($titles) . ')');
        });
    }
} finally {
    $transaction->rollBack();
}

echo $failures ? "\n$failures failed\n" : "Zen export date range fixture passed.\n";
exit($failures ? 1 : 0);
