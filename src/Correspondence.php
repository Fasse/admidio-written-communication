<?php

namespace AdmidioPlugin\WrittenCommunication;

use Admidio\Documents\Service\DocumentsService;
use Admidio\Infrastructure\Exception;
use Admidio\Infrastructure\Language;
use Admidio\Infrastructure\Plugins\LegacyConfig;
use Admidio\Infrastructure\Plugins\Plugin;
use Admidio\Infrastructure\Plugins\PluginRegistry;
use Admidio\Infrastructure\Utils\StringUtils;
use Admidio\Roles\Entity\Membership;
use Admidio\Users\Entity\User;

/**
 * Resolves plugin access, available templates, and recipient data for the current organization.
 */
final class Correspondence
{
    public const ID = 'written-communication';
    public const PREVIOUS_ID = 'written_communications';
    public const TEMPLATE_FOLDER_SETTING = 'written_communication_template_folder_uuid';

    /**
     * Require an authenticated user with access to the enabled plugin.
     * @return Plugin The plugin whose settings apply to the current organization.
     * @throws Exception If the plugin is unavailable or access is denied.
     */
    public static function requireAccess(): Plugin
    {
        global $gCurrentOrgId, $gCurrentUser, $gDb, $gValidLogin;

        $plugin = PluginRegistry::get(self::ID);
        if (!$gValidLogin || $plugin === null || !PluginRegistry::isEnabled(self::ID)) {
            throw new Exception('SYS_NO_RIGHTS');
        }

        $settings = $plugin->getSettingValues();
        if (!$settings['written_communication_restrict_roles']) {
            return $plugin;
        }
        $roles = RoleSelection::configured($settings, RoleSelection::available($gDb, $gCurrentOrgId));
        if (array_intersect(array_column($roles, 'rol_id'), $gCurrentUser->getRoleMemberships()) !== array()) {
            return $plugin;
        }
        throw new Exception('SYS_NO_RIGHTS');
    }

    /**
     * Get the shared template directory relative to the Admidio installation root.
     * @return string The directory path including the configured data directory.
     */
    public static function sharedTemplateDirectory(): string
    {
        return FOLDER_DATA . '/' . self::ID;
    }

    /**
     * Find templates from the existing sources and the configured documents folder.
     * @return array<string,string> Template IDs mapped to absolute file paths.
     * @throws Exception If the template settings, folders or files cannot be read.
     */
    public static function templates(): array
    {
        global $gDb, $gCurrentOrgId, $gCurrentOrganization;

        $folder = $gDb->queryPrepared(
            'SELECT child.fol_uuid
               FROM ' . TBL_FOLDERS . ' child
         INNER JOIN ' . TBL_FOLDERS . ' root ON root.fol_id = child.fol_fol_id_parent
              WHERE root.fol_fol_id_parent IS NULL AND root.fol_org_id = ? AND child.fol_name = ?
                AND root.fol_type = ? AND child.fol_type = ? AND child.fol_org_id = ?',
            array($gCurrentOrgId, 'MSWord_Templates', 'DOCUMENTS', 'DOCUMENTS', $gCurrentOrgId)
        )->fetchColumn();

        $documents = new DocumentsService($gDb);
        $templates = $folder === false ? array() : self::documentTemplates($documents, $folder);
        if ($templates === array()) {
            $sharedDirectory = ADMIDIO_PATH . self::sharedTemplateDirectory();
            $sources = array($sharedDirectory);
            $shortname = (string)$gCurrentOrganization->getValue('org_shortname', 'database');
            if (StringUtils::strValidCharacters($shortname, 'noSpecialChar') && !in_array($shortname, array('.', '..'), true)
                && (DIRECTORY_SEPARATOR !== '\\' || !str_ends_with($shortname, '.'))) {
                array_unshift($sources, $sharedDirectory . '/' . $shortname);
            }

            foreach ($sources as $directory) {
                foreach (glob($directory . '/*') ?: array() as $path) {
                    if (is_file($path) && self::isTemplateFilename(basename($path))) {
                        $templates[hash('sha256', 'file:' . $path)] = $path;
                    }
                }
                if ($templates !== array()) {
                    break;
                }
            }
        }
        $pluginSettings = PluginRegistry::get(self::ID)?->getSettingValues() ?? array();
        $configuredFolder = $pluginSettings[self::TEMPLATE_FOLDER_SETTING] ?? '';
        if ($configuredFolder !== '' && $configuredFolder !== $folder) {
            $templates += self::documentTemplates($documents, $configuredFolder);
        }

        return $templates;
    }

