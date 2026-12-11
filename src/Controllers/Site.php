<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Clock;
use App\Http;
use App\HttpException;
use App\I18n;
use App\Orders;
use App\Phone;
use App\RateLimit;
use App\Settings;
use App\View;
use App\VietQR;

final class Site
{
    public static function home(): never
    {
        I18n::detect();
        View::send('home', [
            'title' => Settings::get('shop_name'),
            'sizes' => \App\Catalog::sizes(),
            'notice' => \App\Schedule::todayNotice(),
            'lookupError' => $_GET['tra-cuu'] ?? null,
        ]);
    }

    public static function order(): never
    {
        $lang = I18n::detect();
        $zones = array_map(fn ($z) => ['id' => (int) $z['id'], 'name' => $z['name'], 'fee' => (int) $z['fee']], Settings::zones());
        $cat = \App\Catalog::boot($lang);
        View::send('order', [
            'title' => t('order.title') . ' · ' . Settings::get('shop_name'),
            'notice' => \App\Schedule::todayNotice(),
            'boot' => [
                'lang' => $lang,
                'sizes' => $cat['sizes'],
                'addons' => $cat['addons'],
                'defaultSize' => $cat['defaultSize'],
                'zones' => $zones,
                'coupons' => Settings::get('coupons_enabled') !== '0',
                'freeShipFrom' => Settings::int('free_ship_from'),
                'maxPhotos' => Settings::int('max_photos'),
                'accepting' => Settings::get('accepting') === '1',
                'cutoff' => Settings::get('cutoff_time'),
                'open' => Settings::get('open_time'),
                'close' => Settings::get('close_time'),
                'shopAddress' => Settings::get('shop_address'),
                'mapUrl' => Settings::get('map_url'),
                'warnDpi' => \App\Images::WARN_DPI,
                'maxEdge' => \App\Images::MAX_EDGE,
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
        $qr = null;
        if ($o['status'] === 'pending' && Settings::bankReady()) {
            $qr = VietQR::payload(Settings::get('bank_bin'), Settings::get('bank_account'), (int) $o['total'], (string) $o['code']);
        }
        $due = in_array($o['status'], ['paid', 'printing', 'printed', 'ready', 'shipping', 'done'], true) ? Orders::amountDue($o) : 0;
        $dueQr = $due > 0 && Settings::bankReady() ? VietQR::payload(Settings::get('bank_bin'), Settings::get('bank_account'), $due, (string) $o['code']) : null;
        View::send('track', [
            'title' => \App\Orders::displayCode($o['code']) . ' · ' . Settings::get('shop_name'),
            'o' => $o,
            'orderItems' => Orders::items((int) $o['id']),
            'due' => $due,
            'dueQr' => $dueQr,
            'photos' => Orders::photos((int) $o['id']),
            'events' => Orders::events((int) $o['id']),
            'qr' => $qr,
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
}
