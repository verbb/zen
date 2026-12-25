<?php
namespace verbb\zen\services;

use verbb\zen\Zen;
use verbb\zen\elements as elementTypes;
use verbb\zen\helpers\Plugin;
use verbb\zen\records\ElementAction;

use Craft;
use craft\base\Component;
use craft\base\ElementInterface;
use craft\db\ActiveRecord;
use craft\db\Query;
use craft\elements\User;
use craft\events\DraftEvent;
use craft\events\ElementEvent;
use craft\events\RegisterComponentTypesEvent;
use craft\helpers\Db;
use craft\helpers\Json;

use Throwable;

class Elements extends Component
{
    // Constants
    // =========================================================================

    public const EVENT_REGISTER_ELEMENT_TYPES = 'registerElementTypes';


    // Properties
    // =========================================================================

    private ?string $_excludedElement = null;
    private array $_cachedSerializedElements = [];
    private array $_cachedNormalizedElements = [];
    private array $_cachedExistingElements = [];
    private array $_structureItems = [];


    // Public Methods
    // =========================================================================

    public function getAllElementTypes(): array
    {
        $elementTypes = [
            elementTypes\Asset::class,
            elementTypes\Category::class,
            elementTypes\Entry::class,
            elementTypes\GlobalSet::class,
            elementTypes\Tag::class,
            elementTypes\User::class,
        ];

        if (Plugin::isPluginInstalledAndEnabled('commerce')) {
            $elementTypes[] = elementTypes\Product::class;
            $elementTypes[] = elementTypes\Variant::class;
        }

        if (Plugin::isPluginInstalledAndEnabled('navigation')) {
            $elementTypes[] = elementTypes\NavigationNode::class;
        }

        if (Plugin::isPluginInstalledAndEnabled('events')) {
            $elementTypes[] = elementTypes\EventsEvent::class;
            $elementTypes[] = elementTypes\EventsTicket::class;
            $elementTypes[] = elementTypes\EventsTicketType::class;
        }

        $event = new RegisterComponentTypesEvent([
            'types' => $elementTypes,
        ]);
        $this->trigger(self::EVENT_REGISTER_ELEMENT_TYPES, $event);

        return $event->types;
    }

    public function getElementByType(string $elementType): ?string
    {
        foreach ($this->getAllElementTypes() as $registeredElementType) {
            if ($registeredElementType::elementType() === $elementType) {
                return $registeredElementType;
            }
        }

        return null;
    }

    public function onApplyDraft(DraftEvent $event): void
    {
        $this->_excludedElement = $event->draft->uid;
    }

    public function onBeforeDeleteElement(ElementEvent $event): void
    {
        // A user's groups can't be fetched once they've been permanently deleted, so load them while we can
        if ($event->element instanceof User) {
            $event->element->getGroups();
        }
    }

    public function onDeleteElement(ElementEvent $event): void
    {
        // Record the deleted element so we have a record
        $record = new ElementAction();
        $record->type = 'delete';

        // Check if we're preventing deletion, mostly for when applying a draft. This is because when applying a draft
        // the draft technically raises a deletion event, but an applied draft isn't something we need to track.
        if ($this->_excludedElement === $event->element->uid) {
            return;
        }

        // We also don't care if discarding a provisional draft
        if ($event->element->isProvisionalDraft) {
            return;
        }

        $this->_onElementAction($record, $event->element);
    }

    public function onRestoreElement(ElementEvent $event): void
    {
        // Record the restored element so we have a record
        $record = new ElementAction();
        $record->type = 'restore';

        $this->_onElementAction($record, $event->element);
    }

    public function getDeletedElementsForExport(string $elementType, array $dateRange, array $criteria): array
    {
        // In order to get the correct deleted elements that haven't since been restored, we need to do extra work
        $deletedElements = $this->_getConsolidatedActions($elementType, $dateRange, $criteria, 'delete');

        return $this->_excludeRecreatedElements($elementType, $deletedElements);
    }

    public function getRestoredElementsForExport(string $elementType, array $dateRange, array $criteria): array
    {
        // In order to get the correct restored elements that haven't since been deleted (again), we need to do extra work
        return $this->_getConsolidatedActions($elementType, $dateRange, $criteria, 'restore');
    }

    public function setCachedSerializedElement(string $uid, array $data): void
    {
        $this->_cachedSerializedElements[$uid] = $data;
    }

    public function getCachedSerializedElement(string $uid): array
    {
        return $this->_cachedSerializedElements[$uid] ?? [];
    }

    public function setCachedNormalizedElement(string $uid, ElementInterface $data): void
    {
        $this->_cachedNormalizedElements[$uid] = $data;
    }

