<?php

// Run only against a disposable Craft 5 site, where Zen is installed from this checkout:
// VERBB_ZEN_TEST_APP=/path/to/disposable/craft php tests/nested/product-fixture.php
// Skipped when Commerce isn’t installed. Database changes are rolled back.
use craft\commerce\elements\Product;
use craft\commerce\elements\Variant;
use craft\commerce\models\CatalogPricingRule;
use craft\commerce\models\ProductType;
use craft\commerce\models\ProductTypeSite;
use craft\commerce\models\ShippingCategory;
use craft\commerce\models\TaxCategory;
use craft\commerce\Plugin as Commerce;
use craft\elements\Entry;
use craft\elements\User;
use craft\enums\CmsEdition;
use craft\fieldlayoutelements\CustomField;
use craft\fields\Entries;
use craft\fields\Matrix;
use craft\fields\PlainText;
use craft\helpers\Json;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\models\Site;
use verbb\zen\elements\Entry as ZenEntry;
use verbb\zen\elements\Product as ZenProduct;
use verbb\zen\helpers\Plugin;
use verbb\zen\Zen;
use yii\base\UserException;

require __DIR__ . '/bootstrap.php';

if (!Plugin::isPluginInstalledAndEnabled('commerce')) {
    echo "Skipped, as Commerce isn’t installed.\n";
    exit(0);
}

function productType(string $handle, array $siteIds, array $fields = [], array $variantFields = [], array $config = []): ProductType
{
    $productType = new ProductType(['name' => $handle, 'handle' => $handle, 'hasDimensions' => true, 'maxVariants' => null] + $config);
    $productType->setSiteSettings(array_combine($siteIds, array_map(fn($siteId) => new ProductTypeSite(['siteId' => $siteId, 'hasUrls' => false]), $siteIds)));
    $productType->getBehavior('productFieldLayout')->setFieldLayout(fieldLayout(Product::class, array_map(fn($field) => new CustomField($field), $fields)));
    $productType->getBehavior('variantFieldLayout')->setFieldLayout(fieldLayout(Variant::class, array_map(fn($field) => new CustomField($field), $variantFields)));

    if (!Commerce::getInstance()->getProductTypes()->saveProductType($productType)) {
        throw new RuntimeException('Unable to save the product type: ' . Json::encode($productType->getErrors()));
    }

    return Commerce::getInstance()->getProductTypes()->getProductTypeByHandle($handle);
}

function createVariant(Product $product, string $title, array $attributes = [], array $fieldValues = []): Variant
{
    $variant = new Variant();
    $variant->setPrimaryOwner($product);
    $variant->setOwner($product);
    Craft::configure($variant, $attributes + ['title' => $title, 'sku' => strtoupper($title), 'basePrice' => 10]);
    $variant->setFieldValues($fieldValues);

    return save($variant);
}

// Variants are given as `['Small' => ['enabled' => false]]`, and the first one is the default unless another says so.
function createProduct(array $variants, string $title = 'Product', string $type = 'zenProduct', array $attributes = []): Product
{
    $product = new Product(['title' => $title, 'typeId' => Commerce::getInstance()->getProductTypes()->getProductTypeByHandle($type)->id] + $attributes);
    save($product);

    foreach ($variants as $name => $variantAttributes) {
        $default = array_filter($variants, fn($item) => $item['isDefault'] ?? false);
        createVariant($product, $name, $variantAttributes + ['isDefault' => !$default && $name === array_key_first($variants)]);
    }

    return product($product->uid);
}

function product(string $uid, ?int $siteId = null): ?Product
{
    return Product::find()->uid($uid)->siteId($siteId ?? Craft::$app->getSites()->getPrimarySite()->id)->status(null)->one();
}

function variants(string $uid, ?int $siteId = null): array
{
    $variants = [];

    foreach (product($uid, $siteId)->getVariants(true) as $variant) {
        $variants[$variant->title] = $variant;
    }

    return $variants;
}

function statuses(string $uid): array
{
    return array_map(fn($variant) => $variant->enabled, variants($uid));
}

function values(string $uid, string $attribute): array
{
    return array_map(fn($variant) => $variant->$attribute, variants($uid));
}

function changeVariant(string $uid, string $title, array $attributes): void
{
    $variant = variants($uid)[$title];
    Craft::configure($variant, $attributes);
    save($variant);
}

function exportProducts(string $type = 'zenProduct'): array
{
    return export(ZenProduct::class, ['type' => $type]);
}

function forget(string $uid): void
{
    Craft::$app->getElements()->deleteElement(product($uid), true);
}

// Returns why the import was stopped
function stopped(callable $callback): ?string
{
    try {
        $callback();
    } catch (UserException $e) {
        return $e->getMessage();
    } finally {
        resetCaches();
    }

    return null;
}

