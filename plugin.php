<?php

use Admidio\Hooks\Hooks;
use Admidio\Infrastructure\Plugins\PluginPanel;
use Admidio\Infrastructure\Plugins\PluginRegistry;
use AdmidioPlugin\WrittenCommunication\Correspondence;
use AdmidioPlugin\WrittenCommunication\Presenter\CorrespondencePreferencesPresenter;

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(404);
    exit();
}

$plugin = PluginRegistry::get(Correspondence::ID);
if ($plugin === null) {
    return;
}

Hooks::addFilter(
    PluginPanel::HOOK,
    static function (array $panels) use ($plugin): array {
        global $gL10n;

        $panels[] = array(
            'id' => PluginPanel::normalizeId($plugin->id),
            'title' => $gL10n->get($plugin->name),
            'icon' => $plugin->icon,
            'create' => array(CorrespondencePreferencesPresenter::class, 'createForm')
        );
        return $panels;
    },
    PluginPanel::DEFAULT_SEQUENCE,
    1,
    $plugin->id
);
