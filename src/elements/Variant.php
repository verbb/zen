<?php
namespace verbb\zen\elements;

use verbb\zen\base\Element as ZenElement;
use verbb\zen\models\ElementImportAction;

use Craft;
use craft\base\ElementInterface;
use craft\elements\db\ElementQueryInterface;
use craft\helpers\ArrayHelper;
use craft\helpers\Cp;

use craft\commerce\Plugin as Commerce;
use craft\commerce\elements\Product as ProductElement;
use craft\commerce\elements\Variant as VariantElement;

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

        return parent::beforeImport($importAction);
    }


    // Private Methods
    // =========================================================================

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
