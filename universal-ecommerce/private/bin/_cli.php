<?php
declare(strict_types=1);

// Shared helpers for the two emergency scripts. Command line only.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function cli_prompt(string $label, bool $hidden = false): string
{
    echo $label;
    $canHide = $hidden && function_exists('shell_exec') && stripos(PHP_OS, 'WIN') === false && function_exists('stream_isatty') && stream_isatty(STDIN);
    if ($canHide) {
        shell_exec('stty -echo');
    } elseif ($hidden) {
        echo "\n(warning: this terminal cannot hide typing) ";
    }
    $line = fgets(STDIN);
    if ($canHide) {
        shell_exec('stty echo');
        echo "\n";
    }
    return $line === false ? '' : rtrim($line, "\r\n");
}

function cli_password(string $email): string
{
    $pw = cli_prompt('New password (at least 10 characters): ', true);
    $error = \App\Auth\Passwords::validate($pw, $email);
    if ($error !== null) {
        fwrite(STDERR, "Not accepted: $error\n");
        exit(1);
    }
    if ($pw !== cli_prompt('Type it again: ', true)) {
        fwrite(STDERR, "The two passwords do not match.\n");
        exit(1);
    }
    return $pw;
}
