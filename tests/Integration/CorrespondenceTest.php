<?php

namespace AdmidioPlugin\WrittenCommunication\Tests;

use Admidio\Documents\Entity\Folder;
use Admidio\Infrastructure\Exception;
use Admidio\Infrastructure\Plugins\Plugin;
use Admidio\Tests\Support\AdmidioTestFixture;
use Admidio\Tests\Support\DatabaseTestCase;
use Admidio\Tests\Support\PermissionContext;
use Admidio\Users\Entity\User;
use AdmidioPlugin\WrittenCommunication\Correspondence;
use AdmidioPlugin\WrittenCommunication\RoleSelection;
use AdmidioPlugin\WrittenCommunication\Service\UpdateStepsCode;
use DateTimeImmutable;

require_once dirname(__DIR__, 2) . '/src/Correspondence.php';
require_once dirname(__DIR__, 2) . '/src/RoleSelection.php';
require_once dirname(__DIR__, 2) . '/src/Service/UpdateStepsCode.php';

final class CorrespondenceTest extends DatabaseTestCase
{
    use PermissionContext;

    public function testLegacyImportStoresTheIdOfTheRoleWithTheNumericName(): void
    {
        $orgId = $GLOBALS['gCurrentOrgId'];
        $fixture = new AdmidioTestFixture($this->getDatabase());
        $unrelated = $fixture->createAndSaveRole('General letters', $orgId)['rol_id'];
        $legacy = $fixture->createAndSaveRole((string)$unrelated, $orgId)['rol_id'];
        $settings = $GLOBALS['gSettingsManager'];
        $settings->set(Correspondence::PREVIOUS_ID . '_roles', (string)$unrelated);

        UpdateStepsCode::setDatabase($this->getDatabase());
        UpdateStepsCode::importLegacySettings();
        UpdateStepsCode::migrateRoleIds();

        self::assertSame((string)$legacy, $settings->getString(RoleSelection::SETTING));
        $plugin = Plugin::read(dirname(__DIR__, 2));
        $selected = RoleSelection::configured($plugin->getSettingValues(), RoleSelection::available($this->getDatabase(), $orgId));
        self::assertSame(array($legacy), array_map('intval', array_column($selected, 'rol_id')));
    }

    public function testInactiveRoleRequiresRoleAssignmentRight(): void
    {
        $orgId = $GLOBALS['gCurrentOrgId'];
        $fixture = new AdmidioTestFixture($this->getDatabase());
        $roleId = $fixture->createAndSaveRole('Inactive letter role', $orgId)['rol_id'];
        $fixture->setRoleValidity($roleId, false);

        $viewer = $this->createActor($fixture, 'viewer', array('rol_all_lists_view' => 1));
        $this->withCurrentUser($viewer, $orgId, true, function () use ($viewer, $roleId): void {
            $GLOBALS['gSettingsManager']->set('groups_roles_export', '1');
            self::assertTrue($viewer->hasRightViewRole($roleId));
            self::assertTrue($viewer->hasRightViewProfiles($roleId));
            self::assertArrayNotHasKey($roleId, Correspondence::roles(false));
            $this->assertExportDenied($roleId, false);
        });

        $manager = $this->createActor($fixture, 'manager', array('rol_all_lists_view' => 1, 'rol_assign_roles' => 1));
        $this->withCurrentUser($manager, $orgId, true, static function () use ($roleId): void {
            self::assertArrayHasKey($roleId, Correspondence::roles(false));
        });
    }

    public function testRoleDownloadsEnforceTheOrganizationExportPolicy(): void
    {
        $orgId = $GLOBALS['gCurrentOrgId'];
        $fixture = new AdmidioTestFixture($this->getDatabase());
        $roleId = $fixture->createAndSaveRole('Letter recipients', $orgId)['rol_id'];
        $this->addRecipient($fixture, $roleId, 'Active', DATE_NOW, '9999-12-31');

        $viewer = $this->createActor($fixture, 'viewer', array('rol_all_lists_view' => 1));
        $this->withCurrentUser($viewer, $orgId, true, function () use ($roleId): void {
            self::assertArrayHasKey($roleId, Correspondence::roles(true));
            foreach (array('0', '2') as $setting) {
                $GLOBALS['gSettingsManager']->set('groups_roles_export', $setting);
                $this->assertExportDenied($roleId, true);
            }
            $GLOBALS['gSettingsManager']->set('groups_roles_export', '1');
            self::assertSame(array('Active'), array_column(Correspondence::recipients($roleId, 0, true, array(), ''), 'Recipient_Name'));
        });

        $editor = $this->createActor($fixture, 'editor', array('rol_all_lists_view' => 1, 'rol_edit_user' => 1));
        $this->withCurrentUser($editor, $orgId, true, static function () use ($roleId): void {
            $GLOBALS['gSettingsManager']->set('groups_roles_export', '2');
            self::assertCount(1, Correspondence::recipients($roleId, 0, true, array(), ''));
        });
    }

