# Written Communications for Admidio

Create individual letters and form letters in Word format from DOCX templates.

## Installation

Requires Admidio 6 and PHP 8.2 or newer. Upload the plugin ZIP in the Admidio plugin manager, or copy the `written-communication` directory into `plugins/` and install it from the list of available plugins. Enable it for the organization. The manager adds the page to **Extensions** and provides the plugin settings.

Open the letter form from **Extensions** or at `plugins/written-communication/modules/index.php`. The form submits to `modules/download.php` through the plugin URL provided by Admidio. Update any bookmarks or custom menu entries pointing to the former PHP files in the plugin root.

## Settings and upgrade

The plugin manager controls role restrictions and the optional numeric printing order. Enter the allowed role names separated by commas and enable the restriction to apply them. Enter the internal name of a numeric profile field to sort form letters by its value, followed by last name and first name. Form letters use the current user's role, former membership and profile field permissions.

When the manager replaces a legacy plugin, its installation imports `$plg_wc_roleAccess`, `$plg_wc_roleArray` and `$plg_wc_printingSequenceFieldName` from the old configuration. If the earlier Admidio 6 package with ID `written_communications` was installed, the new installation copies its three saved settings for each organization. Enable the new ID and use its new menu entry. The old component and its files can be removed separately after checking the new installation. Copy any local placeholder configuration to the new plugin's `config.legacy.php` before removing the old plugin.

Custom profile and text placeholders remain in the local PHP configuration. When the manager carries the file forward as `config.legacy.php`, the plugin uses that file. For a fresh installation, copy `config_sample.php` to `config.legacy.php` to keep custom placeholders across ZIP updates. Back up the local configuration before removing the plugin.

## Word templates

Use the supplied DOCX examples in `docx-templates/`, or create a folder named `MSWord_Templates` directly under the organization's **Documents & Files** root and upload your DOCX templates there. When that folder exists, it supplies the templates according to its folder and file permissions.

Copy the required placeholders from one of the demo templates. Put `${Communication}` in its own paragraph for formatted text. `${UserEmail}` uses the recipient’s visible `EMAIL` profile field when generating letters for role members. Manually entered recipients have no linked profile. The local configuration can override the mapping or add other profile-field placeholders. Text placeholders can be used for reusable content such as a closing line.

## Composer dependencies and local ZIP builds

The plugin uses PHPWord from its own Composer lock file. For a source checkout, run this inside the plugin directory before generating documents:

```sh
composer install --no-dev --prefer-dist --optimize-autoloader
```

For a local installation test, build the ZIP from the plugin directory after installing those dependencies. Use a new output file so the archive cannot retain files from an earlier build:

```sh
package_dir=$(mktemp -d)
zip -qr "$package_dir/written-communication-5.0.0.zip" \
    plugin.json plugin.php composer.json composer.lock LICENSE README.md \
    config_sample.php db_scripts docx-templates languages modules src templates vendor \
    -x '*/.DS_Store' '*/~$*.docx'
```

Admidio's built-in ZIP builder omits `vendor/`. The installer extracts the Composer dependencies from the ZIP built above, so the installation does not require Composer on the web server.

PHPWord 1.4 is licensed under LGPL-3.0-only. Confirm the licensing of the combined package with the maintainers before distributing it.
