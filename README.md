# Written Communications for Admidio

Create individual letters and form letters in Word format from DOCX templates.

## Installation

Requires Admidio 6 and PHP 8.2 or newer. Upload the plugin ZIP in the Admidio plugin manager, or copy the `written-communication` directory into `plugins/` and install it from the list of available plugins. Enable it for the organization. The manager adds the page to **Extensions** and provides the plugin settings.

## Settings and upgrade

The plugin manager controls role restrictions and the optional numeric printing order. Enter the allowed role names separated by commas and enable the restriction to apply them. Enter the internal name of a numeric profile field to sort form letters by its value, followed by last name and first name. Form letters use the current user's role, former membership and profile field permissions.

When the manager replaces a legacy plugin, its installation imports `$plg_wc_roleAccess`, `$plg_wc_roleArray` and `$plg_wc_printingSequenceFieldName` from the old configuration. If the earlier Admidio 6 package with ID `written_communications` was installed, the new installation copies its three saved settings for each organization. Enable the new ID and use its new menu entry. The old component and its files can be removed separately after checking the new installation. Copy any local placeholder configuration to the new plugin's `config.legacy.php` before removing the old plugin.

Custom profile and text placeholders remain in the local PHP configuration. When the manager carries the file forward as `config.legacy.php`, the plugin uses that file. For a fresh installation, copy `config_sample.php` to `config.legacy.php` to keep custom placeholders across ZIP updates. Back up the local configuration before removing the plugin.

## Word templates

Use the supplied DOCX examples in `docx-templates/`, or create a folder named `MSWord_Templates` directly under the organization's **Documents & Files** root and upload your DOCX templates there. When that folder exists, it supplies the templates according to its folder and file permissions.

Copy the required placeholders from one of the demo templates. Put `${Communication}` in its own paragraph for formatted text. Placeholders such as `${UserEmail}` can be linked to internal profile field names in the local configuration. Text placeholders can be used for reusable content such as a closing line.
