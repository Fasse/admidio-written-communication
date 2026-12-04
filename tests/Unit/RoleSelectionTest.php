<?php

namespace AdmidioPlugin\WrittenCommunication\Tests;

use AdmidioPlugin\WrittenCommunication\RoleSelection;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/RoleSelection.php';

/**
 * Checks role selection across current settings and legacy formats.
 */
final class RoleSelectionTest extends TestCase
{
    /**
     * Verify that an ambiguous legacy number cannot select an unrelated role ID.
     */
    public function testNumericLegacyNamesCannotGrantAccessToAnUnrelatedRole(): void
    {
        $roles = array(
            array('rol_id' => 12, 'rol_name' => 'General members'),
            array('rol_id' => 19, 'rol_name' => '12')
        );
        $settings = array(RoleSelection::LEGACY_SETTING => array('12'), RoleSelection::SETTING => RoleSelection::LEGACY_DEFAULT);

        self::assertSame(array(19), array_column(RoleSelection::resolve(array('12'), $roles, true), 'rol_id'));
        self::assertSame(array(), RoleSelection::configured($settings, $roles));

        $settings[RoleSelection::SETTING] = array('12');
        self::assertSame(array(12), array_column(RoleSelection::configured($settings, $roles), 'rol_id'));

        $settings[RoleSelection::LEGACY_SETTING] = array('19');
        $settings[RoleSelection::SETTING] = array();
        self::assertSame(array(), RoleSelection::configured($settings, $roles));
    }

    /**
     * Verify ID and legacy name resolution, including built-in role labels and duplicate handling.
     */
    public function testResolvesIdsAndUnambiguousLegacySelections(): void
    {
        $language = $GLOBALS['gL10n'] ?? null;
        /**
         * Supplies the built-in role label used by the legacy lookup.
         */
        $GLOBALS['gL10n'] = new class {
            /**
             * Translate the built-in administrator label for the role selection test.
             * @param string $key The translation key being resolved.
             * @return string The administrator label or the original key.
             */
            public function get(string $key): string
            {
                return $key === 'SYS_ADMINISTRATOR' ? 'Administrator' : $key;
            }
        };

        try {
            $roles = array(
                array('rol_id' => 1, 'rol_name' => 'SYS_ADMINISTRATOR'),
                array('rol_id' => 2, 'rol_name' => 'Renamed role'),
                array('rol_id' => 3, 'rol_name' => 'Shared name'),
                array('rol_id' => 4, 'rol_name' => 'Shared name')
            );

            $selection = array('Administrator', 'Renamed role', '2', '3', 'Shared name', 'Unknown', '99', '');
            self::assertSame(array(1, 2, 3), array_column(RoleSelection::resolve($selection, $roles), 'rol_id'));
        } finally {
            if ($language === null) {
                unset($GLOBALS['gL10n']);
            } else {
                $GLOBALS['gL10n'] = $language;
            }
        }
    }
}
