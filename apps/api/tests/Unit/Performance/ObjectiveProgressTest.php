<?php

/**
 * OKR-2 · RN-OKR-01 · RN-OKR-02 · Avance de resultados clave y de objetivos con decimal exacto.
 */

use App\Modules\Performance\Domain\ObjectiveProgress;
use App\Modules\Performance\Domain\ObjectiveStateMachine;

test('RN-OKR-02 · avance numérico creciente, decreciente, acotado y sin valor', function (): void {
    expect(ObjectiveProgress::keyResult('number', '0', '200', '50'))->toBe('25.00')
        // Meta decreciente: de 10 a 2, va en 6 → mitad del camino.
        ->and(ObjectiveProgress::keyResult('number', '10', '2', '6'))->toBe('50.00')
        ->and(ObjectiveProgress::keyResult('number', '0', '100', '130'))->toBe('100.00')
        ->and(ObjectiveProgress::keyResult('number', '50', '100', '20'))->toBe('0.00')
        ->and(ObjectiveProgress::keyResult('number', '0', '100', null))->toBe('0.00')
        ->and(ObjectiveProgress::keyResult('percent', null, '100', '33.333'))->toBe('33.33')
        ->and(ObjectiveProgress::keyResult('number', '5', '5', '5'))->toBe('100.00');
});

test('avance por hitos y booleano', function (): void {
    $m = [['title' => 'a', 'done' => true], ['title' => 'b', 'done' => true], ['title' => 'c', 'done' => false]];
    expect(ObjectiveProgress::keyResult('milestone', null, null, null, $m))->toBe('66.67')
        ->and(ObjectiveProgress::keyResult('milestone', null, null, null, []))->toBe('0.00')
        ->and(ObjectiveProgress::keyResult('boolean', '0', '1', '1'))->toBe('100.00')
        ->and(ObjectiveProgress::keyResult('boolean', '0', '1', '0'))->toBe('0.00');
});

test('RN-OKR-01 · el avance del objetivo es el promedio ponderado (o simple si faltan pesos)', function (): void {
    expect(ObjectiveProgress::objective([['progress' => '25.00', 'weight' => '75'], ['progress' => '100.00', 'weight' => '25']]))->toBe('43.75')
        ->and(ObjectiveProgress::objective([['progress' => '25.00', 'weight' => null], ['progress' => '50.00', 'weight' => '10']]))->toBe('37.50')
        ->and(ObjectiveProgress::objective([]))->toBe('0.00');
});

test('ME-27 · transiciones del objetivo', function (): void {
    $m = new ObjectiveStateMachine;
    expect($m->getNextState('draft', 'submit'))->toBe('pending_approval')
        ->and($m->getNextState('pending_approval', 'return'))->toBe('draft')
        ->and($m->getNextState('active', 'change_target'))->toBe('pending_approval')
        ->and($m->getNextState('at_risk', 'check_in'))->toBe('active')
        ->and($m->can('closed', 'check_in'))->toBeFalse()
        ->and($m->can('draft', 'approve'))->toBeFalse()
        ->and($m->can('cancelled', 'cancel'))->toBeFalse();
});
