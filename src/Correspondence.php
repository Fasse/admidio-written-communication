<?php

namespace AdmidioPlugin\WrittenCommunication;

use Admidio\Documents\Entity\Folder;
use Admidio\Infrastructure\Exception;
use Admidio\Infrastructure\Language;
use Admidio\Infrastructure\Plugins\LegacyConfig;
use Admidio\Infrastructure\Plugins\Plugin;
use Admidio\Infrastructure\Plugins\PluginRegistry;
use Admidio\Infrastructure\Utils\StringUtils;
use Admidio\Roles\Entity\Membership;
use Admidio\Users\Entity\User;

final class Correspondence
{
    public const ID = 'written-communication';
    public const PREVIOUS_ID = 'written_communications';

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

    public static function sharedTemplateDirectory(): string
    {
        return FOLDER_DATA . '/written-communications';
    }

    /** Available template IDs and their absolute paths. */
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

        $templates = array();
        if ($folder !== false) {
            $directory = new Folder($gDb);
            try {
                $directory->getFolderForDownload($folder);
                foreach ($directory->getFilesWithProperties() as $file) {
                    if ($file['fil_exists'] && self::isTemplateFilename($file['fil_name'])) {
                        $templates[hash('sha256', 'document:' . $file['fil_uuid'])] = $directory->getFullFolderPath() . '/' . $file['fil_name'];
                    }
                }
            } catch (Exception $exception) {
                if (!in_array($exception->getTranslationId(), array('SYS_FOLDER_NO_RIGHTS', 'SYS_FOLDER_NOT_FOUND'), true)) {
                    throw $exception;
                }
            }
        }
        if ($templates === array()) {
            $sharedDirectory = ADMIDIO_PATH . self::sharedTemplateDirectory();
            $legacyDirectory = ADMIDIO_PATH . FOLDER_DATA . '/' . self::ID;
            $sources = array(array($sharedDirectory, $legacyDirectory));
            $shortname = (string)$gCurrentOrganization->getValue('org_shortname', 'database');
            if (StringUtils::strValidCharacters($shortname, 'noSpecialChar') && !in_array($shortname, array('.', '..'), true)
                && (DIRECTORY_SEPARATOR !== '\\' || !str_ends_with($shortname, '.'))) {
                array_unshift($sources, array($sharedDirectory . '/' . $shortname, $legacyDirectory . '/' . $shortname));
            }

            foreach ($sources as $directories) {
                $files = array();
                foreach ($directories as $directory) {
                    foreach (glob($directory . '/*') ?: array() as $path) {
                        $filename = basename($path);
                        if (is_file($path) && self::isTemplateFilename($filename)) {
                            $files[$filename] ??= $path;
                        }
                    }
                }
                if ($files !== array()) {
                    foreach ($files as $path) {
                        $templates[hash('sha256', 'file:' . $path)] = $path;
                    }
                    break;
                }
            }
        }
        return $templates;
    }

    private static function isTemplateFilename(string $filename): bool
    {
        return !str_starts_with($filename, '~$') && !str_starts_with($filename, '.')
            && in_array(strtolower(pathinfo($filename, PATHINFO_EXTENSION)), array('docx', 'dotx', 'odt', 'ott'), true);
    }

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

    public static function canExportRoleRecipients(): bool
    {
        global $gCurrentUser, $gSettingsManager;

        return match ($gSettingsManager->getInt('groups_roles_export')) {
            1 => true,
            2 => $gCurrentUser->checkRolesRight('rol_edit_user'),
            default => false
        };
    }

    public static function profileValue(User $user, string $field): string
    {
        global $gCurrentUser, $gProfileFields;

        if (!$gProfileFields->getProperty($field, 'usf_id') || !$gCurrentUser->allowedViewProfileField($user, $field)) {
            return '';
        }
        return htmlspecialchars_decode((string)$user->getValue($field), ENT_QUOTES | ENT_HTML5);
    }

    /** @return list<array<string,string>> */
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

    public static function legacySettings(): array
    {
        return array_replace(LegacyConfig::read(self::PREVIOUS_ID), LegacyConfig::read(self::ID));
    }

    /** The optional maps stay in the local configuration because their text can exceed a preference's length. */
    public static function placeholderSettings(): array
    {
        $legacy = self::legacySettings();
        return array(
            (array)($legacy['plg_wc_arrCustomProfileFields'] ?? array()) + array('UserEmail' => 'EMAIL'),
            (array)($legacy['plg_wc_arrCustomText'] ?? array())
        );
    }
}
