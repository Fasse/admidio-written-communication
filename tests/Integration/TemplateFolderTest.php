<?php

namespace AdmidioPlugin\WrittenCommunication\Tests;

use Admidio\Documents\Entity\File;
use Admidio\Documents\Entity\Folder;
use Admidio\Documents\Service\DocumentsService;
use Admidio\Hooks\Hooks;
use Admidio\Infrastructure\Plugins\PluginLoader;
use Admidio\Infrastructure\Plugins\PluginPanel;
use Admidio\Infrastructure\Plugins\PluginRegistry;
use Admidio\Infrastructure\Utils\FileSystemUtils;
use Admidio\Preferences\Service\PreferenceDefinitions;
use Admidio\Preferences\Service\PreferencesService;
use Admidio\Session\Entity\Session;
use Admidio\Tests\Support\AdmidioTestFixture;
use Admidio\Tests\Support\FilesystemTestCase;
use Admidio\Tests\Support\PermissionContext;
use Admidio\UI\Presenter\FormPresenter;
use Admidio\UI\Presenter\PluginSettingsPresenter;
use AdmidioPlugin\WrittenCommunication\Correspondence;
use InvalidArgumentException;
use ReflectionProperty;

/**
 * Tests choosing a Documents & Files folder and reading its templates under the current user's rights.
 */
final class TemplateFolderTest extends FilesystemTestCase
{
    use PermissionContext;

    /**
     * Verify the hierarchy, UUID persistence, file filtering and live permission checks.
     */
    public function testConfiguredFolderUsesDocumentPermissions(): void
    {
        global $gCurrentOrgId, $gCurrentSession, $gSettingsManager;

        $plugin = PluginRegistry::get('written-communication');
        self::assertNotNull($plugin);
        $registered = new ReflectionProperty(PreferenceDefinitions::class, 'registered');
        $previousPreferences = $registered->getValue();
        $previousSession = $gCurrentSession;
        try {
            self::assertTrue(PluginLoader::load($plugin));
            $gSettingsManager->set('documents_files_module_enabled', '2');
            $root = new Folder($this->getDatabase());
            $root->getFolderForDownload('');
            $parent = $this->createFolder($root, 'Letter templates', true);
            $selected = $this->createFolder($parent, 'Stationery', true);
            $restricted = $this->createFolder($parent, 'Internal', false);

            $word = $this->createDocument($selected, 'word.dotx');
            $openDocument = $this->createDocument($selected, 'office.odt');
            $this->createDocument($selected, 'readme.txt');
            $locked = $this->createDocument($selected, 'locked.docx', true);

            $uuid = $selected->getValue('fol_uuid');
            $restrictedUuid = $restricted->getValue('fol_uuid');
            $setting = Correspondence::TEMPLATE_FOLDER_SETTING;
            $preferences = new PreferencesService();
            $gCurrentSession = new Session($this->getDatabase(), COOKIE_PREFIX);
            $panel = PluginPanel::normalizeId($plugin->id);
            $form = new FormPresenter('adm_preferences_form_' . $panel, PluginSettingsPresenter::TEMPLATE);
            PluginSettingsPresenter::addDocumentFolderSelect($form, $setting, 'Template folder', '');
            $gCurrentSession->addFormObject($form);
            $preferences->save($panel, array('adm_csrf_token' => $form->getCsrfToken(), $setting => $uuid));
            self::assertSame($uuid, $plugin->getSettingValues()[$setting]);

            $fixture = new AdmidioTestFixture($this->getDatabase());
            $viewerId = $fixture->createAndSaveUser('template-viewer', '', $gCurrentOrgId)['usr_id'];
            $viewer = $this->loadUserInOrganization($viewerId, $gCurrentOrgId);
            $this->withCurrentUser($viewer, $gCurrentOrgId, true, function () use ($parent, $uuid, $restrictedUuid, $setting, $word, $openDocument, $locked): void {
                $documents = new DocumentsService($this->getDatabase());
                $tree = $documents->findViewableFolderTree();
                $children = array_column($tree[0]['children'], 'children', 'uuid');
                self::assertSame(array($uuid), array_column($children[$parent->getValue('fol_uuid')], 'uuid'));

                $form = new FormPresenter('template_folder_test', PluginSettingsPresenter::TEMPLATE);
                PluginSettingsPresenter::addDocumentFolderSelect($form, $setting, 'Template folder', $uuid);
                $field = $form->getElement($setting);
                self::assertSame($uuid, $field['defaultValue']);
                $entries = array_column($field['values'], 'value', 'id');
                self::assertStringContainsString('Letter templates / Stationery', $entries[$uuid]);
                self::assertArrayNotHasKey($restrictedUuid, $entries);

                $templates = array_values(Correspondence::templates());
                self::assertContains($word, $templates);
                self::assertContains($openDocument, $templates);
                self::assertNotContains($locked, $templates);
                self::assertNotContains('readme.txt', array_map('basename', $templates));

                try {
                    PreferenceDefinitions::normalize($setting, $restrictedUuid);
                    self::fail('A folder without view permission must be rejected.');
                } catch (InvalidArgumentException $exception) {
                    self::assertSame($GLOBALS['gL10n']->get('SYS_FOLDER_NO_RIGHTS'), $exception->getMessage());
                }
            });

            $selected->setValue('fol_public', 0);
            $selected->save();
            $this->withCurrentUser($viewer, $gCurrentOrgId, true, static function () use ($word): void {
                self::assertNotContains($word, array_values(Correspondence::templates()));
            });

            self::assertSame('', $preferences->setEditablePreference($setting, ''));
            self::assertSame('', $plugin->getSettingValues()[$setting]);
        } finally {
            $gCurrentSession = $previousSession;
            Hooks::removeFilter(PluginPanel::HOOK, $plugin->id);
            PluginRegistry::reset();
            PluginLoader::reset();
            $registered->setValue(null, $previousPreferences);
        }
    }

    /**
     * Create a folder record and its matching filesystem directory.
     * @param Folder $parent The parent folder in the test organization's documents tree.
     * @param string $name The name of the test folder.
     * @param bool $public Whether users may open the folder without a role assignment.
     * @return Folder The new documents folder.
     */
    private function createFolder(Folder $parent, string $name, bool $public): Folder
    {
        $folder = new Folder($this->getDatabase());
        $folder->setValue('fol_type', 'DOCUMENTS');
        $folder->setValue('fol_fol_id_parent', $parent->getValue('fol_id'));
        $folder->setValue('fol_path', $parent->getFolderPath());
        $folder->setValue('fol_name', $name);
        $folder->setValue('fol_public', (int)$public);
        $folder->save();
        $this->registerCleanupPath($folder->getFullFolderPath());
        FileSystemUtils::createDirectoryIfNotExists($folder->getFullFolderPath());
        return $folder;
    }

    /**
     * Create a file record with an existing test file on disk.
     * @param Folder $folder The documents folder holding the test file.
     * @param string $name The filename with the extension to test.
     * @param bool $locked Whether the file should only be visible to documents administrators.
     * @return string The absolute file path.
     */
    private function createDocument(Folder $folder, string $name, bool $locked = false): string
    {
        $file = new File($this->getDatabase());
        $file->setValue('fil_fol_id', $folder->getValue('fol_id'));
        $file->setValue('fil_name', $name);
        $file->setValue('fil_locked', (int)$locked);
        $file->save();
        return $this->createFixtureFile($folder->getFullFolderPath(), $name, 'Template fixture');
    }
}
