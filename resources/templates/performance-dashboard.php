<?php

$months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
$money = ['number_format' => 'currency'];
$share = ['number_format' => 'percent'];

// Each measure: its column, its heading, how a month is worked out (null is typed in), its format, and how the year adds up.
$measures = [
    'B' => ['Sales', null, $money, 'sum'],
    'C' => ['Cost of sales', null, $money, 'sum'],
    'D' => ['Gross profit', '=B{r}-C{r}', $money, 'sum'],
    'E' => ['Gross margin', '=IF(OR(B{r}="",B{r}=0),"",D{r}/B{r})', $share, 'share'],
    'F' => ['Overheads', null, $money, 'sum'],
    'G' => ['Net profit', '=D{r}-F{r}', $money, 'sum'],
    'H' => ['Net margin', '=IF(OR(B{r}="",B{r}=0),"",G{r}/B{r})', $share, 'share'],
    'I' => ['Cash in the bank at month end', null, $money, null],
    'J' => ['Owed by customers at month end', null, $money, null],
    'K' => ['New customers', null, null, 'sum'],
    'L' => ['Customers lost', null, null, 'sum'],
];
$first = 3;
$last = $first + count($months) - 1;
$year = $last + 1;
$goal = $last + 2;
$against = $last + 3;

$cells = [
    'A1' => ['v' => '{{ company_name }}', 'x' => ['bold' => true, 'font_size' => 16]],
    'A2' => ['v' => 'Month', 'x' => ['bold' => true]],
    "A{$year}" => ['v' => 'Year', 'x' => ['bold' => true]],
    "A{$goal}" => ['v' => 'Year goal', 'x' => ['bold' => true]],
    "A{$against}" => ['v' => 'Against goal', 'x' => ['bold' => true]],
    'A'.($against + 2) => 'Type each month\'s figures from the management accounts. Set a goal for the year and the last row shows how far along it is.',
];
foreach ($months as $i => $month) {
    $cells['A'.($first + $i)] = $month;
}
foreach ($measures as $column => [$heading, $formula, $format, $sum]) {
    $cells["{$column}2"] = ['v' => $heading, 'x' => ['bold' => true]];
    for ($row = $first; $row <= $last; $row++) {
        $cells["{$column}{$row}"] = ['v' => $formula === null ? '' : str_replace('{r}', (string) $row, $formula), 'x' => $format];
    }
    $cells["{$column}{$year}"] = match ($sum) {
        'sum' => ['v' => "=SUM({$column}{$first}:{$column}{$last})", 'x' => ['bold' => true, ...($format ?? [])]],
        'share' => ['v' => str_replace('{r}', (string) $year, $formula), 'x' => ['bold' => true, ...$format]],
        default => ['v' => '', 'x' => $format],
    };
    if ($sum !== null) {
        $cells["{$column}{$goal}"] = ['v' => '', 'x' => $format];
        $cells["{$column}{$against}"] = ['v' => "=IF(OR({$column}{$goal}=\"\",{$column}{$goal}=0),\"\",{$column}{$year}/{$column}{$goal})", 'x' => $share];
    }
}
$cells = array_map(fn ($cell) => is_array($cell) ? array_filter($cell, fn ($value) => $value !== null) : $cell, $cells);

$widths = ['A' => 110];
foreach (array_keys($measures) as $column) {
    $widths[$column] = 130;
}

return [
    'key' => 'performance-dashboard',
    'title' => 'Monthly performance dashboard',
    'group' => 'Business',
    'summary' => 'Sales, profit, margins, cash and customers month by month, measured against the year\'s goals.',
    'words' => ['dashboard', 'performance', 'kpi', 'kpis', 'goals', 'targets', 'monthly', 'management', 'report'],
    'standard' => [
        'version' => '1.0',
        'status' => 'published',
        'owner' => 'InfoDot library',
        'reviewed_on' => '2026-12-12',
        'review_due_on' => '2027-12-12',
        'jurisdiction' => 'ZA',
        'qa_status' => 'tested',
        'processes' => ['building-a-monthly-performance-dashboard', 'setting-yearly-goals-and-reviewing-them-monthly'],
        'stages' => ['grow'],
        'notice' => null,
        'sample_data' => false,
    ],
    'sheets' => [
        [
            'name' => 'Dashboard',
            'color' => 'teal',
            'frozen_rows' => 2,
            'frozen_cols' => 1,
            'widths' => $widths,
            'cells' => $cells,
            'charts' => [
                ['title' => 'Sales by month', 'type' => 'bar', 'data' => "B{$first}:B{$last}", 'labels' => "A{$first}:A{$last}"],
                ['title' => 'Net profit by month', 'type' => 'line', 'data' => "G{$first}:G{$last}", 'labels' => "A{$first}:A{$last}"],
            ],
        ],
    ],
];
