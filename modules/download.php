<?php

/**
 * Validates the session-backed letter form and streams the generated document.
 *
 * The active_role query parameter selects active roles (default) or inactive roles.
 * The POST form provides adm_csrf_token, plg_wc_template, and the sender and recipient options.
 * sender_user uses profile data for the sender. recipient_mode uses a manual recipient.
 * role_select and show_members identify the role and membership filter for role-based letters.
 * The plg_wc_sender_* and plg_wc_recipient_* fields supply manual addresses.
 * plg_wc_subject and plg_wc_editor supply the subject and letter body.
 */

use Admidio\Infrastructure\Exception;
use Admidio\Infrastructure\Utils\FileSystemUtils;
use Admidio\UI\Presenter\FormPresenter;
use AdmidioPlugin\WrittenCommunication\Correspondence;
use AdmidioPlugin\WrittenCommunication\LetterDocument;

try {
    require_once(__DIR__ . '/../../../system/common.php');
    require_once(ADMIDIO_PATH . FOLDER_SYSTEM . '/login_valid.php');

    $plugin = Correspondence::requireAccess();
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !isset($_POST['adm_csrf_token'])) {
        throw new Exception('SYS_INVALID_PAGE_VIEW');
    }
    foreach ($_POST as $value) {
        if (!is_string($value)) {
            throw new Exception('SYS_INVALID_PAGE_VIEW');
        }
    }
    $form = $gCurrentSession->getFormObject($_POST['adm_csrf_token']);
    $submitted = $_POST;
    if (isset($submitted['plg_wc_editor'])) {
        // The global request sanitizer strips markup before the form can purify this editor field.
        $editorHtml = filter_input(INPUT_POST, 'plg_wc_editor', FILTER_UNSAFE_RAW, FILTER_REQUIRE_SCALAR);
        if (!is_string($editorHtml)) {
            throw new Exception('SYS_INVALID_PAGE_VIEW');
        }
        $submitted['plg_wc_editor'] = $editorHtml;
    }
    if (!empty($submitted['recipient_mode'])) {
        $form = clone $form;
        $roleField = $form->getElement('role_select');
        $roleField['property'] = FormPresenter::FIELD_DEFAULT;
        $form->replaceElement('role_select', $roleField);
    }
    $values = $form->validate($submitted);
    $templates = Correspondence::templates();
    $template = $templates[$values['plg_wc_template']] ?? null;
    if ($template === null) {
        throw new Exception('SYS_FILE_NOT_EXIST');
    }

    /**
     * Convert the corresponding manual address inputs into document placeholder values.
     * @param string $prefix The placeholder prefix, either Sender or Recipient.
     * @return array<string,string> Address fields keyed by placeholder name.
     */
    $address = static function (string $prefix) use ($values): array {
        $address = array();
        foreach (array('Organization', 'Name', 'Street', 'Postcode', 'City') as $field) {
            $address[$prefix . '_' . $field] = $values['plg_wc_' . strtolower($prefix . '_' . $field)] ?? '';
        }
        return $address;
    };

    $settings = $plugin->getSettingValues();
    [$profileFields, $common] = Correspondence::placeholderSettings();
    $sender = $address('Sender');
    if ($values['sender_user']) {
        $sender = array(
            'Sender_Organization' => htmlspecialchars_decode((string)$gCurrentOrganization->getValue('org_longname'), ENT_QUOTES | ENT_HTML5),
            'Sender_Name' => htmlspecialchars_decode((string)$gCurrentUser->getValue('FIRST_NAME'), ENT_QUOTES | ENT_HTML5) . ' ' . htmlspecialchars_decode((string)$gCurrentUser->getValue('LAST_NAME'), ENT_QUOTES | ENT_HTML5),
            'Sender_Street' => htmlspecialchars_decode((string)$gCurrentUser->getValue('STREET'), ENT_QUOTES | ENT_HTML5),
            'Sender_Postcode' => htmlspecialchars_decode((string)$gCurrentUser->getValue('POSTCODE'), ENT_QUOTES | ENT_HTML5),
            'Sender_City' => htmlspecialchars_decode((string)$gCurrentUser->getValue('CITY'), ENT_QUOTES | ENT_HTML5)
        );
    }

    if ($values['recipient_mode']) {
        $recipients = array($address('Recipient'));
    } else {
        $role = (int)($values['role_select'] ?? 0);
        if ($role <= 0) {
            throw new Exception('SYS_FIELD_EMPTY', array($gL10n->get('SYS_ROLE')));
        }
        $activeRole = admFuncVariableIsValid($_GET, 'active_role', 'bool', array('defaultValue' => true));
        $recipients = Correspondence::recipients(
            $role,
            (int)($values['show_members'] ?? 0),
            $activeRole,
            $profileFields,
            $settings['written_communication_sort_field']
        );
    }

    $date = new DateTimeImmutable(DATE_NOW);
    $common = $sender + array(
        'Sender_Address' => $sender['Sender_Street'],
        'Subject' => $values['plg_wc_subject'] ?? '',
        'LetterDate' => $date->format($gSettingsManager->getString('system_date'))
    ) + $common;

    $output = LetterDocument::create($template, $values['plg_wc_editor'] ?? '', $common, $recipients);
    try {
        $extension = LetterDocument::downloadExtension($template);
        $filename = $gL10n->get('PLG_WC_FILENAME') . '_' . $date->format('Y-m-d') . '.' . $extension;
        header('Content-Type: ' . FileSystemUtils::getFileMimeType($filename));
        header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode($filename));
        readfile($output);
    } finally {
        unlink($output);
    }
} catch (Throwable $e) {
    handleException($e);
}
