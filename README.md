# Written Communications for Admidio

Create individual letters and form letters from Word or OpenDocument files. DOCX and DOTX inputs generate DOCX files. ODT and OTT inputs generate ODT files.

This plugin continues development of the original [Written Communications plugin by Thomas-RCV](https://github.com/thomas-rcv/admidio-written_communications).

## Installation

Requires Admidio 6.0 and PHP 8.2 or newer. Upload the plugin ZIP in the Admidio plugin manager, or copy the `written-communication` directory into `plugins/` and install it from the list of available plugins. Enable it for the organization. The manager adds the page to **Extensions** and provides the plugin settings.

Open the letter form from **Extensions** or at `plugins/written-communication/modules/index.php`. The form submits to `modules/download.php` through the plugin URL provided by Admidio. Update any bookmarks or custom menu entries pointing to the former PHP files in the plugin root.

## Settings and upgrade

The plugin manager controls role restrictions and the optional numeric printing order. Select the allowed roles and enable the restriction to apply them. The plugin stores role IDs separately from legacy selections. An empty selection with the restriction enabled denies access. Enter the internal name of a numeric profile field to sort form letters by its value, followed by last name and first name. Form letters use the organization's **Export lists** setting and the current user's role, former membership and profile field permissions. Manual letters are available independently of the export setting.

When the manager replaces a legacy plugin, its installation imports `$plg_wc_roleAccess`, `$plg_wc_roleArray` and `$plg_wc_printingSequenceFieldName` from the old configuration. If the earlier Admidio 6 package with ID `written_communications` was installed, the new installation copies its three saved settings for each organization. Enable the new ID and use its new menu entry. The old component and its files can be removed separately after checking the new installation. Copy any local placeholder configuration to the new plugin's `config.legacy.php` before removing the old plugin.

Existing settings are resolved per organization. If version 5.0.0 is already installed, review and save its settings in each organization to persist the role IDs. Where a legacy number matches both a role name and an unrelated role ID, select the intended role explicitly.

## Letter templates

On Admidio versions that support `db_scripts/install.php`, installing the plugin creates `adm_my_files/written-communication/` and copies the bundled DOTX and OTT examples whose filenames are free. You can edit those copies or create a template in Word or LibreOffice Writer. Older Core versions can still use the bundled examples directly.

Put shared templates directly in `adm_my_files/written-communication/`. For templates specific to one organization, create a subfolder named exactly like its Admidio short name, including capitalization. For example, for an organization with the short name `VereinA`, put the files in `adm_my_files/written-communication/VereinA/`.

The update to 5.0.1 renames `adm_my_files/written-communications/` to `adm_my_files/written-communication/`. If both directories exist, the update stops. Move the templates you want to keep into `written-communication`, move the old directory out of `adm_my_files`, then retry the update.

The letter form uses the following sources in order.

1. The organization's `MSWord_Templates` folder under **Documents & Files**, when it contains supported files the current user can access. Its folder and file permissions apply.
2. The current organization's short-name subfolder, when it contains supported files.
3. The shared folder, when it contains supported files directly in that folder.

In the plugin settings, choose a **Template folder in Documents & Files** to add another source for the organization. The selector shows the paths of folders you can open. The letter form adds supported files directly in the selected folder and checks folder and file permissions for each user. Choose **None** to clear the selection.

The bundled examples in `letter-templates/` are only used during installation. If no templates are available, place a template or a copy of a bundled example in `adm_my_files/written-communication/`.

To create a template, follow these steps.

1. Type or paste each placeholder as ordinary text in the document body. Include the dollar sign and braces, and match the capitalization exactly. For example, type `Subject: ${Subject}` to place the subject next to a fixed label.
2. Put `${Communication}` in its own paragraph to insert the formatted text from the letter editor. Use **Enter** before and after the placeholder to give it a dedicated paragraph.
3. Save the file as a Word template (`.dotx`) or an OpenDocument text template (`.ott`). You can also use a Word document (`.docx`) or an OpenDocument text document (`.odt`) as a template. Put the file in one of the directories above. To upload through Admidio, create `MSWord_Templates` directly under your organization's **Documents & Files** root and upload the file there.

Headers and footers can contain fixed content. Place placeholders in the document body, where the plugin performs replacements.

### Available placeholders

| Placeholder | Value inserted |
| --- | --- |
| `${Subject}` | Subject entered in the letter form |
| `${LetterDate}` | Date the letter is generated, in the configured Admidio date format |
| `${Communication}` | Letter text entered in the editor |
| `${Sender_Organization}` | Organization name entered in the letter form or taken from the current Admidio organization |
| `${Sender_Name}` | Sender's name |
| `${Sender_Street}` or `${Sender_Address}` | Sender's street address |
| `${Sender_Postcode}` | Sender's postal code |
| `${Sender_City}` | Sender's city |
| `${Recipient_Organization}` | Organization entered for a manual recipient. Empty for role members. |
| `${Recipient_Name}` | Recipient's name |
| `${Recipient_Street}` or `${Recipient_Address}` | Recipient's street address |
| `${Recipient_Postcode}` | Recipient's postal code |
| `${Recipient_City}` | Recipient's city |
| `${UserEmail}` | Recipient's visible `EMAIL` profile field by default. Use in templates for role members. |

### Custom placeholders

Create or update `config.legacy.php` in the plugin directory. The plugin also uses this file when the manager carries an existing configuration forward. Use the placeholder name without the dollar sign and braces as the array key.

```php
<?php

$plg_wc_arrCustomProfileFields = array('UserMobile' => 'MOBILE');
$plg_wc_arrCustomText = array('Closing' => 'Best wishes');
```

Insert `${UserMobile}` in the template to use the recipient's visible `MOBILE` profile field when generating letters for role members. You can also override the `UserEmail` mapping in `$plg_wc_arrCustomProfileFields`. Use `${Closing}` to insert the configured closing text. For text used by a single template, you can type it directly into the template. Back up the local configuration before removing the plugin.

## Composer dependencies and local ZIP builds

The plugin uses PHPWord from its own Composer lock file. For a source checkout, run this inside the plugin directory before generating documents:

```sh
composer install --no-dev --prefer-dist --optimize-autoloader
```

For a local installation test, build the ZIP from the plugin directory after installing those dependencies. Use a new output file so the archive cannot retain files from an earlier build:

```sh
package_dir=$(mktemp -d)
zip -qr "$package_dir/written-communication-5.1.0.zip" \
    plugin.json plugin.php composer.json composer.lock LICENSE README.md \
    db_scripts letter-templates languages modules src templates vendor \
    -x '*/.DS_Store' '*/~$*'
```

Admidio's built-in ZIP builder omits `vendor/`. The installer extracts the Composer dependencies from the ZIP built above, so the installation does not require Composer on the web server.

PHPWord 1.4 is licensed under LGPL-3.0-only. Confirm the licensing of the combined package with the maintainers before distributing it.
