<?php

namespace App\Support\Dashboard;

/**
 * The arithmetic behind the dashboard charts: an axis that ends on a round number, bar heights in percent of it,
 * and the points of a line in a 100 by 40 box (the SVG stretches it to its width, so text stays in HTML).
 */
final class Chart
{
    public const WIDTH = 100;

    public const HEIGHT = 40;

    /**
     * The top of the axis and its 5 ticks from 0, the step rounded up to 1, 2, 2.5 or 5 times a power of ten. No
     * axis (max 0, no ticks) when nothing is above 0.
     *
     * @param  list<int|float|null>  $values
     * @return array{max: float, ticks: list<float>}
     */
    public static function scale(array $values): array
    {
        $highest = (float) max([0, ...array_filter($values, fn ($value): bool => $value !== null)]);

        if ($highest <= 0) {
            return ['max' => 0.0, 'ticks' => []];
        }

        $rough = $highest / 4;
        $power = 10 ** floor(log10($rough));
        $step = $power * 10;
        foreach ([1, 2, 2.5, 5, 10] as $factor) {
            if ($factor * $power >= $rough) {
                $step = $factor * $power;
                break;
            }
        }

        // Counts never get a step below 1.
        $step = max($step, 1.0);

        return ['max' => $step * 4, 'ticks' => array_map(fn (int $index): float => $index * $step, range(0, 4))];
    }

    /**
     * A bar's height in percent of the top of the axis.
     */
    public static function percent(int|float $value, float $max): float
    {
        if ($max <= 0) {
            return 0.0;
        }

        return round(min(100.0, max(0.0, $value * 100 / $max)), 2);
    }

    /**
     * The polyline points of each unbroken run of values (a gap at every null; a run of one point draws nothing),
     * the matching areas closed down to the bottom, and the highest value with where it sits.
     *
     * @param  list<?float>  $values
     * @return array{lines: list<string>, areas: list<string>, peak: ?array{index: int, value: float, x: float, y: float}}
     */
    public static function line(array $values, float $max): array
    {
        $count = count($values);
        $x = fn (int $index): float => $count < 2 ? 0.0 : round($index * self::WIDTH / ($count - 1), 2);
        $y = fn (float $value): float => round(self::HEIGHT - self::percent($value, $max) * self::HEIGHT / 100, 2);

        $runs = [];
        $run = [];
        $peak = null;
        foreach ($values as $index => $value) {
            if ($value === null) {
                $runs[] = $run;
                $run = [];

                continue;
            }

            $run[] = [$x($index), $y($value)];
            if ($peak === null || $value > $peak['value']) {
                $peak = ['index' => $index, 'value' => $value, 'x' => $x($index), 'y' => $y($value)];
            }
        }
        $runs[] = $run;

        $lines = [];
        $areas = [];
        foreach ($runs as $points) {
            if (count($points) < 2) {
                continue;
            }

            $line = implode(' ', array_map(fn (array $point): string => self::number($point[0]).','.self::number($point[1]), $points));
            $lines[] = $line;
            $areas[] = self::number($points[0][0]).','.self::HEIGHT.' '.$line.' '.self::number(end($points)[0]).','.self::HEIGHT;
        }

        return ['lines' => $lines, 'areas' => $areas, 'peak' => $peak];
    }

    private static function number(float $value): string
    {
        return $value == (int) $value ? (string) (int) $value : (string) $value;
    }
}
