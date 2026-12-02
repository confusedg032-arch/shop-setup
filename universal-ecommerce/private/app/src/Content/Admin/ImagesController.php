<?php
declare(strict_types=1);

namespace App\Content\Admin;

use App\Auth\Audit;
use App\Auth\Http;
use App\Catalog\Admin\Support;
use App\Content\ContentImages;

final class ImagesController
{
    public static function index(array $params, array $auth): void
    {
        Http::ok(['items' => ContentImages::make()->list()]);
    }

    /** multipart/form-data with one file in the field "image" (and optional "alt_text"). */
    public static function upload(array $params, array $auth): void
    {
        $f = $_FILES['image'] ?? null;
        if (!is_array($f) || !isset($f['error']) || is_array($f['error'])) {
            Http::fail(422, 'validation_failed', 'Choose a picture to upload.', ['image' => 'Choose a picture to upload.']);
        }
        switch ((int) $f['error']) {
            case UPLOAD_ERR_OK:
                break;
            case UPLOAD_ERR_NO_FILE:
                Http::fail(422, 'validation_failed', 'Choose a picture to upload.', ['image' => 'Choose a picture to upload.']);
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
        $alt = isset($_POST['alt_text']) && is_string($_POST['alt_text']) ? $_POST['alt_text'] : '';
        $img = ContentImages::make()->add($tmp, $alt);
        Audit::log(Audit::CONTENT_IMAGE_CHANGED, Support::userId($auth), 'id ' . $img['id'] . ' added');
        Http::ok($img, 201);
    }

    /** Body: { "alt_text": "..." } */
    public static function update(array $params, array $auth): void
    {
        $id = Support::id($params, 'id', 'picture');
        $b = Http::body();
        $img = ContentImages::make()->setAlt($id, $b['alt_text'] ?? null);
        Audit::log(Audit::CONTENT_IMAGE_CHANGED, Support::userId($auth), 'id ' . $id . ' description changed');
        Http::ok($img);
    }

    public static function delete(array $params, array $auth): void
    {
        $id = Support::id($params, 'id', 'picture');
        ContentImages::make()->delete($id);
        Audit::log(Audit::CONTENT_IMAGE_CHANGED, Support::userId($auth), 'id ' . $id . ' deleted');
        Http::ok(['deleted' => true]);
    }
}
