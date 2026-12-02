<?php
declare(strict_types=1);

namespace App\Settings;

use App\Orders\Money;

/**
 * Checks and normalises one value for one registry field. Pure functions, no database.
 * check() returns [string $storedValue, array $errors]. $errors is a map: '' = message for the whole field,
 * '2.key' = message for the "key" column of row 2 (rows only). An empty $errors means the value is good.
 */
final class FieldValidator
{
    private const MAX_TAKA = 10000000;

    /** @return array{0:string,1:array<string,string>} */
    public static function check(array $f, mixed $v): array
    {
        $label = (string) $f['label'];
        if (isset($f['pem'])) {
            return self::pem($f, $v); // a pasted RSA key (task 11): 'pem' is 'private' or 'public'
        }
        switch ($f['type']) {
            case 'text':
            case 'textarea':
                return self::text($f, $v, $label);
            case 'int':
                return self::int($f, $v);
            case 'money':
                return self::moneyField($v, !empty($f['required']), (int) ($f['max'] ?? self::MAX_TAKA));
            case 'bool':
                return self::bool($v);
            case 'choice':
                return self::choice($f, $v);
            case 'email':
                return self::email($f, $v, $label);
            case 'phone':
                return self::phone($f, $v);
            case 'url':
                return self::url($f, $v);
            case 'secret':
                return self::secret($v);
            case 'rows':
                return self::rows($f, $v);
            case 'emails':
                return self::emails($f, $v);
            case 'phones':
                return self::phones($f, $v);
            case 'routes':
                return self::routes($f, $v);
            case 'color':
                return self::color($f, $v);
            case 'link':
                return self::link($f, $v);
            case 'json':
                return self::json($v);
            default: // image: only its own upload route may set it
                return ['', ['' => 'Use the upload button for this one.']];
        }
    }

    private static function err(string $msg): array
    {
        return ['', ['' => $msg]];
    }

    private static function text(array $f, mixed $v, string $label): array
    {
        if ($v === null) {
            $v = '';
        }
        if (!is_string($v)) {
            return self::err('Enter text.');
        }
        if (!preg_match('//u', $v)) {
            return self::err('Use normal text characters only.');
        }
        $s = str_replace(["\r\n", "\r"], "\n", $v);
        if ($f['type'] === 'text') {
            $s = trim((string) preg_replace('/\s+/u', ' ', $s));
            $bad = '/[\x00-\x1F\x7F]/';
        } else {
            $s = trim($s);
            $bad = '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/';
        }
        if (preg_match($bad, $s)) {
            return self::err('Remove the control characters from this text.');
        }
        $len = mb_strlen($s);
        if ($s === '' && !empty($f['required'])) {
            return self::err($label . ' is required.');
        }
        $max = (int) ($f['max'] ?? ($f['type'] === 'text' ? 200 : 1000));
        if ($len > $max) {
            return self::err("Use at most $max characters (now $len).");
        }
        $min = (int) ($f['min'] ?? 0);
        if ($s !== '' && $len < $min) {
            return self::err("Use at least $min characters.");
        }
        if ($s !== '' && isset($f['pattern']) && !preg_match((string) $f['pattern'], $s)) {
            return self::err((string) ($f['pattern_message'] ?? 'This is not in the right format.'));
        }
        return [$s, []];
    }

    private static function int(array $f, mixed $v): array
    {
        $min = (int) ($f['min'] ?? 0);
        $max = (int) ($f['max'] ?? 1000000000);
        $msg = "Enter a whole number between $min and $max.";
        if (is_string($v) && preg_match('/^-?\d{1,9}$/D', trim($v))) {
            $v = (int) trim($v);
        }
        if (!is_int($v) || $v < $min || $v > $max) {
            return self::err($msg);
        }
        return [(string) $v, []];
    }

    /** Public so the rows type can reuse it. Money is taka with up to two decimals, never negative. */
    public static function moneyField(mixed $v, bool $required, int $maxTaka = self::MAX_TAKA): array
    {
        if (is_float($v)) {
            $v = number_format($v, 2, '.', '');
        } elseif (is_int($v)) {
            $v = (string) $v;
        }
        if ($v === null || (is_string($v) && trim($v) === '')) {
            return $required ? self::err('Enter an amount in taka, for example 60 or 60.50.') : ['', []];
        }
        $c = is_string($v) ? Money::cents(trim($v)) : null;
        if ($c === null) {
            return self::err('Enter an amount in taka, for example 60 or 60.50.');
        }
        if ($c < 0) {
            return self::err('The amount cannot be negative.');
        }
        if ($c > $maxTaka * 100) {
            return self::err('This amount is too large.');
        }
        return [Money::dec($c), []];
    }