// What Zen exported on Commerce 5.0 to 5.3, the last versions it could export a product’s variants on. These only had enabled
// variants, with the price they sell for, and no word on anything else Commerce 5 added.
function olderProducts(array $export): array
{
    foreach ($export[ZenProduct::class]['modified'] as &$product) {
        $variants = array_values(array_filter($product['variants'] ?? [], fn($variant) => $variant['enabled'] ?? true));
        $default = $variants[0] ?? [];

        foreach ($variants as $key => $variant) {
            $older = array_intersect_key($variant, array_flip(['type', 'title', 'slug', 'uid', 'enabled', 'dateCreated', 'siteUid', 'fields', 'sku', 'isDefault', 'width', 'height', 'length', 'weight', 'minQty', 'maxQty', 'productUid']));
            $variants[$key] = array_filter($older + ['price' => $variant['basePrice'] ?? null, 'sortOrder' => $key + 1, 'stock' => 7, 'hasUnlimitedStock' => empty($variant['inventoryTracked'])]);
        }

        $product['defaultSku'] = $default['sku'] ?? null;
        $product['defaultPrice'] = $default['basePrice'] ?? null;
        $product['variants'] = $variants;
        $product = array_filter($product);
    }

    return $export;
}

$failed = false;
Craft::$app->edition = CmsEdition::Pro;
Craft::$app->getProjectConfig()->writeYamlAutomatically = false;
$commerce = Commerce::getInstance();
$transaction = Craft::$app->getDb()->beginTransaction();

