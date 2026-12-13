<?php
namespace verbb\zen\elements;

use verbb\zen\Zen;
use verbb\zen\base\Element as ZenElement;
use verbb\zen\helpers\ArrayHelper;
use verbb\zen\helpers\Db;
use verbb\zen\models\ElementImportAction;
use verbb\zen\models\ImportFieldTab;

use Craft;
use craft\base\ElementInterface;
use craft\base\FieldLayoutElement;
use craft\db\Table;
use craft\elements\db\ElementQueryInterface;
use craft\events\CreateFieldLayoutFormEvent;
use craft\helpers\Cp;
use craft\helpers\Html;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;

use yii\base\Event;

use craft\commerce\Plugin as Commerce;
use craft\commerce\elements\Product as ProductElement;
use craft\commerce\elements\Variant as VariantElement;
use craft\commerce\fieldlayoutelements\VariantsField;

class Product extends ZenElement
{
    // Static Methods
    // =========================================================================

    public static function elementType(): string
    {
        return ProductElement::class;
    }

    public static function exportKeyForElement(ElementInterface $element): array
    {
        return ['type' => $element->type->handle];
    }

    public static function getExportOptions(ElementQueryInterface $query): array|bool
    {
        $options = [];

        foreach (Commerce::getInstance()->getProductTypes()->getAllProductTypes() as $type) {
            $options[] = [
                'label' => $type->name,
                'criteria' => ['type' => $type->handle],
                'count' => $query->type($type)->count(),
            ];
        }

        return $options;
    }

    public static function preProcessImportItems(array $newItems): array
    {
        if (!Zen::$plugin->getFields()->getIsOlderExport()) {
            return $newItems;
        }

        return array_map([self::class, '_upgradeOlderItem'], $newItems);
    }

    public static function defineSerializedElement(ElementInterface $element, array $data): array
    {
        // Serialize any additional attributes. Be sure to switch out IDs for UIDs.
        $data['postDate'] = Db::prepareDateForDb($element->postDate);
        $data['expiryDate'] = Db::prepareDateForDb($element->expiryDate);
        $data['typeUid'] = Db::uidById('{{%commerce_producttypes}}', $element->typeId);

        // The product's `default*` attributes are left out, as Commerce sets them from its default variant
        $variants = $element->getVariants(true);

        // Commerce uses the first one when the default variant is missing, but only once the product is saved
        $defaultVariant = $variants->firstWhere('isDefault', true) ?? $variants->firstWhere('enabled', true);

        foreach ($variants as $variant) {
            $data['variants'][] = ['isDefault' => $variant === $defaultVariant] + Variant::getSerializedElement($variant);
        }

        return $data;
    }

    public static function getNormalizedElement(array $data, bool $includeFields = false): ElementInterface
    {
        $product = parent::getNormalizedElement($data, $includeFields);

        // Variants can't do much without their product, such as when previewing them. Leave them if the product type doesn't
        // exist on this install, so that it's shown as an error for this product.
        if ($product->typeId && Commerce::getInstance()->getProductTypes()->getProductTypeById($product->typeId)) {
            foreach ($product->getVariants(true) as $variant) {
                $variant->setPrimaryOwner($product);
                $variant->setOwner($product);
            }
        }

        return $product;
    }

    public static function defineNormalizedElement(array $data): array
    {
        $data['typeId'] = Db::idByUid('{{%commerce_producttypes}}', ArrayHelper::remove($data, 'typeUid') ?? '');
        $productType = $data['typeId'] ? Commerce::getInstance()->getProductTypes()->getProductTypeById($data['typeId']) : null;

        // Anything left without a UID is a variant that's been removed, see `ElementDiffer::applyDiff()`
        $variants = array_filter(ArrayHelper::remove($data, 'variants') ?? [], fn(array $variant) => !empty($variant['uid']));
        $variantIds = self::_getVariantIds($data['id'] ?? null, ArrayHelper::getColumn($variants, 'uid'));

        $data['variants'] = [];

        foreach ($variants as $variant) {
            $variant['id'] = $variantIds[$variant['uid']] ?? null;

            // Ensure we set the field layout from the product type, so that custom fields work correctly
            $variant['fieldLayoutId'] = $productType?->variantFieldLayoutId;

            $data['variants'][] = Variant::getNormalizedElement($variant, true);
        }

        return $data;
    }

