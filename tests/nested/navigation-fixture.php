<?php

// Run only against a disposable Craft 5 site, where Zen is installed from this checkout alongside Navigation 4:
// VERBB_ZEN_TEST_APP=/path/to/disposable/craft php tests/nested/navigation-fixture.php
// Database changes are rolled back.
use craft\helpers\Json;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use verbb\navigation\dynamic\sources\EntrySectionDynamicSource;
use verbb\navigation\elements\Node;
use verbb\navigation\models\MenuSettings;
use verbb\navigation\models\MenuSiteSettings;
use verbb\navigation\Navigation;
use verbb\navigation\nodetypes\Custom;
use verbb\navigation\nodetypes\Dynamic;
use verbb\zen\elements\NavigationNode as ZenNode;
use verbb\zen\Zen;

require __DIR__ . '/bootstrap.php';

function menuNode(MenuSettings $menu, array $attributes): Node
{
    return save(new Node(['menuId' => $menu->id, 'siteId' => Craft::$app->getSites()->getPrimarySite()->id, ...$attributes]));
}

function findNode(string $uid): ?Node
{
    return Node::find()->uid($uid)->status(null)->one();
}

// Goes back far enough that the site's timezone doesn't matter
function exportMenu(MenuSettings $menu): array
{
    resetCaches();

    foreach (ZenNode::getExportOptions(ZenNode::find()->status(null)->siteId('*')) as $option) {
        if ($option['label'] === $menu->name) {
            $criteria = Json::encode([ZenNode::exportKey() => $option['criteria']]);

            return Json::decode(Json::encode(Zen::$plugin->getExport()->getExportData([$criteria], new DateTime('-2 days'), new DateTime('+2 days'))));
        }
    }

    throw new RuntimeException('The menu isn’t on the export screen.');
}

$transaction = Craft::$app->getDb()->beginTransaction();

try {
    Zen::$plugin->getImport()->setAllowUserPrivileges(true);

    $siteId = Craft::$app->getSites()->getPrimarySite()->id;
    $menu = new MenuSettings(['name' => 'Zen Test', 'handle' => 'zenTest']);
    $menu->setSiteSettings([$siteId => new MenuSiteSettings(['siteId' => $siteId, 'enabled' => true])]);

    if (!Navigation::$plugin->getMenus()->saveMenu($menu)) {
        throw new RuntimeException('Unable to save the menu.');
    }

    scenario('a menu’s nodes keep their settings and parents', function(string $label) use ($menu) {
        $parent = menuNode($menu, ['title' => 'Home', 'type' => Custom::class, 'url' => '/home', 'classes' => 'big']);
        $child = menuNode($menu, ['title' => 'Child', 'type' => Custom::class, 'url' => '/child', 'parentId' => $parent->id]);
        $export = exportMenu($menu);

        check(importRows($export) === [], "$label (nothing to import on the same install)");

        foreach ([$child, $parent] as $node) {
            Craft::$app->getElements()->deleteElement(findNode($node->uid), true);
        }

        runImport($export);

        check(findNode($parent->uid)?->getRawUrl() === '/home' && findNode($parent->uid)->classes === 'big', "$label (settings)");
        check(findNode($child->uid)?->getParent()?->uid === $parent->uid, "$label (parent)");
    });

    scenario('a Dynamic node uses the UID of its section', function(string $label) use ($menu, $siteId) {
        $section = new Section(['name' => 'Zen Blog', 'handle' => 'zenBlog', 'type' => Section::TYPE_CHANNEL, 'entryTypes' => [entryType('zenBlog')]]);
        $section->setSiteSettings([$siteId => new Section_SiteSettings(['siteId' => $siteId, 'hasUrls' => false])]);

        if (!Craft::$app->getEntries()->saveSection($section)) {
            throw new RuntimeException('Unable to save the section.');
        }

        $node = menuNode($menu, ['title' => 'Blog', 'type' => Dynamic::class, 'data' => ['dynamicSource' => EntrySectionDynamicSource::handle(), 'sectionId' => $section->id]]);
        $export = exportMenu($menu);
        $data = $export[ZenNode::class]['modified'][0]['data'];

        check($data['sectionUid'] === $section->uid && !isset($data['sectionId']), "$label (exported)");

        Craft::$app->getElements()->deleteElement($node, true);
        runImport($export);

        check((int)findNode($node->uid)?->data['sectionId'] === $section->id, "$label (imported)");
    });

    scenario('unsaved menu builder changes aren’t exported', function(string $label) use ($menu) {
        $added = new Node(['title' => 'Added', 'type' => Custom::class, 'url' => '/added', 'menuId' => $menu->id]);
        $added->setPendingPublish();
        save($added);

        $deleted = menuNode($menu, ['title' => 'Deleted', 'type' => Custom::class, 'url' => '/deleted']);
        $deleted->setPendingDelete();
        save($deleted);

        $export = exportMenu($menu);

        check(array_column($export[ZenNode::class]['modified'], 'title') === ['Deleted'] && !str_contains(Json::encode($export), '_pending'), $label);
    });

    scenario('a deleted node is exported', function(string $label) use ($menu) {
        $node = menuNode($menu, ['title' => 'Home', 'type' => Custom::class, 'url' => '/home']);
        resetCaches();
        Craft::$app->getElements()->deleteElement($node);

        check(array_column(exportMenu($menu)[ZenNode::class]['deleted'] ?? [], 'title') === ['Home'], $label);
    });
} finally {
    $transaction->rollBack();
}

echo $failures ? "\n$failures failed\n" : "Zen Navigation fixture passed.\n";
exit($failures ? 1 : 0);