try {
    Craft::$app->getUser()->setIdentity(User::find()->admin()->status(null)->one());
    $siteId = Craft::$app->getSites()->getPrimarySite()->id;
    $elements = Craft::$app->getElements();

    $text = saveField(new PlainText(['name' => 'Zen Text', 'handle' => 'zenText']));
    $related = saveField(new Entries(['name' => 'Zen Related', 'handle' => 'zenRelated', 'sources' => '*']));
    $blocks = saveField(new Matrix(['name' => 'Zen Blocks', 'handle' => 'zenBlocks', 'entryTypes' => [entryType('zenBlock', [$text])]]));
    $relatedProducts = saveField(new craft\commerce\fields\Products(['name' => 'Zen Products', 'handle' => 'zenProducts', 'sources' => '*']));
    $relatedVariants = saveField(new craft\commerce\fields\Variants(['name' => 'Zen Variants', 'handle' => 'zenVariants', 'sources' => '*']));

    $section = new Section([
        'name' => 'Zen Entries',
        'handle' => 'zenEntries',
        'type' => Section::TYPE_CHANNEL,
        'enableVersioning' => false,
        'entryTypes' => [entryType('zenEntry', [$relatedProducts, $relatedVariants])],
        'siteSettings' => [$siteId => new Section_SiteSettings(['siteId' => $siteId, 'enabledByDefault' => true])],
    ]);

    if (!Craft::$app->getEntries()->saveSection($section)) {
        throw new RuntimeException('Unable to save the section.');
    }

    $entry = fn(string $title, array $values = []) => save((function() use ($section, $title, $values) {
        $entry = new Entry(['title' => $title, 'sectionId' => $section->id, 'typeId' => $section->getEntryTypes()[0]->id]);
        $entry->setFieldValues($values);

        return $entry;
    })());

    $productType = productType('zenProduct', [$siteId], [$text], [$text, $related, $blocks]);

    // Commerce puts variants back to the default category, unless it's available to their product type
    $taxCategory = new TaxCategory(['name' => 'Zen Tax', 'handle' => 'zenTax']);
    $taxCategory->setProductTypes([$productType]);
    $shippingCategory = new ShippingCategory(['name' => 'Zen Shipping', 'handle' => 'zenShipping', 'storeId' => $commerce->getStores()->getPrimaryStore()->id]);
    $shippingCategory->setProductTypes([$productType]);

    if (!$commerce->getTaxCategories()->saveTaxCategory($taxCategory) ||
        !$commerce->getShippingCategories()->saveShippingCategory($shippingCategory)
    ) {
        throw new RuntimeException('Unable to save the categories.');
    }

    $taxCategoryId = $commerce->getTaxCategories()->getTaxCategoryByHandle('zenTax')->id;
    $shippingCategoryId = $commerce->getShippingCategories()->getShippingCategoryByHandle('zenShipping')->id;
    $mixed = ['Small' => [], 'Medium' => ['enabled' => false], 'Large' => []];
    $mixedStatuses = ['Small' => true, 'Medium' => false, 'Large' => true];

    scenario('a new product is created with its variants', function(string $label) use ($mixed, $mixedStatuses) {
        $uid = createProduct($mixed)->uid;
        $uids = values($uid, 'uid');
        $file = exportProducts();
        forget($uid);
        import($file);
        check(statuses($uid) === $mixedStatuses, "$label, including a disabled one");
        check(values($uid, 'uid') === $uids && values($uid, 'sku') === ['Small' => 'SMALL', 'Medium' => 'MEDIUM', 'Large' => 'LARGE'], "$label, with their UIDs and SKUs");
        check(product($uid)->getDefaultVariant()?->title === 'Small' && product($uid)->defaultSku === 'SMALL', "$label, and the same default");
        check(importRows($file) === [], "$label, and importing again has nothing to do");
    });

    scenario('importing a product onto itself has nothing to do', function(string $label) use ($mixed) {
        createProduct($mixed);
        check(importRows(exportProducts()) === [], $label);
    });

    scenario('importing the same file twice creates one set of variants', function(string $label) use ($mixed, $mixedStatuses) {
        $uid = createProduct($mixed)->uid;
        $file = exportProducts();
        forget($uid);
        $first = importRows($file);
        Zen::$plugin->getImport()->runElementAction($first[0]);
        import($file);
        check(statuses($uid) === $mixedStatuses && (int)Variant::find()->status(null)->count() === 3, $label);
    });

    scenario('a product without variants is created', function(string $label) {
        $uid = createProduct([], attributes: ['enabled' => false])->uid;
        $file = exportProducts();
        forget($uid);
        import($file);
        check(product($uid) && variants($uid) === [], $label);
        check(importRows($file) === [], "$label, and importing again has nothing to do");
    });

    scenario('a product with only disabled variants keeps them', function(string $label) {
        $uid = createProduct(['Small' => ['enabled' => false]])->uid;
        $file = exportProducts();
        forget($uid);
        import($file);
        check(statuses($uid) === ['Small' => false], $label);
    });

    foreach (['disabled' => false, 'enabled' => true] as $state => $enabled) {
        scenario("a variant is $state when it was $state on the other install", function(string $label) use ($enabled) {
            $uid = createProduct(['Small' => [], 'Medium' => ['enabled' => $enabled]])->uid;
            $ids = values($uid, 'id');
            $file = exportProducts();
            changeVariant($uid, 'Medium', ['enabled' => !$enabled]);
            check(statuses($uid)['Medium'] === !$enabled, "$label (the test changed it)");
            import($file);
            check(statuses($uid) === ['Small' => true, 'Medium' => $enabled] && values($uid, 'id') === $ids, "$label, as the same variant");
            check(importRows($file) === [], "$label, and importing again has nothing to do");
        });
    }

    $attributes = [
        'sku' => ['NEW-SKU', 'OLD-SKU'],
        'basePrice' => [25.5, 10.0],
        'basePromotionalPrice' => [19.95, null],
        'width' => [1.5, null],
        'height' => [2.5, null],
        'length' => [3.5, null],
        'weight' => [4.5, null],
        'minQty' => [2, null],
        'maxQty' => [8, null],
        'freeShipping' => [true, false],
        'promotable' => [true, false],
        'availableForPurchase' => [false, true],
        'inventoryTracked' => [true, false],
        'allowOutOfStockPurchases' => [true, false],
        'taxCategoryId' => [$taxCategoryId, $commerce->getTaxCategories()->getDefaultTaxCategory()->id],
        'shippingCategoryId' => [$shippingCategoryId, $commerce->getShippingCategories()->getDefaultShippingCategory($commerce->getStores()->getPrimaryStore()->id)->id],
    ];
    $set = array_map(fn($values) => $values[0], $attributes);
    $unset = array_map(fn($values) => $values[1], $attributes);
    $read = fn(string $uid) => array_map(fn($attribute) => variants($uid)['Small']->$attribute, array_combine(array_keys($attributes), array_keys($attributes)));

    foreach (['set' => [$set, $unset], 'cleared' => [$unset, $set]] as $state => [$source, $destination]) {
        scenario("attributes that were $state on the other install", function(string $label) use ($source, $destination, $read) {
            $uid = createProduct(['Small' => $source])->uid;
            check($read($uid) == $source, "$label (before)");
            $file = exportProducts();
            changeVariant($uid, 'Small', $destination);
            check($read($uid) == $destination, "$label (the test changed them)");
            import($file);
            $wrong = array_filter($read($uid), fn($value, $key) => $value != $source[$key] || ($value === null) !== ($source[$key] === null), ARRAY_FILTER_USE_BOTH);
            check($wrong === [], "$label are imported on an existing variant" . ($wrong ? ' ' . Json::encode($wrong) : ''));
            check(importRows($file) === [], "$label, and importing again has nothing to do");
            forget($uid);
            import($file);
            $wrong = array_filter($read($uid), fn($value, $key) => $value != $source[$key] || ($value === null) !== ($source[$key] === null), ARRAY_FILTER_USE_BOTH);
            check($wrong === [], "$label are imported on a new variant" . ($wrong ? ' ' . Json::encode($wrong) : ''));
            check(product($uid)->defaultSku === $source['sku'] && product($uid)->defaultPrice == $source['basePrice'], "$label, with the product’s defaults");
        });
    }

    scenario('categories the install doesn’t have', function(string $label) use ($set, $unset) {
        $uid = createProduct(['Small' => $set])->uid;
        $file = exportProducts();
        $variant = &$file[ZenProduct::class]['modified'][0]['variants'][0];
        $variant['taxCategory'] = $variant['shippingCategory'] = 'unknown';
        $read = fn() => [variants($uid)['Small']->taxCategoryId, variants($uid)['Small']->shippingCategoryId];
        import($file);
        check($read() === [$set['taxCategoryId'], $set['shippingCategoryId']], "$label leave an existing variant with its own");
        forget($uid);
        import($file);
        check($read() === [$unset['taxCategoryId'], $unset['shippingCategoryId']], "$label give a new variant the default ones");
    });

    scenario('a promotional price of zero is kept', function(string $label) {
        $uid = createProduct(['Small' => ['basePromotionalPrice' => 0]])->uid;
        $file = exportProducts();
        changeVariant($uid, 'Small', ['basePromotionalPrice' => 5]);
        import($file);
        check(variants($uid)['Small']->basePromotionalPrice === 0.0, $label);
    });

    scenario('a price from a catalog pricing rule isn’t imported as the variant’s own', function(string $label) use ($commerce) {
        $uid = createProduct(['Small' => ['basePrice' => 100]])->uid;
        $rule = new CatalogPricingRule(['name' => 'Zen', 'apply' => 'toFlat', 'applyAmount' => -60, 'applyPriceType' => 'price', 'storeId' => $commerce->getStores()->getPrimaryStore()->id]);

        if (!$commerce->getCatalogPricingRules()->saveCatalogPricingRule($rule)) {
            throw new RuntimeException('Unable to save the pricing rule: ' . Json::encode($rule->getErrors()));
        }

        // Without any IDs, the prices table is truncated, which MySQL can’t roll back
        $commerce->getCatalogPricing()->generateCatalogPrices([variants($uid)['Small']->id]);
        check(variants($uid)['Small']->price === 60.0, "$label (the rule applies)");
        $file = exportProducts();
        check(importRows($file) === [], "$label when nothing changed");
        changeVariant($uid, 'Small', ['basePrice' => 80]);
        import($file);
        check(variants($uid)['Small']->basePrice === 100.0, $label);
    });

    scenario('stock levels are left to each install', function(string $label) use ($commerce) {
        $uid = createProduct(['Small' => ['inventoryTracked' => true]])->uid;
        $commerce->getInventory()->updatePurchasableInventoryLevel(variants($uid)['Small'], 5);
        $file = exportProducts();
        $commerce->getInventory()->updatePurchasableInventoryLevel(variants($uid)['Small'], 3);
        check(importRows($file) === [], "$label, and aren’t a change");
        changeVariant($uid, 'Small', ['basePrice' => 12]);
        import($file);
        check(variants($uid)['Small']->basePrice === 10.0 && variants($uid)['Small']->getStock() === 3, $label);
    });

    foreach (['permanently deleted' => true, 'deleted' => false] as $state => $hardDelete) {
        scenario("a variant that’s been $state is added back in the same order", function(string $label) use ($mixed, $mixedStatuses, $elements, $hardDelete) {
            $uid = createProduct($mixed)->uid;
            $uids = values($uid, 'uid');
            $file = exportProducts();
            $elements->deleteElement(variants($uid)['Small'], $hardDelete);
            check(array_keys(statuses($uid)) === ['Medium', 'Large'], "$label (before)");
            import($file);
            check(statuses($uid) === $mixedStatuses && values($uid, 'uid') === $uids, $label);
            check(values($uid, 'basePrice') === ['Small' => 10.0, 'Medium' => 10.0, 'Large' => 10.0], "$label, with its price");
            check(importRows($file) === [], "$label, and importing again has nothing to do");
        });
    }

    scenario('a variant removed on the other install is removed', function(string $label) use ($mixed, $elements) {
        $uid = createProduct($mixed)->uid;
        $elements->deleteElement(variants($uid)['Small']);
        $file = exportProducts();
        $before = values($uid, 'id');
        createVariant(product($uid), 'Extra');
        check(count(variants($uid)) === 3, "$label (before)");
        import($file);
        check(statuses($uid) === ['Medium' => false, 'Large' => true] && values($uid, 'id') === $before, $label);
        check(importRows($file) === [], "$label, and importing again has nothing to do");
    });

    scenario('variants are matched by UID rather than position', function(string $label) use ($mixed) {
        $uid = createProduct($mixed)->uid;
        $ids = values($uid, 'id');
        $file = exportProducts();
        changeVariant($uid, 'Small', ['sortOrder' => 9]);
        changeVariant($uid, 'Large', ['basePrice' => 99]);
        check(array_keys(variants($uid)) === ['Medium', 'Large', 'Small'], "$label (before)");
        import($file);
        check(values($uid, 'id') === $ids && values($uid, 'sku') === ['Small' => 'SMALL', 'Medium' => 'MEDIUM', 'Large' => 'LARGE'], $label);
        check(values($uid, 'basePrice')['Large'] === 10.0, "$label, with the right prices");
        check(importRows($file) === [], "$label, and importing again has nothing to do");
    });

    scenario('a different default variant is imported', function(string $label) {
        $uid = createProduct(['Small' => [], 'Large' => ['isDefault' => true, 'basePrice' => 20]])->uid;
        check(product($uid)->getDefaultVariant()->title === 'Large', "$label (before)");
        $file = exportProducts();
        changeVariant($uid, 'Small', ['isDefault' => true]);
        check(product($uid)->getDefaultVariant()->title === 'Small', "$label (the test changed it)");
        import($file);
        check(product($uid)->getDefaultVariant()->title === 'Large' && product($uid)->defaultPrice == 20, $label);
        check(importRows($file) === [], "$label, and importing again has nothing to do");
        forget($uid);
        import($file);
        check(product($uid)->getDefaultVariant()->title === 'Large' && product($uid)->defaultSku === 'LARGE', "$label on a new product");
    });

    scenario('importing another change keeps the variants', function(string $label) use ($mixed, $mixedStatuses, $elements) {
        $product = createProduct($mixed);
        $ids = values($product->uid, 'id');
        $file = exportProducts();
        $product->title = 'Changed';
        save($product);
        import($file);
        check(product($product->uid)->title === 'Product' && statuses($product->uid) === $mixedStatuses && values($product->uid, 'id') === $ids, $label);
    });

    scenario('variants’ custom fields are imported', function(string $label) use ($entry, $elements) {
        $existing = $entry('Existing');
        $missing = $entry('Missing');
        $product = createProduct([]);
        createVariant($product, 'Small', [], [
            'zenText' => 'Text',
            'zenRelated' => [$existing->id, $missing->id],
            'zenBlocks' => [
                'new1' => ['type' => 'zenBlock', 'title' => 'Shown', 'enabled' => true, 'fields' => ['zenText' => 'Nested']],
                'new2' => ['type' => 'zenBlock', 'title' => 'Hidden', 'enabled' => false],
            ],
        ]);
        $uid = $product->uid;
        $read = fn() => [
            variants($uid)['Small']->getFieldValue('zenText'),
            array_map(fn($entry) => $entry->title, variants($uid)['Small']->getFieldValue('zenRelated')->status(null)->all()),
            array_map(fn($block) => [$block->title, $block->enabled, $block->getFieldValue('zenText')], variants($uid)['Small']->getFieldValue('zenBlocks')->status(null)->all()),
        ];
        $before = $read();
        check($before === ['Text', ['Existing', 'Missing'], [['Shown', true, 'Nested'], ['Hidden', false, null]]], "$label (before)");
        $file = exportProducts();
        check(importRows($file) === [], "$label, and importing onto itself has nothing to do");

        $variant = variants($uid)['Small'];
        $blockIds = $variant->getFieldValue('zenBlocks')->status(null)->ids();
        $variant->setFieldValues(['zenText' => 'Changed', 'zenRelated' => []]);
        save($variant);
        import($file);
        check($read() === $before && variants($uid)['Small']->getFieldValue('zenBlocks')->status(null)->ids() === $blockIds, "$label on an existing variant");
        check(importRows($file) === [], "$label on an existing variant, and importing again has nothing to do");

        forget($uid);
        $elements->deleteElement($missing, true);
        import($file);
        check($read() === $before, "$label on a new variant, along with a new related entry");
        check(importRows($file) === [], "$label on a new variant, and importing again has nothing to do");
    });

    scenario('variants are imported for each site', function(string $label) use ($siteId, $mixed, $elements) {
        $site = new Site(['groupId' => Craft::$app->getSites()->getPrimarySite()->groupId, 'name' => 'Second', 'handle' => 'zenSecond', 'language' => 'en-US', 'hasUrls' => false]);
        Craft::$app->getSites()->saveSite($site);
        Craft::$app->getIsMultiSite(true);
        Craft::$app->getIsMultiSite(true, true);
        productType('zenSites', [$siteId, $site->id]);
        $uid = createProduct($mixed, type: 'zenSites')->uid;

        $second = variants($uid, $site->id)['Large'];
        $second->title = 'Grand';
        $second->setEnabledForSite(false);
        save($second);
        $read = fn() => array_map(fn($id) => array_map(fn($variant) => [$variant->title, $variant->enabled, $variant->getEnabledForSite(), $variant->sku], array_values(variants($uid, $id))), [$siteId, $site->id]);
        $before = $read();
        $large = ['Large', true, true, 'LARGE'];
        check($before[0][2] === $large && $before[1][2] === ['Grand', true, false, 'LARGE'], "$label (before)");
        $file = exportProducts('zenSites');
        check(importRows($file) === [], "$label, and importing onto itself has nothing to do");

        $elements->deleteElement(variants($uid)['Large'], true);
        import($file);
        check($read() === $before && (int)Variant::find()->status(null)->count() === 3, "$label when the product exists");

        forget($uid);
        import($file);
        check($read() === $before && (int)Variant::find()->status(null)->count() === 3, "$label when the product is new");
        check(importRows($file) === [], "$label, and importing again has nothing to do");
    });

    scenario('a product with versioning is imported', function(string $label) use ($siteId, $mixed, $mixedStatuses) {
        productType('zenVersions', [$siteId], config: ['enableVersioning' => true]);
        $uid = createProduct($mixed, type: 'zenVersions')->uid;
        $file = exportProducts('zenVersions');
        changeVariant($uid, 'Medium', ['enabled' => true]);
        import($file);
        check(statuses($uid) === $mixedStatuses, $label);
    });

    scenario('a deleted product is deleted, then restored with its variants', function(string $label) use ($mixed, $mixedStatuses, $elements) {
        $uid = createProduct($mixed)->uid;
        $elements->deleteElement(product($uid));
        $deleted = exportProducts();
        check(count($deleted[ZenProduct::class]['deleted'] ?? []) === 1, "$label (the deletion is exported)");
        $elements->restoreElement(Product::find()->uid($uid)->trashed()->status(null)->one());
        import($deleted);
        check(product($uid) === null, "$label (deleted)");

        import([ZenProduct::class => ['restored' => $deleted[ZenProduct::class]['deleted']]]);
        check(product($uid) && statuses($uid) === $mixedStatuses, $label);
    });

    scenario('entries related to products and variants are imported', function(string $label) use ($mixed, $mixedStatuses, $entry, $elements) {
        $product = createProduct($mixed);
        $uid = $product->uid;
        $variant = variants($uid)['Medium'];
        $owner = $entry('Owner', ['zenProducts' => [$product->id], 'zenVariants' => [$variant->id]]);
        $read = fn() => array_map(fn($field) => Entry::find()->uid($owner->uid)->one()->getFieldValue($field)->status(null)->one()?->uid, ['zenProducts', 'zenVariants']);
        $file = export(ZenEntry::class, ['section' => 'zenEntries']);
        $elements->deleteElement($owner, true);
        import($file);
        check($read() === [$uid, $variant->uid], "$label when they exist");

        $elements->deleteElement(Entry::find()->uid($owner->uid)->one(), true);
        forget($uid);
        import($file);
        check($read()[0] === $uid && statuses($uid) === $mixedStatuses, "$label when the product is new");
        check($read()[1] === $variant->uid && (int)Variant::find()->status(null)->count() === 3, "$label when the variant is new");
    });

    scenario('a related variant without its product is left out', function(string $label) use ($mixed, $entry, $elements) {
        $uid = createProduct($mixed)->uid;
        $owner = $entry('Owner', ['zenVariants' => [variants($uid)['Small']->id]]);
        $file = export(ZenEntry::class, ['section' => 'zenEntries']);
        $elements->deleteElement($owner, true);
        forget($uid);
        import($file);
        check(Entry::find()->uid($owner->uid)->exists() && !Variant::find()->status(null)->exists(), $label);
    });

    scenario('the review of a variant’s custom fields', function(string $label) use ($entry, $elements) {
        $missing = $entry('Missing');
        $product = createProduct([]);
        createVariant($product, 'Small', [], ['zenText' => 'Text', 'zenRelated' => [$missing->id]]);
        $key = $product->uid . ':' . $product->getSite()->uid;
        $file = exportProducts();
        $preview = function() use ($key, $file) {
            resetCaches();

            return (string)Zen::$plugin->getImport()->getImportPreview($key, $file)['new'];
        };
        $product = product($product->uid);
        $product->title = 'Changed';
        $product->setFieldValue('zenText', 'Changed');
        save($product);
        $html = $preview();
        check(substr_count($html, 'id="fields.zenText-status"') === 1 && !str_contains($html, 'id="title-status"'), "$label doesn’t mark them when only the product’s changed");

        $variant = variants($product->uid)['Small'];
        $variant->setFieldValue('zenText', 'Changed');
        save($variant);
        check(str_contains($preview(), 'variants.0.fields.zenText-status'), "$label marks them when they’ve changed");

        forget($product->uid);
        $elements->deleteElement($missing, true);
        check(str_contains($preview(), 'Missing'), "$label shows new related entries");
    });

    scenario('the review shows the variants', function(string $label) use ($mixed) {
        $uid = createProduct($mixed)->uid;
        $key = $uid . ':' . product($uid)->getSite()->uid;
        $file = exportProducts();
        changeVariant($uid, 'Medium', ['sku' => 'CHANGED']);
        resetCaches();
        $preview = Zen::$plugin->getImport()->getImportPreview($key, $file);
        check(str_contains((string)$preview['new'], 'MEDIUM') && str_contains((string)$preview['old'], 'CHANGED'), "$label of an existing product");
        check(str_contains((string)$preview['new'], 'variants.1.sku-status') && !str_contains((string)$preview['new'], 'variants.0.sku-status'), "$label as changed");
        check(!str_contains((string)$preview['new'], 'Craft.Commerce') && substr_count((string)$preview['new'], 'data-attribute="variants"') === 1, "$label once");

        forget($uid);
        resetCaches();
        $preview = Zen::$plugin->getImport()->getImportPreview($key, $file);
        check(str_contains((string)$preview['new'], 'MEDIUM') && str_contains((string)$preview['new'], 'variants-status'), "$label of a new product");
        resetCaches();
        check(Zen::$plugin->getImport()->getImportConfiguration($file)['summary']['add'] === 1, "$label (the list shows the product)");
    });

    echo "-- SKUs used by other products\n";

    $taken = 'The SKU “%s” is already used by “%s”.';

    scenario('a new product with a SKU another product has', function(string $label) use ($taken) {
        $uid = createProduct(['Small' => [], 'Large' => []])->uid;
        $file = exportProducts();
        forget($uid);
        $other = createProduct(['Taken' => ['sku' => 'large', 'enabled' => false]], 'Other', attributes: ['enabled' => false])->uid;
        check(stopped(fn() => import($file)) === sprintf($taken, 'large', 'Other'), "$label stops the import, whatever the case or status");
        check(product($uid) === null && (int)Variant::find()->status(null)->count() === 1, "$label isn’t created");
        check(stopped(fn() => runImport($file)) !== null, "$label stops the whole import");
        changeVariant($other, 'Taken', ['sku' => 'OTHER']);
        import($file);
        check(values($uid, 'sku') === ['Small' => 'SMALL', 'Large' => 'LARGE'], "$label is created once the SKU is free");
    });

    scenario('an existing variant changed to a SKU another product has', function(string $label) use ($taken) {
        $uid = createProduct(['Small' => ['sku' => 'TAKEN'], 'Large' => []])->uid;
        $file = exportProducts();
        changeVariant($uid, 'Small', ['sku' => 'MINE']);
        createProduct(['Taken' => []], 'Other');
        check(stopped(fn() => import($file)) === sprintf($taken, 'TAKEN', 'Other'), "$label stops the import");
        check(values($uid, 'sku') === ['Small' => 'MINE', 'Large' => 'LARGE'], "$label is left as it was");
    });

    scenario('every SKU that’s taken', function(string $label) use ($taken) {
        $uid = createProduct(['Small' => [], 'Large' => []])->uid;
        $file = exportProducts();
        forget($uid);
        createProduct(['One' => ['sku' => 'SMALL']], 'First');
        createProduct(['Two' => ['sku' => 'LARGE']], 'Second');
        $message = (string)stopped(fn() => import($file));
        check(str_contains($message, sprintf($taken, 'SMALL', 'First')) && str_contains($message, sprintf($taken, 'LARGE', 'Second')), "$label is in the error");
    });

    scenario('a SKU that a deleted product had', function(string $label) use ($elements) {
        $uid = createProduct(['Small' => []])->uid;
        $file = exportProducts();
        forget($uid);
        $elements->deleteElement(createProduct(['Small' => []], 'Other'));
        import($file);
        check(values($uid, 'sku') === ['Small' => 'SMALL'], "$label can be used");
    });

    scenario('a SKU that’s only in a draft of another product', function(string $label) {
        $uid = createProduct(['Small' => []])->uid;
        $file = exportProducts();
        forget($uid);
        $draft = Craft::$app->getDrafts()->createDraft(createProduct(['Other' => []], 'Other'), Craft::$app->getUser()->getId());
        createVariant($draft, 'Small');
        import($file);
        check(values($uid, 'sku') === ['Small' => 'SMALL'], "$label can be used");
    });

    scenario('variants without a SKU', function(string $label) {
        $uid = createProduct(['Small' => ['sku' => '', 'enabled' => false]])->uid;
        $file = exportProducts();
        forget($uid);
        createProduct(['Other' => ['sku' => '', 'enabled' => false]], 'Other');
        import($file);
        check(variants($uid)['Small']->getSkuAsText() === '', "$label don’t stop the import");
    });

    scenario('SKUs that moved between the variants of one product', function(string $label) {
        $uid = createProduct(['Small' => ['sku' => 'A'], 'Large' => ['sku' => 'B']])->uid;
        $file = exportProducts();
        changeVariant($uid, 'Small', ['sku' => 'C']);
        changeVariant($uid, 'Large', ['sku' => 'A']);
        changeVariant($uid, 'Small', ['sku' => 'B']);
        import($file);
        check(values($uid, 'sku') === ['Small' => 'A', 'Large' => 'B'], "$label are imported");
    });

    scenario('a SKU that was already used twice', function(string $label) {
        $product = createProduct(['Small' => []]);
        $file = exportProducts();
        $product->title = 'Changed';
        save($product);
        createProduct(['Small' => []], 'Other');
        import($file);
        check(product($product->uid)->title === 'Product', "$label doesn’t stop other changes to the product");
    });

    scenario('SKUs that were swapped between products', function(string $label) use ($taken) {
        $first = createProduct(['Small' => ['sku' => 'A']], 'First')->uid;
        $second = createProduct(['Large' => ['sku' => 'B']], 'Second')->uid;
        $file = exportProducts();
        changeVariant($first, 'Small', ['sku' => 'C']);
        changeVariant($second, 'Large', ['sku' => 'A']);
        changeVariant($first, 'Small', ['sku' => 'B']);
        $read = fn() => [values($first, 'sku')['Small'], values($second, 'sku')['Large']];

        foreach ([0 => 'the first', 1 => 'the second'] as $index => $name) {
            check(str_contains((string)stopped(fn() => runImport($file, ['product' => [$index]])), 'is already used by'), "$label stop the import when $name is left out of it");
            check($read() === ['B', 'A'], "$label are left as they were when $name is left out");
        }

        runImport($file);
        check($read() === ['A', 'B'], "$label are imported together");
    });

    scenario('a SKU from a product that’s deleted in the same import', function(string $label) use ($elements) {
        $uid = createProduct(['Small' => []])->uid;
        $file = exportProducts();
        forget($uid);
        $other = createProduct(['Small' => []], 'Other');
        $elements->deleteElement($other);
        $file[ZenProduct::class]['deleted'] = array_values(array_filter(exportProducts()[ZenProduct::class]['deleted'], fn($item) => $item['uid'] === $other->uid));
        $elements->restoreElement(Product::find()->uid($other->uid)->trashed()->status(null)->one());
        check(values($other->uid, 'sku') === ['Small' => 'SMALL'], "$label (before)");
        runImport($file);
        check(values($uid, 'sku') === ['Small' => 'SMALL'] && product($other->uid) === null, "$label can be used");
    });

    scenario('a SKU from a product that can’t be imported itself', function(string $label) use ($taken) {
        $first = createProduct(['Small' => ['sku' => 'A']], 'First')->uid;
        $second = createProduct(['Large' => ['sku' => 'B']], 'Second')->uid;
        $file = exportProducts();
        changeVariant($first, 'Small', ['sku' => 'C']);
        changeVariant($second, 'Large', ['sku' => 'A']);
        createProduct(['Other' => ['sku' => 'B']], 'Other');
        check(stopped(fn() => runImport($file)) !== null, "$label stops the import");
        check([values($first, 'sku')['Small'], values($second, 'sku')['Large']] === ['C', 'A'], "$label isn’t used twice");
    });

    scenario('a related product or variant with a SKU another product has', function(string $label) use ($entry, $elements, $taken) {
        $product = createProduct(['Small' => [], 'Large' => []]);
        $owner = $entry('Owner', ['zenProducts' => [$product->id]]);
        $file = export(ZenEntry::class, ['section' => 'zenEntries']);
        $elements->deleteElement($owner, true);
        forget($product->uid);
        $other = createProduct(['Small' => []], 'Other');
        check(stopped(fn() => import($file)) === sprintf($taken, 'SMALL', 'Other'), "$label stops the import for a product");

        $elements->deleteElement($other, true);
        $product = createProduct(['Small' => [], 'Large' => []]);
        $owner = $entry('Owner', ['zenVariants' => [variants($product->uid)['Small']->id]]);
        $file = export(ZenEntry::class, ['section' => 'zenEntries']);
        $elements->deleteElement($owner, true);
        $elements->deleteElement(variants($product->uid)['Small'], true);
        createProduct(['Small' => []], 'Other');
        check(stopped(fn() => import($file)) === sprintf($taken, 'SMALL', 'Other'), "$label stops the import for a variant");
        check(array_keys(variants($product->uid)) === ['Large'] && !Entry::find()->uid($owner->uid)->status(null)->exists(), "$label isn’t imported");
    });

    scenario('the review shows the Matrix blocks of a variant', function(string $label) {
        $product = createProduct([]);
        createVariant($product, 'Small', [], ['zenText' => 'Text', 'zenBlocks' => [
            'new1' => ['type' => 'zenBlock', 'title' => 'Shown', 'enabled' => true, 'fields' => ['zenText' => 'Shown text']],
            'new2' => ['type' => 'zenBlock', 'title' => 'Hidden', 'enabled' => false, 'fields' => ['zenText' => 'Hidden text']],
        ]]);
        $uid = $product->uid;
        $file = exportProducts();
        $blocks = fn($html) => $html->filter('.matrixblock [data-attribute="title"] input')->each(fn($node) => $node->attr('value'));

        $product = product($uid);
        $product->title = 'Changed';
        save($product);
        $variant = variants($uid)['Small'];
        $variant->setFieldValue('zenText', 'Changed');
        save($variant);
        $review = review($uid, $file);
        check($blocks($review['old']) === ['Shown', 'Hidden'] && $blocks($review['new']) === ['Shown', 'Hidden'], "$label of an existing product");
        check($review['new']->filter('.status-badge')->each(fn($node) => $node->attr('id')) === ['variants.0.fields.zenText-status'], "$label without marking them as changed");

        forget($uid);
        check($blocks(review($uid, $file)['new']) === ['Shown', 'Hidden'], "$label of a new product");
    });

    echo "-- Older export files\n";

    scenario('an older file creates a new product with the variants it has', function(string $label) use ($set) {
        $uid = createProduct(['Small' => ['basePrice' => 25.5, 'inventoryTracked' => true, 'width' => 2], 'Medium' => ['enabled' => false], 'Large' => ['isDefault' => true]])->uid;
        $file = importFile(olderProducts(exportProducts()), true);
        forget($uid);
        import($file);
        check(statuses($uid) === ['Small' => true, 'Large' => true], $label);
        check(variants($uid)['Small']->basePrice === 25.5 && variants($uid)['Small']->inventoryTracked && !variants($uid)['Large']->inventoryTracked, "$label, with their prices and inventory tracking");
        check(product($uid)->getDefaultVariant()->title === 'Large', "$label, and their default");
        check(importRows($file) === [], "$label, and importing again has nothing to do");
    });

    scenario('an older file without its default variant', function(string $label) {
        $uid = createProduct(['Small' => ['enabled' => false, 'isDefault' => true], 'Large' => []])->uid;
        $file = importFile(olderProducts(exportProducts()), true);
        check(importRows($file) === [], "$label has nothing to do on the same product");
        forget($uid);
        import($file);
        check(statuses($uid) === ['Large' => true] && product($uid)->getDefaultVariant()->title === 'Large', "$label uses the first one");
        check(importRows($file) === [], "$label, and importing again has nothing to do");
    });

    scenario('an older file onto the same product has nothing to do', function(string $label) use ($mixed, $mixedStatuses, $set) {
        $uid = createProduct(['Small' => $set] + $mixed)->uid;
        check(importRows(importFile(olderProducts(exportProducts()), true)) === [] && statuses($uid) === $mixedStatuses, $label);
    });

    scenario('an older file changes what it knows about, and leaves the rest', function(string $label) use ($mixed, $set, $read) {
        $uid = createProduct(['Small' => $set] + $mixed)->uid;
        $file = importFile(olderProducts(exportProducts()), true);
        changeVariant($uid, 'Small', ['basePrice' => 1, 'basePromotionalPrice' => 0.5]);
        changeVariant($uid, 'Large', ['enabled' => false]);
        createVariant(product($uid), 'Extra');
        import($file);
        check(array_diff_assoc(array_map('strval', $read($uid)), array_map('strval', ['basePromotionalPrice' => 0.5] + $set)) === [], $label);
        check(statuses($uid) === ['Small' => true, 'Medium' => false, 'Large' => true, 'Extra' => true], "$label, including variants it doesn’t have");
        check(importRows($file) === [], "$label, and importing again has nothing to do");
    });
} catch (Throwable $e) {
    $failed = true;
    echo $e::class . ': ' . $e->getMessage() . ' ' . $e->getFile() . ':' . $e->getLine() . "\n";
} finally {
    $transaction->rollBack();
}

echo $failures || $failed ? "\n$failures failed\n" : "Zen product fixture passed.\n";
exit($failures || $failed ? 1 : 0);
