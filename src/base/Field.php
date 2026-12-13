<?php
namespace verbb\zen\base;

use verbb\zen\Zen;
use verbb\zen\base\FieldInterface as ZenFieldInterface;
use verbb\zen\events\ElementFieldImportEvent;

use craft\base\ElementInterface;
use craft\base\FieldInterface;
use craft\elements\db\ElementQuery;

use yii\base\Event;

abstract class Field implements ZenFieldInterface
{
    // Constants
    // =========================================================================

    public const EVENT_BEFORE_ELEMENT_IMPORT = 'beforeElementImport';
    public const EVENT_AFTER_ELEMENT_IMPORT = 'afterElementImport';


    // Static Methods
    // =========================================================================

    public static function isSupported(): bool
    {
        return true;
    }

    public static function serializeValue(FieldInterface $field, ElementInterface $element, mixed $value): mixed
    {
        return $field->serializeValue($value, $element);
    }

    public static function normalizeValue(FieldInterface $field, ElementInterface $element, mixed $value): mixed
    {
        // We don't need to normalize here, as the element will do that, when calling `setFieldValues()`
        return $value;
    }

    public static function getFieldForPreview(FieldInterface $field, ElementInterface $element, string $type): void
    {

    }

    public static function handleValueForDiff(FieldInterface $field, mixed &$oldValue, mixed &$newValue): ?array
    {
        return null;
    }

    public static function beforeElementImport(FieldInterface $field, ElementInterface $element): bool
    {
        // Trigger a 'beforeImport' event
        $event = new ElementFieldImportEvent([
            'field' => $field,
            'element' => $element,
        ]);
        Event::trigger(static::class, self::EVENT_BEFORE_ELEMENT_IMPORT, $event);

        return $event->isValid;
    }

    public static function afterElementImport(FieldInterface $field, ElementInterface $element): void
    {
        // Trigger an 'afterImport' event
        Event::trigger(static::class, self::EVENT_AFTER_ELEMENT_IMPORT, new ElementFieldImportEvent([
            'field' => $field,
            'element' => $element,
        ]));
    }


    // Protected Methods
    // =========================================================================

    protected static function getValueElements(mixed $value): iterable
    {
        // Eager-loaded values already have their disabled elements, see `Fields::getEagerLoadingMap()`. Changing a query
        // also clears any unsaved elements it was given, which already have their disabled ones too.
        if (
            $value instanceof ElementQuery &&
            $value->getCachedResult() === null &&
            !Zen::$plugin->getFields()->getIsOlderExport()
        ) {
            $value = (clone $value)->status(null);
        }

        return $value->all();
    }

}
