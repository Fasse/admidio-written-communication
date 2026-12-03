<?php

namespace AdmidioPlugin\WrittenCommunication;

use Admidio\Infrastructure\Database;
use Admidio\Infrastructure\Language;

final class RoleSelection
{
    public const SETTING = 'written_communication_roles';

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

    /** Resolve role IDs and unambiguous legacy names in the current organization. */
    public static function resolve(array $selection, array $roles): array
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
            if (ctype_digit($value)) {
                $role = $byId[$value] ?? null;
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
