<?php

namespace AdmidioPlugin\WrittenCommunication;

use Admidio\Infrastructure\Database;
use Admidio\Infrastructure\Language;

/**
 * Resolves role allowlists against the current organization's active roles.
 */
final class RoleSelection
{
    public const SETTING = 'written_communication_role_ids';
    public const LEGACY_SETTING = 'written_communication_roles';
    // Distinguish an existing installation from an administrator explicitly clearing the new selection.
    public const LEGACY_DEFAULT = array('legacy');

    /**
     * Read the active roles available to an organization's settings form.
     * @param Database $database The Admidio database connection.
     * @param int $organizationId The organization whose roles are in scope.
     * @return list<array{rol_id:int|string, rol_name:string, cat_name:string}> Active organization and shared roles.
     */
    public static function available(Database $database, int $organizationId): array
    {
        return $database->queryPrepared(
            'SELECT rol_id, rol_name, cat_name
               FROM ' . TBL_ROLES . '
         INNER JOIN ' . TBL_CATEGORIES . ' ON cat_id = rol_cat_id
              WHERE rol_valid = true AND (cat_org_id = ? OR cat_org_id IS NULL)
           ORDER BY cat_sequence, rol_name',
            array($organizationId)
        )->fetchAll();
    }

    /**
     * Get the roles selected in the dedicated ID setting or its legacy fallback.
     * @param array<string,mixed> $settings The plugin settings for the current organization.
     * @param list<array{rol_id:int|string, rol_name:string, cat_name:string}> $roles Available role records.
     * @return list<array{rol_id:int|string, rol_name:string, cat_name:string}> The resolved role records.
     */
    public static function configured(array $settings, array $roles): array
    {
        if ($settings[self::SETTING] === self::LEGACY_DEFAULT) {
            return self::resolve($settings[self::LEGACY_SETTING], $roles);
        }

        return array_values(array_intersect_key(array_column($roles, null, 'rol_id'), array_flip($settings[self::SETTING])));
    }

    /**
     * Resolve older role selections and exclude ambiguous values.
     * @param list<int|string> $selection The saved role values.
     * @param list<array{rol_id:int|string, rol_name:string, cat_name?:string}> $roles Candidate role records.
     * @param bool $legacyNamesOnly Whether the source is known to contain role names, including numeric names.
     * @return list<array{rol_id:int|string, rol_name:string, cat_name?:string}> The resolved role records without duplicates.
     */
    public static function resolve(array $selection, array $roles, bool $legacyNamesOnly = false): array
    {
        $byId = array_column($roles, null, 'rol_id');
        $byName = array();
        foreach ($roles as $role) {
            $byName[$role['rol_name']][] = $role;
        }

        $resolved = array();
        foreach ($selection as $value) {
            $value = trim((string)$value);
            if ($value === '') {
                continue;
            }
            if (!$legacyNamesOnly && ctype_digit($value)) {
                $matches = $byName[$value] ?? array();
                $role = $byId[$value] ?? null;
                if ($matches !== array() && (count($matches) !== 1 || $matches[0] !== $role)) {
                    $role = null;
                }
            } else {
                $matches = $byName[$value] ?? array();
                if ($matches === array()) {
                    $candidates = Language::getTranslationCandidates($value, array('SYS_ADMINISTRATOR', 'SYS_MEMBER', 'INS_BOARD'));
                    // The old default was stored in English, independently of the organization language.
                    if ($value === 'Administrator') {
                        $candidates[] = 'SYS_ADMINISTRATOR';
                    }
                    foreach (array_unique($candidates) as $candidate) {
                        $matches = array_merge($matches, $byName[$candidate] ?? array());
                    }
                }
                $role = count($matches) === 1 ? $matches[0] : null;
            }
            if ($role !== null) {
                $resolved[$role['rol_id']] = $role;
            }
        }
        return array_values($resolved);
    }
}
