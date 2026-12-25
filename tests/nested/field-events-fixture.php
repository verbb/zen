<?php

// Run only against a disposable Craft 5 site, where Zen is installed from this checkout:
// VERBB_ZEN_TEST_APP=/path/to/disposable/craft php tests/nested/field-events-fixture.php
// Database changes are rolled back.
use craft\elements\Entry;
use craft\enums\CmsEdition;
use craft\fields\Entries;
use craft\fields\Matrix;
use craft\fields\PlainText;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use verbb\zen\base\Field as ZenField;
use verbb\zen\elements\Entry as ZenEntry;
use verbb\zen\events\ElementFieldImportEvent;
use verbb\zen\Zen;
use yii\base\Event;

require __DIR__ . '/bootstrap.php';

$transaction = Craft::$app->getDb()->beginTransaction();

try {
    Craft::$app->setEdition(CmsEdition::Pro);

    $siteId = Craft::$app->getSites()->getPrimarySite()->id;
    $text = saveField(new PlainText(['name' => 'Text', 'handle' => 'eventText']));
    $related = saveField(new Entries(['name' => 'Related', 'handle' => 'eventRelated']));
    $blocks = saveField(new Matrix(['name' => 'Blocks', 'handle' => 'eventBlocks', 'entryTypes' => [entryType('eventBlock', [$text, $related])]]));

    $section = new Section([
        'name' => 'Events',
        'handle' => 'fieldEvents',
        'type' => Section::TYPE_CHANNEL,
        'enableVersioning' => false,
        'entryTypes' => [entryType('eventOwner', [$related, $blocks])],
        'siteSettings' => [$siteId => new Section_SiteSettings(['siteId' => $siteId, 'enabledByDefault' => true])],
    ]);

    if (!Craft::$app->getEntries()->saveSection($section)) {
        throw new RuntimeException('Unable to save the section.');
    }

    $create = function(string $title, array $fieldValues = []) use ($section): Entry {
        $entry = new Entry(['title' => $title, 'sectionId' => $section->id, 'typeId' => $section->getEntryTypes()[0]->id]);
        $entry->setFieldValues($fieldValues);

        return save($entry);
    };

    $target = $create('Target');
    $uid = $create('Owner', [
        'eventRelated' => [$target->id],
        'eventBlocks' => [
            'new1' => ['type' => 'eventBlock', 'title' => 'Live', 'fields' => ['eventText' => 'Live', 'eventRelated' => [$target->id]]],
            'new2' => ['type' => 'eventBlock', 'title' => 'Hidden', 'enabled' => false, 'fields' => ['eventText' => 'Hidden', 'eventRelated' => [$target->id]]],
        ],
    ])->uid;

    $file = export(ZenEntry::class, ['section' => 'fieldEvents']);
    $file[ZenEntry::class]['modified'] = array_values(array_filter($file[ZenEntry::class]['modified'], fn($item) => $item['uid'] === $uid));

    $fired = [];
    $stopAt = null;

    foreach ([ZenField::EVENT_BEFORE_ELEMENT_IMPORT, ZenField::EVENT_AFTER_ELEMENT_IMPORT] as $name) {
        Event::on(ZenField::class, $name, function(ElementFieldImportEvent $event) use (&$fired, &$stopAt, $name) {
            $key = $event->element->title . ':' . $event->field->handle;
            $fired[$name][] = $key;

            if ($name === ZenField::EVENT_BEFORE_ELEMENT_IMPORT && $key === $stopAt) {
                $event->isValid = false;
            }
        });
    }

    $find = fn() => Entry::find()->uid($uid)->status(null)->one();
    $keys = ['Owner:eventRelated', 'Live:eventText', 'Live:eventRelated', 'Hidden:eventText', 'Hidden:eventRelated', 'Owner:eventBlocks'];

    scenario('field events run once for each field', function(string $label) use (&$fired, $find, $file, $keys) {
        Craft::$app->getElements()->deleteElement($find(), true);
        $fired = [];
        import($file);

        foreach ($fired as $name => $firedKeys) {
            check(array_values(array_intersect($firedKeys, $keys)) === $keys, "$label ($name)");
        }

        check(count($fired) === 2 && $find()->getFieldValue('eventRelated')->one()?->title === 'Target', "$label, and the relation is kept");
    });

    foreach ($keys as $key) {
        scenario("an event for $key stops the import", function(string $label) use (&$stopAt, $find, $file, $key) {
            Craft::$app->getElements()->deleteElement($find(), true);
            $stopAt = $key;

            foreach (importRows($file) as $action) {
                check(!Zen::$plugin->getImport()->runElementAction($action) && !$find(), $label);
            }

            $stopAt = null;
        });
    }
} finally {
    $transaction->rollBack();
}

echo $failures ? "\n$failures failed\n" : "Zen field events fixture passed.\n";
exit($failures ? 1 : 0);
