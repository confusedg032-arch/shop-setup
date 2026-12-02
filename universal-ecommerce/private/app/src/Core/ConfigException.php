<?php
declare(strict_types=1);

namespace App\Core;

/** Thrown when .env is missing or wrong. The message never contains a secret value. */
final class ConfigException extends \RuntimeException
{
}
