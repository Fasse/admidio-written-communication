<?php

use Admidio\Infrastructure\Exception;
use Admidio\Infrastructure\Plugins\Plugin;
use Admidio\Infrastructure\Utils\FileSystemUtils;
use AdmidioPlugin\WrittenCommunication\Correspondence;

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(404);
    exit();
}

/** @var Plugin $plugin The plugin supplied by the Core installer. */
$directory = ADMIDIO_PATH . Correspondence::sharedTemplateDirectory();
FileSystemUtils::createDirectoryIfNotExists($directory);

$sourceDirectory = $plugin->path . '/letter-templates';
foreach (array('example-letter-de.dotx', 'example-letter-de.ott', 'example-letter-en.dotx', 'example-letter-en.ott') as $filename) {
    $destination = $directory . '/' . $filename;
    if (file_exists($destination) || is_link($destination)) {
        continue;
    }

    $contents = @file_get_contents($sourceDirectory . '/' . $filename);
    if ($contents === false) {
        throw new Exception('SYS_FILE_NOT_EXIST');
    }

    // Exclusive creation also preserves a file added between the existence check and this write.
    $file = @fopen($destination, 'xb');
    if ($file === false) {
        clearstatcache(true, $destination);
        if (file_exists($destination) || is_link($destination)) {
            continue;
        }
        throw new Exception('SYS_FILE_NOT_CREATED', array($filename));
    }

    $bytesWritten = @fwrite($file, $contents);
    $closed = @fclose($file);
    if ($bytesWritten !== strlen($contents) || !$closed) {
        unlink($destination);
        throw new Exception('SYS_FILE_NOT_CREATED', array($filename));
    }
}