    /**
     * Read eligible files directly inside a Documents & Files folder the current user can open.
     * @param DocumentsService $documents The service that checks organization ownership and folder visibility.
     * @param string $uuid The UUID of the folder containing the templates.
     * @return array<string,string> Template IDs mapped to absolute file paths.
     * @throws Exception If the folder or files cannot be read from the database.
     */
    private static function documentTemplates(DocumentsService $documents, string $uuid): array
    {
        $directory = $documents->findViewableFolder($uuid);
        if ($directory === null) {
            return array();
        }

        $templates = array();
        foreach ($directory->getFilesWithProperties() as $file) {
            if ($file['fil_exists'] && self::isTemplateFilename($file['fil_name'])) {
                $templates[hash('sha256', 'document:' . $file['fil_uuid'])] = $directory->getFullFolderPath() . '/' . $file['fil_name'];
            }
        }
        return $templates;
    }

    /**
     * Check the extension and exclude hidden files and Office lock files.
     * @param string $filename The base name of a candidate template.
     * @return bool Whether the file name is eligible for template lookup.
     */
    private static function isTemplateFilename(string $filename): bool
    {
        return !str_starts_with($filename, '~$') && !str_starts_with($filename, '.')
            && in_array(strtolower(pathinfo($filename, PATHINFO_EXTENSION)), array('docx', 'dotx', 'odt', 'ott'), true);
    }

