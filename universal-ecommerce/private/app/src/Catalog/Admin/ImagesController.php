<?php
declare(strict_types=1);

namespace App\Catalog\Admin;

use App\Auth\Audit;
use App\Auth\Http;
use App\Catalog\ProductImages;

final class ImagesController
{
    /** multipart/form-data with one file in the field "image" (and optional "alt_text"). One photo per request, so the screen can show progress. */
    public static function upload(array $params, array $auth): void
    {
        $pid = Support::id($params, 'id', 'product');
        $f = $_FILES['image'] ?? null;
        if (!is_array($f) || !isset($f['error']) || is_array($f['error'])) {
            Http::fail(422, 'validation_failed', 'Choose a photo to upload.', ['image' => 'Choose a photo to upload.']);
        }
        switch ((int) $f['error']) {
            case UPLOAD_ERR_OK:
                break;
            case UPLOAD_ERR_NO_FILE:
                Http::fail(422, 'validation_failed', 'Choose a photo to upload.', ['image' => 'Choose a photo to upload.']);
            case UPLOAD_ERR_INI_SIZE:
            case UPLOAD_ERR_FORM_SIZE:
                $m = 'This photo is too big for the server (limit ' . ini_get('upload_max_filesize') . '; the shop allows 5 MB). Make it smaller.';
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
        $alt = isset($_POST['alt_text']) && is_string($_POST['alt_text']) ? $_POST['alt_text'] : '';
        $img = ProductImages::make()->add($pid, $tmp, $alt);
        Audit::log(Audit::PRODUCT_CHANGED, Support::userId($auth), 'id ' . $pid . ' photo added');
        Http::ok($img, 201);
    }

    public static function delete(array $params, array $auth): void
    {
        $pid = Support::id($params, 'id', 'product');
        $iid = Support::id($params, 'imageId', 'photo');
        ProductImages::make()->delete($pid, $iid);
        Audit::log(Audit::PRODUCT_CHANGED, Support::userId($auth), 'id ' . $pid . ' photo deleted');
        Http::ok(['deleted' => true]);
    }

    public static function reorder(array $params, array $auth): void
    {
        $pid = Support::id($params, 'id', 'product');
        $ids = Http::body()['ids'] ?? null;
        if (!is_array($ids) || !array_is_list($ids)) {
            Http::fail(422, 'validation_failed', 'Please fix the highlighted fields.', ['ids' => 'Send a list of photo ids.']);
        }
        $list = ProductImages::make()->reorder($pid, $ids);
        Audit::log(Audit::PRODUCT_CHANGED, Support::userId($auth), 'id ' . $pid . ' photos reordered');
        Http::ok(['items' => $list]);
    }

    public static function primary(array $params, array $auth): void
    {
        $pid = Support::id($params, 'id', 'product');
        $iid = Support::id($params, 'imageId', 'photo');
        $list = ProductImages::make()->setPrimary($pid, $iid);
        Audit::log(Audit::PRODUCT_CHANGED, Support::userId($auth), 'id ' . $pid . ' primary photo ' . $iid);
        Http::ok(['items' => $list]);
    }

    public static function update(array $params, array $auth): void
    {
        $pid = Support::id($params, 'id', 'product');
        $iid = Support::id($params, 'imageId', 'photo');
        $body = Http::body();
        if (!array_key_exists('alt_text', $body)) {
            Http::fail(422, 'validation_failed', 'Please fix the highlighted fields.', ['alt_text' => 'Send alt_text.']);
        }
        $img = ProductImages::make()->setAlt($pid, $iid, $body['alt_text']);
        Audit::log(Audit::PRODUCT_CHANGED, Support::userId($auth), 'id ' . $pid . ' photo ' . $iid . ' alt text');
        Http::ok($img);
    }
}
