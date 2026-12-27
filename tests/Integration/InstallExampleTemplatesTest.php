<?php

namespace AdmidioPlugin\WrittenCommunication\Tests;

use Admidio\Components\Entity\ComponentUpdate;
use Admidio\Documents\Entity\File;
use Admidio\Documents\Entity\Folder;
use Admidio\Hooks\Hooks;
use Admidio\Infrastructure\Plugins\Plugin;
use Admidio\Infrastructure\Plugins\PluginInstaller;
use Admidio\Infrastructure\Plugins\PluginLoader;
use Admidio\Infrastructure\Plugins\PluginPanel;
use Admidio\Infrastructure\Plugins\PluginRegistry;
use Admidio\Infrastructure\Utils\FileSystemUtils;
use Admidio\Preferences\Service\PreferenceDefinitions;
use Admidio\Tests\Support\FilesystemTestCase;
use AdmidioPlugin\WrittenCommunication\Correspondence;
use AdmidioPlugin\WrittenCommunication\Service\UpdateStepsCode;
use ReflectionProperty;

/**
 * Exercises template provisioning and migration through Admidio's plugin installer.
 */
final class InstallExampleTemplatesTest extends FilesystemTestCase
{
    /**
     * Verify that installation provisions examples, retries preserve edits, and upgrading moves existing templates.
     */
    public function testInstallationAndUpgradePreserveTemplates(): void
    {
        global $gSettingsManager;

        $directory = $this->getTestDataRoot() . '/written-communication';
        $oldDirectory = $this->getTestDataRoot() . '/written-communications';
        if (file_exists($directory) || is_link($directory) || file_exists($oldDirectory) || is_link($oldDirectory)) {
            self::markTestSkipped('This regression test needs unused template directories inside the test data root.');
        }
        $this->registerCleanupPath($directory);
        $this->registerCleanupPath($oldDirectory);

        $pluginsPath = $this->createIsolatedDirectory('written-communication-install');
        $source = dirname(__DIR__, 2);
        $package = $pluginsPath . '/written-communication';
        foreach (array('db_scripts', 'languages', 'letter-templates', 'src') as $folder) {
            FileSystemUtils::copyDirectory($source . '/' . $folder, $package . '/' . $folder);
        }
        FileSystemUtils::copyFile($source . '/plugin.php', $package . '/plugin.php');
        $manifest = json_decode(file_get_contents($source . '/plugin.json'), true, flags: JSON_THROW_ON_ERROR);
        // The development core still reports 5.1.0 even though it supports the installation lifecycle.
        unset($manifest['requires']['admidio']);
        $this->createFixtureFile($package, 'plugin.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        $plugin = Plugin::read($package);
        $registered = new ReflectionProperty(PreferenceDefinitions::class, 'registered');
        $previousPreferences = $registered->getValue();
        try {
            PluginRegistry::setPluginsPath($pluginsPath);
            FileSystemUtils::createDirectoryIfNotExists($oldDirectory);
            $oldTemplate = $this->createFixtureFile($oldDirectory, 'old-template.dotx', 'old template');
            $gSettingsManager->set('documents_files_module_enabled', '2');
            $root = new Folder($this->getDatabase());
            $root->getFolderForDownload('');
            $legacyFolder = new Folder($this->getDatabase());
            $legacyFolder->setValue('fol_type', 'DOCUMENTS');
            $legacyFolder->setValue('fol_fol_id_parent', $root->getValue('fol_id'));
            $legacyFolder->setValue('fol_name', 'MSWord_Templates');
            $legacyFolder->setValue('fol_path', $root->getFolderPath());
            $legacyFolder->setValue('fol_public', 1);
            $legacyFolder->save();
            $legacyPath = $legacyFolder->getFullFolderPath();
            $this->registerCleanupPath($legacyPath);
            FileSystemUtils::createDirectoryIfNotExists($legacyPath);
            $legacyDocument = $this->createFixtureFile($legacyPath, 'legacy.docx', 'legacy template');
            $file = new File($this->getDatabase());
            $file->setValue('fil_fol_id', $legacyFolder->getValue('fol_id'));
            $file->setValue('fil_name', 'legacy.docx');
            $file->save();

            PluginInstaller::install($plugin, false);

            self::assertDirectoryExists($directory);
            $folderSetting = Correspondence::TEMPLATE_FOLDER_SETTING;
            self::assertSame('', $plugin->getSettingValues()[$folderSetting]);
            self::assertSame('old template', file_get_contents($oldTemplate));
            self::assertFileDoesNotExist($directory . '/old-template.dotx');
            unlink($oldTemplate);
            rmdir($oldDirectory);
            foreach (array('example-letter-de.dotx', 'example-letter-de.ott', 'example-letter-en.dotx', 'example-letter-en.ott') as $filename) {
                self::assertFileEquals($plugin->path . '/letter-templates/' . $filename, $directory . '/' . $filename);
            }
            self::assertContains($directory . '/example-letter-en.dotx', array_values(Correspondence::templates()));

            $custom = $this->createFixtureFile($directory, 'example-letter-de.dotx', 'customized template');
            $missing = $directory . '/example-letter-en.ott';
            unlink($missing);
            PluginInstaller::update($plugin);
            self::assertFileDoesNotExist($missing);

            require $package . '/db_scripts/install.php';

            self::assertSame('customized template', file_get_contents($custom));
            self::assertFileEquals($plugin->path . '/letter-templates/example-letter-en.ott', $missing);

            $organizationDirectory = $directory . '/VereinA';
            FileSystemUtils::createDirectoryIfNotExists($organizationDirectory);
            $organizationTemplate = $this->createFixtureFile($organizationDirectory, 'organization.dotx', 'organization template');
            self::assertTrue(rename($directory, $oldDirectory));
            self::assertSame(array(), Correspondence::templates());

            $component = new ComponentUpdate($this->getDatabase());
            $component->readDataById(PluginRegistry::getComponentId($plugin->id));
            $component->setValue('com_version', '5.0.0');
            $component->setValue('com_update_step', 20);
            $component->save();
            PluginRegistry::reset();
            PluginInstaller::update($plugin);

            self::assertDirectoryDoesNotExist($oldDirectory);
            self::assertSame('customized template', file_get_contents($custom));
            self::assertSame('organization template', file_get_contents($organizationTemplate));
            self::assertContains($custom, array_values(Correspondence::templates()));
            self::assertSame($legacyFolder->getValue('fol_uuid'), $plugin->getSettingValues()[$folderSetting]);
            self::assertContains($legacyDocument, array_values(Correspondence::templates()));

            $gSettingsManager->set($folderSetting, $root->getValue('fol_uuid'));
            UpdateStepsCode::migrateTemplateFolder();
            self::assertSame($root->getValue('fol_uuid'), $plugin->getSettingValues()[$folderSetting]);
            self::assertNotContains($legacyDocument, array_values(Correspondence::templates()));
        } finally {
            Hooks::removeFilter(PluginPanel::HOOK, $plugin->id);
            PluginRegistry::setPluginsPath(null);
            PluginRegistry::reset();
            PluginLoader::reset();
            $registered->setValue(null, $previousPreferences);
        }
    }
}
