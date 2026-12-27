<?php

use App\Support\Translations;
use Illuminate\Support\Arr;

it('translates fuel-card usage copy and counted volume units in every locale', function () {
    foreach (array_keys(Translations::LOCALES) as $locale) {
        $vehicles = Translations::all($locale)['vehicles'];
        expect($vehicles['fuel_card_add_usage'])->not->toBeEmpty()
            ->and($vehicles['fuel_card_add_usage'])->not->toBe('vehicles.fuel_card_add_usage')
            ->and($vehicles['fuel_card_usage_no_spend'])->not->toBeEmpty()
            ->and($vehicles['fuel_card_optional_field'])->not->toBeEmpty()
            ->and($vehicles['fuel_card_unit_l_one'])->not->toBeEmpty()
            ->and($vehicles['fuel_card_unit_us_few'])->not->toBeEmpty()
            ->and($vehicles['fuel_card_unit_imp_other'])->not->toBeEmpty()
            ->and($vehicles['add_fuel'])->not->toBeEmpty();
    }

    $pl = Translations::all('pl')['vehicles'];
    expect($pl['fuel_card_add_usage'])->toBe('Dodaj zużycie')
        ->and($pl['fuel_card_usage_no_spend'])->toBe('Opłacane przez pracodawcę: to zużycie nie wpływa na wydatki domowe.')
        ->and($pl['add_fuel'])->toBe('Dodaj tankowanie')
        ->and($pl['fuel_card_unit_l_one'])->toBe('litr')
        ->and($pl['fuel_card_unit_l_few'])->toBe('litry')
        ->and($pl['fuel_card_unit_l_many'])->toBe('litrów')
        ->and($pl['fuel_card_unit_us_other'])->toBe('galona amerykańskiego');

    $en = Arr::dot(Translations::all('en'));
    expect($en['vehicles.fuel_card_add_usage'])->toBe('Add usage');
});
