<?php

use Modules\Inventory\ExactQty;

it('parses tiny and maximum quantities without floats', function () {
    expect(ExactQty::parse('0.000001', 6))->toBe('0.000001')
        ->and(ExactQty::parse('99999999999999.999999', 6))->toBe('99999999999999.999999')
        ->and(ExactQty::parse('1.50', 6))->toBe('1.5');
});

it('rejects fractional count quantities and overflow', function () {
    expect(fn () => ExactQty::parse('1.5', 0))->toThrow(InvalidArgumentException::class)
        ->and(fn () => ExactQty::parse('100000000000000', 6))->toThrow(InvalidArgumentException::class)
        ->and(fn () => ExactQty::parse('1.0000001', 6))->toThrow(InvalidArgumentException::class);
});

it('rejects multiplication overflow and inexact destination scale', function () {
    expect(fn () => ExactQty::mulExact('100000000', '100000000', 6))->toThrow(InvalidArgumentException::class)
        ->and(fn () => ExactQty::mulExact('0.000001', '0.000001', 6))->toThrow(InvalidArgumentException::class)
        ->and(ExactQty::mulExact('1.5', '1000', 6))->toBe('1500')
        ->and(ExactQty::convert('1.5', '1000', '1', 6))->toBe('1500')
        ->and(ExactQty::convert('1500', '1', '1000', 6))->toBe('1.5');
});

it('does not treat a scale-6 bcmul truncation as proof of exactness', function () {
    $product = bcmul('0.000001', '0.1', 6);
    expect($product)->toBe('0.000000')
        ->and(fn () => ExactQty::mulExact('0.000001', '0.1', 6))->toThrow(InvalidArgumentException::class);
});
