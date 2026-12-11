<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Clock;
use App\Http;
use App\HttpException;
use App\Images;
use App\Orders;
use App\Payments;
use App\RateLimit;
use App\Schedule;
use App\Settings;

final class Api
{
    private static function draft(string $track): array
    {
        $tok = (string) ($_SERVER['HTTP_X_DRAFT_TOKEN'] ?? '');
        return Orders::draftFor($track, $tok);
    }

    private static function photoJson(array $p, string $track): array
    {
        return [
            'id' => (int) $p['id'],
            'name' => $p['orig_name'],
            'w' => (int) $p['w_px'],
            'h' => (int) $p['h_px'],
            'taken' => $p['taken_at'],
            'faces' => Images::faces($p),
            'thumb' => '/api/thumb/' . $track . '/' . (int) $p['id'],
        ];
    }

    /** Khung giờ còn trống cho đơn cần ?sheets=N tờ A4 (số tờ do /quote trả về; server kiểm lại khi chốt đơn). */
    public static function slots(): never
    {
        $sheets = max(1, min(2000, (int) ($_GET['sheets'] ?? 1)));
        Http::json(['ok' => true, 'accepting' => Settings::get('accepting') === '1', 'slots' => Schedule::current($sheets)]);
    }

    public static function createDraft(): never
    {
        RateLimit::guard('draft:' . Http::ip(), 30, 3600);
        if (Settings::get('accepting') !== '1') {
            throw new HttpException(503, 'not_accepting');
        }
        $body = Http::jsonBody();
        $o = Orders::createDraft((string) ($body['lang'] ?? 'vi'));
        Http::json(['ok' => true, 'track' => $o['track_token'], 'token' => $o['draft_token']], 201);
    }

    public static function getDraft(string $track): never
    {
        $o = self::draft($track);
        if ($o['status'] !== 'draft') {
            Http::json(['ok' => true, 'submitted' => true, 'track' => $track]);
        }
        $photos = array_map(fn ($p) => self::photoJson($p, $track), Orders::photos((int) $o['id']));
        Http::json(['ok' => true, 'submitted' => false, 'photos' => $photos, 'lines' => Orders::draftLines((int) $o['id'])]);
    }

