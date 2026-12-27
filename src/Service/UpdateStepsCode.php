<?php

namespace AdmidioPlugin\WrittenCommunication\Service;

use Admidio\Infrastructure\Database;
use Admidio\Infrastructure\Exception;
use Admidio\Organizations\Entity\Organization;
use AdmidioPlugin\WrittenCommunication\Correspondence;
use AdmidioPlugin\WrittenCommunication\RoleSelection;

/**
 * Provides PHP steps dispatched by Admidio's versioned plugin migrations.
 */
final class UpdateStepsCode
{
    private static Database $db;

    /**
     * Set the Admidio database connection supplied by the script runner.
     * @param Database $database The connection used by the migration steps.
     */
    public static function setDatabase(Database $database): void
    {
        self::$db = $database;
    }

    /**
     * Import legacy configuration and settings from the previous plugin ID for each organization.
     */
    public static function importLegacySettings(): void
    {
        global $gSettingsManager;

        // Keep the carried file available for the custom placeholder maps.
        $legacy = Correspondence::legacySettings();
        $defaults = array(
            'restrict_roles' => isset($legacy['plg_wc_roleAccess']) ? (int)(bool)$legacy['plg_wc_roleAccess'] : null,
            'roles' => isset($legacy['plg_wc_roleArray']) ? array_values((array)$legacy['plg_wc_roleArray'])
                : (!empty($legacy['plg_wc_roleAccess']) ? array('Administrator') : null),
            'sort_field' => $legacy['plg_wc_printingSequenceFieldName'] ?? null
        );

        $organizations = self::$db->queryPrepared('SELECT org_id FROM ' . TBL_ORGANIZATIONS)->fetchAll(\PDO::FETCH_COLUMN);
        foreach ($organizations as $organizationId) {
            $organization = new Organization(self::$db, (int)$organizationId);
            $settings = $organization->getSettingsManager();
            $values = array();
            foreach ($defaults as $suffix => $default) {
                $previousName = Correspondence::PREVIOUS_ID . '_' . $suffix;
                $value = $settings->has($previousName) ? $settings->getString($previousName) : $default;
                if ($suffix === 'roles' && $value !== null) {
                    $names = is_array($value) ? $value : explode(',', $value);
                    $roles = RoleSelection::resolve($names, RoleSelection::available(self::$db, (int)$organizationId), true);
                    $values[RoleSelection::SETTING] = array_column($roles, 'rol_id');
                } elseif ($value !== null) {
                    $values['written_communication_' . $suffix] = is_array($value) ? $value : (string)$value;
                }
            }
            if ($values !== array()) {
                $settings->setMulti($values);
            }
        }
        $gSettingsManager?->resetAll();
    }

    /**
     * Populate the dedicated role-ID setting from resolvable selections in the previous setting.
     */
    public static function migrateRoleIds(): void
    {
        global $gSettingsManager;

        $organizations = self::$db->queryPrepared('SELECT org_id FROM ' . TBL_ORGANIZATIONS)->fetchAll(\PDO::FETCH_COLUMN);
        foreach ($organizations as $organizationId) {
            $organization = new Organization(self::$db, (int)$organizationId);
            $settings = $organization->getSettingsManager();
            if (!$settings->has(RoleSelection::LEGACY_SETTING)
                || ($settings->has(RoleSelection::SETTING)
                    && $settings->getString(RoleSelection::SETTING) !== implode(',', RoleSelection::LEGACY_DEFAULT))) {
                continue;
            }

            $roles = RoleSelection::resolve(explode(',', $settings->getString(RoleSelection::LEGACY_SETTING)),
                RoleSelection::available(self::$db, (int)$organizationId));
            $settings->set(RoleSelection::SETTING, array_column($roles, 'rol_id'));
        }
        $gSettingsManager?->resetAll();
    }

    /**
     * Rename the former template directory, preserving its files and organization subfolders.
     * @throws Exception If the destination already exists or the directory cannot be renamed.
     */
    public static function renameTemplateDirectory(): void
    {
        $oldDirectory = FOLDER_DATA . '/written-communications';
        $source = ADMIDIO_PATH . $oldDirectory;
        if (!file_exists($source) && !is_link($source)) {
            return;
        }

        $newDirectory = Correspondence::sharedTemplateDirectory();
        $destination = ADMIDIO_PATH . $newDirectory;
        if (file_exists($destination) || is_link($destination)) {
            throw new Exception('SYS_FOLDER_EXISTS', array($newDirectory));
        }
        if (!is_dir($source) || is_link($source) || !@rename($source, $destination)) {
            throw new Exception('SYS_FOLDER_RENAME_ERROR', array($oldDirectory));
        }
    }

    /**
     * Set the template folder for organizations that used the legacy folder and have no selection yet.
     */
    public static function migrateTemplateFolder(): void
    {
        global $gSettingsManager;

        $folders = self::$db->queryPrepared(
            'SELECT child.fol_org_id, child.fol_uuid
               FROM ' . TBL_FOLDERS . ' child
         INNER JOIN ' . TBL_FOLDERS . ' root ON root.fol_id = child.fol_fol_id_parent
                                          AND root.fol_org_id = child.fol_org_id
              WHERE root.fol_fol_id_parent IS NULL
                AND root.fol_type = ? AND child.fol_type = ? AND child.fol_name = ?
           ORDER BY child.fol_id',
            array('DOCUMENTS', 'DOCUMENTS', 'MSWord_Templates')
        )->fetchAll();

        $name = Correspondence::TEMPLATE_FOLDER_SETTING;
        foreach ($folders as $folder) {
            $organization = new Organization(self::$db, (int)$folder['fol_org_id']);
            $settings = $organization->getSettingsManager();
            if (!$settings->has($name) || $settings->getString($name) === '') {
                $settings->set($name, $folder['fol_uuid']);
            }
        }
        $gSettingsManager?->resetAll();
    }
}
