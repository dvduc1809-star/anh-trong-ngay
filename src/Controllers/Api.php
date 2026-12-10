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
            'qty' => (int) $p['qty'],
            'thumb' => '/api/thumb/' . $track . '/' . (int) $p['id'],
        ];
    }

    public static function slots(): never
    {
        $qty = max(1, min(999, (int) ($_GET['qty'] ?? 1)));
        Http::json(['ok' => true, 'accepting' => Settings::get('accepting') === '1', 'slots' => Schedule::current($qty)]);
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
