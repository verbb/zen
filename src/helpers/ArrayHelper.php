<?php
namespace verbb\zen\helpers;

use verbb\base\helpers\ArrayHelper as BaseArrayHelper;

class ArrayHelper extends BaseArrayHelper
{
    // Static Methods
    // =========================================================================

    public static function recursiveRemove(array &$array, string $value): void
    {
        // We only want to filter true empty values
        self::remove($array, $value);

        foreach ($array as &$item) {
            if (is_array($item)) {
                self::recursiveRemove($item, $value);
            }
        }
    }

    public static function filterSerializedData(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $value = self::filterSerializedData($value);
            }

            // Keep disabled statuses, as anything without one is imported as enabled
            if ($value === false && in_array($key, ['enabled', 'enabledForSite'], true)) {
                continue;
            }

            // A promotional price of zero is free, where an empty one isn't on promotion
            if ($key === 'basePromotionalPrice' && is_numeric($value)) {
                continue;
            }

            if (!$value) {
                unset($data[$key]);
            }
        }

        return $data;
    }

    public static function getAllKeys(array $array1, array $array2): array
    {
        return array_unique(array_merge(
            array_keys($array1),
            array_keys($array2)
        ));
    }

}
