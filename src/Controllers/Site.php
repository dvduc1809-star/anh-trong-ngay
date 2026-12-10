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
            'sizes' => Settings::sizes(),
            'lookupError' => $_GET['tra-cuu'] ?? null,
        ]);
    }

    public static function order(): never
    {
        $lang = I18n::detect();
        $sizes = array_map(fn ($s) => [
            'id' => (int) $s['id'], 'name' => $s['name'], 'w' => (int) $s['w_mm'], 'h' => (int) $s['h_mm'], 'price' => (int) $s['price'],
        ], Settings::sizes());
        $zones = array_map(fn ($z) => ['id' => (int) $z['id'], 'name' => $z['name'], 'fee' => (int) $z['fee']], Settings::zones());
        View::send('order', [
            'title' => t('order.title') . ' · ' . Settings::get('shop_name'),
            'boot' => [
                'lang' => $lang,
                'sizes' => $sizes,
                'zones' => $zones,
                'laminatePrice' => Settings::int('laminate_price'),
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
        View::send('track', [
            'title' => \App\Orders::displayCode($o['code']) . ' · ' . Settings::get('shop_name'),
            'o' => $o,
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
