<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Auth;
use App\Catalog;
use App\Csrf;
use App\Db;
use App\Http;
use App\HttpException;
use App\I18n;
use App\IdPhoto;
use App\Images;
use App\Orders;

/**
 * Admin: xem ảnh gốc và ảnh thẻ đã xử lý cạnh nhau, mở lại công cụ chỉnh (cùng code với trang khách: idphoto.js)
 * để sửa trước khi in (SPEC 4). Chủ tiệm và nhân viên đều làm được (việc xử lý đơn, như in lại — D-029).
 */
final class AdminIdPhoto
{
    /** @return array{0:array,1:array,2:array,3:array,4:array} đơn, dòng, ảnh đã xử lý, ảnh gốc, mẫu */
    private static function load(string $itemId): array
    {
        $it = Db::one('SELECT * FROM order_items WHERE id = ?', [(int) $itemId]);
        $o = $it ? Orders::find((int) $it['order_id']) : null;
        $out = $it ? Db::one('SELECT * FROM order_photos WHERE id = ? AND order_id = ?', [$it['photo_id'], $it['order_id']]) : null;
        $src = $out && $out['src_id'] !== null ? Db::one('SELECT * FROM order_photos WHERE id = ? AND order_id = ?', [$out['src_id'], $it['order_id']]) : null;
        $size = $it ? Catalog::size((int) $it['size_id']) : null;
        if ($it === null || $o === null || $out === null || $src === null || $size === null || $it['product_type'] !== IdPhoto::TYPE) {
            throw new HttpException(404, 'not_found');
        }
        if ($out['file'] === '' || $src['file'] === '') {
            throw new HttpException(410, 'photos_deleted');
        }
        return [$o, $it, $out, $src, IdPhoto::preset($size, 'vi')];
    }

    public static function tool(string $itemId): never
    {
        Auth::require();
        [$o, $it, $out, $src, $preset] = self::load($itemId);
        $p = $preset;
        unset($p['row']);
        $p['guides'] = IdPhoto::guides($p);
        I18n::use('vi');
        Admin::page('admin/idphoto', [
            'title' => 'Ảnh thẻ · ' . Orders::displayCode((string) $o['code']), 'nav' => 'orders', 'o' => $o, 'it' => $it, 'out' => $out, 'src' => $src,
            'preset' => $preset, 'meta' => IdPhoto::meta($out) ?? [], 'editable' => IdPhoto::canReedit($o, $it),
            'boot' => [
                'presets' => [$p], 'presetId' => $p['id'], 'ai' => IdPhoto::aiReady(), 'state' => IdPhoto::meta($out),
                'src' => '/admin/anh/' . (int) $src['id'] . '?full=1', 'save' => '/admin/dong/' . (int) $it['id'] . '/anh-the',
                'back' => '/admin/don/' . (int) $o['id'], 'csrf' => Csrf::token(), 'i18n' => I18n::jsDict(),
            ],
        ]);
    }

    /** Lưu ảnh đã xử lý mới (multipart: processed, params). Trả JSON (cả khi lỗi, để công cụ báo đúng lý do). */
    public static function save(string $itemId): never
    {
        $user = Auth::require();
        Csrf::verify();
        try {
            self::store($itemId, $user);
        } catch (HttpException $e) {
            Http::json(['ok' => false, 'error' => $e->errorCode], $e->status);
        }
    }

    /** @throws HttpException */
    private static function store(string $itemId, string $user): never
    {
        [$o, $it, , $src, $preset] = self::load($itemId);
        if (!IdPhoto::canReedit($o, $it)) {
            throw new HttpException(409, 'not_editable');
        }
        $f = $_FILES['processed'] ?? null;
        if (!is_array($f) || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
            throw new HttpException(400, 'no_file');
        }
        $stored = Images::store($f['tmp_name']);
        $meta = IdPhoto::sanitizeMeta((string) ($_POST['params'] ?? ''), $preset, (int) $src['w_px'], (int) $src['h_px']);
        if (!IdPhoto::sizeMatches((int) $stored['w'], (int) $stored['h'], $preset) || $meta === null) {
            Images::delete($stored['file']);
            throw new HttpException(422, $meta === null ? 'invalid_params' : 'id_size_mismatch');
        }
        IdPhoto::replaceProcessed($o, $it, $stored, $meta, $user);
        Admin::flash('Đã lưu ảnh thẻ mới. File in sẽ được tạo lại.', 'ok');
        Http::json(['ok' => true, 'back' => '/admin/don/' . (int) $o['id']]);
    }
}