    private static function bool(mixed $v): array
    {
        if ($v === true || $v === 1 || $v === '1' || $v === 'true') {
            return ['1', []];
        }
        if ($v === false || $v === 0 || $v === '0' || $v === 'false') {
            return ['0', []];
        }
        return self::err('Choose on or off.');
    }

    private static function choice(array $f, mixed $v): array
    {
        if ((is_string($v) || is_int($v)) && in_array((string) $v, array_map('strval', array_keys($f['choices'])), true)) {
            return [(string) $v, []];
        }
        return self::err('Choose one of the options in the list.');
    }

    private static function email(array $f, mixed $v, string $label): array
    {
        $s = is_string($v) ? trim($v) : ($v === null ? '' : false);
        if ($s === false) {
            return self::err('Enter an email address.');
        }
        if ($s === '') {
            return !empty($f['required']) ? self::err($label . ' is required.') : ['', []];
        }
        if (strlen($s) > 120 || !filter_var($s, FILTER_VALIDATE_EMAIL)) {
            return self::err('Enter a valid email address, for example name@example.com.');
        }
        return [$s, []];
    }

    private static function phone(array $f, mixed $v): array
    {
        $s = is_string($v) ? trim($v) : ($v === null ? '' : false);
        if ($s === false) {
            return self::err('Enter a phone number.');
        }
        if ($s === '') {
            return !empty($f['required']) ? self::err('A phone number is required.') : ['', []];
        }
        $digits = preg_match_all('/\d/', $s);
        if (!preg_match('/^\+?[0-9][0-9 ()\-]{4,24}$/D', $s) || $digits < 6 || $digits > 15) {
            return self::err('Enter a phone number like 01712 345678 or +880 1712 345678.');
        }
        return [$s, []];
    }

    /** Only https links. If the field has "hosts", the host name must be exactly one of them. */
    private static function url(array $f, mixed $v): array
    {
        $s = is_string($v) ? trim($v) : ($v === null ? '' : false);
        if ($s === false) {
            return self::err('Enter a web address.');
        }
        if ($s === '') {
            return !empty($f['required']) ? self::err('A link is required.') : ['', []];
        }
        $start = 'The link must start with https:// (links like javascript: or data: are not allowed).';
        if (strlen($s) > 300 || preg_match('/[\x00-\x20\x7F\\\\]/', $s) || !preg_match('//u', $s)) {
            return self::err('This is not a valid link. Copy it again from the browser address bar.');
        }
        $p = parse_url($s);
        if ($p === false || !isset($p['scheme']) || strtolower($p['scheme']) !== 'https') {
            return self::err($start);
        }
        $host = strtolower((string) ($p['host'] ?? ''));
        if ($host === '' || !preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/D', $host)) {
            return self::err('This is not a valid link. Copy it again from the browser address bar.');
        }
        if (isset($p['user']) || isset($p['pass'])) {
            return self::err('Remove the user name or password from the link.');
        }
        if (isset($p['port']) && (int) $p['port'] !== 443) {
            return self::err('Remove the port number from the link.');
        }
        if (!empty($f['hosts']) && !in_array($host, array_map('strtolower', $f['hosts']), true)) {
            return self::err('Only links on ' . implode(', ', $f['hosts']) . ' are accepted here.');
        }
        return [$s, []];
    }

    /**
     * A pasted RSA key. The answer is a clean PEM, or a plain-words error that never contains the pasted text.
     * A private key pasted into the public box (and the other way round) gets its own message, because mixing them up is the usual mistake.
     */
    private static function pem(array $f, mixed $v): array
    {
        if (!is_string($v)) {
            return self::err('Paste the key as text.');
        }
        $t = trim($v);
        if ($t === '') {
            return ['', []];
        }
        if (!\App\Payments\Nagad\Keys::available()) {
            return self::err('This server has no PHP OpenSSL extension, so the key cannot be checked or used. Ask your host to enable it.');
        }
        $isPrivateKind = \App\Payments\Nagad\Keys::privatePem($t) !== null;
        $isPublicKind = \App\Payments\Nagad\Keys::publicPem($t) !== null;
        if ($f['pem'] === 'private') {
            $pem = \App\Payments\Nagad\Keys::privatePem($t);
            if ($pem !== null) {
                return [$pem, []];
            }
            if ($isPublicKind) {
                return self::err('This is a PUBLIC key. This box needs your own PRIVATE key (the one you made, not the one Nagad gave you).');
            }
            if (preg_match('/ENCRYPTED/i', $t)) {
                return self::err('This private key is protected by a passphrase. Make or export one without a passphrase and paste that.');
            }
            return self::err('This is not a readable RSA private key of at least 2048 bits. Paste the whole key, including the BEGIN and END lines if you have them.');
        }
        $pem = \App\Payments\Nagad\Keys::publicPem($t);
        if ($pem !== null) {
            return [$pem, []];
        }
        if ($isPrivateKind || preg_match('/PRIVATE KEY/i', $t)) {
            return self::err('This looks like a private key. Never paste your private key here: this box is for the public key Nagad gave you.');
        }
        return self::err('This is not a readable RSA public key of at least 2048 bits. Paste the whole key Nagad gave you.');
    }