    public function testFormerRecipientsExcludeRejoinedMembersAndIncludeMembershipsEndingToday(): void
    {
        $orgId = $GLOBALS['gCurrentOrgId'];
        $fixture = new AdmidioTestFixture($this->getDatabase());
        $roleId = $fixture->createAndSaveRole('Letter recipients', $orgId)['rol_id'];
        $yesterday = (new DateTimeImmutable(DATE_NOW))->modify('-1 day')->format('Y-m-d');
        $tomorrow = (new DateTimeImmutable(DATE_NOW))->modify('+1 day')->format('Y-m-d');
        $rejoinedId = $this->addRecipient($fixture, $roleId, 'Rejoined', '2000-01-01', $yesterday);
        $fixture->assignUserToRolePeriod($rejoinedId, $roleId, DATE_NOW, '9999-12-31');
        $this->addRecipient($fixture, $roleId, 'Former', '2000-01-01', DATE_NOW);
        $this->addRecipient($fixture, $roleId, 'Future', $tomorrow, '9999-12-31');

        $manager = $this->createActor($fixture, 'manager', array('rol_all_lists_view' => 1, 'rol_assign_roles' => 1));
        $this->withCurrentUser($manager, $orgId, true, static function () use ($roleId): void {
            $GLOBALS['gSettingsManager']->setMulti(array('groups_roles_export' => '1', 'groups_roles_show_former_members' => '1'));
            foreach (array(0 => array('Rejoined'), 1 => array('Former'), 2 => array('Former', 'Rejoined')) as $status => $expected) {
                $recipients = Correspondence::recipients($roleId, $status, true, array(), '');
                self::assertSame($expected, array_column($recipients, 'Recipient_Name'));
            }
        });
    }

    /** @dataProvider documentsFolderVisibility */
    public function testUnavailableDocumentsFolderFallsBackToBundledTemplates(bool $public): void
    {
        $orgId = $GLOBALS['gCurrentOrgId'];
        $fixture = new AdmidioTestFixture($this->getDatabase());
        $owner = $this->createActor($fixture, 'documents-owner', array('rol_documents_files' => 1));
        $this->withCurrentUser($owner, $orgId, true, function () use ($public): void {
            $root = new Folder($this->getDatabase());
            $root->getFolderForDownload('');
            $folder = new Folder($this->getDatabase());
            $folder->setValue('fol_type', 'DOCUMENTS');
            $folder->setValue('fol_name', 'MSWord_Templates');
            $folder->setValue('fol_fol_id_parent', $root->getValue('fol_id'));
            $folder->setValue('fol_path', $root->getFolderPath());
            $folder->setValue('fol_public', (int)$public);
            $folder->save();
        });

        $viewer = $this->createActor($fixture, 'viewer', array());
        $this->withCurrentUser($viewer, $orgId, true, static function (): void {
            $plugin = Plugin::read(dirname(__DIR__, 2));
            self::assertContains('example-letter-en.dotx', array_map('basename', Correspondence::templates($plugin)));
        });
    }

    public static function documentsFolderVisibility(): array
    {
        return array('restricted' => array(false), 'readable but empty' => array(true));
    }

    private function assertExportDenied(int $roleId, bool $activeRole): void
    {
        try {
            Correspondence::recipients($roleId, 0, $activeRole, array(), '');
            self::fail('The role export must be denied.');
        } catch (Exception $exception) {
            self::assertSame('SYS_NO_RIGHTS', $exception->getTranslationId());
        }
    }

    private function createActor(AdmidioTestFixture $fixture, string $name, array $rights): User
    {
        $orgId = $GLOBALS['gCurrentOrgId'];
        $userId = $fixture->createAndSaveUser('letter-' . $name, '', $orgId)['usr_id'];
        $roleId = $fixture->createAndSaveRoleWithRights('Letter ' . $name, $orgId, $rights)['rol_id'];
        $fixture->assignUserToRole($userId, $roleId);

        return $this->loadUserInOrganization($userId, $orgId);
    }

    private function addRecipient(AdmidioTestFixture $fixture, int $roleId, string $name, string $begin, string $end): int
    {
        $userId = $fixture->createAndSaveUser('letter-' . strtolower($name), '')['usr_id'];
        $user = new User($this->getDatabase(), null, $userId);
        $user->saveChangesWithoutRights();
        $user->setValue('LAST_NAME', $name);
        $user->save();
        $fixture->assignUserToRolePeriod($userId, $roleId, $begin, $end);

        return $userId;
    }
}
