<?php

/**
 * ENC-4 · ENC-5 · Reglas puras de anonimato con umbral (RN-ENC-02, RN-ENC-03) y fórmula del eNPS (RN-ENC-06).
 */

use App\Modules\Surveys\Domain\Anonymity;
use App\Modules\Surveys\Domain\Enps;

test('el umbral efectivo nunca baja del mínimo de la plataforma', function (): void {
    expect(Anonymity::threshold(1))->toBe(Anonymity::PLATFORM_MINIMUM)
        ->and(Anonymity::threshold(null, 2))->toBe(Anonymity::PLATFORM_MINIMUM)
        ->and(Anonymity::threshold(5, 7))->toBe(7)
        ->and(Anonymity::threshold(8, 5))->toBe(8);
});

test('un segmento bajo el umbral se oculta y, si queda solo, también el visible más chico (supresión complementaria)', function (): void {
    // Un área de dos personas oculta sola se deduciría restando las demás del total: se oculta también la más chica.
    expect(Anonymity::suppressed(['a' => 2, 'b' => 10, 'c' => 5], 3))->toEqualCanonicalizing(['a', 'c']);
    // Dos áreas ocultas que juntas cumplen el umbral no necesitan más supresión.
    expect(Anonymity::suppressed(['a' => 2, 'b' => 2, 'c' => 9], 3))->toEqualCanonicalizing(['a', 'b']);
    // Todo cumple: nada se oculta; los segmentos vacíos no cuentan.
    expect(Anonymity::suppressed(['a' => 3, 'b' => 4, 'c' => 0], 3))->toBe([]);
});

test('un filtro procede solo si lo filtrado y su complemento cumplen el umbral', function (): void {
    expect(Anonymity::filterAllowed(7, 11, 3))->toBeTrue()
        ->and(Anonymity::filterAllowed(2, 11, 3))->toBeFalse()
        ->and(Anonymity::filterAllowed(9, 11, 3))->toBeFalse()
        ->and(Anonymity::filterAllowed(11, 11, 3))->toBeTrue();
});

test('las unidades bajo el umbral se agrupan con su superior y, en la raíz, con el resto de la organización', function (): void {
    $parents = ['ope' => null, 'alm' => 'ope', 'pick' => 'alm', 'ven' => null, 'lab' => null];
    $group = Anonymity::rollUp(['ope' => 5, 'alm' => 1, 'pick' => 1, 'ven' => 4, 'lab' => 2], $parents, 3);
    expect($group)->toBe(['ope' => 'ope', 'alm' => 'ope', 'pick' => 'ope', 'ven' => 'ven', 'lab' => Anonymity::REST]);
    // Una subunidad que sumada a su superior directa ya cumple no sube más.
    expect(Anonymity::rollUp(['alm' => 2, 'pick' => 1], $parents, 3))->toBe(['alm' => 'alm', 'pick' => 'alm']);
});

test('eNPS: promotores menos detractores sobre las respuestas válidas, con un decimal y sin coma flotante', function (): void {
    $r = Enps::compute([10, 10, 9, 8, 7, 6, 0, '10.00', 'x', 11]);
    expect($r)->toMatchArray(['responses' => 8, 'promoters' => 4, 'passives' => 2, 'detractors' => 2, 'promoters_pct' => '50.0', 'score' => '25.0']);
    expect(Enps::compute([10, 10, 10, 10, 10, 10, 7, 5, 5, 5, 5])['score'])->toBe('18.2')
        ->and(Enps::compute([0, 0, 0])['score'])->toBe('-100.0')
        ->and(Enps::compute([])['score'])->toBeNull()
        ->and(Enps::tenths(-1, 3))->toBe('-0.3')
        ->and(Enps::tenths(2, 3))->toBe('0.7');
});
