<?php

use Modules\Inventory\Barcode;

it('normalizes equivalent retail encodings to the same GTIN-14 and keeps leading zeros', function () {
    $upca = Barcode::normalize('036000291452', 'upca');
    $ean = Barcode::normalize('0036000291452', 'ean13');
    expect($upca['gtin14'])->toBe('00036000291452')
        ->and($ean['gtin14'])->toBe($upca['gtin14'])
        ->and($upca['code_raw'])->toBe('036000291452');
});

it('requires an explicit format for eight-digit input', function () {
    expect(fn () => Barcode::normalize('96385074', null))->toThrow(InvalidArgumentException::class);
    $ean8 = Barcode::normalize('96385074', 'ean8');
    expect($ean8['gtin14'])->toBe('00000096385074');
});

it('expands known UPC-E vectors and validates the check digit', function () {
    expect(Barcode::expandUpce('01234565'))->toBe('012345000065')
        ->and(Barcode::normalize('01234565', 'upce')['gtin14'])->toBe('00012345000065')
        ->and(Barcode::expandUpce('04252614'))->toBe('042100005264');
});

it('rejects invalid check digits and declared format mismatches', function () {
    expect(fn () => Barcode::normalize('036000291453', 'upca'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Barcode::normalize('036000291452', 'ean13'))->toThrow(InvalidArgumentException::class);
});
