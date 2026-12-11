<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Cash;
use App\Catalog;
use App\Clock;
use App\Contact;
use App\Http;
use App\HttpException;
use App\I18n;
use App\Images;
use App\Orders;
use App\Phone;
use App\RateLimit;
use App\Receipt;
use App\Schedule;
use App\Seo;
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
        $printType = null;
        foreach (Catalog::productTypes() as $t) {
            if ($t['code'] === 'print') {
                $printType = $t;
            }
        }
        View::send('home', [
            'title' => Settings::get('shop_name') . ' · ' . t('home.title'),
            'schema' => true,
            'printDesc' => $printType ? Catalog::desc($printType, $lang) : '',
            'sizes' => Catalog::sizes('print'),
            'idPresets' => \App\IdPhoto::presets($lang),
            'designs' => \App\Design::forClient($lang),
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
        // Ảnh thẻ (SPEC 4): mẫu đang bật, tuỳ chọn thêm áp dụng cho mẫu, model AI có sẵn chưa
        $idPresets = \App\IdPhoto::forClient($lang);
        $idType = null;
        foreach (Catalog::productTypes() as $t) {
            if ($t['code'] === \App\IdPhoto::TYPE) {
                $idType = $t;
            }
        }
        $zones = array_map(fn ($z) => ['id' => (int) $z['id'], 'name' => Catalog::name($z, $lang), 'fee' => (int) $z['fee']], Settings::zones());
        // Polaroid, collage, sticker (giai đoạn 7)
        $design = \App\Design::forClient($lang);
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
                'accepting' => Settings::get('accepting') === '1' && ($cat['sizes'] !== [] || $idPresets !== [] || $design !== []),
                'design' => $design,
                'idPresets' => $idPresets,
                'idAddons' => $idPresets !== [] ? Catalog::forClient($lang, \App\IdPhoto::TYPE)['addons'] : [],
                'idAi' => \App\IdPhoto::aiReady(),
                'idDesc' => $idType ? Catalog::desc($idType, $lang) : '',
                'cutoff' => Settings::get('cutoff_time'),
                'open' => Settings::get('open_time'),
                'close' => Settings::get('close_time'),
                'shopAddress' => Settings::get('shop_address'),
                'mapUrl' => Settings::get('map_url'),
                'warnDpi' => Images::WARN_DPI,
                'maxEdge' => Images::maxEdge(),
                // Cắt thông minh (SPEC 3.3): bật trong admin và đã có model MediaPipe tự host
                'smartCrop' => Settings::get('smart_crop') === '1' && Images::faceModelReady(),
                // Trả tiền mặt khi nhận tại tiệm (SPEC 3.8); số điện thoại bị chặn chỉ biết khi gửi đơn
                'cash' => Cash::enabled() ? ['max' => Cash::maxTotal()] : null,
                'bank' => Settings::bankReady(),
                'apps' => Contact::APPS,
                // Kênh thông báo khách chọn được (SPEC 3.7): kênh đang bật; trình duyệt lọc tiếp theo số điện thoại / email
                'notify' => array_values(array_intersect(\App\Notify::enabledChannels(), \App\Notify::CHOOSABLE)),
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
            'noindex' => true,
            'receipt' => Receipt::available($o),
            'o' => $o,
            'items' => Orders::items((int) $o['id']),
            'photos' => Orders::photosById((int) $o['id']),
            'events' => Orders::events((int) $o['id']),
            'qr' => $qr,
            'due' => $due,
            'canReorder' => !in_array($o['status'], ['pending', 'expired'], true) && Orders::photosKept((int) $o['id']) && Settings::get('accepting') === '1',
            // Web Push (SPEC 10.1): khoá công khai VAPID; trang này dùng manifest riêng để iPhone "Thêm vào MH chính" mở đúng đơn
            'pushKey' => \App\Notify::enabled('webpush') && in_array($o['status'], Api::PUSH_STATUSES, true) ? Settings::get('vapid_public') : '',
            'manifest' => '/don/' . $o['track_token'] . '/manifest.webmanifest',
            'now' => Clock::now(),
        ]);
    }

    /**
     * Manifest riêng của trang theo dõi: trên iPhone, Web Push chỉ chạy khi web được "Thêm vào MH chính";
     * start_url trỏ về đúng đơn để mở từ biểu tượng là thấy đơn (bộ nhớ của ứng dụng đã cài tách khỏi Safari).
     */
    public static function trackManifest(string $token): never
    {
        $o = Orders::byTrack($token);
        if ($o === null || $o['status'] === 'draft') {
            throw new HttpException(404, 'not_found');
        }
        $base = json_decode((string) file_get_contents(PUBLIC_ROOT . '/manifest.webmanifest'), true);
        $m = (is_array($base) ? $base : []) + ['icons' => []];
        unset($m['share_target']);
        $m['id'] = '/don/' . $o['track_token'];
        $m['start_url'] = '/don/' . $o['track_token'];
        $m['name'] = Settings::get('shop_name') . ' · ' . Orders::displayCode($o['code']);
        $m['short_name'] = Orders::displayCode($o['code']);
        header('Content-Type: application/manifest+json; charset=utf-8');
        header('Cache-Control: private, no-store');
        header('X-Robots-Tag: noindex');
        echo json_encode($m, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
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

    /** Biên nhận in được (SPEC 3.8), theo ngôn ngữ của đơn (đổi bằng ?lang=). */
    public static function receipt(string $token): never
    {
        $o = self::paidOrder($token);
        $lang = Receipt::lang($o);
        I18n::use($lang);
        View::send('receipt', ['title' => t('rc.title') . ' ' . Orders::displayCode($o['code']), 'd' => Receipt::data($o, $lang), 'o' => $o], 200, null);
    }

    public static function receiptPdf(string $token): never
    {
        $o = self::paidOrder($token);
        RateLimit::guard('receipt:' . Http::ip(), 60, 3600);
        $pdf = Receipt::pdf($o, Receipt::lang($o));
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="bien-nhan-' . preg_replace('/[^A-Za-z0-9]/', '', (string) $o['code']) . '.pdf"');
        header('Content-Length: ' . strlen($pdf));
        header('Cache-Control: no-store');
        echo $pdf;
        exit;
    }

    private static function paidOrder(string $token): array
    {
        $o = Orders::byTrack($token);
        if ($o === null || $o['status'] === 'draft' || !Receipt::available($o)) {
            throw new HttpException(404, 'not_found');
        }
        return $o;
    }

    /** Chính sách quyền riêng tư (bản nháp 5 ngôn ngữ — SPEC 14; chủ tiệm cho luật sư rà trước khi chạy thật). */
    public static function privacy(): never
    {
        I18n::detect();
        View::send('privacy', [
            'title' => t('legal.privacy') . ' · ' . Settings::get('shop_name'),
            'description' => t('legal.privacy_lede'),
            'keepDays' => 7,
            'idKeepDays' => Settings::int('id_keep_days'),
        ]);
    }

    public static function sitemap(): never
    {
        header('Content-Type: application/xml; charset=utf-8');
        header('Cache-Control: public, max-age=3600');
        echo Seo::sitemap();
        exit;
    }

    public static function robots(): never
    {
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: public, max-age=3600');
        echo Seo::robots();
        exit;
    }
}
