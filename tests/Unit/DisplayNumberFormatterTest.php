<?php

use App\Support\Formatting\DisplayNumberFormatter;

test('amounts and rates use Indian grouping with exactly two decimals', function () {
    expect(DisplayNumberFormatter::amount('158400'))->toBe('₹1,58,400.00')
        ->and(DisplayNumberFormatter::amount('25164.245'))->toBe('₹25,164.25')
        ->and(DisplayNumberFormatter::amount('-1500.5'))->toBe('-₹1,500.50')
        ->and(DisplayNumberFormatter::amount(0))->toBe('₹0.00')
        ->and(DisplayNumberFormatter::rate('2640.0000'))->toBe('₹2,640.00')
        ->and(DisplayNumberFormatter::amount(null))->toBe('—');
});

test('percentages keep up to two decimals without trailing zeros', function () {
    expect(DisplayNumberFormatter::percent('1.000'))->toBe('1%')
        ->and(DisplayNumberFormatter::percent('2.500'))->toBe('2.5%')
        ->and(DisplayNumberFormatter::percent('2.75'))->toBe('2.75%')
        ->and(DisplayNumberFormatter::percent(''))->toBe('—');
});

test('weights show MT with up to three decimals and convert canonical KG', function () {
    expect(DisplayNumberFormatter::kgAsMt('60000.000'))->toBe('60 MT')
        ->and(DisplayNumberFormatter::kgAsMt('25125'))->toBe('25.125 MT')
        ->and(DisplayNumberFormatter::weightMt('1250.5'))->toBe('1,250.5 MT')
        ->and(DisplayNumberFormatter::kgAsMt(null))->toBe('—');
});

test('print weights switch from KG to MT at one metric tonne', function () {
    expect(DisplayNumberFormatter::printWeightFromKg('25'))->toBe('25 KG')
        ->and(DisplayNumberFormatter::printWeightFromKg('250'))->toBe('250 KG')
        ->and(DisplayNumberFormatter::printWeightFromKg('750'))->toBe('750 KG')
        ->and(DisplayNumberFormatter::printWeightFromKg('999'))->toBe('999 KG')
        ->and(DisplayNumberFormatter::printWeightFromKg('1000'))->toBe('1 MT')
        ->and(DisplayNumberFormatter::printWeightFromKg('1250'))->toBe('1.25 MT')
        ->and(DisplayNumberFormatter::printWeightFromKg('16500'))->toBe('16.5 MT')
        ->and(DisplayNumberFormatter::printWeightFromKg('0'))->toBe('0 KG')
        ->and(DisplayNumberFormatter::printWeightFromKg(null))->toBe('—')
        ->and(DisplayNumberFormatter::printWeightFromMt('0.025'))->toBe('25 KG')
        ->and(DisplayNumberFormatter::printWeightFromMt('0.250'))->toBe('250 KG')
        ->and(DisplayNumberFormatter::printWeightFromMt('0.750'))->toBe('750 KG')
        ->and(DisplayNumberFormatter::printWeightFromMt('0.999'))->toBe('999 KG')
        ->and(DisplayNumberFormatter::printWeightFromMt('1.000'))->toBe('1 MT')
        ->and(DisplayNumberFormatter::printWeightFromMt('1.250'))->toBe('1.25 MT')
        ->and(DisplayNumberFormatter::printWeightFromMt('16.500'))->toBe('16.5 MT')
        ->and(DisplayNumberFormatter::printWeightFromMt(null))->toBe('—');
});

test('quantities are whole numbers unless fractional', function () {
    expect(DisplayNumberFormatter::quantity('10.000'))->toBe('10')
        ->and(DisplayNumberFormatter::quantity('2.5'))->toBe('2.5');
});
