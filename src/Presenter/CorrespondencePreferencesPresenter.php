<?php

namespace AdmidioPlugin\WrittenCommunication\Presenter;

use Admidio\Infrastructure\Language;
use Admidio\Infrastructure\Plugins\PluginPanel;
use Admidio\Infrastructure\Plugins\PluginRegistry;
use Admidio\Infrastructure\Utils\SecurityUtils;
use Admidio\UI\Presenter\FormPresenter;
use Admidio\UI\Presenter\PluginSettingsPresenter;
use Admidio\UI\Presenter\PreferencesPresenter;
use AdmidioPlugin\WrittenCommunication\Correspondence;
use AdmidioPlugin\WrittenCommunication\RoleSelection;

/**
 * Builds the Written Communications settings panel for the current organization.
 */
final class CorrespondencePreferencesPresenter
{
    /**
     * Render and register the form for role restrictions, recipient print order and the template folder.
     * @param PreferencesPresenter $page The preferences page that provides the Smarty context.
     * @return string The rendered plugin settings form.
     */
    public static function createForm(PreferencesPresenter $page): string
    {
        global $gCurrentOrgId, $gCurrentSession, $gDb, $gL10n;

        $plugin = PluginRegistry::requireEnabled(Correspondence::ID);
        $panel = PluginPanel::normalizeId($plugin->id);
        $values = $plugin->getSettingValues();
        $roles = RoleSelection::available($gDb, $gCurrentOrgId);
        $selected = RoleSelection::configured($values, $roles);
        $options = array();
        foreach ($roles as $role) {
            $label = Language::translateIfTranslationStrId($role['cat_name']) . ' – '
                . Language::translateIfTranslationStrId($role['rol_name']);
            $options[$role['rol_id']] = SecurityUtils::encodeHTML(html_entity_decode($label, ENT_QUOTES | ENT_HTML5));
        }

        $form = new FormPresenter(
            'adm_preferences_form_' . $panel,
            PluginSettingsPresenter::TEMPLATE,
            SecurityUtils::encodeUrl(
                ADMIDIO_URL . FOLDER_MODULES . '/preferences.php',
                array('mode' => 'save', 'panel' => $panel)
            ),
            null,
            array('class' => 'form-preferences')
        );
        $form->addCheckbox('written_communication_restrict_roles', $gL10n->get('PLG_WC_RESTRICT_ROLES'),
            $values['written_communication_restrict_roles']);
        $form->addSelectBox(RoleSelection::SETTING, $gL10n->get('PLG_WC_ROLES'), $options, array(
            'defaultValue' => array_column($selected, 'rol_id'),
            'showContextDependentFirstEntry' => false,
            'helpTextId' => 'PLG_WC_ROLES_DESC',
            'multiselect' => true
        ));
        $form->addInput('written_communication_sort_field', $gL10n->get('PLG_WC_SORT_FIELD'),
            $values['written_communication_sort_field']);
        PluginSettingsPresenter::addDocumentFolderSelect($form, Correspondence::TEMPLATE_FOLDER_SETTING,
            $gL10n->get('PLG_WC_TEMPLATE_FOLDER'), $values[Correspondence::TEMPLATE_FOLDER_SETTING],
            array('helpTextId' => 'PLG_WC_TEMPLATE_FOLDER_DESC'));
        $form->addSubmitButton('adm_button_save_' . $panel, $gL10n->get('SYS_SAVE'),
            array('icon' => 'bi-check-lg', 'class' => 'offset-sm-3'));

        $smarty = $page->getSmartyTemplate();
        $form->addToSmarty($smarty);
        $gCurrentSession->addFormObject($form);
        return $smarty->fetch(PluginSettingsPresenter::TEMPLATE);
    }
}
