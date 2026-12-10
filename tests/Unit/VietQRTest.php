<?php
use App\VietQR;

/** CRC-16/CCITT-FALSE viết lại độc lập theo bảng tra để đối chiếu. */
function crc_ref(string $s): string
{
    $table = [];
    for ($i = 0; $i < 256; $i++) {
        $c = $i << 8;
        for ($j = 0; $j < 8; $j++) {
            $c = ($c & 0x8000) ? (($c << 1) ^ 0x1021) & 0xFFFF : ($c << 1) & 0xFFFF;
        }
        $table[$i] = $c;
    }
    $crc = 0xFFFF;
    foreach (str_split($s) as $ch) {
        $crc = (($crc << 8) & 0xFFFF) ^ $table[(($crc >> 8) ^ ord($ch)) & 0xFF];
    }
    return sprintf('%04X', $crc);
}

/** Đọc chuỗi TLV thành mảng id => value */
function tlv_parse(string $s): array
{
    $out = [];
    $i = 0;
    while ($i < strlen($s)) {
        $id = substr($s, $i, 2);
        $len = (int) substr($s, $i + 2, 2);
        $out[$id] = substr($s, $i + 4, $len);
        $i += 4 + $len;
    }
    return $out;
}

test('CRC chuẩn: "123456789" → 29B1', function () {
    eq('29B1', VietQR::crc16('123456789'));
});

test('payload đúng cấu trúc EMVCo / NAPAS', function () {
    $p = VietQR::payload('970436', '1234567890', 56000, 'IA0412');
    $f = tlv_parse($p);
    eq('01', $f['00']);
    eq('12', $f['01'], 'QR động có số tiền');
    $m = tlv_parse($f['38']);
    eq('A000000727', $m['00']);
    eq('QRIBFTTA', $m['02']);
    $b = tlv_parse($m['01']);
    eq('970436', $b['00']);
    eq('1234567890', $b['01']);
    eq('704', $f['53']);
    eq('56000', $f['54']);
    eq('VN', $f['58']);
    eq('IA0412', tlv_parse($f['62'])['08']);
    eq(crc_ref(substr($p, 0, -4)), substr($p, -4), 'CRC khớp');
});

test('nội dung chuyển khoản chỉ còn chữ và số', function () {
    eq('IA0412 abc', VietQR::cleanContent('IA-0412 ábc!'));
    eq('Dao Van Duc', VietQR::cleanContent('Đào Văn Đức'));
});

test('sai BIN / số tài khoản thì báo lỗi', function () {
    throws(InvalidArgumentException::class, fn () => VietQR::payload('97043', '123', 1000, 'x'));
    throws(InvalidArgumentException::class, fn () => VietQR::payload('970436', 'abc def', 1000, 'x'));
});
