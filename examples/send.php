<?php

declare(strict_types=1);

use DashaMail\SymfonyMailer\DashaMailClient;
use DashaMail\SymfonyMailer\Exception\ApiException;
use DashaMail\SymfonyMailer\Exception\DashaMailTransportException;
use DashaMail\SymfonyMailer\Transport\DashaMailTransport;
use Symfony\Component\Mime\Email;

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
$from = getenv('DASHAMAIL_TEST_FROM');
$to = getenv('DASHAMAIL_TEST_TO');

if (! is_string($apiKey) || '' === $apiKey || ! is_string($from) || '' === $from || ! is_string($to) || '' === $to) {
    fwrite(
        \STDERR,
        "Set DASHAMAIL_API_KEY, DASHAMAIL_TEST_FROM and DASHAMAIL_TEST_TO to send one test message.\n",
    );
    exit(1);
}

$client = new DashaMailClient($apiKey);
$transport = new DashaMailTransport($client);
$email = (new Email())
    ->from($from)
    ->to($to)
    ->subject('DashaMail Symfony Mailer integration test')
    ->text('This is a test message sent through the DashaMail Symfony Mailer transport.')
    ->html('<p>This is a test message sent through the DashaMail <strong>Symfony Mailer</strong> transport.</p>');

try {
    $sent = $transport->send($email);
    echo 'transaction_id='.($sent?->getMessageId() ?? '')."\n";
    echo "The message was accepted for delivery. Check its status through checkMessage() or getLog().\n";
} catch (DashaMailTransportException $error) {
    $api = $error->getPrevious();
    if ($api instanceof ApiException) {
        fwrite(\STDERR, "DashaMail API error: HTTP {$api->status}, code {$api->apiCode}.\n");
    } else {
        fwrite(\STDERR, "DashaMail transport error. Check the message log before resending.\n");
    }
    exit(2);
}