    /**
     * List roles in scope whose membership lists and member profiles the current user may view.
     * @param bool $active True for active roles, or false for inactive roles.
     * @return array<int,string> Role IDs mapped to display labels.
     */
    public static function roles(bool $active): array
    {
        global $gDb, $gCurrentOrgId, $gCurrentUser;

        if (!$active && !$gCurrentUser->checkRolesRight('rol_assign_roles')) {
            return array();
        }

        $roles = array();
        $rows = $gDb->queryPrepared(
            'SELECT rol_id, rol_name, cat_name
               FROM ' . TBL_ROLES . '
         INNER JOIN ' . TBL_CATEGORIES . ' ON cat_id = rol_cat_id
              WHERE (cat_org_id = ? OR cat_org_id IS NULL) AND rol_valid = ' . ($active ? 'true' : 'false') . '
           ORDER BY cat_sequence, rol_name',
            array($gCurrentOrgId)
        );
        while ($role = $rows->fetch()) {
            $id = (int)$role['rol_id'];
            if ($gCurrentUser->hasRightViewRole($id) && $gCurrentUser->hasRightViewProfiles($id)) {
                $categoryName = Language::translateIfTranslationStrId($role['cat_name']);
                $roleName = Language::translateIfTranslationStrId($role['rol_name']);
                $roles[$id] = html_entity_decode($categoryName . ' – ' . $roleName, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }
        return $roles;
    }

    /**
     * Check the current organization's list export policy for the current user.
     * @return bool Whether role-based letters may be downloaded.
     */
    public static function canExportRoleRecipients(): bool
    {
        global $gCurrentUser, $gSettingsManager;

        return match ($gSettingsManager->getInt('groups_roles_export')) {
            1 => true,
            2 => $gCurrentUser->checkRolesRight('rol_edit_user'),
            default => false
        };
    }

    /**
     * Read a profile field as plain text if the current user may view it.
     * @param User $user The recipient whose profile is being read.
     * @param string $field The internal profile field name.
     * @return string The visible field value, or an empty string if unavailable.
     */
    public static function profileValue(User $user, string $field): string
    {
        global $gCurrentUser, $gProfileFields;

        if (!$gProfileFields->getProperty($field, 'usf_id') || !$gCurrentUser->allowedViewProfileField($user, $field)) {
            return '';
        }
        return htmlspecialchars_decode((string)$user->getValue($field), ENT_QUOTES | ENT_HTML5);
    }

    /**
     * Build authorized recipient values in print order for one role.
     * @param int $role The selected role ID.
     * @param int $status The membership filter (0 for active, 1 for former, and 2 for both).
     * @param bool $activeRole Whether the selected role itself must be active.
     * @param array<string,string> $fields Custom placeholder names mapped to internal profile field names.
     * @param string $sortField The internal name of a numeric profile field, or an empty string to sort by name.
     * @return list<array<string,string>> One map of placeholder values per recipient.
     * @throws Exception If export is denied, the filter is invalid, or no recipients match.
     */
    public static function recipients(int $role, int $status, bool $activeRole, array $fields, string $sortField): array
    {
        global $gDb, $gProfileFields, $gCurrentUser;

        if (!self::canExportRoleRecipients() || !isset(self::roles($activeRole)[$role])) {
            throw new Exception('SYS_NO_RIGHTS');
        }
        if ($status !== 0 && !$gCurrentUser->hasRightViewFormerRolesMembers($role)) {
            throw new Exception('SYS_NO_RIGHTS');
        }
        $active = Membership::getSqlValidCondition(null, 'm');
        $current = Membership::getSqlValidCondition(null, 'current_membership');
        [$condition, $params] = match ($status) {
            0 => array($active['sql'], $active['params']),
            1 => array('m.mem_end <= ? AND NOT EXISTS (
                            SELECT 1 FROM ' . TBL_MEMBERS . ' current_membership
                             WHERE current_membership.mem_rol_id = m.mem_rol_id
                               AND current_membership.mem_usr_id = m.mem_usr_id
                               AND ' . $current['sql'] . ')', array(DATE_NOW, ...$current['params'])),
            2 => array('m.mem_begin <= ?', array(DATE_NOW)),
            default => throw new Exception('SYS_INVALID_PAGE_VIEW')
        };
        $rows = $gDb->queryPrepared(
            'SELECT DISTINCT usr_id
               FROM ' . TBL_MEMBERS . ' m
         INNER JOIN ' . TBL_USERS . ' ON usr_id = m.mem_usr_id
              WHERE m.mem_rol_id = ? AND usr_valid = true AND ' . $condition,
            array($role, ...$params)
        );

        $recipients = array();
        while ($row = $rows->fetch()) {
            $user = new User($gDb, $gProfileFields, (int)$row['usr_id']);
            $firstName = self::profileValue($user, 'FIRST_NAME');
            $lastName = self::profileValue($user, 'LAST_NAME');
            $values = array(
                'Recipient_Organization' => '',
                'Recipient_Name' => trim($firstName . ' ' . $lastName),
                'Recipient_Street' => self::profileValue($user, 'STREET'),
                'Recipient_Postcode' => self::profileValue($user, 'POSTCODE'),
                'Recipient_City' => self::profileValue($user, 'CITY')
            );
            foreach ($fields as $placeholder => $field) {
                $values[$placeholder] = self::profileValue($user, strtoupper($field));
            }
            $sequence = $sortField === '' ? '' : self::profileValue($user, strtoupper($sortField));
            $recipients[] = array('order' => array((float)$sequence, $lastName, $firstName), 'values' => $values);
        }
        if ($recipients === array()) {
            throw new Exception('PLG_WC_NO_RECIPIENTS');
        }
        usort($recipients, static fn (array $a, array $b): int => $a['order'] <=> $b['order']);
        return array_column($recipients, 'values');
    }

    /**
     * Load local configuration for the current and previous plugin IDs.
     * @return array<string,mixed> Legacy variables, with current plugin values taking precedence.
     */
    public static function legacySettings(): array
    {
        return array_replace(LegacyConfig::read(self::PREVIOUS_ID), LegacyConfig::read(self::ID));
    }

    /**
     * Read the custom placeholder maps from local configuration, where long text can be stored.
     * @return array{array<string,string>, array<string,string>} Profile field mappings followed by fixed text values.
     */
    public static function placeholderSettings(): array
    {
        $legacy = self::legacySettings();
        return array(
            (array)($legacy['plg_wc_arrCustomProfileFields'] ?? array()) + array('UserEmail' => 'EMAIL'),
            (array)($legacy['plg_wc_arrCustomText'] ?? array())
        );
    }
}
