<?php
namespace verbb\zen\elements;

use verbb\zen\Zen;
use verbb\zen\base\Element as ZenElement;
use verbb\zen\models\ElementImportAction;

use Craft;
use craft\base\ElementInterface;
use craft\db\Query;
use craft\db\Table;
use craft\elements\db\ElementQueryInterface;
use craft\helpers\ArrayHelper;
use craft\helpers\Cp;

use yii\base\UserException;

use craft\commerce\Plugin as Commerce;
use craft\commerce\db\Table as CommerceTable;
use craft\commerce\elements\Product as ProductElement;
use craft\commerce\elements\Variant as VariantElement;
use craft\commerce\helpers\Purchasable as PurchasableHelper;

class Variant extends ZenElement
{
    // Static Methods
    // =========================================================================

    public static function elementType(): string
    {
        return VariantElement::class;
    }

    public static function exportKeyForElement(ElementInterface $element): array
    {
        return ['productUid' => $element->getOwner()?->uid];
    }

    public static function getExportOptions(ElementQueryInterface $query): array|bool
    {
        return false;
    }

    public static function defineSerializedElement(ElementInterface $element, array $data): array
    {
        $commerce = Commerce::getInstance();

        // Serialize any additional attributes. Be sure to switch out IDs for UIDs.
        $data['sku'] = $element->sku;
        $data['isDefault'] = $element->isDefault;

        // Not `price` and `promotionalPrice`, which come from the catalog pricing rules and sales of this install
        $data['basePrice'] = $element->basePrice;
        $data['basePromotionalPrice'] = $element->basePromotionalPrice;

        $data['width'] = $element->width;
        $data['height'] = $element->height;
        $data['length'] = $element->length;
        $data['weight'] = $element->weight;
        $data['minQty'] = $element->minQty;
        $data['maxQty'] = $element->maxQty;

        // Stock levels are left out, as they change with the orders and inventory locations of each install
        foreach (self::_getBooleanAttributes() as $attribute) {
            $data[$attribute] = $element->$attribute;
        }

        $data['taxCategory'] = $commerce->getTaxCategories()->getTaxCategoryById($element->taxCategoryId)?->handle;
        $data['shippingCategory'] = $commerce->getShippingCategories()->getShippingCategoryById($element->shippingCategoryId, $element->storeId)?->handle;
        $data['productUid'] = $element->getOwner()?->uid;

        return $data;
    }

    public static function defineNormalizedElement(array $data): array
    {
        // Only used for a variant imported on its own. Otherwise, the product it's attached to is already known
        ArrayHelper::remove($data, 'productUid');

        // Empty values aren't exported, but they don't all match the defaults for a new variant
        $data['basePrice'] ??= 0;

        foreach (self::_getBooleanAttributes() as $attribute) {
            $data[$attribute] ??= false;
        }

        // From export files before variants were supported on Commerce 5.4 and later, see `Product::preProcessImportItems()`
        foreach (['price', 'sortOrder', 'stock', 'hasUnlimitedStock', 'deletedWithProduct'] as $attribute) {
            ArrayHelper::remove($data, $attribute);
        }

        $taxCategoryHandle = ArrayHelper::remove($data, 'taxCategory');
        $shippingCategoryHandle = ArrayHelper::remove($data, 'shippingCategory');

        $commerce = Commerce::getInstance();
        $storeId = $data['siteId'] ? $commerce->getStores()->getStoreBySiteId($data['siteId'])?->id : null;

        $data['taxCategoryId'] = $taxCategoryHandle ? $commerce->getTaxCategories()->getTaxCategoryByHandle($taxCategoryHandle)?->id : null;
        $data['shippingCategoryId'] = $shippingCategoryHandle && $storeId ? $commerce->getShippingCategories()->getShippingCategoryByHandle($shippingCategoryHandle, $storeId)?->id : null;

        // Categories aren't in project config, so they might not exist on this install. Keep the ones an existing variant has,
        // and new variants get the default ones.
        if (isset($data['id']) && (!$data['taxCategoryId'] || !$data['shippingCategoryId'])) {
            $variant = VariantElement::find()->id($data['id'])->siteId($data['siteId'])->status(null)->trashed(null)->one();

            $data['taxCategoryId'] ??= $variant?->taxCategoryId;
            $data['shippingCategoryId'] ??= $variant?->shippingCategoryId;
        }

        return $data;
    }

