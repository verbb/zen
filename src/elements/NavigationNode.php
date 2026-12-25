<?php
namespace verbb\zen\elements;

use verbb\zen\Zen;
use verbb\zen\base\Element as ZenElement;
use verbb\zen\helpers\Db;
use verbb\zen\models\ElementImportAction;
use verbb\zen\models\ElementImportDependency;
use verbb\zen\models\ImportFieldTab;
use verbb\zen\services\Import;

use Craft;
use craft\base\ElementInterface;
use craft\base\FieldInterface;
use craft\db\Table;
use craft\elements\db\ElementQueryInterface;
use craft\helpers\ArrayHelper;
use craft\helpers\Cp;

use verbb\navigation\Navigation;
use verbb\navigation\elements\Node;
use verbb\navigation\nodetypes\Dynamic as DynamicNodeType;
use verbb\navigation\nodetypes\Site as SiteNodeType;

class NavigationNode extends ZenElement
{
    // Properties
    // =========================================================================

    private static array $_cachedElements = [];


    // Static Methods
    // =========================================================================

    public static function elementType(): string
    {
        return Node::class;
    }

    public static function displayName(): string
    {
        return 'Navigation ' . parent::displayName();
    }

    public static function lowerDisplayName(): string
    {
        return 'Navigation ' . parent::lowerDisplayName();
    }

    public static function pluralDisplayName(): string
    {
        return 'Navigation ' . parent::pluralDisplayName();
    }

    public static function pluralLowerDisplayName(): string
    {
        return 'Navigation ' . parent::pluralLowerDisplayName();
    }

    public static function exportKeyForElement(ElementInterface $element): array
    {
        return ['nav' => self::isNavigation3() ? $element->nav->handle : self::getNavById((int)$element->menuId)?->handle];
    }

    public static function exportKeyForCriteria(array $criteria): array
    {
        $navId = $criteria[self::navIdAttribute()] ?? null;
        $nav = $navId ? self::getNavById((int)$navId) : null;

        return $nav ? ['nav' => $nav->handle] : $criteria;
    }

    public static function getExportOptions(ElementQueryInterface $query): array|bool
    {
        $options = [];
        $navIdAttribute = self::navIdAttribute();
        $navs = self::isNavigation3() ? Navigation::$plugin->getNavs()->getAllNavs() : Navigation::$plugin->getMenus()->getAllMenus();

        foreach ($navs as $nav) {
            $options[] = [
                'label' => $nav->name,
                'criteria' => [$navIdAttribute => $nav->id],
                'count' => $query->$navIdAttribute($nav->id)->count(),
            ];
        }

        return $options;
    }

    public static function getExportData(ElementQueryInterface $query, array $params): array
    {
        $nodes = parent::getExportData($query, $params);

        if (self::isNavigation3()) {
            return $nodes;
        }

        // Nodes added in the menu builder aren't part of the menu until it's saved
        return array_values(array_filter($nodes, fn(Node $node) => !$node->getIsPendingPublish()));
    }

    public static function defineSerializedElement(ElementInterface $element, array $data): array
    {
        // Serialize any additional attributes. Be sure to switch out IDs for UIDs.
        $data['navUid'] = Db::uidById(self::navTable(), $element->{self::navIdAttribute()});
        $data['url'] = $element->getRawUrl();
        $data['nodeType'] = $element->type;
        $data['classes'] = $element->classes;
        $data['urlSuffix'] = $element->urlSuffix;
        $data['customAttributes'] = $element->customAttributes;
        $data['data'] = $element->data;
        $data['newWindow'] = $element->newWindow;

        if (!self::isNavigation3()) {
            // Leave out what the menu builder keeps about unsaved changes, as it only makes sense on this install
            $data['data'] = array_diff_key($data['data'], array_flip([
                Node::PENDING_DELETE_DATA_KEY,
                Node::PENDING_DELETE_STATE_DATA_KEY,
                Node::PENDING_EDIT_DATA_KEY,
            ]));

            foreach (self::sourceTables($element->type, $data['data']) as $key => $table) {
                if ($sourceId = ArrayHelper::remove($data['data'], "{$key}Id")) {
                    $data['data']["{$key}Uid"] = Db::uidById($table, (int)$sourceId);
                }
            }

            // Only needed when a node links to an element in another site
            if ($element->elementId && $element->getElementSiteId() !== $element->siteId) {
                $data['linkedElementSiteUid'] = Db::uidById(Table::SITES, $element->getElementSiteId());
            }
        }

        // Check for the linked element for element nodes
        if ($linkedElement = $element->getElement()) {
            if ($registeredElement = Zen::$plugin->getElements()->getElementByType(get_class($linkedElement))) {
                $data['linkedElement'] = $registeredElement::getSerializedElement($linkedElement);
            }
        }

        return $data;
    }

