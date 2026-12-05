<?php
/**
 * One stock rule for the whole system:
 *   0 units          -> Out of stock (red)
 *   1 to 10 units    -> Low stock    (red)
 *   more than 10     -> In stock     (green)
 */
if (!defined('STOCK_LOW_THRESHOLD')) {
    define('STOCK_LOW_THRESHOLD', 10);
}

if (!function_exists('stockStatus')) {
    /** Returns 'out', 'low' or 'in'. */
    function stockStatus($qty): string
    {
        $qty = (int)$qty;
        if ($qty <= 0) {
            return 'out';
        }
        return $qty <= STOCK_LOW_THRESHOLD ? 'low' : 'in';
    }

    function stockLabel($qty): string
    {
        return ['out' => 'Out of stock', 'low' => 'Low stock', 'in' => 'In stock'][stockStatus($qty)];
    }

    /** Bootstrap colour class: red for out/low, green for in stock. */
    function stockBadgeClass($qty): string
    {
        return stockStatus($qty) === 'in' ? 'bg-success' : 'bg-danger';
    }

    /** Red or green badge, e.g. "4 · Low stock". $unit adds text after the number ("units"). */
    function stockBadge($qty, string $unit = ''): string
    {
        $qty = (int)$qty;
        $number = $qty . ($unit !== '' ? ' ' . $unit : '');
        return '<span class="badge ' . stockBadgeClass($qty) . '" title="' . stockLabel($qty) . '">'
            . htmlspecialchars($number . ' · ' . stockLabel($qty), ENT_QUOTES, 'UTF-8') . '</span>';
    }
}