    public static function getPreviewFields(VariantElement $variant): array
    {
        $text = fn(string $attribute, string $label, mixed $value) => Cp::textFieldHtml([
            'label' => $label,
            'attribute' => $attribute,
            'value' => $value,
            'disabled' => true,
        ]);

        $lightswitch = fn(string $attribute, string $label) => Cp::lightswitchFieldHtml([
            'label' => $label,
            'attribute' => $attribute,
            'on' => $variant->$attribute,
            'disabled' => true,
        ]);

        $fields = [
            $text('title', Craft::t('app', 'Title'), $variant->title),
            $text('sku', Craft::t('commerce', 'SKU'), $variant->sku),
            $lightswitch('enabled', Craft::t('app', 'Enabled')),
            $lightswitch('isDefault', Craft::t('commerce', 'Default')),
            $text('basePrice', Craft::t('commerce', 'Base Price'), $variant->basePrice),
            $text('basePromotionalPrice', Craft::t('commerce', 'Base Promotional Price'), $variant->basePromotionalPrice),
        ];

        if ($variant->getOwner()?->getType()->hasDimensions) {
            $fields[] = $text('width', Craft::t('commerce', 'Width'), $variant->width);
            $fields[] = $text('height', Craft::t('commerce', 'Height'), $variant->height);
            $fields[] = $text('length', Craft::t('commerce', 'Length'), $variant->length);
            $fields[] = $text('weight', Craft::t('commerce', 'Weight'), $variant->weight);
        }

        $fields[] = $text('minQty', Craft::t('commerce', 'Min Qty'), $variant->minQty);
        $fields[] = $text('maxQty', Craft::t('commerce', 'Max Qty'), $variant->maxQty);

        $labels = [
            'inventoryTracked' => Craft::t('commerce', 'Inventory Tracked'),
            'allowOutOfStockPurchases' => Craft::t('commerce', 'Allow out of stock purchases'),
            'freeShipping' => Craft::t('commerce', 'Free Shipping'),
            'promotable' => Craft::t('commerce', 'Promotable'),
            'availableForPurchase' => Craft::t('commerce', 'Available for purchase'),
        ];

        foreach (self::_getBooleanAttributes() as $attribute) {
            $fields[] = $lightswitch($attribute, $labels[$attribute]);
        }

        $commerce = Commerce::getInstance();
        $taxCategory = $variant->taxCategoryId ? $commerce->getTaxCategories()->getTaxCategoryById($variant->taxCategoryId) : null;
        $shippingCategory = $variant->shippingCategoryId ? $commerce->getShippingCategories()->getShippingCategoryById($variant->shippingCategoryId, $variant->storeId) : null;

        $fields[] = $text('taxCategory', Craft::t('commerce', 'Tax Category'), $taxCategory?->name);
        $fields[] = $text('shippingCategory', Craft::t('commerce', 'Shipping Category'), $shippingCategory?->name);

        foreach ($variant->getFieldLayout()?->getCustomFieldElements() ?? [] as $layoutElement) {
            $fields[] = (string)$layoutElement->formHtml($variant, true);
        }

        return $fields;
    }

    public static function beforeImport(ElementImportAction $importAction): bool
    {
        // Variants related to from other elements are imported without their product, but can't be saved without one
        if (!$importAction->element->getOwner()) {
            $productUid = $importAction->data['productUid'] ?? null;
            $product = $productUid ? ProductElement::find()->uid($productUid)->siteId($importAction->element->siteId)->status(null)->one() : null;

            if (!$product) {
                return false;
            }

            $importAction->element->setPrimaryOwner($product);
            $importAction->element->setOwner($product);
        }

        self::requireUniqueSkus($product ?? $importAction->element->getOwner(), [$importAction->element]);

        return parent::beforeImport($importAction);
    }

