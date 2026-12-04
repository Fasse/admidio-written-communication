<?php

/**
 * Renders the letter form for the authenticated user and stores it in the session.
 *
 * Optional query parameters:
 * - headline overrides the page title.
 * - active_role selects active roles (default) or inactive roles.
 */

use Admidio\Infrastructure\Plugins\Plugin;
use Admidio\Infrastructure\Utils\SecurityUtils;
use Admidio\UI\Presenter\FormPresenter;
use Admidio\UI\Presenter\PagePresenter;
use AdmidioPlugin\WrittenCommunication\Correspondence;

try {
    require_once(__DIR__ . '/../../../system/common.php');
    require_once(ADMIDIO_PATH . FOLDER_SYSTEM . '/login_valid.php');

    $plugin = Correspondence::requireAccess();
    $headline = admFuncVariableIsValid($_GET, 'headline', 'string',
        array('defaultValue' => $gL10n->get('PLG_WC_CREATE_WRITTEN_COMMUNICATIONS')));
    $activeRole = admFuncVariableIsValid($_GET, 'active_role', 'bool', array('defaultValue' => true));
    $page = PagePresenter::withHtmlIDAndHeadline('adm_plugin_written_communication', $headline);
    $page->addTemplateFolder($plugin->getDirectory(Plugin::DIR_TEMPLATES));
    $gNavigation->addUrl(CURRENT_URL, $headline);

    $form = new FormPresenter(
        'plg_wc_form',
        'plugin.written-communication.edit.tpl',
        SecurityUtils::encodeUrl($plugin->getUrl('download.php'), array('active_role' => (int)$activeRole)),
        $page
    );

    $templates = array();
    foreach (Correspondence::templates() as $id => $path) {
        $templates[$id] = SecurityUtils::encodeHTML(basename($path));
    }
    $form->addSelectBox('plg_wc_template', $gL10n->get('PLG_WC_CHOOSE_TEMPLATE'), $templates,
        array(
            'property' => FormPresenter::FIELD_REQUIRED,
            'helpTextId' => array('PLG_WC_CHOOSE_TEMPLATE_DESC',
                array(SecurityUtils::encodeHTML(ltrim(Correspondence::sharedTemplateDirectory(), '/'))))
        ));
    $form->addCheckbox('sender_user', $gL10n->get('PLG_WC_ADDRESS_USER'), true);
    $canExportRoleRecipients = Correspondence::canExportRoleRecipients();
    $page->assignSmartyVariable('canExportRoleRecipients', $canExportRoleRecipients);
    $form->addCheckbox('recipient_mode', $gL10n->get('PLG_WC_INDIVIDUAL_RECIPIENT'), !$canExportRoleRecipients);
    $roles = $canExportRoleRecipients ? array_map(SecurityUtils::encodeHTML(...), Correspondence::roles($activeRole)) : array();
    $form->addSelectBox('role_select', $gL10n->get('SYS_ROLE'), $roles,
        array('property' => $canExportRoleRecipients ? FormPresenter::FIELD_REQUIRED : FormPresenter::FIELD_DEFAULT,
            'firstEntry' => $gL10n->get('SYS_PLEASE_CHOOSE')));
    $form->addSelectBox('show_members', $gL10n->get('SYS_CONFIGURATION'), array(
        $gL10n->get('SYS_ACTIVE_MEMBERS'),
        $gL10n->get('SYS_FORMER_MEMBERS'),
        $gL10n->get('SYS_ACTIVE_FORMER_MEMBERS')
    ), array('defaultValue' => 0, 'showContextDependentFirstEntry' => false));

    $addressLabels = array(
        'organization' => 'SYS_ORGANIZATION',
        'name' => 'SYS_NAME',
        'street' => 'SYS_STREET',
        'postcode' => 'SYS_POSTCODE',
        'city' => 'SYS_CITY'
    );
    foreach (array('sender', 'recipient') as $address) {
        foreach ($addressLabels as $field => $label) {
            $form->addInput('plg_wc_' . $address . '_' . $field, $gL10n->get($label), '');
        }
    }

    $form->addInput('plg_wc_subject', $gL10n->get('SYS_SUBJECT'), '');
    $form->addEditor('plg_wc_editor', $gL10n->get('SYS_TEXT'), '', array('toolbar' => 'AdmidioNoMedia'));
    $form->addSubmitButton('adm_button_send', $gL10n->get('PLG_WC_DOWNLOAD_DOCUMENT'),
        array('icon' => 'bi-download'));

    $page->addJavascript('
        function updateAddressFields() {
            const manualRecipient = $("#recipient_mode").prop("checked");
            $("#plg_wc_recipient_role").toggle(!manualRecipient);
            $("#role_select").prop("required", !manualRecipient);
            $("#role_select_group").toggleClass("admidio-form-group-required", !manualRecipient);
            $("#plg_wc_recipient_manual").toggle(manualRecipient);
            $("#plg_wc_sender_manual").toggle(!$("#sender_user").prop("checked"));
        }
        $("#recipient_mode, #sender_user").on("change", updateAddressFields);
        updateAddressFields();
    ', true);

    $form->addToHtmlPage(false);
    $gCurrentSession->addFormObject($form);
    $page->show();
} catch (Throwable $e) {
    handleException($e);
}
