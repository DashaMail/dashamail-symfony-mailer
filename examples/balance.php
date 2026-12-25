<?php

declare(strict_types=1);

use DashaMail\SymfonyMailer\DashaMailClient;
use DashaMail\SymfonyMailer\Exception\ApiException;

$autoloaders = [
    __DIR__.'/../vendor/autoload.php', // repository checkout
    __DIR__.'/../../../autoload.php',  // vendor/dashamail/symfony-mailer/examples
    getcwd().'/vendor/autoload.php',   // run from a project root
];
$loaded = false;
foreach ($autoloaders as $autoloader) {
    if (is_file($autoloader)) {
        require $autoloader;
        $loaded = true;
        break;
    }
}
if (! $loaded) {
    fwrite(\STDERR, "Install the package dependencies with Composer first.\n");
    exit(1);
}

$apiKey = getenv('DASHAMAIL_API_KEY');
if (! is_string($apiKey) || '' === $apiKey) {
    fwrite(\STDERR, "Set DASHAMAIL_API_KEY to a DashaMail API key.\n");
    exit(1);
}

try {
    $response = (new DashaMailClient($apiKey))->getBalance();
    echo json_encode($response->data, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR)."\n";
} catch (ApiException $error) {
    fwrite(\STDERR, "DashaMail API error: HTTP {$error->status}, code {$error->apiCode}.\n");
    exit(2);
}
