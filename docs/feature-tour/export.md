# Export
The first step with Zen is to visit the install where you want to export your content _from_. Here, you'll be able to pick the elements you want to export, and the date range to include modified elements from. Once selected, this data will be downloaded as a `.zip` for you to upload when importing on your destination install.

![Selecting content to export with Zen](../../screenshots/zen-import-export.png)

Exports will contain a `.json` file which is a serialized collection of your content for all elements. It'll also contain any local assets for any asset fields or asset elements. These are so that they can be uploaded along with the asset element itself. A second, smaller `.json` file records the version of Zen that made the export.

## Elements
Most elements are grouped in some form. Entries have sections, Categories have groups, Users have groups, etc. When exporting, you can pick all element "groups", or pick just what you need.

Users can belong to several groups, so they're included when you pick any one of them. Users without a group are under **Ungrouped**.

## Deleted and Restored Elements
Zen records when an element is deleted or restored while the plugin is installed. If that happened within the date range, it's included in the export of the group the element belongs to, and the same element is deleted or restored on the destination when you import it. An element that was deleted and then restored within the date range isn't included as deleted.

A deleted user isn't included if another user now has the same email address, because the import would delete that user instead.

## Date Range
For particularly large installs, it might be helpful to select a date range of content to export, rather than export _everything_. Using the date range controls, this will select only elements whose `dateUpdated` value falls between the two dates.

Elements are included whatever their status, so disabled, scheduled and expired entries are exported along with live ones. They keep that status when they're imported, including when they're only disabled for one site.

The same goes for content inside an element. Disabled Matrix entries, Neo blocks and Super Table rows are exported and stay disabled when they're imported, and relations to disabled elements are kept.

## Commerce Products
Products are exported with all of their variants, including disabled ones. Importing a product creates, updates, reorders and removes variants so they match the install you exported from. A variant that only exists on the destination is removed when you import a change to its product, so check the **Variants** tab in the [import preview](docs:feature-tour/import) first.

Each variant keeps its own base price and base promotional price. Prices from catalog pricing rules aren't exported, because the rules on each install work those out. Tax and shipping categories are matched by handle. If the destination doesn't have the category, an existing variant keeps the one it has and a new variant gets the default.

An import stops when a variant's SKU is already used by another product on the destination, and the error gives the SKU and the product that has it. Anything imported before that point stays, so change one of the SKUs and run the import again. If you've turned off **Stop on Error** in Zen's settings, only that product is skipped. SKUs that moved between products are fine when those products are in the same import.

Stock levels aren't exported, as they change with the orders on each install. A new variant that tracks inventory starts with no stock, so set its stock on the destination after importing.

## Start with a Small Round Trip

Use related installations of the same Craft project with matching project configuration. Zen identifies content and its related configuration using identifiers such as UIDs; it is not a field-layout migration tool for unrelated sites. Ensure the destination has the required sections, fields, sites and plugins before exporting content.

For a first test, choose one recognisable entry and its related asset content. Export the ZIP, then [review the import](docs:feature-tour/import) on the destination. This makes it easier to check field values, relations and files before transferring a larger selection.
