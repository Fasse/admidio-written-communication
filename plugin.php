<?php

/**
 * Registers the plugin's organization preferences panel through Admidio's plugin loader.
 */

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
    /**
     * Add the Written Communications panel to the available preference panels.
     * @param list<array<string,mixed>> $panels Panels collected so far.
     * @return list<array<string,mixed>> The panels with the plugin panel appended.
     */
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
