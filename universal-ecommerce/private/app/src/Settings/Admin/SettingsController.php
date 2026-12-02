<?php
declare(strict_types=1);

namespace App\Settings\Admin;

use App\Auth\Audit;
use App\Auth\Guard;
use App\Auth\Http;
use App\Auth\Permissions;
use App\Catalog\ImageStore;
use App\Settings\SettingsService;

final class SettingsController
{
    /** GET /admin/settings: the groups this person may see (none for a staff account), each with its fields. */
    public static function index(array $params, array $auth): void
    {
        $role = (string) $auth['user']['role'];
        Http::ok(['groups' => SettingsService::make()->describeAll(static fn(string $p): bool => Permissions::roleHas($role, $p))]);
    }

    /** GET /admin/settings/{group} */
    public static function show(array $params, array $auth): void
    {
        $svc = SettingsService::make();
        $group = self::group($svc, $params, $auth);
        Http::ok($svc->describeGroup($group));
    }

    /** PUT /admin/settings/{group}   body: { "values": { key: value }, "clear_secrets": [key] } */
    public static function update(array $params, array $auth): void
    {
        $svc = SettingsService::make();
        $group = self::group($svc, $params, $auth);
        $body = Http::body();
        $values = $body['values'] ?? [];

        // A setting can have its own permission; the person must hold it for every key they send.
        if (is_array($values)) {
            foreach (array_keys($values) as $key) {
                if ($svc->registry()->field((string) $key) !== null && $svc->registry()->field((string) $key)['group'] === $group) {
                    Guard::requirePermission($auth, $svc->registry()->permissionOf((string) $key));
                }
            }
        }

        [$clean, $clear, $errors] = $svc->validateGroup($group, $values, $body['clear_secrets'] ?? null);
        if ($errors) {
            Http::fail(422, 'validation_failed', 'Please fix the highlighted fields. Nothing was saved.', $errors);
        }
        if ($group === 'appearance') {
            // The look needs its own checks (contrast) and rewrites theme.css, so it has its own save.
            \App\Appearance\Admin\AppearanceController::saveSettings($svc, $clean, $auth);
        }
        $uid = (int) $auth['user']['id'];
        $changed = $svc->apply($group, $clean, $clear, $uid);
        if ($changed) {
            // keys only, never values
            Audit::log(Audit::SETTINGS_CHANGED, $uid, $group . ': ' . implode(', ', $changed));
        }
        Http::ok(['group' => $svc->describeGroup($group), 'changed' => $changed]);
    }

    /** GET /admin/config (any signed-in admin) */
    public static function config(array $params, array $auth): void
    {
        Http::ok(SettingsService::make()->config());
    }

    /** POST /admin/settings/shop/logo   multipart/form-data, one file in the field "image" */
    public static function logoUpload(array $params, array $auth): void
    {
        $svc = SettingsService::make();
        $tmp = self::uploadedFile();
        $store = ImageStore::make();
        $info = $store->storeSite($tmp);
        $old = $svc->logo();
        $uid = (int) $auth['user']['id'];
        try {
            $svc->setLogo($info, $uid);
        } catch (\Throwable $e) {
            $store->deleteSite($info['path']); // the new file must not stay behind if the setting could not be saved
            throw $e;
        }
        if ($old !== null && $old['path'] !== $info['path']) {
            $store->deleteSite($old['path']);
        }
        Audit::log(Audit::SETTINGS_CHANGED, $uid, 'shop: shop_logo');
        Http::ok(['logo' => $svc->logo()], 201);
    }

    /** DELETE /admin/settings/shop/logo */
    public static function logoDelete(array $params, array $auth): void
    {
        $svc = SettingsService::make();
        $old = $svc->logo();
        $uid = (int) $auth['user']['id'];
        $svc->clearLogo($uid);
        if ($old !== null) {
            ImageStore::make()->deleteSite($old['path']);
            Audit::log(Audit::SETTINGS_CHANGED, $uid, 'shop: shop_logo');
        }
        Http::ok(['logo' => null]);
    }

    /** Group from the path: unknown = 404, no permission = 403. */
    private static function group(SettingsService $svc, array $params, array $auth): string
    {
        $g = (string) ($params['group'] ?? '');
        if (!$svc->registry()->groupExists($g)) {
            Http::fail(404, 'not_found', 'That settings group does not exist.');
        }
        Guard::requirePermission($auth, $svc->registry()->group($g)['permission']);
        return $g;
    }

    private static function uploadedFile(): string
    {
        $none = 'Choose a picture to upload.';
        $f = $_FILES['image'] ?? null;
        if (!is_array($f) || !isset($f['error']) || is_array($f['error'])) {
            Http::fail(422, 'validation_failed', $none, ['image' => $none]);
        }
        switch ((int) $f['error']) {
            case UPLOAD_ERR_OK:
                break;
            case UPLOAD_ERR_NO_FILE:
                Http::fail(422, 'validation_failed', $none, ['image' => $none]);
            case UPLOAD_ERR_INI_SIZE:
            case UPLOAD_ERR_FORM_SIZE:
                $m = 'This picture is too big for the server (limit ' . ini_get('upload_max_filesize') . '; the shop allows 5 MB). Make it smaller.';
                Http::fail(422, 'validation_failed', $m, ['image' => $m]);
            case UPLOAD_ERR_PARTIAL:
                Http::fail(422, 'validation_failed', 'The upload was cut off. Please try again.', ['image' => 'The upload was cut off. Please try again.']);
            default:
                Http::fail(500, 'storage_unavailable', 'The server could not receive the file (no temporary folder or disk full). Ask your host.');
        }
        $tmp = (string) ($f['tmp_name'] ?? '');
        if ($tmp === '' || !is_uploaded_file($tmp)) {
            Http::fail(422, 'validation_failed', 'The upload was not accepted.', ['image' => 'The upload was not accepted.']);
        }
        return $tmp;
    }
}
