<?php
$templatePath = __DIR__ . '/templates/receipt.html';
$template = file_get_contents($templatePath);
if ($template === false) {
    die('Failed to load template: ' . $templatePath);
} else {
    echo 'Template loaded successfully';
}