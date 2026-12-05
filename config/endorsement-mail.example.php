<?php
declare(strict_types=1);

/**
 * Copy this file to config/endorsement-mail.php on the server.
 * This mailbox is used only for customer endorsement notifications.
 * Never commit config/endorsement-mail.php or put a real App Password here.
 * Use the Google Workspace App Password for endorsements@aceinsures.com,
 * not the mailbox's normal Google Account password.
 */
return [
    'from_email' => 'endorsements@aceinsures.com',
    'from_name' => 'ACE Insurance',

    'smtp_host' => 'smtp.gmail.com',
    'smtp_port' => 587,
    'smtp_encryption' => 'tls', // tls = STARTTLS on 587; ssl = implicit TLS on 465
    'smtp_username' => 'endorsements@aceinsures.com',
    'smtp_password' => '', // Enter this mailbox's Google App Password on the server only, without spaces.
    'smtp_timeout' => 20,
];
