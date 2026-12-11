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

    /** Ảnh thẻ của bản nháp cho trang đặt in (ảnh đã xử lý + tham số; ảnh gốc tải riêng khi khách chỉnh lại). */
    private static function idJson(array $p, string $track): array
    {
        $m = \App\IdPhoto::meta($p) ?? [];
        return [
            'id' => (int) $p['id'], 'src' => (int) $p['src_id'], 'name' => $p['orig_name'], 'preset' => (int) ($m['preset'] ?? 0),
            'bg' => $m['bg'] ?? null, 'mode' => $m['mode'] ?? 'manual', 't' => $m['t'] ?? null, 'pts' => $m['pts'] ?? null,
            'feather' => (int) ($m['feather'] ?? 3), 'checks' => $m['checks'] ?? [], 'dpi' => $m['dpi'] ?? null,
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
        $all = Orders::photos((int) $o['id']);
        $photos = array_map(fn ($p) => self::photoJson($p, $track), array_values(array_filter($all, fn ($p) => ($p['kind'] ?? 'photo') === 'photo')));
        $ids = array_map(fn ($p) => self::idJson($p, $track), array_values(array_filter($all, fn ($p) => $p['kind'] === \App\IdPhoto::KIND_OUT)));
        $parts = array_map(fn ($p) => self::photoJson($p, $track), array_values(array_filter($all, fn ($p) => $p['kind'] === 'part')));
        Http::json(['ok' => true, 'submitted' => false, 'photos' => $photos, 'ids' => $ids, 'parts' => $parts, 'lines' => Orders::draftLines((int) $o['id'])]);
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
        // kind=part: ảnh dùng trong polaroid / collage / sticker (không hiện ở lưới ảnh in thường)
        $p = Orders::addPhoto($o, $stored, (string) ($f['name'] ?? ''), $taken, $faces, ($_POST['kind'] ?? '') === 'part' ? 'part' : 'photo');
        Http::json(['ok' => true, 'photo' => self::photoJson($p, $track)], 201);
    }

    /**
     * Ảnh thẻ (SPEC 4 bước 5): nhận ảnh gốc (đã mã hoá lại trong trình duyệt) + ảnh đã xử lý (đúng điểm ảnh của mẫu ở 300 DPI)
     * + tham số. Server mã hoá lại cả hai, kiểm kích thước ảnh ra, tính lại các cảnh báo hình học. `replace`: ảnh cũ khách chỉnh lại.
     */
    public static function uploadId(string $track): never
    {
        RateLimit::guard('upload:' . Http::ip(), 600, 3600);
        $o = self::draft($track);
        $len = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
        if ($len > 0 && $len > \App\SystemCheck::bytes((string) ini_get('post_max_size'))) {
            throw new HttpException(413, 'file_too_large');
        }
        $preset = null;
        foreach (\App\IdPhoto::presets() as $pr) {
            if ($pr['id'] === (int) ($_POST['preset'] ?? 0)) {
                $preset = $pr;
            }
        }
        if ($preset === null) {
            throw new HttpException(422, 'invalid_preset');
        }
        $tmp = [];
        foreach (['original', 'processed'] as $k) {
            $f = $_FILES[$k] ?? null;
            if (!is_array($f) || !isset($f['error'])) {
                throw new HttpException(400, 'no_file');
            }
            if ($f['error'] === UPLOAD_ERR_INI_SIZE || $f['error'] === UPLOAD_ERR_FORM_SIZE) {
                throw new HttpException(413, 'file_too_large');
            }
            if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
                throw new HttpException(400, 'upload_error');
            }
            $tmp[$k] = $f;
        }
        $src = Images::store($tmp['original']['tmp_name']);
        try {
            $out = Images::store($tmp['processed']['tmp_name']);
        } catch (HttpException $e) {
            Images::delete($src['file']);
            throw $e;
        }
        $meta = \App\IdPhoto::sanitizeMeta((string) ($_POST['params'] ?? ''), $preset, (int) $src['w'], (int) $src['h']);
        $why = !\App\IdPhoto::sizeMatches((int) $out['w'], (int) $out['h'], $preset) ? 'id_size_mismatch' : ($meta === null ? 'invalid_params' : null);
        if ($why !== null) {
            Images::delete($src['file']);
            Images::delete($out['file']);
            throw new HttpException(422, $why);
        }
        $replace = (int) ($_POST['replace'] ?? 0);
        $p = Orders::addIdPhoto($o, $src, $out, (string) ($tmp['original']['name'] ?? ''), (array) $meta, $replace > 0 ? $replace : null);
        Http::json(['ok' => true, 'id' => self::idJson($p, $track)], 201);
    }

    /** Ảnh gốc đầy đủ của bản nháp (công cụ ảnh thẻ mở lại sau khi tải lại trang). Cần khoá bản nháp. */
    public static function photoFile(string $track, string $id): never
    {
        $o = self::draft($track);
        $p = \App\Db::one('SELECT file FROM order_photos WHERE id = ? AND order_id = ?', [(int) $id, $o['id']]);
        $path = $p ? Images::path('uploads', $p['file']) : null;
        if ($path === null) {
            throw new HttpException(404, 'not_found');
        }
        header('Content-Type: image/jpeg');
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: private, no-store');
        readfile($path);
        exit;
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

    /**
     * Kiểm chú thích (SPEC 5): ký tự phông chữ đã chọn không vẽ được — báo khách trước khi đặt. Cần khoá bản nháp.
     */
    public static function captionCheck(string $track): never
    {
        RateLimit::guard('caption:' . Http::ip(), 600, 600);
        self::draft($track);
        $in = Http::jsonBody();
        $font = in_array($in['font'] ?? null, \App\TextRender::FACES, true) ? (string) $in['font'] : 'sans';
        $text = mb_substr((string) (is_scalar($in['text'] ?? null) ? $in['text'] : ''), 0, 200);
        Http::json(['ok' => true, 'missing' => \App\TextRender::missing($text, $font)]);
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

    /** Trạng thái đơn còn nhận được thông báo Web Push. */
    public const PUSH_STATUSES = ['pending', 'pending_cash', 'review', 'paid', 'printing', 'printed', 'ready', 'shipping'];
    public const PUSH_MAX_PER_ORDER = 5;

    /**
     * Khách bật Web Push ở trang theo dõi đơn (SPEC 10.1). Quyền: biết track token (128 bit) của đơn.
     * Địa chỉ push chỉ nhận của máy chủ push các trình duyệt lớn (WebPush::allowedEndpoint, chống SSRF).
     */
    public static function pushSubscribe(string $track): never
    {
        if (!\App\Notify::enabled('webpush')) {
            throw new HttpException(404, 'disabled');
        }
        $o = Orders::byTrack($track);
        if ($o === null || $o['status'] === 'draft') {
            throw new HttpException(404, 'not_found');
        }
        if (!in_array($o['status'], self::PUSH_STATUSES, true)) {
            throw new HttpException(409, 'order_closed');
        }
        if (!RateLimit::hit('push:' . Http::ip(), 20, 3600)) {
            throw new HttpException(429, 'rate_limited');
        }
        $in = Http::jsonBody();
        $sub = \App\Channels\WebPush::validSubscription($in['subscription'] ?? null);
        if ($sub === null) {
            throw new HttpException(422, 'invalid_subscription');
        }
        $hash = hash('sha256', $sub['endpoint']);
        $exists = \App\Db::value('SELECT id FROM push_subscriptions WHERE order_id = ? AND endpoint_hash = ?', [$o['id'], $hash]);
        if ($exists === null && (int) \App\Db::value('SELECT COUNT(*) FROM push_subscriptions WHERE order_id = ?', [$o['id']]) >= self::PUSH_MAX_PER_ORDER) {
            throw new HttpException(409, 'too_many');
        }
        $given = \App\I18n::valid($in['lang'] ?? null);
        $lang = $given ? (string) $in['lang'] : (string) $o['lang'];
        // Gửi lại không kèm ngôn ngữ thì giữ ngôn ngữ đã lưu
        \App\Db::run(
            'INSERT INTO push_subscriptions (order_id, endpoint, endpoint_hash, p256dh, auth, lang, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE p256dh = VALUES(p256dh), auth = VALUES(auth), fails = 0' . ($given ? ', lang = VALUES(lang)' : ''),
            [$o['id'], $sub['endpoint'], $hash, $sub['p256dh'], $sub['auth'], $lang, Clock::sql()]
        );
        Http::json(['ok' => true], $exists === null ? 201 : 200);
    }

    /** Khách tắt Web Push cho đơn này trên thiết bị (gửi lại endpoint của trình duyệt). */
    public static function pushUnsubscribe(string $track): never
    {
        $o = Orders::byTrack($track);
        if ($o === null || $o['status'] === 'draft') {
            throw new HttpException(404, 'not_found');
        }
        $in = Http::jsonBody();
        $endpoint = is_string($in['endpoint'] ?? null) ? trim($in['endpoint']) : '';
        $n = \App\Db::run('DELETE FROM push_subscriptions WHERE order_id = ? AND endpoint_hash = ?', [$o['id'], hash('sha256', $endpoint)])->rowCount();
        Http::json(['ok' => true, 'removed' => $n]);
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
