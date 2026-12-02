<?php
declare(strict_types=1);

namespace App\Messages;

use App\Settings\SettingsService;

/**
 * The customer messages this shop can send (foundation F4).
 *
 * One row here is one editable message: the settings field that holds it, the placeholders it may use, the
 * standard text, and the length limit. The settings registry builds its form from this table, so the admin
 * screen, the save-time check and the code that sends the message all read the same numbers.
 */
final class Templates
{
    /**
     * key => field (the setting), label (owner-facing), max (characters), default, placeholders (from Placeholders::ALL).
     * @var array<string,array{field:string,label:string,max:int,default:string,placeholders:string[]}>
     */
    public const ALL = [
        'order_confirmed' => [
            'field' => 'msg_order_confirmed',
            'label' => 'Order confirmed',
            'max' => 480,
            'default' => 'Hi {name}, order {order_no} is confirmed. Total {total}. We will call you before delivery. - {shop_name}',
            'placeholders' => ['name', 'order_no', 'total', 'shop_name'],
        ],
        'order_shipped' => [
            'field' => 'msg_order_shipped',
            'label' => 'Order on its way',
            'max' => 480,
            'default' => 'Hi {name}, order {order_no} is on its way with {courier}. - {shop_name}',
            'placeholders' => ['name', 'order_no', 'courier', 'shop_name'],
        ],
        'order_delivered' => [
            'field' => 'msg_order_delivered',
            'label' => 'Order delivered',
            'max' => 480,
            'default' => 'Hi {name}, order {order_no} was delivered. Thank you for shopping with {shop_name}.',
            'placeholders' => ['name', 'order_no', 'shop_name'],
        ],
        'otp' => [
            'field' => 'msg_otp',
            'label' => 'Phone check code',
            'max' => 480,
            'default' => 'Your {shop_name} code is {code}. It works for {minutes} minutes. Do not share it.',
            'placeholders' => ['shop_name', 'code', 'minutes'],
        ],
        'cart_reminder' => [
            'field' => 'msg_cart_reminder',
            'label' => 'Cart reminder',
            'max' => 480,
            'default' => 'Hi {name}, {item_count} item(s) are still in your cart at {shop_name}. Finish here: {cart_link}',
            'placeholders' => ['name', 'item_count', 'shop_name', 'cart_link'],
        ],
        'whatsapp_product' => [
            'field' => 'msg_whatsapp_product',
            'label' => 'WhatsApp: one product',
            'max' => 480,
            'default' => 'Hi {shop_name}, I would like to order {product_name}: {product_link}',
            'placeholders' => ['shop_name', 'product_name', 'product_link'],
        ],
        'whatsapp_cart' => [
            'field' => 'msg_whatsapp_cart',
            'label' => 'WhatsApp: the whole cart',
            'max' => 480,
            'default' => 'Hi {shop_name}, I would like to order these: {cart_link}',
            'placeholders' => ['shop_name', 'cart_link'],
        ],
    ];

    /** @return string[] */
    public static function keys(): array
    {
        return array_keys(self::ALL);
    }

    /** The settings field that holds one template. */
    public static function field(string $key): string
    {
        return self::meta($key)['field'];
    }

    /** The message as saved, or the standard text when the owner left it empty. */
    public static function body(string $key): string
    {
        $saved = SettingsService::make()->raw(self::field($key));
        return trim($saved) === '' ? self::meta($key)['default'] : $saved;
    }

    /** @param array<string,string> $values */
    public static function render(string $key, array $values): array
    {
        return Renderer::render(self::body($key), $values);
    }

    /** The settings field definition, built from the table above so nothing can drift. */
    public static function setting(string $key, string $help): array
    {
        $t = self::meta($key);
        $shown = implode(', ', array_map(static fn(string $p): string => '{' . $p . '}', $t['placeholders']));
        return [
            'group' => 'messages',
            'label' => $t['label'],
            'help' => $help,
            'type' => 'textarea',
            'default' => $t['default'],
            'max' => $t['max'],
            'pattern' => Placeholders::pattern($t['placeholders']),
            'pattern_message' => 'Use plain words and only these placeholders: ' . $shown . '.',
        ];
    }

    /** Every template with a filled-in example, for the preview endpoint. */
    public static function describe(): array
    {
        $out = [];
        foreach (self::ALL as $key => $t) {
            $values = array_intersect_key(Placeholders::samples(), array_flip($t['placeholders']));
            $sample = self::render($key, $values);
            $out[] = [
                'key' => $key,
                'field' => $t['field'],
                'label' => $t['label'],
                'body' => self::body($key),
                'max' => $t['max'],
                'placeholders' => array_map(static fn(string $p): array => [
                    'name' => $p,
                    'label' => Placeholders::ALL[$p]['label'],
                    'sample' => Placeholders::ALL[$p]['sample'],
                ], $t['placeholders']),
                'sample' => $sample['text'],
                'characters' => mb_strlen($sample['text']),
                'sms_parts' => Renderer::parts($sample['text']),
                'missing' => $sample['missing'],
                'unknown' => $sample['unknown'],
            ];
        }
        return $out;
    }

    /** @return array{field:string,label:string,max:int,default:string,placeholders:string[]} */
    private static function meta(string $key): array
    {
        return self::ALL[$key] ?? throw new \InvalidArgumentException("Unknown message template: \"$key\".");
    }
}
