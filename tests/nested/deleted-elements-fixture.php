<?php

// Run only against a disposable Craft 5 site, where Zen is installed from this checkout:
// VERBB_ZEN_TEST_APP=/path/to/disposable/craft php tests/nested/deleted-elements-fixture.php
// Navigation nodes are covered when Navigation 3 is installed. Database changes are rolled back.
use craft\elements\User;
use craft\enums\CmsEdition;
use craft\helpers\Json;
use craft\models\UserGroup;
use verbb\navigation\elements\Node;
use verbb\navigation\models\Nav;
use verbb\navigation\models\Nav_SiteSettings;
use verbb\navigation\Navigation;
use verbb\navigation\nodetypes\CustomType;
use verbb\zen\elements\NavigationNode as ZenNode;
use verbb\zen\elements\User as ZenUser;
use verbb\zen\helpers\Plugin;
use verbb\zen\Zen;

require __DIR__ . '/bootstrap.php';

function createUser(string $username, array $groups = []): User
{
    save(new User(['username' => $username, 'email' => "$username@example.test", 'active' => true]));
    Craft::$app->getUsers()->assignUserToGroups(findUser($username)->id, array_map(fn($handle) => Craft::$app->getUserGroups()->getGroupByHandle($handle)->id, $groups));

    return findUser($username);
}

function findUser(string $username, bool $trashed = false): ?User
{
    return User::find()->username($username)->status(null)->trashed($trashed)->one();
}

function delete(User $user, bool $permanently = false): void
{
    resetCaches();
    Craft::$app->getElements()->deleteElement($user, $permanently);
}

function restore(string $username): void
{
    resetCaches();
    Craft::$app->getElements()->restoreElement(findUser($username, true));
}

// Exports with the criteria of an option on the export screen
function exportOption(string $elementType, string $label): array
{
    $query = $elementType::find()->status(null)->siteId('*');

    foreach ($elementType::getExportOptions($query) as $option) {
        if ($option['label'] === $label) {
            return export($elementType, $option['criteria']);
        }
    }

    throw new RuntimeException("No export option for $label.");
}

// Returns the usernames of users in the given state for each export option
function exported(string $state): array
{
    $usernames = [];

    foreach (['Zen Editors', 'Zen Authors', 'Ungrouped'] as $label) {
        $usernames[$label] = array_column(exportOption(ZenUser::class, $label)[ZenUser::class][$state] ?? [], 'username');
    }

    return array_filter($usernames);
}

$transaction = Craft::$app->getDb()->beginTransaction();

try {
    Craft::$app->setEdition(CmsEdition::Pro);
    Zen::$plugin->getImport()->setAllowUserPrivileges(true);

    foreach (['zenEditors' => 'Zen Editors', 'zenAuthors' => 'Zen Authors'] as $handle => $name) {
        if (!Craft::$app->getUserGroups()->saveGroup(new UserGroup(['name' => $name, 'handle' => $handle]))) {
            throw new RuntimeException('Unable to save the user group.');
        }
    }

    $kinds = [
        'in one group' => [['zenEditors'], ['Zen Editors' => ['zentest']]],
        'in several groups' => [['zenEditors', 'zenAuthors'], ['Zen Editors' => ['zentest'], 'Zen Authors' => ['zentest']]],
        'without a group' => [[], ['Ungrouped' => ['zentest']]],
    ];

    foreach ($kinds as $kind => [$groups, $expected]) {
        foreach ([false, true] as $permanently) {
            scenario("a user $kind is exported as deleted" . ($permanently ? ' permanently' : ''), function(string $label) use ($groups, $expected, $permanently) {
                delete(createUser('zentest', $groups), $permanently);
                check(exported('deleted') === $expected, $label);
            });
        }

        scenario("a user $kind is deleted, then restored, by an import", function(string $label) use ($groups, $expected) {
            delete(createUser('zentest', $groups));
            $option = array_key_first($expected);
            $file = exportOption(ZenUser::class, $option);
            $file = [ZenUser::class => ['deleted' => $file[ZenUser::class]['deleted']]];

            restore('zentest');
            check(exported('deleted') === [], "$label (restoring cancels the deletion)");

            import($file);
            check(!findUser('zentest') && findUser('zentest', true), "$label (deleted)");

            // Start from when the user is already deleted
            Craft::$app->getDb()->createCommand()->delete('{{%zen_elements}}')->execute();
            restore('zentest');
            check(exported('restored') === $expected, "$label (exported as restored)");
            $file = exportOption(ZenUser::class, $option);
            $file = [ZenUser::class => ['restored' => $file[ZenUser::class]['restored']]];

            delete(findUser('zentest'));
            import($file);
            $handles = array_column(findUser('zentest')?->getGroups() ?? [], 'handle');
            sort($handles);
            sort($groups);
            check(findUser('zentest') && $handles === $groups, "$label (restored)");
        });
    }

    scenario('a deleted user isn’t exported when their email is used again', function(string $label) {
        delete(createUser('zentest', ['zenEditors']));
        createUser('zentest', ['zenAuthors']);
        check(exported('deleted') === [], $label);
    });

    scenario('a deleted user never includes their password', function(string $label) {
        $user = createUser('zentest');
        $user->password = 'hash';
        delete($user);
        check(!str_contains(Json::encode(exportOption(ZenUser::class, 'Ungrouped')), '"hash"'), $label);
    });

    if (Plugin::isPluginInstalledAndEnabled('navigation') && version_compare(Navigation::$plugin->getVersion(), '4.0.0', '<')) {
        scenario('a navigation node is exported as deleted, then restored', function(string $label) {
            $siteId = Craft::$app->getSites()->getPrimarySite()->id;
            $nav = new Nav(['name' => 'Zen Test', 'handle' => 'zenTest']);
            $nav->setSiteSettings([$siteId => new Nav_SiteSettings(['siteId' => $siteId, 'enabled' => true])]);

            if (!Navigation::$plugin->getNavs()->saveNav($nav)) {
                throw new RuntimeException('Unable to save the navigation.');
            }

            $node = save(new Node(['title' => 'Home', 'navId' => $nav->id, 'siteId' => $siteId, 'url' => '/home', 'type' => CustomType::class]));
            $titles = fn(string $state) => array_column(exportOption(ZenNode::class, 'Zen Test')[ZenNode::class][$state] ?? [], 'title');

            resetCaches();
            Craft::$app->getElements()->deleteElement($node);
            check($titles('deleted') === ['Home'], "$label (deleted)");

            Craft::$app->getDb()->createCommand()->delete('{{%zen_elements}}')->execute();
            Craft::$app->getElements()->restoreElement(Node::find()->id($node->id)->status(null)->trashed()->one());
            check($titles('restored') === ['Home'], "$label (restored)");
        });
    }
} finally {
    $transaction->rollBack();
}

echo $failures ? "\n$failures failed\n" : "Zen deleted elements fixture passed.\n";
exit($failures ? 1 : 0);