    public static function beforeImport(ElementImportAction $importAction): bool
    {
        $product = $importAction->element;

        if ($importAction->action !== ElementImportAction::ACTION_DELETE) {
            Variant::requireUniqueSkus($product);

            foreach ($product->getVariants(true) as $variant) {
                if (!Zen::$plugin->getFields()->beforeElementImport($variant)) {
                    return false;
                }
            }

            // Commerce only saves variants when they've been marked as changed. It's called `allVariants` in some versions.
            $product->setDirtyAttributes([$product->getVariantManager()->attribute]);
        }

        return parent::beforeImport($importAction);
    }

    public static function afterImport(ElementImportAction $importAction): void
    {
        if ($importAction->action !== ElementImportAction::ACTION_DELETE) {
            foreach ($importAction->element->getVariants(true) as $variant) {
                Zen::$plugin->getFields()->afterElementImport($variant);
            }
        }

        parent::afterImport($importAction);
    }

    public static function checkExistingImportedElement(ElementImportAction $importAction): void
    {
        parent::checkExistingImportedElement($importAction);

        // A new variant could've been created since it was prepared, when the same product is imported for another site
        $variants = $importAction->element->getVariants(true)->filter(fn(VariantElement $variant) => !$variant->id);
        $variantIds = self::_getVariantIds($importAction->element->id, $variants->pluck('uid')->all());

        foreach ($variants as $variant) {
            $variant->id = $variantIds[$variant->uid] ?? null;
        }
    }

    public static function defineImportTableAttributes(): array
    {
        return [
            'type' => Craft::t('zen', 'Product Type'),
        ];
    }

    public static function defineImportTableValues(?ElementInterface $newElement, ?ElementInterface $currentElement, ?string $state): array
    {
        // Use either the new or current element to get data for, at this generic stage.
        $element = $newElement ?? $currentElement ?? null;

        if (!$element) {
            return [];
        }

        return [
            'type' => $element->type->name,
        ];
    }

    public static function getElementForPreview(ElementInterface $element, string $type): void
    {
        $fieldsService = Zen::$plugin->getFields();

        foreach ($element->getVariants(true) as $variant) {
            foreach ($fieldsService->getCustomFields($variant) as $field) {
                $fieldsService->getFieldForPreview($field, $variant, $type);
            }
        }
    }

    public static function generateCompareHtml(?ElementInterface $element, array $diffSummary, string $type): array
    {
        // Commerce's own list of variants always shows the ones on this install, so leave it out in favour of our own
        $removeVariantsField = function(CreateFieldLayoutFormEvent $event) {
            $event->tabs = array_map(function(FieldLayoutTab $tab) {
                $tab = clone $tab;
                $tab->setElements(array_filter($tab->getElements(), fn(FieldLayoutElement $layoutElement) => !$layoutElement instanceof VariantsField));

                return $tab;
            }, $event->tabs);
        };

        Event::on(FieldLayout::class, FieldLayout::EVENT_CREATE_FORM, $removeVariantsField);

        try {
            return parent::generateCompareHtml($element, $diffSummary, $type);
        } finally {
            Event::off(FieldLayout::class, FieldLayout::EVENT_CREATE_FORM, $removeVariantsField);
        }
    }

    public static function defineImportFieldTabs(ElementInterface $element, string $type): array
    {
        return [
            new ImportFieldTab([
                'name' => Craft::t('commerce', 'Variants'),
                'fields' => [
                    'variants' => self::_getVariantsHtml($element),
                ],
            ]),
            new ImportFieldTab([
                'name' => Craft::t('zen', 'Meta'),
                'fields' => array_merge(
                    [
                    'uid' => Cp::textFieldHtml([
                        'label' => Craft::t('app', 'UID'),
                        'id' => 'uid',
                        'value' => $element->uid,
                        'disabled' => true,
                    ]),
                    'slug' => Cp::textFieldHtml([
                        'label' => Craft::t('app', 'Slug'),
                        'id' => 'slug',
                        'value' => $element->slug,
                        'disabled' => true,
                    ]),
                    'enabled' => Cp::lightswitchFieldHtml([
                        'label' => Craft::t('app', 'Enabled'),
                        'id' => 'enabled',
                        'on' => $element->enabled,
                        'disabled' => true,
                    ]),
                    'postDate' => Cp::dateTimeFieldHtml([
                        'label' => Craft::t('app', 'Post Date'),
                        'id' => 'postDate',
                        'value' => $element->postDate,
                        'disabled' => true,
                    ]),
                    'expiryDate' => Cp::dateTimeFieldHtml([
                        'label' => Craft::t('app', 'Expiry Date'),
                        'id' => 'expiryDate',
                        'value' => $element->expiryDate,
                        'disabled' => true,
                    ]),
                    'dateCreated' => Cp::dateTimeFieldHtml([
                        'label' => Craft::t('app', 'Date Created'),
                        'id' => 'dateCreated',
                        'value' => $element->dateCreated,
                        'disabled' => true,
                    ]),
                ],
                    static::getRawDataHtml($element),
                ),
            ]),
        ];
    }


