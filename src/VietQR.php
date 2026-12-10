<?php
declare(strict_types=1);

namespace App;

/** Tạo chuỗi VietQR (chuẩn EMVCo / NAPAS 247) để chuyển khoản vào tài khoản. */
final class VietQR
{
    public static function payload(string $bankBin, string $account, int $amount, string $content): string
    {
        if (!preg_match('/^\d{6}$/', $bankBin)) {
            throw new \InvalidArgumentException('bank_bin');
        }
        if (!preg_match('/^[0-9A-Za-z]{4,19}$/', $account)) {
            throw new \InvalidArgumentException('account');
        }
        $content = self::cleanContent($content);
        $beneficiary = self::tlv('00', $bankBin) . self::tlv('01', $account);
        $merchant = self::tlv('00', 'A000000727') . self::tlv('01', $beneficiary) . self::tlv('02', 'QRIBFTTA');
        $s = self::tlv('00', '01')
            . self::tlv('01', '12')
            . self::tlv('38', $merchant)
            . self::tlv('53', '704')
            . ($amount > 0 ? self::tlv('54', (string) $amount) : '')
            . self::tlv('58', 'VN')
            . ($content !== '' ? self::tlv('62', self::tlv('08', $content)) : '')
            . '6304';
        return $s . self::crc16($s);
    }

    /** Ngân hàng chỉ nhận chữ, số, khoảng trắng trong nội dung. */
    public static function cleanContent(string $c): string
    {
        $c = str_replace(['đ', 'Đ'], ['d', 'D'], $c);
        if (class_exists(\Normalizer::class)) {
            $c = preg_replace('/\p{Mn}/u', '', (string) \Normalizer::normalize($c, \Normalizer::FORM_D)) ?? $c;
        }
        $c = preg_replace('/[^0-9A-Za-z ]/', '', $c) ?? '';
        return substr(trim($c), 0, 25);
    }

    private static function tlv(string $id, string $value): string
    {
        $len = strlen($value);
        if ($len > 99) {
            throw new \InvalidArgumentException('tlv too long');
        }
        return $id . str_pad((string) $len, 2, '0', STR_PAD_LEFT) . $value;
    }

    /** CRC-16/CCITT-FALSE */
    public static function crc16(string $data): string
    {
        $crc = 0xFFFF;
        $n = strlen($data);
        for ($i = 0; $i < $n; $i++) {
            $crc ^= ord($data[$i]) << 8;
            for ($b = 0; $b < 8; $b++) {
                $crc = ($crc & 0x8000) ? (($crc << 1) ^ 0x1021) : ($crc << 1);
                $crc &= 0xFFFF;
            }
        }
        return strtoupper(str_pad(dechex($crc), 4, '0', STR_PAD_LEFT));
    }
}
