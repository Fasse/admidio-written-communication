<?php

namespace AdmidioPlugin\WrittenCommunication\Service;

use Admidio\Infrastructure\Database;
use Admidio\Infrastructure\Exception;
use Admidio\Infrastructure\Utils\FileSystemUtils;
use Admidio\Organizations\Entity\Organization;
use AdmidioPlugin\WrittenCommunication\Correspondence;
use AdmidioPlugin\WrittenCommunication\RoleSelection;

/**
 * Provides PHP steps dispatched by Admidio's plugin installation and update scripts.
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
     * Create the shared template directory and copy missing bundled examples.
     * @throws Exception If an example cannot be read or written.
     * @throws \RuntimeException If the shared directory cannot be created.
     * @throws \UnexpectedValueException If the filesystem helper rejects the directory path.
     */
    public static function installExampleTemplates(): void
    {
        $directory = ADMIDIO_PATH . Correspondence::sharedTemplateDirectory();
        FileSystemUtils::createDirectoryIfNotExists($directory);

        $sourceDirectory = dirname(__DIR__, 2) . '/letter-templates';
        foreach (array('example-letter-de.dotx', 'example-letter-de.ott', 'example-letter-en.dotx', 'example-letter-en.ott') as $filename) {
            $destination = $directory . '/' . $filename;
            if (file_exists($destination) || is_link($destination)) {
                continue;
            }

            $contents = @file_get_contents($sourceDirectory . '/' . $filename);
            if ($contents === false) {
                throw new Exception('SYS_FILE_NOT_EXIST');
            }

            // Exclusive creation also preserves a file added between the existence check and this write.
            $file = @fopen($destination, 'xb');
            if ($file === false) {
                clearstatcache(true, $destination);
                if (file_exists($destination) || is_link($destination)) {
                    continue;
                }
                throw new Exception('SYS_FILE_NOT_CREATED', array($filename));
            }

            $bytesWritten = @fwrite($file, $contents);
            $closed = @fclose($file);
            if ($bytesWritten !== strlen($contents) || !$closed) {
                unlink($destination);
                throw new Exception('SYS_FILE_NOT_CREATED', array($filename));
            }
        }
    }
}
