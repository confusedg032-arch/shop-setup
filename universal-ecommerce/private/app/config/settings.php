<?php
// THE settings registry: the one list of every setting the shop owner can change in the admin.
// Add a field here and it gets validation, saving, secret protection, the API and the admin form automatically.
// See "Settings registry" in CONVENTIONS.md.
//
// Group:  label, help, permission (a name from Auth/permissions.php), order
// Field:  group, label, help, type, default, public, secret (type 'secret' implies it), permission (optional, else the group's)
// Types:  text, textarea, int, money, bool, choice, email, phone, url, secret, rows, image
// Extra keys by type:
//   text/textarea: min, max, required, pattern (+ pattern_message)      int: min, max, required      money: max (in taka), required
//   choice: choices [value => label]       url: hosts [allowed host names] (https only)
//   emails: up to 3 addresses, comma separated      routes: events [key => label], channels [key => label]
//   rows:   max_rows, columns [ key => [label, type slug|text|money, max, unique] ]
//   image:  readonly (set only by its own upload route)
//   public_when: key of an on/off setting; the field is public only while that one is on
// Money values are taka with at most two decimals ("60" or "60.00"). On/off values are stored as "1" and "0".

// Appearance (task 12): choice lists come from config/appearance.php and the loaded style packs.
$pickOrPack = static fn(array $choices, string $what): array => ['' => "Use the style pack's $what"] + $choices;
$fontChoices = array_map(static fn(array $f): string => $f['label'], \App\Appearance\Config::fonts());
$noMarkup = '/^[^<>]*$/u';
$noMarkupMsg = 'Plain text only: remove the < and > characters.';

