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
            'thumb' => '/api/thumb/' . $track . '/' . (int) $p['id'],
        ];
    }

    /** Khung giờ còn trống cho một đơn khoảng N tờ A4 (chỉ để xem; khi chốt đơn server tự tính lại số tờ). */
    public static function slots(): never
    {
        $sheets = max(1, min(500, (int) ($_GET['sheets'] ?? 1)));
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
        Http::json(['ok' => true, 'submitted' => false, 'photos' => $photos]);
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
        // Ngày chụp: đọc từ EXIF của file nhận được; ảnh HEIC đã đổi sang JPEG trong trình duyệt nên mất EXIF,
        // khi đó dùng ngày trình duyệt đọc được từ file gốc (chỉ dùng để in ngày lên ảnh, kiểm định dạng chặt).
        $taken = $stored['taken'] ?? Images::parseExifDate((string) ($_POST['taken'] ?? ''));
        $p = Orders::addPhoto($o, $stored, (string) ($f['name'] ?? ''), $taken);
        Http::json(['ok' => true, 'photo' => self::photoJson($p, $track)], 201);
    }

    public static function deletePhoto(string $track, string $id): never
    {
        $o = self::draft($track);
        Orders::removePhoto($o, (int) $id);
        Http::json(['ok' => true]);
    }

    /** Mã giảm giá sai bị tính vào giới hạn thử mã (chống dò mã). */
    private static function couponAttempt(array $body, ?string $status): void
    {
        if (trim((string) ($body['coupon'] ?? '')) === '' || $status === 'ok') {
            return;
        }
        if (!RateLimit::hit('coupon:' . Http::ip(), 10, 600)) {
            throw new HttpException(429, 'rate_limited');
        }
    }

    /** Báo giá giỏ hàng: giá theo bậc, mã giảm giá, phí giao, số tờ, khung giờ. */
    public static function quote(string $track): never
    {
        RateLimit::guard('quote:' . Http::ip(), 600, 3600);
        $o = self::draft($track);
        if ($o['status'] !== 'draft') {
            throw new HttpException(409, 'already_submitted');
        }
        $body = Http::jsonBody();
        if (trim((string) ($body['coupon'] ?? '')) !== '' && RateLimit::blocked('coupon:' . Http::ip(), 10, 600)) {
            throw new HttpException(429, 'rate_limited');
        }
        $r = Orders::quote($o, $body);
        if (!$r['ok']) {
            Http::json(['ok' => false, 'error' => 'validation', 'fields' => $r['errors']], 422);
        }
        self::couponAttempt($body, $r['coupon']['status'] ?? null);
        Http::json($r);
    }

    public static function submit(string $track): never
    {
        RateLimit::guard('submit:' . Http::ip(), 30, 3600);
        $o = self::draft($track);
        if ($o['status'] !== 'draft') {
            Http::json(['ok' => true, 'track' => $track]);
        }
        $body = Http::jsonBody();
        if (trim((string) ($body['coupon'] ?? '')) !== '' && RateLimit::blocked('coupon:' . Http::ip(), 10, 600)) {
            throw new HttpException(429, 'rate_limited');
        }
        $r = Orders::submit($o, $body);
        if ($r['errors']) {
            self::couponAttempt($body, isset($r['errors']['coupon']) ? (string) $r['errors']['coupon'] : 'ok');
            Http::json(['ok' => false, 'error' => 'validation', 'fields' => $r['errors']], 422);
        }
        Http::json(['ok' => true, 'track' => $track]);
    }

    /** "In lại đơn này": bản nháp mới với ảnh còn lưu. Cần đúng link theo dõi (track token). */
    public static function reorder(string $track): never
    {
        RateLimit::guard('reorder:' . Http::ip(), 10, 3600);
        RateLimit::guard('draft:' . Http::ip(), 30, 3600);
        $o = Orders::byTrack($track);
        if ($o === null || $o['status'] === 'draft') {
            throw new HttpException(404, 'not_found');
        }
        $r = Orders::reorder($o);
        Http::json([
            'ok' => true, 'track' => $r['order']['track_token'], 'token' => $r['order']['draft_token'],
            'photos' => array_map(fn ($p) => self::photoJson($p, $r['order']['track_token']), $r['photos']),
            'items' => $r['items'],
        ], 201);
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
        Http::json(['ok' => true, 'status' => $o['status'], 'updated' => $o['updated_at']]);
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
