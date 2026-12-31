# Changelog

## Unreleased

### Fixed
- Fixed an error on control panel pages when Zen is disabled while an import is still in the queue. Imports queued before updating still cause the error, so let them finish or remove them from the queue before disabling Zen.

## 2.1.1 - 2026-12-28

### Changed
- The JavaScript stack trace for a failed request when importing or exporting is now only shown in Dev Mode.
- Updated the frontend build toolchain to Vite 8.3.8.

### Fixed
- Fixed two high-severity access control vulnerabilities.
- Fixed a high-severity SQL injection vulnerability.
- Fixed an error when exporting Navigation nodes with Navigation 4, which stopped the whole export. Both installs need this version to import them.
- Fixed the export date range being shifted by the difference between the site’s timezone and UTC. Sites ahead of UTC, such as in Australia, were missing the most recent changes from their exports, and sites behind UTC were missing changes from the start of the first day.
- Fixed deleted and restored users not being included in exports, for users in one group, several groups or none. Users deleted before updating weren’t recorded, so they aren’t included.
- Fixed deleted and restored Navigation nodes not being included in exports.
- Fixed the `beforeElementImport` event not being triggered for relation fields.
- Fixed the `afterElementImport` event not being triggered for fields inside Matrix, Neo and Super Table blocks, which triggered `beforeElementImport` a second time instead.
- Fixed the `beforeElementImport` event not being able to stop an import for fields inside Matrix, Neo and Super Table blocks.

## 2.1.0 - 2026-12-19