    public function getCachedNormalizedElement(string $uid): ?ElementInterface
    {
        return $this->_cachedNormalizedElements[$uid] ?? null;
    }

    public function setCachedExistingElement(string $uid, ElementInterface $data): void
    {
        $this->_cachedExistingElements[$uid] = $data;
    }

    public function getCachedExistingElement(string $uid): ?ElementInterface
    {
        return $this->_cachedExistingElements[$uid] ?? null;
    }

    public function setStructureItem(string $uid, array $siblingInfo): void
    {
        $this->_structureItems[$uid] = $siblingInfo;
    }

    public function getStructureItem(string $uid): ?string
    {
        return $this->_structureItems[$uid] ?? null;
    }

    public function getStructureItems(): array
    {
        return $this->_structureItems;
    }


    // Private Methods
    // =========================================================================

    private function _onElementAction(ActiveRecord $record, ElementInterface $element): void
    {
        try {
            $record->elementId = $element->id;
            $record->elementSiteId = $element->siteId;
            $record->elementType = get_class($element);
            $record->draftId = $element->draftId;
            $record->canonicalId = $element->canonicalId;

            // If there's a matching Zen-ready element type, serialize the data
            $registeredElement = $this->getElementByType(get_class($element));

            // This is an element not configured to work with Zen, so bail
            if (!$registeredElement) {
                return;
            }

            $exportKeys = $registeredElement::exportKeysForElement($element);

            if (!$exportKeys) {
                return;
            }

            $record->data = $registeredElement::getSerializedElement($element);

            // Record it for each export option that it belongs to, so it's included when exporting any of them
            foreach ($exportKeys as $exportKey) {
                $elementRecord = clone $record;
                $elementRecord->exportKey = Json::encode([$registeredElement::exportKey() => $exportKey]);
                $elementRecord->save(false);
            }
        } catch (Throwable $e) {
            Zen::error('Unable to record element action: “{message}” {file}:{line}. Trace: “{trace}”', [
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);
        }
    }

    private function _excludeRecreatedElements(string $elementType, array $deletedElements): array
    {
        $registeredElement = $this->getElementByType($elementType);
        $elementIdentifier = $registeredElement ? $registeredElement::elementUniqueIdentifier() : 'uid';

        // UIDs are never used again, but a new user can have the email of a deleted one. Importing that deletion
        // would delete the new user.
        if ($elementIdentifier === 'uid') {
            return $deletedElements;
        }

        $identifiers = array_filter(array_column($deletedElements, $elementIdentifier));

        if (!$identifiers) {
            return $deletedElements;
        }

        $existingElements = $registeredElement::find()
            ->$elementIdentifier(array_map(fn($identifier) => Db::escapeParam((string)$identifier), $identifiers))
            ->status(null)
            ->siteId('*')
            ->all();

        $existingIdentifiers = array_map(fn($element) => mb_strtolower($element->$elementIdentifier), $existingElements);

        return array_values(array_filter($deletedElements, function($deletedElement) use ($elementIdentifier, $existingIdentifiers) {
            return !in_array(mb_strtolower($deletedElement[$elementIdentifier] ?? ''), $existingIdentifiers, true);
        }));
    }

    private function _getConsolidatedActions(string $elementType, array $dateRange, array $criteria, string $type): array
    {
        if ($registeredElement = $this->getElementByType($elementType)) {
            $criteria = array_map(fn($params) => is_array($params) ? $registeredElement::exportKeyForCriteria($params) : $params, $criteria);
        }

        $actions = (new Query())
            ->select(['*'])
            ->from(ElementAction::tableName())
            ->where(['elementType' => $elementType, 'exportKey' => Json::encode($criteria)])
            ->andWhere(['between', 'dateCreated', $dateRange[0], $dateRange[1]])
            ->all();

        $processed = [];
        $data = [];

        // To ensure that we check if one action is cancelling out a previous one (deleted then restored, etc.)
        // we process each item, only caring about the latest action.
        foreach ($actions as $action) {
            $previousAction = $processed[$action['elementId']] ?? [];

            // Are we restoring a deleted element within the same payload? If so, that's pointless, they cancel it out.
            if ($previousAction && $previousAction['type'] === 'delete' && $action['type'] === 'restore') {
                unset($processed[$action['elementId']]);

                continue;
            }

            $processed[$action['elementId']] = $action;
        }

        foreach ($processed as $action) {
            if ($action['type'] === $type) {
                // parse potential stream-resources originating from the query
                if (gettype($action['data']) === 'resource'
                    && get_resource_type($action['data']) === 'stream') {
                    $data[] = Json::decode(stream_get_contents($action['data']));
                } else {
                    $data[] = Json::decode($action['data']);
                }
            }
        }

        return $data;
    }
}
