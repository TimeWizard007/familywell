<?php

use App\Support\Translations;

it('translates bulk selection strings in every locale with matching placeholders', function () {
    $plain = [
        'shopping.select_items',
        'shopping.select_all',
        'shopping.select_shop',
        'shopping.select_department',
        'shopping.clear_selection',
        'shopping.buy_selected',
        'shopping.restore_selected',
        'shopping.confirm_selection',
        'shopping.mixed_bulk_title',
        'shopping.confirm_buy_selected_title',
        'shopping.confirm_restore_selected_title',
        'shopping.confirm_buy_selected_mixed',
        'shopping.confirm_restore_selected_mixed',
        'shopping.bulk_failed',
        'shopping.bulk_stale',
        'shopping.bulk_wrong_list',
        'shopping.bulk_empty',
        'shopping.bulk_limit',
    ];
    $counted = [
        'shopping.selected_count',
        'shopping.confirm_buy_selected_body',
        'shopping.confirm_restore_selected_body',
    ];

    foreach (array_keys(Translations::LOCALES) as $locale) {
        foreach ($plain as $key) {
            $shown = Translations::get($key, $locale);
            expect($shown)->not->toBe($key)->and($shown)->not->toStartWith('shopping.');
            if ($key === 'shopping.bulk_limit' || $key === 'shopping.confirm_selection') {
                expect($shown)->toContain(':count');
            }
            if (str_ends_with($key, '_mixed')) {
                expect($shown)->toContain(':changing')->and($shown)->toContain(':unchanged');
            }
        }
        foreach ([1, 2, 5, 22] as $count) {
            foreach ($counted as $key) {
                $shown = Translations::choice($key, $count, $locale);
                expect($shown)->toContain((string) $count)
                    ->and($shown)->not->toContain(':count')
                    ->and($shown)->not->toStartWith('shopping.');
            }
        }
    }

    expect(Translations::get('shopping.select_items', 'pl'))->toBe('Zaznacz produkty')
        ->and(Translations::get('shopping.select_all', 'pl'))->toBe('Zaznacz wszystkie')
        ->and(Translations::get('shopping.select_shop', 'pl'))->toBe('Zaznacz cały sklep')
        ->and(Translations::get('shopping.select_department', 'pl'))->toBe('Zaznacz cały dział')
        ->and(Translations::get('shopping.clear_selection', 'pl'))->toBe('Wyczyść zaznaczenie')
        ->and(Translations::get('shopping.buy_selected', 'pl'))->toBe('Kup zaznaczone')
        ->and(Translations::get('shopping.restore_selected', 'pl'))->toBe('Przywróć zaznaczone')
        ->and(Translations::get('shopping.confirm_selection', 'pl'))->toBe('Zatwierdź zaznaczenie (:count)')
        ->and(Translations::get('shopping.bulk_limit', 'pl'))->toBe('Można zaznaczyć najwyżej :count produktów naraz.');
});
