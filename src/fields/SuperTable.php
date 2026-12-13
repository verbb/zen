<?php
namespace verbb\zen\fields;

use verbb\zen\Zen;

use craft\base\ElementInterface;
use craft\base\FieldInterface;

use verbb\supertable\fields\SuperTableField;

// Super Table fields are Matrix fields, and their rows are entries. The exported format is kept from when they weren’t.
class SuperTable extends Matrix
{
    // Static Methods
    // =========================================================================

    public static function fieldType(): string
    {
        return SuperTableField::class;
    }

    public static function serializeValue(FieldInterface $field, ElementInterface $element, mixed $value): mixed
    {
        // Swap IDs to UIDs for export
        $blocks = [];

        $fieldsService = Zen::$plugin->getFields();

        foreach (static::getValueElements($value) as $block) {
            $serializedFieldValues = [];

            // Serialize all nested fields properly through Zen
            foreach ($fieldsService->getCustomFields($block->getType()) as $subField) {
                // Use the field UID to maintain uniqueness, as handles can be the same in Matrix/etc fields. This helps with diffing resolution.
                $fieldKey = $subField->handle . ':' . $subField->uid;

                $subValue = $block->getFieldValue($subField->handle);

                $serializedFieldValues[$fieldKey] = $fieldsService->serializeValue($subField, $block, $subValue);
            }

            $data = [
                'type' => $block->getType()->uid,
                'uid' => $block->uid,
                'fields' => $serializedFieldValues,
            ];

            if (!$block->enabled) {
                $data['enabled'] = false;
            }

            if ($block->getType()->hasTitleField && !$fieldsService->getIsOlderExport()) {
                $data['title'] = $block->title;
            }

            $blocks[] = $data;
        }

        return $blocks;
    }

    public static function normalizeValue(FieldInterface $field, ElementInterface $element, mixed $value): mixed
    {
        if (is_array($value)) {
            foreach ($value as $key => $block) {
                if ($block) {
                    $value[$key]['typeUid'] = $block['type'] ?? null;
                    $value[$key]['enabled'] = $block['enabled'] ?? true;
                }
            }
        }

        return parent::normalizeValue($field, $element, $value);
    }

}