    public static function upload(string $track): never
    {
        RateLimit::guard('upload:' . Http::ip(), 600, 3600);
        $o = self::draft($track);
        $len = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
        if ($len > 0 && $len > \App\SystemCheck::bytes((string) ini_get('post_max_size'))) {
            throw new HttpException(413, 'file_too_large');
        }
        $f = $_FILES['photo'] ?? null;
        if (!is_array($f) || !isset($f['error'])) {
            throw new HttpException(400, 'no_file');
        }
        if ($f['error'] === UPLOAD_ERR_INI_SIZE || $f['error'] === UPLOAD_ERR_FORM_SIZE) {
            throw new HttpException(413, 'file_too_large');
        }
        if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
            throw new HttpException(400, 'upload_error');
        }
        $stored = Images::store($f['tmp_name']);
        // Ngày chụp đọc trong trình duyệt (ảnh HEIC / ảnh đã thu nhỏ mất EXIF); server kiểm định dạng.
        $taken = Images::normalizeTakenAt((string) ($_POST['taken_at'] ?? '')) ?? $stored['taken_at'];
        // Khuôn mặt phát hiện trong trình duyệt (cắt thông minh, SPEC 3.3); server kiểm và chuẩn hoá
        $faces = Settings::get('smart_crop') === '1' ? Images::sanitizeFaces((string) ($_POST['faces'] ?? '')) : null;
        $p = Orders::addPhoto($o, $stored, (string) ($f['name'] ?? ''), $taken, $faces);
        Http::json(['ok' => true, 'photo' => self::photoJson($p, $track)], 201);
    }

    public static function deletePhoto(string $track, string $id): never
    {
        $o = self::draft($track);
        Orders::removePhoto($o, (int) $id);
        Http::json(['ok' => true]);
    }

    /**
     * Báo giá cho giỏ hiện tại: giá từng dòng, mã giảm giá, phí giao, số tờ A4, gợi ý bậc giá.
     * Thử mã sai bị giới hạn 15 lần / 10 phút mỗi IP (chống dò mã).
     */
    /**
     * Xem bản in (SPEC 3.4): dựng ảnh một dòng ở độ phân giải thấp bằng chính code dựng file in (Images::lineImage).
     * Có cache theo ảnh + tham số; cache bị xoá cùng ảnh (Images::delete).
     */
    public static function preview(string $track): never
    {
        RateLimit::guard('preview:' . Http::ip(), 240, 3600);
        $o = self::draft($track);
        $in = Http::jsonBody();
        $line = is_array($in['line'] ?? null) ? $in['line'] : [];
        $line['qty'] = 1;
        $cart = \App\Cart::items([$line], Orders::photosById((int) $o['id']));
        $it = $cart['items'][0] ?? null;
        if ($it === null) {
            throw new HttpException(422, 'invalid_line');
        }
        $path = Images::preview($it);
        header('Content-Type: image/jpeg');
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: private, max-age=600');
        readfile($path);
        exit;
    }

    public static function quote(string $track): never
    {
        RateLimit::guard('quote:' . Http::ip(), 600, 600);
        $o = self::draft($track);
        if ($o['status'] !== 'draft') {
            // Báo giá đang bay khi khách vừa chốt đơn: trả 200 để trình duyệt không ghi lỗi
            Http::json(['ok' => false, 'error' => 'already_submitted', 'track' => $track]);
        }
        $in = Http::jsonBody();
        $code = \App\Coupons::normalize((string) ($in['coupon'] ?? ''));
        if ($code !== '' && \App\Coupons::find($code) === null && !RateLimit::hit('coupon:' . Http::ip(), 15, 600)) {
            throw new HttpException(429, 'rate_limited');
        }
        $r = Orders::quoteDraft($o, $in);
        $q = $r['quote'];
        $p = $q['pricing'];
        Http::json([
            'ok' => true,
            'errors' => $r['errors'],
            'lines' => array_map(fn ($l) => ['unit' => $l['unit'], 'addon_unit' => $l['addon_unit'], 'total' => $l['line_total']], $p['lines']),
            'qty' => $p['qty'], 'subtotal' => $p['subtotal'], 'discount' => $p['discount'], 'ship_fee' => $p['ship_fee'],
            'ship_discount' => $p['ship_discount'], 'total' => $p['total'], 'coupon' => $q['coupon'], 'sheets' => $q['sheets'], 'hint' => $q['hint'],
        ]);
    }

    public static function submit(string $track): never
    {
        RateLimit::guard('submit:' . Http::ip(), 30, 3600);
        $o = self::draft($track);
        if ($o['status'] !== 'draft') {
            Http::json(['ok' => true, 'track' => $track]);
        }
        $in = Http::jsonBody();
        $code = \App\Coupons::normalize((string) ($in['coupon'] ?? ''));
        if ($code !== '' && \App\Coupons::find($code) === null && !RateLimit::hit('coupon:' . Http::ip(), 15, 600)) {
            throw new HttpException(429, 'rate_limited');
        }
        $r = Orders::submit($o, $in);
        if ($r['errors']) {
            Http::json(['ok' => false, 'error' => 'validation', 'fields' => $r['errors']], 422);
        }
        Http::json(['ok' => true, 'track' => $track]);
    }

    public static function status(string $track): never
    {
        $o = Orders::byTrack($track);
        if ($o === null || $o['status'] === 'draft') {
            throw new HttpException(404, 'not_found');
        }
        if ($o['status'] === 'pending' && $o['expires_at'] < Clock::sql()) {
            $o = Orders::transition((int) $o['id'], 'expired', 'hệ thống');
        }
        Http::json(['ok' => true, 'status' => $o['status'], 'code' => Orders::displayCode($o['code']), 'updated' => $o['updated_at']]);
    }

    public static function thumb(string $track, string $id): never
    {
        $o = Orders::byTrack($track);
        if ($o === null) {
            throw new HttpException(404, 'not_found');
        }
        $p = \App\Db::one('SELECT file FROM order_photos WHERE id = ? AND order_id = ?', [(int) $id, $o['id']]);
        $path = $p ? Images::path('thumbs', $p['file']) : null;
        if ($path === null) {
            throw new HttpException(404, 'not_found');
        }
        header('Content-Type: image/jpeg');
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: private, max-age=86400');
        readfile($path);
        exit;
    }

    public static function webhook(): never
    {
        RateLimit::guard('webhook:' . Http::ip(), 600, 3600);
        $auth = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        $r = Payments::webhook(Http::jsonBody(), $auth, \App\Migrator::isBehind());
        Http::json($r['body'], $r['status']);
    }
}
