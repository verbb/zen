<?php

// Boots the disposable Craft 5 site in VERBB_ZEN_TEST_APP, and provides what the fixtures here share.
use craft\base\ElementInterface;
use craft\base\FieldInterface;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Entry;
use craft\fieldlayoutelements\CustomField;
use craft\fieldlayoutelements\entries\EntryTitleField;
use craft\helpers\FileHelper;
use craft\helpers\Json;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use verbb\zen\base\Element as ZenElement;
use verbb\zen\services\Elements;
use verbb\zen\services\Export;
use verbb\zen\Zen;
use Wa72\HtmlPageDom\HtmlPageCrawler;

$appPath = getenv('VERBB_ZEN_TEST_APP');

if (!$appPath || !is_file($appPath . '/bootstrap.php')) {
    throw new RuntimeException('Set VERBB_ZEN_TEST_APP to a disposable Craft 5 application.');
}

// The import review needs a control panel request
$_SERVER['HTTP_HOST'] = $_SERVER['SERVER_NAME'] = 'zen-test.test';
$_SERVER['REQUEST_URI'] = '/index.php?p=admin';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = $appPath . '/web/index.php';
$_GET['p'] = 'admin';

require $appPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/web.php';

$failures = 0;

function check(bool $condition, string $description): void
{
    global $failures;

    echo ($condition ? 'PASS' : 'FAIL') . " $description\n";
    $failures += $condition ? 0 : 1;
}

// Runs a scenario without stopping the ones after it.
function scenario(string $description, callable $callback): void
{
    $transaction = Craft::$app->getDb()->beginTransaction();

    try {
        $callback($description);
    } catch (Throwable $e) {
        check(false, $description . ' (' . $e::class . ': ' . $e->getMessage() . ' ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
    } finally {
        $transaction->rollBack();
        Zen::$plugin->getFields()->setIsOlderExport(false);
        resetCaches();
    }
}

function save(ElementInterface $element): ElementInterface
{
    if (!Craft::$app->getElements()->saveElement($element)) {
        throw new RuntimeException('Unable to save ' . $element::class . ': ' . Json::encode($element->getErrors()));
    }

    return $element;
}

function saveField(FieldInterface $field): FieldInterface
{
    if (!Craft::$app->getFields()->saveField($field)) {
        throw new RuntimeException('Unable to save the field: ' . Json::encode($field->getErrors()));
    }

    return Craft::$app->getFields()->getFieldByHandle($field->handle);
}

function fieldLayout(string $type, array $elements): FieldLayout
{
    $layout = new FieldLayout(['type' => $type]);
    $tab = new FieldLayoutTab(['name' => 'Content', 'layout' => $layout]);
    $tab->setElements($elements);
    $layout->setTabs([$tab]);

    return $layout;
}

function entryType(string $handle, array $fields = [], bool $hasTitle = true): EntryType
{
    $entryType = new EntryType(['name' => $handle, 'handle' => $handle, 'hasTitleField' => $hasTitle]);
    $entryType->setFieldLayout(fieldLayout(Entry::class, [...($hasTitle ? [new EntryTitleField()] : []), ...array_map(fn($field) => new CustomField($field), $fields)]));

    if (!Craft::$app->getEntries()->saveEntryType($entryType)) {
        throw new RuntimeException('Unable to save the entry type.');
    }

    return $entryType;
}

// Exports and imports normally run in their own requests
function resetCaches(): void
{
    Zen::$plugin->set('elements', new Elements());
    (new ReflectionProperty(ZenElement::class, 'processedElements'))->setValue(null, []);
    (new ReflectionProperty(verbb\zen\fields\RelationField::class, '_cachedElements'))->setValue(null, []);
    Craft::$app->getElements()->invalidateAllCaches();
}

function export(string $elementType, array $criteria): array
{
    resetCaches();

    return Json::decode(Json::encode(Zen::$plugin->getExport()->getExportData([Json::encode([$elementType::exportKey() => $criteria])], new DateTime(), new DateTime())));
}

function importRows(array $export): array
{
    resetCaches();

    return Zen::$plugin->getImport()->getImportConfiguration($export, true)[0]['rows'] ?? [];
}

// Passes the content through an export file, and gives its name to the callback
function withImportFile(array $export, bool $older, callable $callback): mixed
{
    $filename = 'zen-import-' . random_int(100000, 999999) . '_' . random_int(100000, 999999) . '.zip';
    $path = Craft::$app->getPath()->getTempPath() . DIRECTORY_SEPARATOR . $filename;
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::CREATE);
    $zip->addFromString('content.json', Json::encode($export));

    if (!$older) {
        $zip->addFromString(Export::INFO_FILENAME, '{}');
    }

    $zip->close();

    try {
        return $callback($filename);
    } finally {
        FileHelper::unlink($path);
        FileHelper::removeDirectory(substr($path, 0, -4));
    }
}

// Older files are told apart by what’s in the .zip
function importFile(array $export, bool $older): array
{
    return withImportFile($export, $older, fn(string $filename) => Zen::$plugin->getImport()->getImportPayload($filename));
}

// Runs the whole import as Zen does, for what depends on everything that’s in the file
function runImport(array $export, array $elementsToExclude = []): void
{
    resetCaches();

    try {
        withImportFile($export, false, fn(string $filename) => Zen::$plugin->getImport()->runImport($filename, $elementsToExclude));
    } finally {
        resetCaches();
    }
}

function import(array $export): void
{
    foreach (importRows($export) as $action) {
        if (!Zen::$plugin->getImport()->runElementAction($action)) {
            throw new RuntimeException('Unable to import: ' . Json::encode($action->element->getErrors()));
        }
    }

    resetCaches();
}

// Returns what the review shows on each side, without the raw data, which has everything whether it’s shown or not
function review(string $uid, array $export): array
{
    resetCaches();

    $count = fn() => array_map(fn($table) => (int)(new Query())->from($table)->count(), [Table::ELEMENTS, Table::ELEMENTS_SITES, Table::ENTRIES, Table::RELATIONS]);
    $before = $count();
    $preview = Zen::$plugin->getImport()->getImportPreview($uid . ':' . Craft::$app->getSites()->getPrimarySite()->uid, $export);

    if ($count() !== $before) {
        check(false, 'the review doesn’t save anything');
    }

    return array_map(function(string $side) use ($preview) {
        $html = HtmlPageCrawler::create('<div>' . $preview[$side] . '</div>');
        $html->filter('.zui-raw-data')->remove();

        return $html;
    }, ['old' => 'old', 'new' => 'new']);
}

function removeItem(array $data, string $uid): array
{
    foreach ($data as $key => $value) {
        if (is_array($value)) {
            $data[$key] = ($value['uid'] ?? null) === $uid ? null : removeItem($value, $uid);
        }
    }

    return array_is_list($data) ? array_values(array_filter($data, fn($value) => $value !== null)) : $data;
}