    public static function defineNormalizedElement(array $data): array
    {
        $data[self::navIdAttribute()] = Db::idByUid(self::navTable(), ArrayHelper::remove($data, 'navUid'));
        $data['type'] = ArrayHelper::remove($data, 'nodeType');

        if (!empty($data['data']) && !self::isNavigation3()) {
            foreach (self::sourceTables($data['type'], $data['data']) as $key => $table) {
                if ($sourceUid = ArrayHelper::remove($data['data'], "{$key}Uid")) {
                    $data['data']["{$key}Id"] = Db::idByUid($table, $sourceUid);
                }
            }
        }

        if ($linkedElementSiteUid = ArrayHelper::remove($data, 'linkedElementSiteUid')) {
            $data['elementSiteId'] = Db::idByUid(Table::SITES, $linkedElementSiteUid);
        }

        // Create the linked-to element, if an element node
        if ($linkedElement = ArrayHelper::remove($data, 'linkedElement')) {
            // Save it to the cache so we can use it in the preview
            self::$_cachedElements['linkedElement'] = $linkedElement;

            Import::createDependency($linkedElement, $data, function(ElementInterface $element, ElementImportDependency $dependency) {
                // Assign the link element now that it's been imported
                $element->elementId = $dependency->elementImportAction->element->id;
            });
        }

        return $data;
    }

    public static function getElementForPreview(ElementInterface $element, string $type): void
    {
        $linkedElement = self::$_cachedElements['linkedElement'] ?? [];

        if ($linkedElement) {
            $elementType = $linkedElement['type'] ?? null;

            if ($elementType) {
                // Check our cached elements for any new ones we need to create
                if ($registeredElement = Zen::$plugin->getElements()->getElementByType($elementType)) {
                    $element->setElement($registeredElement::getNormalizedElement($linkedElement));
                }
            }
        }
    }

    public static function defineImportTableAttributes(): array
    {
        return [
            'type' => Craft::t('zen', 'Type'),
            'nav' => Craft::t('zen', 'Navigation'),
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
            'type' => $element->getTypeLabel(),
            'nav' => self::isNavigation3() ? $element->nav->name : self::getNavById((int)$element->menuId)?->name,
        ];
    }

    public static function defineImportFieldTabs(ElementInterface $element, string $type): array
    {
        return [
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
                    'enabled' => Cp::lightswitchFieldHtml([
                        'label' => Craft::t('app', 'Enabled'),
                        'id' => 'enabled',
                        'on' => $element->enabled,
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

    private static function isNavigation3(): bool
    {
        // Navigation 4 renamed navigations to menus
        return version_compare(Navigation::$plugin->getVersion(), '4.0.0-alpha', '<');
    }

    private static function navIdAttribute(): string
    {
        return self::isNavigation3() ? 'navId' : 'menuId';
    }

    private static function navTable(): string
    {
        return self::isNavigation3() ? '{{%navigation_navs}}' : '{{%navigation_menus}}';
    }

    private static function sourceTables(?string $nodeType, array $nodeData): array
    {
        // What a node's settings refer to by ID, which can be different on each install. Custom sources are left as they are.
        if ($nodeType === SiteNodeType::class) {
            return ['site' => Table::SITES];
        }

        if ($nodeType !== DynamicNodeType::class) {
            return [];
        }

        return match ($nodeData['dynamicSource'] ?? null) {
            'entrySection' => ['section' => Table::SECTIONS],
            'categoryGroup' => ['group' => Table::CATEGORYGROUPS],
            'assetVolume' => ['volume' => Table::VOLUMES],
            'productType' => ['productType' => '{{%commerce_producttypes}}'],
            default => [],
        };
    }

    private static function getNavById(int $id): mixed
    {
        return self::isNavigation3() ? Navigation::$plugin->getNavs()->getNavById($id) : Navigation::$plugin->getMenus()->getMenuById($id);
    }
}
