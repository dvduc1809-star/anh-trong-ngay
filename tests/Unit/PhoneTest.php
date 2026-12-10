<?php
use App\Phone;

test('số Việt Nam nhiều cách viết', function () {
    eq('0905123456', Phone::normalize('0905 123 456'));
    eq('0905123456', Phone::normalize('0905.123.456'));
    eq('0905123456', Phone::normalize('+84 905 123 456'));
    eq('0905123456', Phone::normalize('84905123456'));
    eq('0905123456', Phone::normalize('0084905123456'));
    eq('0258123456', Phone::normalize('0258 123 456'), 'số bàn');
});

test('số nước ngoài', function () {
    eq('+79161234567', Phone::normalize('+7 916 123-45-67'));
    eq('+821012345678', Phone::normalize('+82 10-1234-5678'));
    eq('+8613812345678', Phone::normalize('+86 138 1234 5678'));
});

test('số sai bị từ chối', function () {
    foreach (['', '123', '0905', '090512345', '09051234567', 'abc', '+0123456', '0105123456'] as $bad) {
        eq(null, Phone::normalize($bad), "“{$bad}”");
    }
});
