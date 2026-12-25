<?php

// Run only against a disposable Craft 5 site, where Zen is installed from this checkout:
// VERBB_ZEN_TEST_APP=/path/to/disposable/craft php tests/nested/user-import-fixture.php
// Database changes are rolled back.
use craft\elements\Entry;
use craft\elements\User;
use craft\enums\CmsEdition;
use verbb\zen\elements\Entry as ZenEntry;
use verbb\zen\elements\User as ZenUser;
use verbb\zen\models\ElementImportAction;
use verbb\zen\Zen;

require __DIR__ . '/bootstrap.php';

function createUser(string $username, bool $admin = false): User
{
    return save(new User(['username' => $username, 'email' => "$username@example.test", 'fullName' => 'Before Import', 'active' => true, 'admin' => $admin]));
}

function findUser(string $username): ?User
{
    return User::find()->username($username)->status(null)->one();
}

// An import row that changes the user's name
function userRow(User $user): array
{
    resetCaches();

    return ['name' => 'After Import', 'fullName' => 'After Import'] + ZenUser::getSerializedElement($user);
}

function importUser(User $user): void
{
    import([ZenUser::class => ['modified' => [userRow($user)]]]);
}

function isRefused(callable $callback): bool
{
    try {
        $callback();
    } catch (Exception $e) {
        return $e->getMessage() === 'Only admins can import changes to admin accounts.';
    }

    return false;
}

$transaction = Craft::$app->getDb()->beginTransaction();

try {
    Craft::$app->setEdition(CmsEdition::Pro);
    Zen::$plugin->getImport()->setAllowUserPrivileges(false);

    scenario('a non-admin can import changes to a user', function(string $label) {
        importUser(createUser('zentest'));
        check(findUser('zentest')->fullName === 'After Import', $label);
    });

    scenario('a non-admin can’t import changes to an admin', function(string $label) {
        $admin = createUser('zentest', true);
        check(isRefused(fn() => importUser($admin)) && findUser('zentest')->fullName === 'Before Import', $label);
    });

    scenario('a non-admin can’t import changes to an admin under another element type', function(string $label) {
        $admin = createUser('zentest', true);
        $admin->fullName = 'After Import';
        $importAction = new ElementImportAction(['elementType' => ZenEntry::class, 'action' => ElementImportAction::ACTION_SAVE, 'element' => $admin]);

        check(isRefused(fn() => Zen::$plugin->getImport()->runElementAction($importAction)) && findUser('zentest')->fullName === 'Before Import', $label);
    });

    scenario('an admin can import changes to an admin', function(string $label) {
        Zen::$plugin->getImport()->setAllowUserPrivileges(true);

        try {
            importUser(createUser('zentest', true));
            check(findUser('zentest')->fullName === 'After Import', $label);
        } finally {
            Zen::$plugin->getImport()->setAllowUserPrivileges(false);
        }
    });

    scenario('nested attributes in a row are ignored', function(string $label) {
        $row = userRow(createUser('zentest'));

        foreach (['attributes', 'Attributes', 'attributesFromRequest', 'ATTRIBUTESFROMREQUEST'] as $key) {
            resetCaches();
            $user = ZenUser::getNormalizedElement($row + [$key => ['fullName' => 'Nested']]);
            check($user->fullName === 'After Import', "$label ($key)");
        }

        resetCaches();
        check(ZenUser::getNormalizedElement($row + ['scenario' => User::SCENARIO_PASSWORD])->getScenario() === User::SCENARIO_DEFAULT, "$label (scenario)");
    });

    scenario('elements of different types with the same UID are kept apart', function(string $label) {
        $row = userRow(createUser('zentest'));
        $user = ZenUser::getNormalizedElement($row);
        $entry = ZenEntry::getNormalizedElement(['uid' => $row['uid'], 'siteUid' => $row['siteUid'], 'title' => 'Entry']);

        check($user instanceof User && $entry instanceof Entry, $label);
    });
} finally {
    $transaction->rollBack();
}

echo $failures ? "\n$failures failed\n" : "Zen user import fixture passed.\n";
exit($failures ? 1 : 0);
