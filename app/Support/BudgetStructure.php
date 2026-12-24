<?php

namespace App\Support;

use App\Services\Budget\CategorySnapshot;
use Illuminate\Support\Collection;

final class BudgetStructure
{
    /** @var list<string> */
    private const COLORS = ['#38bdf8', '#34d399', '#fde68a', '#fb923c', '#fb7185', '#a78bfa', '#94a3b8', '#f472b6', '#2dd4bf'];

    /**
     * Top-level expense groups with a planned amount, largest first.
     * Nested lines are part of the parent total.
     *
     * @param  Collection<int, CategorySnapshot>  $expenseGroups
     * @return list<array{id: int, name: string, planned: int, percent: string, share: float, color: string}>
     */
    public static function slices(Collection $expenseGroups): array
    {
        $categories = $expenseGroups->map(fn (CategorySnapshot $group) => $group->category);
        $slices = [];

        foreach ($expenseGroups as $group) {
            if ($group->category->parent_id !== null) {
                continue;
            }

            $descendantIds = CategoryTree::descendantIds($categories, (int) $group->category->id);
            $planned = $group->planned + (int) $expenseGroups
                ->filter(fn (CategorySnapshot $item): bool => in_array((int) $item->category->id, $descendantIds, true))
                ->sum('planned');

            if ($planned <= 0) {
                continue;
            }

            $slices[] = [
                'id' => (int) $group->category->id,
                'name' => (string) $group->category->name,
                'planned' => $planned,
            ];
        }

        usort($slices, fn (array $left, array $right): int => $right['planned'] <=> $left['planned']);

        $total = self::total($slices);

        foreach ($slices as $index => $slice) {
            $share = $slice['planned'] / $total * 100;
            $slices[$index]['color'] = self::COLORS[$index % count(self::COLORS)];
            $slices[$index]['percent'] = self::percentLabel($slice['planned'], $total);
            $slices[$index]['share'] = $share;
        }

        return $slices;
    }

    /**
     * @param  list<array{planned: int}>  $slices
     */
    public static function total(array $slices): int
    {
        return max(1, (int) array_sum(array_column($slices, 'planned')));
    }

    /**
     * Whole percents stay whole. A real expense that would round to 0 keeps a tenth, so 4 € of about 1 000 € is 0,4 rather than 0.
     */
    public static function percentLabel(int $planned, int $total): string
    {
        if ($planned <= 0 || $total <= 0) {
            return '0';
        }

        $share = $planned / $total * 100;
        $rounded = (int) round($share);

        if ($rounded > 0) {
            return (string) $rounded;
        }

        for ($decimals = 1; $decimals <= 4; $decimals++) {
            $label = rtrim(rtrim(number_format($share, $decimals, ',', ''), '0'), ',');

            if ($label !== '' && $label !== '0') {
                return $label;
            }
        }

        return '0,0001';
    }
}