return [
    'groups' => [
        'shop' => ['label' => 'Shop', 'help' => 'Your shop name and contact details. Customers see these.', 'permission' => 'settings.manage', 'order' => 10],
        'delivery' => ['label' => 'Delivery', 'help' => 'What delivery costs and when it is free.', 'permission' => 'settings.manage', 'order' => 20],
        'seo' => ['label' => 'Search engine text', 'help' => 'The words Google and social media show when your shop is found or shared.', 'permission' => 'settings.manage', 'order' => 30],
        'chat' => ['label' => 'Chat links', 'help' => 'Buttons that open your WhatsApp or Messenger chat.', 'permission' => 'chat.settings', 'order' => 40],
        'telegram' => ['label' => 'Telegram', 'help' => 'Get new order alerts in a Telegram chat.', 'permission' => 'notifications.settings', 'order' => 60],
        'email' => ['label' => 'Email', 'help' => 'Get alerts by email. You need the mail server details from your email provider or hosting.', 'permission' => 'notifications.settings', 'order' => 70],
        'whatsapp' => ['label' => 'WhatsApp', 'help' => 'Get alerts on WhatsApp (official WhatsApp Cloud API). Needs a Meta Business account and an approved message template.', 'permission' => 'notifications.settings', 'order' => 72],
        'messenger' => ['label' => 'Messenger', 'help' => 'Get alerts on Messenger. It only works within 24 hours after you last wrote to your Page.', 'permission' => 'notifications.settings', 'order' => 74],
        'alerts' => ['label' => 'Which alerts go where', 'help' => 'Choose which channel gets which alert.', 'permission' => 'notifications.settings', 'order' => 80],
        'appearance' => ['label' => 'Appearance', 'help' => 'The look of your shop: style pack, colours, fonts, menus, announcement bar, social links and footer text.', 'permission' => 'appearance.manage', 'order' => 45],
        'payments' => ['label' => 'Payments', 'help' => 'How customers can pay: cash on delivery, bKash and Nagad.', 'permission' => 'payments.settings', 'order' => 55],
        'providers' => ['label' => 'Courier and SMS', 'help' => 'The outside services that book parcels and send text messages.', 'permission' => 'settings.manage', 'order' => 56],
        'messages' => ['label' => 'Customer messages', 'help' => 'The words customers get by SMS, WhatsApp and one-click links. Leave one empty to use the standard text.', 'permission' => 'settings.manage', 'order' => 57],
        'security' => ['label' => 'Security', 'help' => 'How long an admin can stay signed in.', 'permission' => 'settings.manage', 'order' => 50],
    ],

    'fields' => [
        // ---- shop ----
        'shop_name' => ['group' => 'shop', 'label' => 'Shop name', 'help' => 'Shown in the browser tab, on orders and in emails.', 'type' => 'text', 'default' => '', 'max' => 80, 'required' => true, 'public' => true],
        'shop_phone' => ['group' => 'shop', 'label' => 'Phone number', 'help' => 'For example 01712 345678 or +880 1712 345678.', 'type' => 'phone', 'default' => '', 'public' => true],
        'shop_email' => ['group' => 'shop', 'label' => 'Shop email', 'help' => 'The address customers can write to.', 'type' => 'email', 'default' => '', 'public' => true],
        'shop_address' => ['group' => 'shop', 'label' => 'Shop address', 'help' => 'Shown on the contact page and in the footer.', 'type' => 'textarea', 'default' => '', 'max' => 300, 'public' => true],
        'shop_timezone' => ['group' => 'shop', 'label' => 'Time zone', 'help' => 'Order times in the admin are shown in this time zone. Bangladesh is Asia/Dhaka.', 'type' => 'choice', 'default' => 'Asia/Dhaka', 'public' => true, 'choices' => [
            'Asia/Dhaka' => 'Asia/Dhaka (Bangladesh)', 'Asia/Kolkata' => 'Asia/Kolkata (India)', 'Asia/Karachi' => 'Asia/Karachi (Pakistan)',
            'Asia/Kathmandu' => 'Asia/Kathmandu (Nepal)', 'Asia/Colombo' => 'Asia/Colombo (Sri Lanka)', 'Asia/Dubai' => 'Asia/Dubai (UAE)',
            'Asia/Riyadh' => 'Asia/Riyadh (Saudi Arabia)', 'Asia/Singapore' => 'Asia/Singapore', 'Asia/Kuala_Lumpur' => 'Asia/Kuala_Lumpur (Malaysia)',
            'Asia/Bangkok' => 'Asia/Bangkok (Thailand)', 'Asia/Hong_Kong' => 'Asia/Hong_Kong', 'Asia/Tokyo' => 'Asia/Tokyo (Japan)',
            'Europe/London' => 'Europe/London (UK)', 'Europe/Paris' => 'Europe/Paris', 'America/New_York' => 'America/New_York',
            'America/Los_Angeles' => 'America/Los_Angeles', 'Australia/Sydney' => 'Australia/Sydney', 'UTC' => 'UTC',
        ]],
        'shop_logo' => ['group' => 'shop', 'label' => 'Logo', 'help' => 'JPEG, PNG or WebP, up to 5 MB. It is made at most 600 px wide.', 'type' => 'image', 'default' => '', 'public' => true, 'readonly' => true],

        // ---- delivery (task 05 reads these exact keys) ----
        'delivery_charge_default' => ['group' => 'delivery', 'label' => 'Delivery charge', 'help' => 'Taka. Used when the delivery area is not in the list below. Enter 0 for free delivery.', 'type' => 'money', 'default' => '0', 'public' => true],
        'delivery_free_over' => ['group' => 'delivery', 'label' => 'Free delivery over', 'help' => 'Taka. Orders of this amount or more get free delivery. Leave empty to switch this off.', 'type' => 'money', 'default' => '', 'public' => true],
        'delivery_areas' => ['group' => 'delivery', 'label' => 'Delivery areas', 'help' => 'Add an area to give it its own charge, for example Dhaka city or Outside Dhaka. Up to 50.', 'type' => 'rows', 'default' => '[]', 'public' => true, 'max_rows' => 50, 'columns' => [
            'key' => ['label' => 'Short name', 'type' => 'slug', 'max' => 40, 'unique' => true, 'help' => 'Lower-case letters, digits and hyphens, for example dhaka-city.'],
            'label' => ['label' => 'Area name', 'type' => 'text', 'max' => 60, 'help' => 'What customers see.'],
            'charge' => ['label' => 'Charge (taka)', 'type' => 'money', 'help' => '0 or more.'],
        ]],

        // ---- seo ----
        'seo_default_title' => ['group' => 'seo', 'label' => 'Default page title', 'help' => 'Used when a page has no title of its own. Up to 60 characters shows fully in Google.', 'type' => 'text', 'default' => '', 'max' => 60, 'public' => true],
        'seo_default_description' => ['group' => 'seo', 'label' => 'Default description', 'help' => 'One or two sentences about your shop. Up to 155 characters.', 'type' => 'textarea', 'default' => '', 'max' => 155, 'public' => true],
        'seo_share_text' => ['group' => 'seo', 'label' => 'Text for social sharing', 'help' => 'Shown when someone shares a link to your shop on Facebook or WhatsApp.', 'type' => 'textarea', 'default' => '', 'max' => 200, 'public' => true],

        // ---- chat ----
        'chat_buttons_enabled' => ['group' => 'chat', 'label' => 'Show chat buttons on the shop', 'help' => 'Turn on to show the buttons. Only links that are filled in below appear.', 'type' => 'bool', 'default' => '0', 'public' => true],
        'chat_whatsapp_url' => ['group' => 'chat', 'label' => 'WhatsApp link', 'help' => 'Example: https://wa.me/8801712345678 (your number with the country code, no plus sign or spaces).', 'type' => 'url', 'default' => '', 'hosts' => ['wa.me', 'wa.link', 'api.whatsapp.com'], 'public' => true, 'public_when' => 'chat_buttons_enabled'],
        'chat_messenger_url' => ['group' => 'chat', 'label' => 'Messenger link', 'help' => 'Example: https://m.me/yourpagename', 'type' => 'url', 'default' => '', 'hosts' => ['m.me', 'www.messenger.com', 'www.facebook.com'], 'public' => true, 'public_when' => 'chat_buttons_enabled'],

        // ---- appearance (task 12). The Appearance page saves these; saving also rewrites public_html/assets/theme.css ----
        'appearance_pack' => ['group' => 'appearance', 'label' => 'Style pack', 'help' => 'The starting look. The colours, fonts and shapes below start from this pack.', 'type' => 'choice', 'default' => 'clean-light', 'choices' => \App\Appearance\Packs::choices(), 'public' => true],
        'appearance_primary_color' => ['group' => 'appearance', 'label' => 'Main colour', 'help' => 'Used for buttons and highlights. Leave empty to use the pack\'s colour. Text on it turns black or white automatically so it stays readable.', 'type' => 'color', 'default' => '', 'public' => true],
        'appearance_accent_color' => ['group' => 'appearance', 'label' => 'Accent colour', 'help' => 'Used for small text such as prices and labels, so it must be easy to read on your page background. Leave empty to use the pack\'s colour.', 'type' => 'color', 'default' => '', 'public' => true],
        'appearance_heading_font' => ['group' => 'appearance', 'label' => 'Heading font', 'help' => 'Fonts are stored on your own site; nothing loads from other websites.', 'type' => 'choice', 'default' => '', 'choices' => $pickOrPack($fontChoices, 'font'), 'public' => true],
        'appearance_body_font' => ['group' => 'appearance', 'label' => 'Body font', 'help' => 'The font for normal text.', 'type' => 'choice', 'default' => '', 'choices' => $pickOrPack($fontChoices, 'font'), 'public' => true],
        'appearance_radius' => ['group' => 'appearance', 'label' => 'Corners', 'help' => 'How round the corners of buttons, cards and pictures are.', 'type' => 'choice', 'default' => '', 'choices' => $pickOrPack(\App\Appearance\Config::choices('radius'), 'corners'), 'public' => true],
        'appearance_density' => ['group' => 'appearance', 'label' => 'Spacing', 'help' => 'How much empty space there is between things.', 'type' => 'choice', 'default' => '', 'choices' => $pickOrPack(\App\Appearance\Config::choices('density'), 'spacing'), 'public' => true],
        'appearance_button_style' => ['group' => 'appearance', 'label' => 'Buttons', 'help' => 'Solid, outline or pill-shaped buttons.', 'type' => 'choice', 'default' => '', 'choices' => $pickOrPack(\App\Appearance\Config::choices('button_style'), 'buttons'), 'public' => true],

        // ---- storefront look (the 11-axis look). The Storefront tab saves these two values; nothing else may write them.
        // They are read on the server only, so they are not public and never reach the shop page as settings.
        'storefront_axes' => ['group' => 'appearance', 'label' => 'Storefront layout', 'help' => 'Saved from the Appearance page, Storefront tab.', 'type' => 'json', 'default' => '', 'max' => 4000],
        'storefront_colors' => ['group' => 'appearance', 'label' => 'Storefront colour changes', 'help' => 'Saved from the Appearance page, Storefront tab.', 'type' => 'json', 'default' => '', 'max' => 4000],

        'announcement_enabled' => ['group' => 'appearance', 'label' => 'Show the announcement bar', 'help' => 'A thin bar at the top of every page, for example "Free delivery this week".', 'type' => 'bool', 'default' => '0', 'public' => true],
        'announcement_text' => ['group' => 'appearance', 'label' => 'Announcement text', 'help' => 'Up to 160 characters, plain text.', 'type' => 'text', 'default' => '', 'max' => 160, 'pattern' => $noMarkup, 'pattern_message' => $noMarkupMsg, 'public' => true, 'public_when' => 'announcement_enabled'],
        'announcement_link' => ['group' => 'appearance', 'label' => 'Announcement link', 'help' => 'Optional. A page on your shop such as /category/sale, or a full https:// address.', 'type' => 'link', 'default' => '', 'public' => true, 'public_when' => 'announcement_enabled'],

        'social_facebook' => ['group' => 'appearance', 'label' => 'Facebook page', 'help' => 'Example: https://www.facebook.com/yourshop', 'type' => 'url', 'default' => '', 'hosts' => ['facebook.com', 'www.facebook.com', 'm.facebook.com', 'fb.com', 'www.fb.com'], 'public' => true],
        'social_instagram' => ['group' => 'appearance', 'label' => 'Instagram', 'help' => 'Example: https://www.instagram.com/yourshop', 'type' => 'url', 'default' => '', 'hosts' => ['instagram.com', 'www.instagram.com'], 'public' => true],
        'social_youtube' => ['group' => 'appearance', 'label' => 'YouTube', 'help' => 'Example: https://www.youtube.com/@yourshop', 'type' => 'url', 'default' => '', 'hosts' => ['youtube.com', 'www.youtube.com', 'm.youtube.com', 'youtu.be'], 'public' => true],
        'social_tiktok' => ['group' => 'appearance', 'label' => 'TikTok', 'help' => 'Example: https://www.tiktok.com/@yourshop', 'type' => 'url', 'default' => '', 'hosts' => ['tiktok.com', 'www.tiktok.com', 'vm.tiktok.com'], 'public' => true],

        'footer_about' => ['group' => 'appearance', 'label' => 'Footer: about your shop', 'help' => 'A short text for the footer. Up to 300 characters, plain text.', 'type' => 'textarea', 'default' => '', 'max' => 300, 'pattern' => $noMarkup, 'pattern_message' => $noMarkupMsg, 'public' => true],
        'footer_copyright' => ['group' => 'appearance', 'label' => 'Footer: copyright line', 'help' => 'For example "© 2026 Your Shop. All rights reserved." Plain text.', 'type' => 'text', 'default' => '', 'max' => 120, 'pattern' => $noMarkup, 'pattern_message' => $noMarkupMsg, 'public' => true],

        // ---- payments (task 10). Secrets are encrypted and never leave the server. The storefront reads only PaymentSettings::publicMethods() ----
        'cod_enabled' => ['group' => 'payments', 'label' => 'Accept cash on delivery', 'help' => 'Customers pay the courier when the parcel arrives.', 'type' => 'bool', 'default' => '1'],
        'cod_label' => ['group' => 'payments', 'label' => 'Cash on delivery name', 'help' => 'What customers see at checkout.', 'type' => 'text', 'default' => 'Cash on delivery', 'max' => 60, 'required' => true, 'pattern' => '/^[^<>]*$/uD', 'pattern_message' => 'Plain text only: remove the < and > characters.'],
        'bkash_enabled' => ['group' => 'payments', 'label' => 'Accept bKash', 'help' => 'Switch on after you have finished the bKash set-up below.', 'type' => 'bool', 'default' => '0'],
        'bkash_mode' => ['group' => 'payments', 'label' => 'How bKash payments work', 'help' => 'Manual: the customer sends money to your own bKash number and types the transaction ID. Online payment: the customer pays on bKash\'s own page and your shop confirms it automatically.', 'type' => 'choice', 'default' => 'manual', 'choices' => ['manual' => 'Manual (send money and enter the transaction ID)', 'gateway' => 'Online payment (bKash checkout page)']],
        'bkash_sandbox' => ['group' => 'payments', 'label' => 'Test mode (sandbox)', 'help' => 'Test mode: no real money moves. Switch it off only when bKash has given you live details.', 'type' => 'bool', 'default' => '1'],
        'bkash_app_key' => ['group' => 'payments', 'label' => 'App key', 'help' => 'From your bKash merchant credentials. Used for online payment only.', 'type' => 'secret'],
        'bkash_app_secret' => ['group' => 'payments', 'label' => 'App secret', 'help' => 'From your bKash merchant credentials. Keep it private.', 'type' => 'secret'],
        'bkash_username' => ['group' => 'payments', 'label' => 'Username', 'help' => 'The API username bKash gave you.', 'type' => 'secret'],
        'bkash_password' => ['group' => 'payments', 'label' => 'Password', 'help' => 'The API password bKash gave you. Keep it private.', 'type' => 'secret'],
        'bkash_manual_number' => ['group' => 'payments', 'label' => 'Your bKash number (manual mode)', 'help' => 'The bKash number customers send money to, for example 01712345678.', 'type' => 'phone', 'default' => ''],
        'bkash_manual_note' => ['group' => 'payments', 'label' => 'Instructions for customers (manual mode)', 'help' => 'Plain text shown at checkout, for example: Send the exact total using Send Money, then type the transaction ID.', 'type' => 'textarea', 'default' => '', 'max' => 500, 'pattern' => '/^[^<>]*$/uD', 'pattern_message' => 'Plain text only: remove the < and > characters.'],
        // ---- Nagad (task 11). NOT TESTED WITH REAL NAGAD. The private key is a secret (encrypted); Nagad's public key is not. Both are checked when saved. ----
        'nagad_enabled' => ['group' => 'payments', 'label' => 'Accept Nagad', 'help' => 'Switch on after you have finished the Nagad set-up below.', 'type' => 'bool', 'default' => '0'],
        'nagad_mode' => ['group' => 'payments', 'label' => 'How Nagad payments work', 'help' => 'Manual: the customer sends money to your own Nagad number and types the transaction ID. Online payment: the customer pays on Nagad\'s page and your shop confirms it. Online payment has not been tested with real Nagad yet: use manual until you have confirmed a test payment.', 'type' => 'choice', 'default' => 'manual', 'choices' => ['manual' => 'Manual (send money and enter the transaction ID)', 'gateway' => 'Online payment (Nagad checkout page), not tested with real Nagad yet']],
        'nagad_sandbox' => ['group' => 'payments', 'label' => 'Nagad test mode (sandbox)', 'help' => 'Test mode: no real money moves. Switch it off only when Nagad has given you live details.', 'type' => 'bool', 'default' => '1'],
        'nagad_merchant_id' => ['group' => 'payments', 'label' => 'Nagad merchant ID', 'help' => 'Given to you by Nagad when your merchant application is approved. Used for online payment only.', 'type' => 'text', 'default' => '', 'max' => 40, 'pattern' => '/^[A-Za-z0-9_-]*$/D', 'pattern_message' => 'Letters, digits, dash and underscore only.'],
        'nagad_merchant_account' => ['group' => 'payments', 'label' => 'Nagad merchant account number', 'help' => 'The wallet number of your Nagad merchant account, for example 01712345678.', 'type' => 'text', 'default' => '', 'max' => 20, 'pattern' => '/^(\\+?88)?01[0-9]{9}$|^$/D', 'pattern_message' => 'Enter an 11-digit mobile number that starts with 01.'],
        'nagad_pg_public_key' => ['group' => 'payments', 'label' => 'Nagad\'s public key', 'help' => 'The public key Nagad gave you. It is not secret. Paste it with or without the BEGIN and END lines.', 'type' => 'textarea', 'default' => '', 'max' => 4000, 'pem' => 'public'],
        'nagad_merchant_private_key' => ['group' => 'payments', 'label' => 'Your private key', 'help' => 'The private key you made (its public half is the one you gave Nagad). Keep it private: it is saved encrypted and never shown again.', 'type' => 'secret', 'pem' => 'private', 'max' => 4000],
        'nagad_manual_number' => ['group' => 'payments', 'label' => 'Your Nagad number (manual mode)', 'help' => 'The Nagad number customers send money to, for example 01712345678.', 'type' => 'phone', 'default' => ''],
        'nagad_manual_note' => ['group' => 'payments', 'label' => 'Nagad instructions for customers (manual mode)', 'help' => 'Plain text shown at checkout, for example: Send the exact total using Send Money, then type the transaction ID.', 'type' => 'textarea', 'default' => '', 'max' => 500, 'pattern' => '/^[^<>]*$/uD', 'pattern_message' => 'Plain text only: remove the < and > characters.'],

        // ---- security (task 02 reads these two keys) ----
        'admin_idle_minutes' => ['group' => 'security', 'label' => 'Sign out after minutes without activity', 'help' => 'Between 5 and 240. An admin who does nothing for this long must sign in again.', 'type' => 'int', 'default' => '30', 'min' => 5, 'max' => 240],
        'admin_max_hours' => ['group' => 'security', 'label' => 'Longest time signed in (hours)', 'help' => 'Between 1 and 24. After this time everyone must sign in again, even if active.', 'type' => 'int', 'default' => '12', 'min' => 1, 'max' => 24],
        // ---- notifications (task 08) ----
        'telegram_enabled' => ['group' => 'telegram', 'label' => 'Send alerts to Telegram', 'help' => 'Switch on after you have filled in the bot token and chat ID below.', 'type' => 'bool', 'default' => '0'],
        'telegram_bot_token' => ['group' => 'telegram', 'label' => 'Bot token', 'help' => 'The long text BotFather gave you when you made the bot. It looks like 123456789:AA... Keep it private.', 'type' => 'secret'],
        'telegram_chat_id' => ['group' => 'telegram', 'label' => 'Chat ID', 'help' => 'A number (a group number starts with a minus) or a channel name like @myshopalerts.', 'type' => 'text', 'default' => '', 'max' => 40, 'pattern' => '/^(-?[0-9]{1,20}|@[A-Za-z][A-Za-z0-9_]{4,31})$/D', 'pattern_message' => 'Enter a number such as 123456789 or -1001234567890, or a channel name such as @myshopalerts.'],

        'smtp_enabled' => ['group' => 'email', 'label' => 'Send alerts by email', 'help' => 'Switch on after you have filled in the mail server details below.', 'type' => 'bool', 'default' => '0'],
        'smtp_host' => ['group' => 'email', 'label' => 'Mail server (host)', 'help' => 'For example smtp.gmail.com or mail.yourshop.com.', 'type' => 'text', 'default' => '', 'max' => 190, 'pattern' => '/^[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?$/D', 'pattern_message' => 'Enter only the server name, for example smtp.gmail.com (no https:// and no spaces).'],
        'smtp_port' => ['group' => 'email', 'label' => 'Port', 'help' => '465 with SSL is the most reliable on shared hosting. 587 is used with TLS.', 'type' => 'int', 'default' => '465', 'min' => 1, 'max' => 65535],
        'smtp_encryption' => ['group' => 'email', 'label' => 'Security', 'help' => 'Use SSL with port 465, or TLS with port 587.', 'type' => 'choice', 'default' => 'ssl', 'choices' => ['ssl' => 'SSL (port 465)', 'tls' => 'TLS (port 587)', 'none' => 'None (not recommended)']],
        'smtp_username' => ['group' => 'email', 'label' => 'User name', 'help' => 'Usually the full email address.', 'type' => 'text', 'default' => '', 'max' => 190],
        'smtp_password' => ['group' => 'email', 'label' => 'Password', 'help' => 'For Gmail use an app password, not your normal password.', 'type' => 'secret'],
        'email_from_name' => ['group' => 'email', 'label' => 'Sender name', 'help' => 'Shown as the sender, for example your shop name.', 'type' => 'text', 'default' => '', 'max' => 80],
        'email_from_address' => ['group' => 'email', 'label' => 'Sender email address', 'help' => 'Most providers only allow an address that belongs to your mail account.', 'type' => 'email', 'default' => ''],
        'notify_email_to' => ['group' => 'email', 'label' => 'Send alerts to', 'help' => 'One to three email addresses, separated by commas.', 'type' => 'emails', 'default' => ''],

        // ---- WhatsApp (task 09) ----
        'wa_enabled' => ['group' => 'whatsapp', 'label' => 'Send alerts to WhatsApp', 'help' => 'Switch on after you have filled in everything below and created the template.', 'type' => 'bool', 'default' => '0'],
        'wa_phone_number_id' => ['group' => 'whatsapp', 'label' => 'Phone number ID', 'help' => 'A long number from the API Setup page in Meta (WhatsApp, then API Setup). It is not your phone number.', 'type' => 'text', 'default' => '', 'max' => 25, 'pattern' => '/^[0-9]{5,25}$/D', 'pattern_message' => 'Enter digits only, for example 106540352242922.'],
        'wa_access_token' => ['group' => 'whatsapp', 'label' => 'Access token', 'help' => 'A permanent token made from a System User in Meta Business. A temporary token stops working after a day. Keep it private.', 'type' => 'secret'],
        'wa_owner_numbers' => ['group' => 'whatsapp', 'label' => 'Your WhatsApp numbers', 'help' => 'One to three numbers that get the alerts, separated by commas. Write 01712345678 or +8801712345678, both work.', 'type' => 'phones', 'default' => ''],
        'wa_template_name' => ['group' => 'whatsapp', 'label' => 'Template name', 'help' => 'The name you gave the template in Meta. Lower-case letters, digits and underscores.', 'type' => 'text', 'default' => 'shop_order_alert', 'max' => 100, 'pattern' => '/^[a-z0-9_]{1,100}$/D', 'pattern_message' => 'Use only small letters, digits and underscores, for example shop_order_alert.'],
        'wa_template_language' => ['group' => 'whatsapp', 'label' => 'Template language code', 'help' => 'The language you chose for the template, for example en or en_US.', 'type' => 'text', 'default' => 'en', 'max' => 10, 'pattern' => '/^[a-z]{2,3}(_[A-Z]{2})?$/D', 'pattern_message' => 'Use a code such as en, en_US or bn.'],

        // ---- Messenger (task 09) ----
        'fb_enabled' => ['group' => 'messenger', 'label' => 'Send alerts to Messenger', 'help' => 'Switch on after you have filled in the page details and chosen yourself in the list below.', 'type' => 'bool', 'default' => '0'],
        'fb_page_id' => ['group' => 'messenger', 'label' => 'Page ID', 'help' => 'The number of your Facebook Page (Page settings, Page transparency, Page ID).', 'type' => 'text', 'default' => '', 'max' => 25, 'pattern' => '/^[0-9]{5,25}$/D', 'pattern_message' => 'Enter digits only.'],
        'fb_page_access_token' => ['group' => 'messenger', 'label' => 'Page access token', 'help' => 'Made in your Meta app for your Page. Keep it private.', 'type' => 'secret'],
        'fb_app_secret' => ['group' => 'messenger', 'label' => 'App secret', 'help' => 'From App settings, Basic in your Meta app. The shop uses it to check that messages really come from Meta. Keep it private.', 'type' => 'secret'],
        'fb_webhook_verify_token' => ['group' => 'messenger', 'label' => 'Verify token', 'help' => 'Any private text you make up. Paste the same text into the webhook settings in Meta. The Generate button makes a good one.', 'type' => 'secret'],
        'fb_owner_psid' => ['group' => 'messenger', 'label' => 'Your Messenger ID', 'help' => 'Filled in when you choose yourself in the list of people who messaged your Page. You can leave it empty.', 'type' => 'text', 'default' => '', 'max' => 30, 'pattern' => '/^[0-9]{5,30}$/D', 'pattern_message' => 'Enter digits only, or choose yourself from the list.'],

        'notification_routes' => ['group' => 'alerts', 'label' => 'Which alerts go where', 'help' => 'A channel only sends when it is switched on and set up.', 'type' => 'routes',
            'default' => '{"new_order":["telegram","email"],"payment_needs_verification":["telegram","email"],"order_cancelled":["telegram"]}',
            'events' => ['new_order' => 'New order', 'payment_needs_verification' => 'Payment needs checking', 'order_cancelled' => 'Order cancelled'],
            'channels' => ['telegram' => 'Telegram', 'email' => 'Email', 'whatsapp' => 'WhatsApp', 'messenger' => 'Messenger']],

        // ---- Courier and SMS providers (foundation F3). Provider code reads these through App\Providers\ProviderSettings. ----
        'courier_provider' => ['group' => 'providers', 'label' => 'Courier service', 'help' => 'Which parcel service the shop books with. Choose none to keep courier booking switched off.', 'type' => 'choice', 'default' => '', 'choices' => ['' => 'None', 'fake' => 'Test courier (no real parcel)']],
        'courier_api_key' => ['group' => 'providers', 'label' => 'Courier API key', 'help' => 'From your courier account. Keep it private.', 'type' => 'secret'],
        'courier_api_secret' => ['group' => 'providers', 'label' => 'Courier API secret', 'help' => 'Only if your courier gives you a second key. Keep it private.', 'type' => 'secret'],
        'sms_provider' => ['group' => 'providers', 'label' => 'SMS gateway', 'help' => 'Which SMS service sends your text messages. Choose none to keep sending switched off.', 'type' => 'choice', 'default' => '', 'choices' => ['' => 'None', 'fake' => 'Test SMS gateway (no message sent)']],
        'sms_api_key' => ['group' => 'providers', 'label' => 'SMS API key', 'help' => 'From your SMS gateway account. Keep it private.', 'type' => 'secret'],
        'sms_sender_id' => ['group' => 'providers', 'label' => 'SMS sender ID', 'help' => 'The name customers see as the sender, if your gateway needs one. Letters, digits and spaces only.', 'type' => 'text', 'default' => '', 'max' => 20, 'pattern' => '/^[A-Za-z0-9 ]{0,20}$/D', 'pattern_message' => 'Use letters, digits and spaces only.'],

        // ---- Customer messages (foundation F4). The standard text, the length limit and the allowed placeholders
        // live in App\Messages\Templates, so the form, the save check and the sender share one source. ----
        'msg_order_confirmed' => \App\Messages\Templates::setting('order_confirmed', 'Sent when an order is placed. One SMS is 160 characters, so keep it short.'),
        'msg_order_shipped' => \App\Messages\Templates::setting('order_shipped', 'Sent when you mark the order as on its way, with the courier name.'),
        'msg_order_delivered' => \App\Messages\Templates::setting('order_delivered', 'Sent when you mark the order as delivered.'),
        'msg_otp' => \App\Messages\Templates::setting('otp', 'The code a customer types to prove their phone number. Never add other details here.'),
        'msg_cart_reminder' => \App\Messages\Templates::setting('cart_reminder', 'Sent to a customer who left items in the cart without ordering.'),
        'msg_whatsapp_product' => \App\Messages\Templates::setting('whatsapp_product', 'The text that fills in when a customer taps Order on WhatsApp on a product page.'),
        'msg_whatsapp_cart' => \App\Messages\Templates::setting('whatsapp_cart', 'The text that fills in when a customer taps Order on WhatsApp from the cart.'),
    ],
];