    // Private Methods
    // =========================================================================

    private static function _getVariantsHtml(ProductElement $product): string
    {
        $html = '';

        foreach ($product->getVariants(true) as $variant) {
            $html .= Html::tag('h2', Html::encode($variant->title)) . implode('', Variant::getPreviewFields($variant)) . Html::tag('hr');
        }

        // Match the attribute that fields have, so that changes to a variant are shown alongside it
        return Html::tag('div', $html, ['data-attribute' => 'variants']);
    }

    private static function _getVariantIds(?int $productId, array $uids): array
    {
        $uids = array_filter($uids);

        if (!$productId || !$uids) {
            return [];
        }

        // Only from the same product, so that an import can't take a variant from another one
        return VariantElement::find()
            ->productId($productId)
            ->uid($uids)
            ->siteId('*')
            ->unique()
            ->status(null)
            ->trashed(null)
            ->select(['elements.uid', 'elements.id'])
            ->pairs();
    }

    /**
     * Export files from earlier versions only have enabled variants, and not everything about them. Start with what's on this
     * install, and apply what the file does have, so that nothing looks like it was cleared or removed.
     */
    private static function _upgradeOlderItem(array $item): array
    {
        // Commerce sets these from the default variant
        foreach (['defaultVariantUid', 'defaultSku', 'defaultPrice', 'defaultHeight', 'defaultLength', 'defaultWidth', 'defaultWeight'] as $attribute) {
            ArrayHelper::remove($item, $attribute);
        }

        // These belonged to the product before Commerce 5
        $productAttributes = [];

        foreach (['taxCategory', 'shippingCategory', 'promotable', 'freeShipping', 'availableForPurchase'] as $attribute) {
            if (($value = ArrayHelper::remove($item, $attribute)) !== null) {
                $productAttributes[$attribute] = $value;
            }
        }

        $product = ProductElement::find()
            ->uid($item['uid'] ?? '')
            ->siteId(Db::idByUid(Table::SITES, $item['siteUid'] ?? '') ?? 0)
            ->status(null)
            ->trashed(null)
            ->one();

        $currentVariants = $product ? ArrayHelper::index(self::getSerializedElement($product)['variants'] ?? [], 'uid') : [];
        $currentPrices = $product ? $product->getVariants(true)->keyBy('uid') : [];

        // The default variant is missing from the file when it was disabled
        $hasDefault = (bool)array_filter(ArrayHelper::getColumn($item['variants'] ?? [], 'isDefault'));

        // These are always in the file, unless they were empty
        $olderAttributes = array_flip(['type', 'title', 'slug', 'uid', 'enabled', 'dateCreated', 'siteUid', 'enabledForSite', 'fields', 'sku', 'isDefault', 'width', 'height', 'length', 'weight', 'minQty', 'maxQty', 'productUid']);
        $olderVariants = [];

        foreach ($item['variants'] ?? [] as $olderVariant) {
            $uid = $olderVariant['uid'] ?? '';
            $currentVariant = $currentVariants[$uid] ?? ['availableForPurchase' => true];

            $variant = array_merge(array_diff_key($currentVariant, $olderAttributes), $productAttributes, array_intersect_key($olderVariant, $olderAttributes));
            $variant['inventoryTracked'] = !($olderVariant['hasUnlimitedStock'] ?? false);

            if (!$hasDefault) {
                $variant['isDefault'] = $currentVariant['isDefault'] ?? false;
            }

            // This was the price after any catalog pricing rules, so it can't be told apart from the variant's own when there are some
            if (!isset($currentPrices[$uid]) || $currentPrices[$uid]->price === $currentPrices[$uid]->basePrice) {
                $variant['basePrice'] = $olderVariant['price'] ?? 0;
            }

            $olderVariants[$uid] = $variant;
        }

        $variants = [];
        $queue = array_values($olderVariants);

        // Use the order from the file, with any variants it doesn't have left where they are
        foreach ($currentVariants as $uid => $currentVariant) {
            if (isset($olderVariants[$uid])) {
                $variants[] = array_shift($queue);
            } else {
                $variants[] = $hasDefault ? array_diff_key($currentVariant, ['isDefault' => true]) : $currentVariant;
            }
        }

        $variants = array_merge($variants, $queue);

        if ($variants && !array_filter(ArrayHelper::getColumn($variants, 'isDefault'))) {
            $variants[0]['isDefault'] = true;
        }

        $item['variants'] = $variants;

        return ArrayHelper::filterSerializedData($item);
    }
}
