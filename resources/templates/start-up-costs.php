<?php

$money = ['number_format' => 'currency'];
$items = ['Registering the business', 'Licences and permits', 'Premises deposit', 'Fitting out the premises', 'Equipment and tools', 'Furniture', 'Computers and software', 'Opening stock', 'Vehicle', 'Signage', 'Website', 'Launch marketing', 'First insurance payment', 'Professional fees', 'Other'];

$costs = [
    'A1' => ['v' => '{{ company_name }}', 'x' => ['bold' => true, 'font_size' => 16]],
    'A2' => ['v' => 'Start-up costs', 'x' => ['bold' => true]],
    'A3' => 'What it costs once to open the doors, and where the money comes from. Amounts include VAT where you pay it.',
    'A5' => ['v' => 'One-time cost', 'x' => ['bold' => true]],
    'B5' => ['v' => 'Amount', 'x' => ['bold' => true]],
    'C5' => ['v' => 'Notes', 'x' => ['bold' => true]],
    'A21' => ['v' => 'Total start-up costs', 'x' => ['bold' => true]],
    'B21' => ['v' => '=SUM(B6:B20)', 'x' => ['bold' => true, ...$money]],
    'A22' => 'Buffer for the unexpected, as a share',
    'B22' => ['v' => '', 'x' => ['number_format' => 'percent']],
    'A23' => 'Buffer',
    'B23' => ['v' => '=IF(B22="",0,B21*B22)', 'x' => $money],
    'A24' => 'Months of running costs to hold back',
    'B24' => ['v' => '', 'x' => ['number_format' => 'number', 'decimals' => 0]],
    'A25' => 'Running costs held back',
    'B25' => ['v' => "=IF(B24=\"\",0,B24*'First budget'!B13)", 'x' => $money],
    'A26' => ['v' => 'Money needed', 'x' => ['bold' => true]],
    'B26' => ['v' => '=B21+B23+B25', 'x' => ['bold' => true, ...$money]],
    'A28' => ['v' => 'Where the money comes from', 'x' => ['bold' => true]],
    'A29' => 'Own money',
    'B29' => ['v' => '', 'x' => $money],
    'A30' => 'Loans',
    'B30' => ['v' => '', 'x' => $money],
    'A31' => 'Investors',
    'B31' => ['v' => '', 'x' => $money],
    'A32' => 'Grants',
    'B32' => ['v' => '', 'x' => $money],
    'A33' => ['v' => 'Total funding', 'x' => ['bold' => true]],
    'B33' => ['v' => '=SUM(B29:B32)', 'x' => ['bold' => true, ...$money]],
    'A34' => ['v' => 'Left over, or short', 'x' => ['bold' => true]],
    'B34' => ['v' => '=B33-B26', 'x' => ['bold' => true, ...$money]],
    'A35' => '=IF(B26=0,"",IF(B34<0,"Short of what is needed: find more funding or cut costs.","Enough to start."))',
];
foreach ($items as $i => $item) {
    $row = $i + 6;
    $costs["A{$row}"] = $item;
    $costs["B{$row}"] = ['v' => '', 'x' => $money];
}

// The first year, month by month: money in, money out, and the cash left from what the start-up funding leaves over.
$lines = [4 => 'Sales', 5 => 'Other income', 8 => 'Cost of sales', 9 => 'Salaries and wages', 10 => 'Rent', 11 => 'Utilities', 12 => 'Other running costs'];
$columns = ['B', 'C', 'D', 'E', 'F', 'G', 'H', 'I', 'J', 'K', 'L', 'M'];
$budget = [
    'A1' => ['v' => '{{ company_name }}', 'x' => ['bold' => true, 'font_size' => 16]],
    'A2' => ['v' => 'First budget', 'x' => ['bold' => true]],
    'A3' => ['v' => 'Money in', 'x' => ['bold' => true]],
    'A6' => ['v' => 'Total in', 'x' => ['bold' => true]],
    'A7' => ['v' => 'Money out', 'x' => ['bold' => true]],
    'A13' => ['v' => 'Total out', 'x' => ['bold' => true]],
    'A14' => ['v' => 'Net for the month', 'x' => ['bold' => true]],
    'A15' => 'Cash at the start',
    'A16' => ['v' => 'Cash at the end', 'x' => ['bold' => true]],
    'A18' => 'Lowest cash in the year',
    'B18' => ['v' => '=MIN(B16:M16)', 'x' => $money],
    'A19' => 'The first month starts with what is left over from the start-up costs. If it drops below zero, you need more funding.',
];
foreach ($columns as $i => $column) {
    $budget["{$column}2"] = ['v' => 'Month '.($i + 1), 'x' => ['bold' => true]];
    foreach (array_keys($lines) as $row) {
        $budget["{$column}{$row}"] = ['v' => '', 'x' => $money];
    }
    $budget["{$column}6"] = ['v' => "=SUM({$column}4:{$column}5)", 'x' => ['bold' => true, ...$money]];
    $budget["{$column}13"] = ['v' => "=SUM({$column}8:{$column}12)", 'x' => ['bold' => true, ...$money]];
    $budget["{$column}14"] = ['v' => "={$column}6-{$column}13", 'x' => ['bold' => true, ...$money]];
    $budget["{$column}15"] = ['v' => $i === 0 ? "='Start-up costs'!B33-'Start-up costs'!B21-'Start-up costs'!B23" : '='.$columns[$i - 1].'16', 'x' => $money];
    $budget["{$column}16"] = ['v' => "={$column}15+{$column}14", 'x' => ['bold' => true, ...$money]];
}
foreach ($lines as $row => $line) {
    $budget["A{$row}"] = $line;
}
$budget['N2'] = ['v' => 'Year', 'x' => ['bold' => true]];
foreach ([4, 5, 6, 8, 9, 10, 11, 12, 13, 14] as $row) {
    $budget["N{$row}"] = ['v' => "=SUM(B{$row}:M{$row})", 'x' => $money];
}

return [
    'key' => 'start-up-costs',
    'title' => 'Start-up costs and first budget',
    'group' => 'Business',
    'summary' => 'The one-time costs of starting, how they are funded, and a first year\'s budget month by month.',
    'words' => ['startup', 'start-up', 'starting', 'costs', 'funding', 'budget', 'new', 'business', 'plan', 'launch'],
    'standard' => [
        'version' => '1.0',
        'status' => 'published',
        'owner' => 'InfoDot library',
        'reviewed_on' => '2026-12-12',
        'review_due_on' => '2027-12-12',
        'jurisdiction' => 'ZA',
        'qa_status' => 'tested',
        'processes' => ['working-out-start-up-costs-and-a-first-budget'],
        'stages' => ['start'],
        'notice' => null,
        'sample_data' => false,
    ],
    'sheets' => [
        [
            'name' => 'Start-up costs',
            'color' => 'teal',
            'widths' => ['A' => 300, 'B' => 140, 'C' => 260],
            'cells' => $costs,
        ],
        [
            'name' => 'First budget',
            'color' => 'green',
            'frozen_rows' => 2,
            'frozen_cols' => 1,
            'widths' => ['A' => 220, ...array_fill_keys($columns, 110), 'N' => 130],
            'cells' => $budget,
            'charts' => [['title' => 'Cash at the end of each month', 'type' => 'line', 'data' => 'B16:M16']],
        ],
    ],
];
