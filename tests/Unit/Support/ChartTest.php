<?php

use App\Support\Dashboard\Chart;

it('rounds the top of the axis up to a round step', function (array $values, float $max, array $ticks) {
    expect(Chart::scale($values))->toBe(['max' => $max, 'ticks' => $ticks]);
})->with([
    'money' => [[0.0, 930_000.0, 410_000.0], 1_000_000.0, [0.0, 250_000.0, 500_000.0, 750_000.0, 1_000_000.0]],
    'counts' => [[19, 31, 4], 40.0, [0.0, 10.0, 20.0, 30.0, 40.0]],
    'small counts' => [[1, 3], 4.0, [0.0, 1.0, 2.0, 3.0, 4.0]],
    'exactly on a step' => [[100], 100.0, [0.0, 25.0, 50.0, 75.0, 100.0]],
]);

it('gives no axis when there is nothing to draw', function (array $values) {
    expect(Chart::scale($values))->toBe(['max' => 0.0, 'ticks' => []]);
})->with([[[]], [[0, 0.0]], [[-5]]]);

it('gives a height in percent of the top of the axis, never below 0 or above 100', function () {
    expect(Chart::percent(25, 100))->toBe(25.0)
        ->and(Chart::percent(5, 0))->toBe(0.0)
        ->and(Chart::percent(-3, 10))->toBe(0.0)
        ->and(Chart::percent(150, 100))->toBe(100.0);
});

it('draws a line across the hours, broken where an hour has no value, and marks the peak', function () {
    $line = Chart::line([10.0, null, 20.0, 40.0, 30.0], 40.0);

    expect($line['lines'])->toBe(['50,20 75,0 100,10'])
        ->and($line['areas'])->toBe(['50,40 50,20 75,0 100,10 100,40'])
        ->and($line['peak'])->toBe(['index' => 3, 'value' => 40.0, 'x' => 75.0, 'y' => 0.0]);
});

it('draws no line without two values in a row', function () {
    expect(Chart::line([null, 5.0, null], 10.0))->toBe(['lines' => [], 'areas' => [], 'peak' => ['index' => 1, 'value' => 5.0, 'x' => 50.0, 'y' => 20.0]])
        ->and(Chart::line([null, null], 10.0))->toBe(['lines' => [], 'areas' => [], 'peak' => null]);
});