    private static function secret(mixed $v): array
    {
        if (!is_string($v)) {
            return self::err('Enter the value as text.');
        }
        $s = trim($v);
        if (strlen($s) > 500 || preg_match('/[\x00-\x1F\x7F]/', $s)) {
            return self::err('This value is too long or contains characters that are not allowed. Copy it again.');
        }
        return [$s, []];
    }

    private static function rows(array $f, mixed $v): array
    {
        if ($v === null) {
            $v = [];
        }
        $max = (int) ($f['max_rows'] ?? 50);
        if (!is_array($v) || !array_is_list($v)) {
            return self::err('Send the rows as a list.');
        }
        if (count($v) > $max) {
            return self::err("You can add at most $max rows.");
        }
        $errors = [];
        $clean = [];
        $seen = [];
        foreach ($v as $i => $row) {
            if (!is_array($row) || array_is_list($row) && $row !== []) {
                $errors["$i"] = 'This row is not valid.';
                continue;
            }
            $out = [];
            foreach (array_keys($row) as $given) {
                if (!isset($f['columns'][$given])) {
                    $errors["$i.$given"] = 'This column does not exist.';
                }
            }
            foreach ($f['columns'] as $col => $def) {
                $cell = $row[$col] ?? null;
                $path = "$i.$col";
                $clabel = (string) ($def['label'] ?? $col);
                switch ($def['type']) {
                    case 'slug':
                        $s = is_string($cell) ? trim($cell) : '';
                        $m = (int) ($def['max'] ?? 40);
                        if (!preg_match('/^[a-z0-9-]{1,' . $m . '}$/D', $s)) {
                            $errors[$path] = "$clabel: use 1 to $m lower-case letters, digits or hyphens, with no spaces.";
                        } elseif (!empty($def['unique']) && isset($seen[$col][$s])) {
                            $errors[$path] = "$clabel is used twice. Each row needs its own.";
                        } else {
                            $seen[$col][$s] = true;
                            $out[$col] = $s;
                        }
                        break;
                    case 'money':
                        [$val, $e] = self::moneyField($cell, true);
                        if ($e) {
                            $errors[$path] = $clabel . ': ' . $e[''];
                        } else {
                            $out[$col] = $val;
                        }
                        break;
                    default: // text
                        [$val, $e] = self::text(['type' => 'text', 'max' => (int) ($def['max'] ?? 60), 'required' => true], $cell, $clabel);
                        if ($e) {
                            $errors[$path] = $e[''];
                        } else {
                            $out[$col] = $val;
                        }
                }
            }
            $clean[] = $out;
        }
        if ($errors) {
            $errors[''] = 'Fix the rows marked below.';
            return ['', $errors];
        }
        return [(string) json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), []];
    }

    /** One to three email addresses, comma, semicolon or line separated. Stored as "a@x.com, b@y.com". */
    private static function emails(array $f, mixed $v): array
    {
        if ($v === null) {
            $v = '';
        }
        if (!is_string($v)) {
            return self::err('Enter email addresses separated by commas.');
        }
        $parts = preg_split('/[,;\r\n]+/', $v) ?: [];
        $list = [];
        foreach ($parts as $p) {
            $p = trim($p);
            if ($p === '') {
                continue;
            }
            if (strlen($p) > 120 || !filter_var($p, FILTER_VALIDATE_EMAIL)) {
                return self::err("\"$p\" is not a valid email address.");
            }
            $list[strtolower($p)] = $p;
        }
        if (count($list) > 3) {
            return self::err('Enter at most three email addresses.');
        }
        if (!$list && !empty($f['required'])) {
            return self::err('Enter at least one email address.');
        }
        return [implode(', ', array_values($list)), []];
    }

    /** One to three phone numbers, comma, semicolon or line separated. Stored in international digits: "8801712345678, 8801811111111". */
    private static function phones(array $f, mixed $v): array
    {
        if ($v === null) {
            $v = '';
        }
        if (!is_string($v)) {
            return self::err('Enter phone numbers separated by commas.');
        }
        $list = [];
        foreach (preg_split('/[,;\r\n]+/', $v) ?: [] as $p) {
            $p = trim($p);
            if ($p === '') {
                continue;
            }
            $n = \App\Notifications\PhoneNumber::normalize($p);
            if ($n === null) {
                return self::err('"' . mb_substr($p, 0, 30) . '" is not a usable mobile number. Write it like 01712345678 or +8801712345678.');
            }
            $list[$n] = $n;
        }
        if (count($list) > 3) {
            return self::err('Enter at most three numbers.');
        }
        if (!$list && !empty($f['required'])) {
            return self::err('Enter at least one number.');
        }
        return [implode(', ', array_values($list)), []];
    }

    /** Which channels get which event: { "new_order": ["telegram","email"], ... }. Unknown events or channels are refused. */
    private static function routes(array $f, mixed $v): array
    {
        if ($v === null || $v === []) {
            $v = [];
        }
        if (!is_array($v) || ($v !== [] && array_is_list($v))) {
            return self::err('Send the alerts as an object: event name and a list of channels.');
        }
        $out = [];
        foreach ($f['events'] as $event => $label) {
            $out[(string) $event] = [];
        }
        foreach ($v as $event => $channels) {
            if (!isset($out[(string) $event])) {
                return self::err('Unknown alert: ' . (string) $event . '.');
            }
            if (!is_array($channels) || !array_is_list($channels)) {
                return self::err('Send a list of channels for each alert.');
            }
            foreach ($channels as $c) {
                if (!is_string($c) || !isset($f['channels'][$c])) {
                    return self::err('Unknown channel: ' . (is_string($c) ? $c : '?') . '.');
                }
                if (!in_array($c, $out[(string) $event], true)) {
                    $out[(string) $event][] = $c;
                }
            }
        }
        return [(string) json_encode($out, JSON_UNESCAPED_SLASHES), []];
    }

    /** A colour as #rrggbb (stored lower-case), or empty when the field is optional. Nothing else is ever accepted. */
    private static function color(array $f, mixed $v): array
    {
        if ($v === null) {
            $v = '';
        }
        if (!is_string($v) || strlen($v) > 30) {
            return self::err('Use a colour like #1a2b3c (a # and six letters or digits).');
        }
        $s = trim($v);
        if ($s === '') {
            return !empty($f['required']) ? self::err('A colour is required.') : ['', []];
        }
        if (!\App\Appearance\Contrast::isHex($s)) {
            return self::err('Use a colour like #1a2b3c (a # and six letters or digits).');
        }
        return [strtolower($s), []];
    }

    /**
     * A small JSON object stored as text (the storefront look). An array is accepted and encoded.
     * Empty means "not saved yet". Invalid JSON or anything over 4 KB is refused.
     */
    private static function json(mixed $v): array
    {
        if ($v === null) {
            $v = '';
        }
        if (is_array($v)) {
            $v = json_encode($v, JSON_UNESCAPED_SLASHES);
        }
        if (!is_string($v)) {
            return self::err('Send this value as JSON.');
        }
        $s = trim($v);
        if ($s === '') {
            return ['', []];
        }
        if (strlen($s) > 4096) {
            return self::err('This value is too large (the limit is 4096 characters).');
        }
        $decoded = json_decode($s, true);
        if (!is_array($decoded)) {
            return self::err('This value must be JSON, for example {"palette":"ocean"}.');
        }
        $out = json_encode($decoded, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return $out === false ? self::err('This value must be JSON.') : [$out, []];
    }

    /** A link on this shop (starts with /) or an https:// address. javascript:, data:, http: and anything else are refused. */
    private static function link(array $f, mixed $v): array
    {
        if ($v === null) {
            $v = '';
        }
        if (!is_string($v) || strlen($v) > 1000) {
            return self::err('This link is not valid.');
        }
        $s = trim($v);
        if ($s === '') {
            return !empty($f['required']) ? self::err('A link is required.') : ['', []];
        }
        $m = \App\Appearance\Address::check($s);
        return $m === null ? [$s, []] : self::err($m);
    }
}