### Fixed
- Fixed disabled, scheduled and expired elements being left out of exports, so disabling an entry was never carried over to the install it’s imported into. ([#12](https://github.com/verbb/zen/issues/12))
- Fixed elements that are disabled for one site being imported as enabled for it. The import review now shows **Enabled for Site** on multi-site installs.
- Fixed disabled Matrix blocks being imported as enabled.
- Fixed disabled Neo blocks and Super Table rows being left out of exports, and being deleted from the install you import into when anything else in the same element changed. Both installs need this version, and export files from earlier versions still import as they did.
- Fixed an error when exporting Commerce products on Commerce 5.4 and later, and variants being ignored when importing a product. New, changed, disabled and removed variants are now imported with their prices, categories, inventory settings and custom fields, and the import review shows them. An import stops if a variant’s SKU is already used by another product. Both installs need this version. Stock levels aren’t imported, and export files from earlier versions leave any variants they don’t have as they are.
- Fixed relations to disabled, scheduled and expired elements being left out of exports, and being removed from the install you import into when anything else in the same element changed.
- Fixed an error when importing elements with Super Table rows, and row titles being left out of exports.
- Fixed new elements being imported at the top level of their structure when their parent is disabled.
- Fixed an error when viewing an element’s details in the import review on Craft 5.9 and later with Dev Mode on.
- Fixed the import review not showing the incoming Matrix blocks and Super Table rows of an element, including those nested in other blocks and on Commerce variants.
- Fixed the import review not marking what changed for elements with a Neo field.
- Fixed elements being saved when reviewing an import for elements with a Content Block field.
- Fixed Zen being unable to install or update on PHP 8.2 and 8.3 with Composer’s default settings, as Composer blocks a package that Zen’s text comparison library needed. Zen no longer uses that library, and the import review shows text changes as before.

## 2.0.18 - 2026-11-30

### Fixed
- Fixed a high-severity cross-site scripting vulnerability.

## 2.0.17 - 2026-11-29

### Changed
- Updated Vue to 3.5.42 in the control panel.

## 2.0.16 - 2026-11-05

### Changed
- Importing and exporting now requires a control panel request and permission to access Zen.

### Fixed
- Fixed an access control vulnerability.
- Fixed excluded elements still being imported when an import runs directly instead of through the queue.
- Fixed the import preview comparing a multi-site element against another site’s content.
- Fixed failed import jobs reporting the full stack trace as their error message.
- Fixed export counts including entries from other sections when an entry type is shared between sections.

## 2.0.15 - 2026-10-17

### Fixed
- Fixed element queries being incorrectly identified when serializing Matrix fields.

## 2.0.14 - 2026-10-15

### Changed
- Updated Craft API usage to avoid deprecated calls.

## 2.0.13 - 2026-10-07

### Changed
- Require Verbb Base 3.0.20 or later so shared control-panel layouts use the current asset bundle namespace. ([verbb-base#3](https://github.com/verbb/verbb-base/issues/3))

## 2.0.12 - 2026-10-02

### Changed
- Updated the required version of `verbb/base` to 3.0.19.

## 2.0.11 - 2026-09-30

### Changed
- Route plugin settings through the plugin’s authorized settings controller.

## 2.0.10 - 2026-09-14

### Changed
- Updated documentation for clearer, more consistent guidance.
- Clarified optional PHP configuration with focused examples and linkable setting details.

## 2.0.9 - 2026-09-13

### Changed
- Normalize plugin settings.

## 2.0.8 - 2026-03-03

### Added
- Add support for Entry Singles.

## 2.0.7 - 2026-01-23

### Fixed
- Fix an error when exporting and field layout fields cannot be found.
- Fix Matrix field exports containing unnecessary data.
- Fix diffs for Matrix blocks including unused attributes (Post Date, etc).
- Fix Matrix fields showing field edit controls when using the preview.
- Fix Matrix fields in non-blocks view mode showing incorrectly in the change preview.

## 2.0.6 - 2025-07-18

### Fixed
- Fix infinite nesting issues.
- Fix Matrix field block handling.
- Fix collapsed Neo block rendering.
- Fix invalid data for Matrix/Neo/Super Table fields when normalizing.
- Fix a recursion error when exporting elements with element select (relationship) fields.
- Fix handling of Matrix fields and Entries.

## 2.0.5 - 2025-05-01

### Added
- Add extra log info to failed element change state.

### Changed
- Update `ArrayHelper` class to use `verbb-base`.

### Fixed
- Fix an error when importing/exporting Hyper fields.
- Fix Super Table exporting.

## 2.0.4 - 2025-03-05

### Fixed
- Fix some Craft 5+ compatibility issues for Import interface.

## 2.0.3 - 2025-02-02

### Fixed
- Update error messages from ajax responses.

## 2.0.2 - 2025-01-10

### Added
- Add support for streams on delete and restore actions. (thanks @FabianRutishauser).

## 2.0.1 - 2024-09-07

### Added
- Add configurable backup option to review step before importing.
- Add Craft Teams support for permissions.

### Changed
- Update English translations.
- Update Product element handling for Commerce 5.x.
- Improve error messaging.

### Fixed
- Fix an error in Safari when viewing the export form interface.
- Fix Craft 5 visual issues.
- Fix a Craft 5 compatibility error.
- Fix an error when importing Matrix fields.
- Fix error handling for Entries where the section/entry type/author could not be found due to missing project config settings (these objects not - on the destination install).

## 2.0.0 - 2024-05-18

### Added
- Add support for Hyper fields

### Changed
- Now requires PHP `8.2.0+`.
- Now requires Craft `5.0.0+`.

### Fixed
- Fix some fields like Hyper and Vizy not showing in preview correctly.
- Fix display of importing deleted elements.
- Fix deleted/restored elements not exporting correctly.
- Fix an error when importing users and permissions.
- Fix some errors when importing assets where folders or file cannot be found.
- Fix an error when trying to preview an element with no parent.
- Fix an error for non-English sites.

## 1.0.7 - 2025-05-01

### Fixed
- Fix an error in Craft 4.15+.

## 1.0.6 - 2025-02-02

### Fixed
- Update error messages from ajax responses.

## 1.0.5 - 2024-09-07

### Added
- Add configurable backup option to review step before importing.

### Changed
- Update English translations.

### Fixed
- Fix an error in Safari when viewing the export form interface.

## 1.0.4 - 2024-03-18

### Added
- Add support for Hyper fields

### Fixed
- Fix some fields like Hyper and Vizy not showing in preview correctly.
- Fix display of importing deleted elements.
- Fix deleted/restored elements not exporting correctly.
- Fix an error when importing users and permissions.
- Fix some errors when importing assets where folders or file cannot be found.
- Fix an error when trying to preview an element with no parent.
- Fix an error for non-English sites.

## 1.0.3 - 2024-03-04

### Fixed
- Fix order of operations when uninstalling the plugin.

## 1.0.2 - 2023-12-08

### Added
- Add support for Event plugin Events/Tickets.

### Fixed
- Fix Neo field exports.
- Fix export dates not working correctly for non-US-based locales.

## 1.0.1 - 2023-11-05

### Fixed
- Fix an error installing on Postgres installs.
- Fix disabled dropdown values in preview, due to selectize.

## 1.0.0 - 2023-09-19

### Added
- Initial release
