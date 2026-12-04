<?php
declare(strict_types=1);

/**
 * Copy this file to config/mail.php on the server.
 * Never commit config/mail.php or put a real mailbox password in this file.
 * For Google Workspace, use a dedicated 16-character App Password, not the
 * mailbox's normal Google Account password.
 */
return [
    'from_email' => 'certs@aceinsures.com',
    'from_name' => 'ACE Insurance',

    'smtp_host' => 'smtp.gmail.com',
    'smtp_port' => 587,
    'smtp_encryption' => 'tls', // tls = STARTTLS on 587; ssl = implicit TLS on 465
    'smtp_username' => 'certs@aceinsures.com',
    'smtp_password' => '', // Enter the Google App Password on the server only, without spaces.
    'smtp_timeout' => 20,
];
