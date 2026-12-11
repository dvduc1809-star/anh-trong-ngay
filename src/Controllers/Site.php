<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Catalog;
use App\Clock;
use App\Http;
use App\HttpException;
use App\I18n;
use App\Images;
use App\Orders;
use App\Phone;
use App\RateLimit;
use App\Schedule;
use App\Settings;
use App\View;
use App\VietQR;

final class Site
{
    public static function home(): never
    {
        $lang = I18n::detect();
        $lam = null;
        foreach (Catalog::addons() as $a) {
            if ($a['code'] === 'laminate') {
                $lam = $a;
            }
        }
        View::send('home', [
            'title' => Settings::get('shop_name'),
            'sizes' => Catalog::sizes('print'),
            'laminate' => $lam,
            'lookupError' => $_GET['tra-cuu'] ?? null,
            'notice' => Schedule::todayNotice(),
            'statusLabels' => array_combine(Orders::STATUSES, array_map(fn ($s) => t('st.' . $s), Orders::STATUSES)),
            'lang' => $lang,
        ]);
    }

    public static function order(): never
    {
        $lang = I18n::detect();
        $cat = Catalog::forClient($lang);
        $zones = array_map(fn ($z) => ['id' => (int) $z['id'], 'name' => $z['name'], 'fee' => (int) $z['fee']], Settings::zones());
        View::send('order', [
            'title' => t('order.title') . ' · ' . Settings::get('shop_name'),
            'notice' => Schedule::todayNotice(),
            'boot' => [
                'lang' => $lang,
                'sizes' => $cat['sizes'],
                'addons' => $cat['addons'],
                'defaultSize' => $cat['defaultSize'],
                'zones' => $zones,
                'freeShipFrom' => Settings::int('free_ship_from'),
                'maxPhotos' => Settings::int('max_photos'),
                'accepting' => Settings::get('accepting') === '1' && $cat['sizes'] !== [],
                'cutoff' => Settings::get('cutoff_time'),
                'open' => Settings::get('open_time'),
                'close' => Settings::get('close_time'),
                'shopAddress' => Settings::get('shop_address'),
                'mapUrl' => Settings::get('map_url'),
                'warnDpi' => Images::WARN_DPI,
                'maxEdge' => Images::maxEdge(),
                // Cắt thông minh (SPEC 3.3): bật trong admin và đã có model MediaPipe tự host
                'smartCrop' => Settings::get('smart_crop') === '1' && Images::faceModelReady(),
                'i18n' => I18n::jsDict(),
            ],
        ]);
    }

    public static function track(string $token): never
    {
        $o = Orders::byTrack($token);
        if ($o === null || $o['status'] === 'draft') {
            throw new HttpException(404, 'not_found');
        }
        if ($o['status'] === 'pending' && $o['expires_at'] !== null && $o['expires_at'] < Clock::sql()) {
            $o = Orders::transition((int) $o['id'], 'expired', 'hệ thống');
        }
        I18n::detect();
        $due = Orders::amountDue($o);
        $qr = null;
        // QR cho đơn chờ tiền, và cho phần còn thiếu khi chủ tiệm sửa đơn sau khi khách đã trả
        $amount = 0;
        if ($o['status'] === 'pending') {
            $amount = (int) $o['total'];
        } elseif ($due > 0 && in_array($o['status'], ['paid', 'review'], true) && (int) $o['paid_amount'] > 0) {
            $amount = $due;
        }
        if ($amount > 0 && Settings::bankReady()) {
            $qr = VietQR::payload(Settings::get('bank_bin'), Settings::get('bank_account'), $amount, (string) $o['code']);
        }
        View::send('track', [
            'title' => Orders::displayCode($o['code']) . ' · ' . Settings::get('shop_name'),
            'o' => $o,
            'items' => Orders::items((int) $o['id']),
            'photos' => Orders::photosById((int) $o['id']),
            'events' => Orders::events((int) $o['id']),
            'qr' => $qr,
            'due' => $due,
            'canReorder' => !in_array($o['status'], ['pending', 'expired'], true) && Orders::photosKept((int) $o['id']) && Settings::get('accepting') === '1',
            'now' => Clock::now(),
        ]);
    }

    public static function lookup(): never
    {
        I18n::detect();
        if (!RateLimit::hit('lookup:' . Http::ip(), 10, 600)) {
            Http::redirect('/?tra-cuu=limit#tra-cuu');
        }
        $phone = Phone::normalize((string) ($_POST['phone'] ?? ''));
        $o = Orders::byCode((string) ($_POST['code'] ?? ''));
        if ($o === null || $phone === null || !hash_equals((string) $o['phone'], $phone)) {
            Http::redirect('/?tra-cuu=fail#tra-cuu');
        }
        Http::redirect('/don/' . $o['track_token']);
    }

    /** "In lại đơn này": tạo bản nháp mới từ ảnh còn lưu rồi mở trang đặt in. */
    public static function reorder(string $token): never
    {
        RateLimit::guard('reorder:' . Http::ip(), 20, 3600);
        $o = Orders::byTrack($token);
        if ($o === null || $o['status'] === 'draft') {
            throw new HttpException(404, 'not_found');
        }
        $d = Orders::reorder($o);
        Http::redirect('/dat-in#nhap=' . $d['track_token'] . '.' . $d['draft_token']);
    }

    /**
     * Nhận ảnh chia sẻ từ thư viện ảnh Android (PWA Web Share Target, SPEC 3.1): tạo bản nháp, lưu ảnh, mở trang đặt in.
     * Không cần CSRF: yêu cầu chỉ tạo bản nháp mới (không đụng dữ liệu có sẵn) và có giới hạn số lần.
     */
    public static function share(): never
    {
        RateLimit::guard('draft:' . Http::ip(), 30, 3600);
        if (Settings::get('accepting') !== '1') {
            Http::redirect('/dat-in');
        }
        $files = $_FILES['photos'] ?? null;
        if (!is_array($files) || !isset($files['tmp_name'])) {
            Http::redirect('/dat-in');
        }
        $tmp = (array) $files['tmp_name'];
        $names = (array) ($files['name'] ?? []);
        $errs = (array) ($files['error'] ?? []);
        $d = Orders::createDraft(I18n::detect());
        $max = Settings::int('max_photos');
        $n = 0;
        foreach ($tmp as $i => $path) {
            if ($n >= $max || ($errs[$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $path)) {
                continue;
            }
            try {
                Orders::addPhoto($d, Images::store((string) $path), (string) ($names[$i] ?? ''));
                $n++;
            } catch (HttpException) {
                // ảnh không đọc được: bỏ qua, các ảnh khác vẫn vào đơn
            }
        }
        Http::redirect('/dat-in#nhap=' . $d['track_token'] . '.' . $d['draft_token']);
    }
}
