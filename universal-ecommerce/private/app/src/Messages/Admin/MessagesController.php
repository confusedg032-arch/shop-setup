<?php
declare(strict_types=1);

namespace App\Messages\Admin;

use App\Auth\Http;
use App\Messages\Placeholders;
use App\Messages\Templates;

/** Admin endpoint for customer messages (foundation F4). Routes are in routes/admin_messages.php. */
final class MessagesController
{
    /** GET /admin/message-templates: every message as saved, an example with sample values, and the placeholder catalog. */
    public static function index(array $params, array $auth): void
    {
        Http::ok([
            'templates' => Templates::describe(),
            'placeholders' => Placeholders::describe(),
        ]);
    }
}
