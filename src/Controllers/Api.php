<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Catalog;
use App\Clock;
use App\Coupons;
use App\Http;
use App\HttpException;
use App\Images;
use App\Orders;
use App\Payments;
use App\Phone;
use App\Pricing;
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
            'qty' => (int) $p['qty'],
            'thumb' => '/api/thumb/' . $track . '/' . (int) $p['id'],
        ];
    }

    /**
     * Khung giờ còn nhận. ?mix=<id khổ>:<số tấm>,… — số tờ A4 của đơn được ước tính bằng thuật toán ghép khổ.
     * (?qty=n kiểu cũ: coi như n tờ.)
     */
    public static function slots(): never
    {
        $sheets = isset($_GET['mix']) ? self::sheetsOf((string) $_GET['mix']) : max(1, min(999, (int) ($_GET['qty'] ?? 1)));
        Http::json(['ok' => true, 'accepting' => Settings::get('accepting') === '1', 'sheets' => $sheets, 'slots' => Schedule::current(max(1, $sheets))]);
    }

    private static function sheetsOf(string $mix): int
    {
        $pieces = [];
        foreach (array_slice(explode(',', $mix), 0, 50) as $part) {
            if (!preg_match('/^(\d{1,6}):(\d{1,4})$/', trim($part), $m)) {
                continue;
            }
            $s = Catalog::size((int) $m[1]);
            $q = min(Orders::MAX_QTY_TOTAL, (int) $m[2]);
            if ($s !== null && $q > 0) {
                $pieces[] = ['key' => (string) $s['id'], 'w' => (int) $s['w_mm'], 'h' => (int) $s['h_mm'], 'qty' => $q, 'media' => (int) ($s['media_id'] ?? 1)];
            }
        }
        return $pieces ? Orders::estimateSheets($pieces) : 1;
    }

    /**
     * Thử mã giảm giá cho giỏ hiện tại (có giới hạn số lần thử). Máy chủ tính lại toàn bộ khi chốt đơn.
     * Body: {code, items:[{size_id, qty, addons[]}], phone?, zone_id?}
     */
    public static function coupon(): never
    {
        RateLimit::guard('coupon:' . Http::ip(), 20, 600);
        $b = Http::jsonBody();
        $lines = [];
        foreach (array_slice((array) ($b['items'] ?? []), 0, Orders::MAX_LINES) as $l) {
            $s = is_array($l) ? Catalog::size((int) ($l['size_id'] ?? 0)) : null;
            $q = (int) ($l['qty'] ?? 0);
            if ($s === null || $q < 1 || $q > Pricing::MAX_LINE_QTY) {
                continue;
            }
            $known = array_map(fn ($a) => (int) $a['id'], Catalog::addons());
            $lines[] = ['size_id' => (int) $s['id'], 'qty' => $q, 'addons' => array_values(array_intersect(array_map('intval', (array) ($l['addons'] ?? [])), $known)), 'type' => 'print'];
        }
        $code = Coupons::normalize((string) ($b['code'] ?? ''));
        if ($code === '' || !$lines) {
            Http::json(['ok' => true, 'valid' => false, 'error' => $code === '' ? 'not_found' : 'not_applicable']);
        }
        $catalog = Catalog::pricing();
        $c = Coupons::find($code);
        $zone = isset($b['zone_id']) ? \App\Db::one('SELECT fee FROM zones WHERE id = ? AND enabled = 1', [(int) $b['zone_id']]) : null;
        $q = Pricing::compute($lines, $catalog, $c ? Coupons::forPricing($c) : null, $zone ? (int) $zone['fee'] : null, Settings::int('free_ship_from'));
        $phone = isset($b['phone']) ? Phone::normalize((string) $b['phone']) : null;
        $chk = Coupons::check($code, $q['subtotal'], $q['eligible'], $phone);
        if (!$chk['ok']) {
            Http::json(['ok' => true, 'valid' => false, 'error' => $chk['error'], 'min' => $chk['min'] ?? null]);
        }
        Http::json([
            'ok' => true, 'valid' => true, 'code' => $code, 'kind' => $chk['coupon']['kind'],
            'discount' => $q['discount'], 'ship_discount' => $q['ship_discount'], 'eligible' => $q['eligible'],
            'coupon' => Coupons::forPricing($chk['coupon']),
        ]);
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
        $p = Orders::addPhoto($o, $stored, (string) ($f['name'] ?? ''));
        Http::json(['ok' => true, 'photo' => self::photoJson($p, $track)], 201);
    }

    public static function deletePhoto(string $track, string $id): never
    {
        $o = self::draft($track);
        Orders::removePhoto($o, (int) $id);
        Http::json(['ok' => true]);
    }

    public static function submit(string $track): never
    {
        RateLimit::guard('submit:' . Http::ip(), 30, 3600);
        $o = self::draft($track);
        if ($o['status'] !== 'draft') {
            Http::json(['ok' => true, 'track' => $track]);
        }
        $r = Orders::submit($o, Http::jsonBody());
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