    /**
     * Commerce only checks for this when a product is saved from the control panel, so an import would use the same SKU twice.
     */
    public static function requireUniqueSkus(ProductElement $product, ?array $variants = null): void
    {
        $errors = [];

        foreach (self::_getSkuConflicts($product, $variants ?? $product->getVariants(true)->all()) as $conflict) {
            $purchasable = Craft::$app->getElements()->getElementById($conflict['id'], null, '*');
            $element = $purchasable instanceof VariantElement ? ($purchasable->getOwner() ?? $purchasable) : $purchasable;

            $errors[] = Craft::t('zen', 'The SKU “{sku}” is already used by “{title}”.', [
                'sku' => $conflict['sku'],
                'title' => $element?->getUiLabel() ?? $conflict['id'],
            ]);
        }

        if ($errors) {
            // Use the same code as element errors, so that the import only shows the message
            throw new UserException(implode(' ', $errors), 1);
        }
    }


    // Private Methods
    // =========================================================================

    private static function _getSkus(array $variants): array
    {
        $skus = array_map(fn(VariantElement $variant) => mb_strtolower($variant->getSku()), $variants);

        return array_values(array_unique(array_filter($skus, fn(string $sku) => $sku !== '' && !PurchasableHelper::isTempSku($sku))));
    }

    private static function _getSkuConflicts(ProductElement $product, array $variants, array $checkedUids = []): array
    {
        if (!$skus = self::_getSkus($variants)) {
            return [];
        }

        $purchasables = (new Query())
            ->select(['purchasables.id', 'purchasables.sku', 'productId' => 'products.id', 'productUid' => 'products.uid'])
            ->from(['purchasables' => CommerceTable::PURCHASABLES])
            ->innerJoin(['elements' => Table::ELEMENTS], '[[elements.id]] = [[purchasables.id]]')
            ->leftJoin(['variants' => CommerceTable::VARIANTS], '[[variants.id]] = [[purchasables.id]]')
            ->leftJoin(['products' => Table::ELEMENTS], '[[products.id]] = [[variants.primaryOwnerId]]')
            ->where([
                // MySQL already ignores the case, and can't use its index with `lower()`
                Craft::$app->getDb()->getIsPgsql() ? 'lower([[purchasables.sku]])' : 'purchasables.sku' => $skus,
                'elements.dateDeleted' => null,
                'elements.draftId' => null,
                'elements.revisionId' => null,
                'products.dateDeleted' => null,
                'products.draftId' => null,
                'products.revisionId' => null,
            ])
            ->all();

        // Leave a SKU the product already has on this install, as importing it doesn't change anything
        $currentSkus = array_map(
            fn(array $purchasable) => mb_strtolower($purchasable['sku']),
            array_filter($purchasables, fn(array $purchasable) => $purchasable['productUid'] === $product->uid),
        );

        $checkedUids[] = $product->uid;

        return array_filter($purchasables, function(array $purchasable) use ($currentSkus, $checkedUids) {
            return !in_array(mb_strtolower($purchasable['sku']), $currentSkus, true) && !self::_isSkuReleased($purchasable, $checkedUids);
        });
    }

    /**
     * Whether the product using a SKU is about to stop using it, such as when it's moved to another product in the same import.
     */
    private static function _isSkuReleased(array $purchasable, array $checkedUids): bool
    {
        if (!$purchasable['productId']) {
            return false;
        }

        foreach (Zen::$plugin->getImport()->getPendingActions(Product::class) as $importAction) {
            $product = $importAction->element;

            if ($product->id !== (int)$purchasable['productId']) {
                continue;
            }

            if ($importAction->action === ElementImportAction::ACTION_DELETE) {
                return true;
            }

            $variants = $product->getVariants(true)->all();

            if (in_array(mb_strtolower($purchasable['sku']), self::_getSkus($variants), true)) {
                continue;
            }

            // It'll keep the SKU if it can't be imported itself
            if (in_array($product->uid, $checkedUids, true) || !self::_getSkuConflicts($product, $variants, $checkedUids)) {
                return true;
            }
        }

        return false;
    }

    private static function _getBooleanAttributes(): array
    {
        // Not every version of Commerce 5 has all of these
        return array_filter([
            'inventoryTracked',
            'allowOutOfStockPurchases',
            'freeShipping',
            'promotable',
            'availableForPurchase',
        ], fn(string $attribute) => property_exists(VariantElement::class, $attribute));
    }
}
