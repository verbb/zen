<?php
namespace verbb\zen\helpers;

use craft\helpers\Html;

class TextDiff
{
    // Static Methods
    // =========================================================================

    /**
     * Returns both texts merged as HTML, with removed lines in `<del>` and added lines in `<ins>`.
     */
    public static function getHtml(string $oldText, string $newText): string
    {
        $html = '';

        foreach (self::_compareLines(self::_splitLines($oldText), self::_splitLines($newText)) as [$tag, $line]) {
            $html .= Html::tag($tag, Html::encode($line)) . '<br>';
        }

        return Html::tag('div', $html, ['class' => 'text-diff-container']);
    }


    // Private Methods
    // =========================================================================

    private static function _splitLines(string $text): array
    {
        return preg_split('/\R/u', $text) ?: [$text];
    }

    /**
     * Based on Kate Morley’s public domain diff implementation, https://iamkate.com/code/diff-implementation/
     */
    private static function _compareLines(array $oldLines, array $newLines): array
    {
        // Lines that match at the start and end don't need comparing, which keeps the table below small
        $shortest = min(count($oldLines), count($newLines));
        $start = 0;
        $end = 0;

        while ($start < $shortest && $oldLines[$start] === $newLines[$start]) {
            $start++;
        }

        while ($end < $shortest - $start && $oldLines[count($oldLines) - $end - 1] === $newLines[count($newLines) - $end - 1]) {
            $end++;
        }

        $before = array_slice($oldLines, 0, $start);
        $after = array_slice($oldLines, count($oldLines) - $end);
        $oldLines = array_slice($oldLines, $start, count($oldLines) - $start - $end);
        $newLines = array_slice($newLines, $start, count($newLines) - $start - $end);

        // Work out how many lines can be kept, for every combination of how much of each text is used
        $oldCount = count($oldLines);
        $newCount = count($newLines);
        $kept = [array_fill(0, $newCount + 1, 0)];

        for ($old = 1; $old <= $oldCount; $old++) {
            $kept[$old] = [0];

            for ($new = 1; $new <= $newCount; $new++) {
                $kept[$old][$new] = $oldLines[$old - 1] === $newLines[$new - 1]
                    ? $kept[$old - 1][$new - 1] + 1
                    : max($kept[$old - 1][$new], $kept[$old][$new - 1]);
            }
        }

        // Then follow the longest match back from the end
        $changed = [];

        while ($oldCount || $newCount) {
            if ($oldCount && $newCount && $oldLines[$oldCount - 1] === $newLines[$newCount - 1]) {
                $changed[] = ['span', $oldLines[--$oldCount]];
                $newCount--;
            } elseif ($newCount && $kept[$oldCount][$newCount] === $kept[$oldCount][$newCount - 1]) {
                $changed[] = ['ins', $newLines[--$newCount]];
            } else {
                $changed[] = ['del', $oldLines[--$oldCount]];
            }
        }

        $unchanged = fn($line) => ['span', $line];

        return array_merge(array_map($unchanged, $before), array_reverse($changed), array_map($unchanged, $after));
    }
}
