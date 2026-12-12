<?php

$money = ['number_format' => 'currency'];
$bold = ['bold' => true];
$income = [8 => 'Sales', 9 => 'Other income'];
$spending = [12 => 'Cost of sales', 13 => 'Salaries and wages', 14 => 'Rent', 15 => 'Water and electricity', 16 => 'Fuel and transport', 17 => 'Marketing', 18 => 'Insurance', 19 => 'Professional fees', 20 => 'Bank charges', 21 => 'Loan repayments', 22 => 'Other'];

$cells = [
    'A1' => ['v' => '{{ company_name }}', 'x' => ['bold' => true, 'font_size' => 16]],
    'A2' => ['v' => 'Monthly budget', 'x' => $bold],
    'A3' => 'VAT rate, checked against SARS',
    'B3' => ['v' => '0.15', 'x' => ['number_format' => 'percent']],
    'A4' => 'Month',
    'B4' => ['v' => '', 'x' => ['number_format' => 'date', 'date_style' => 'long']],
    'A6' => ['v' => 'Line', 'x' => $bold],
    'B6' => ['v' => 'Budget', 'x' => $bold],
    'C6' => ['v' => 'Actual', 'x' => $bold],
    'D6' => ['v' => 'Difference', 'x' => $bold],
    'E6' => ['v' => 'Difference, share', 'x' => $bold],
    'F6' => ['v' => 'VAT charged', 'x' => $bold],
    'G6' => ['v' => 'VAT in actual', 'x' => $bold],
    'A7' => ['v' => 'Income', 'x' => $bold],
    'A10' => ['v' => 'Total income', 'x' => $bold],
    'A11' => ['v' => 'Spending', 'x' => $bold],
    'A23' => ['v' => 'Total spending', 'x' => $bold],
    'A24' => ['v' => 'Left over', 'x' => $bold],
    'A26' => ['v' => 'VAT', 'x' => $bold],
    'A27' => 'VAT on sales',
    'B27' => ['v' => '=SUM(G8:G9)', 'x' => $money],
    'A28' => 'VAT on spending',
    'B28' => ['v' => '=SUM(G12:G22)', 'x' => $money],
    'A29' => ['v' => 'VAT to pay, or to claim back if below zero', 'x' => $bold],
    'B29' => ['v' => '=B27-B28', 'x' => ['bold' => true, ...$money]],
    'A31' => 'Amounts include VAT. Mark Yes where VAT was charged, and the VAT in it is worked out from the rate above. Copy this sheet for each month.',
];
foreach ($income + $spending as $row => $line) {
    $cells["A{$row}"] = $line;
    $cells["B{$row}"] = ['v' => '', 'x' => $money];
    $cells["C{$row}"] = ['v' => '', 'x' => $money];
    $cells["G{$row}"] = ['v' => "=IF(OR(C{$row}=\"\",F{$row}<>\"Yes\"),\"\",C{$row}*\$B\$3/(1+\$B\$3))", 'x' => $money];
}
foreach ([...array_keys($income), 10, ...array_keys($spending), 23, 24] as $row) {
    $cells["D{$row}"] = ['v' => "=IF(AND(B{$row}=\"\",C{$row}=\"\"),\"\",C{$row}-B{$row})", 'x' => in_array($row, [10, 23, 24], true) ? ['bold' => true, ...$money] : $money];
    $cells["E{$row}"] = ['v' => "=IF(OR(B{$row}=\"\",B{$row}=0,C{$row}=\"\"),\"\",(C{$row}-B{$row})/ABS(B{$row}))", 'x' => ['number_format' => 'percent']];
}
foreach (['B', 'C'] as $column) {
    $cells["{$column}10"] = ['v' => "=SUM({$column}8:{$column}9)", 'x' => ['bold' => true, ...$money]];
    $cells["{$column}23"] = ['v' => "=SUM({$column}12:{$column}22)", 'x' => ['bold' => true, ...$money]];
    $cells["{$column}24"] = ['v' => "={$column}10-{$column}23", 'x' => ['bold' => true, ...$money]];
}

return [
    'key' => 'monthly-budget',
    'title' => 'Monthly business budget',
    'group' => 'Business',
    'summary' => 'Budget against actual for each line, what is over or under, and the VAT to pay or claim back.',
    'words' => ['budget', 'budgeting', 'monthly', 'actual', 'variance', 'vat', 'spending', 'income', 'yearly'],
    'rates' => ['Budget!B3'],
    'standard' => [
        'version' => '1.0',
        'status' => 'published',
        'owner' => 'InfoDot library',
        'reviewed_on' => '2026-12-12',
        'review_due_on' => '2027-12-12',
        'jurisdiction' => 'ZA',
        'qa_status' => 'tested',
        'processes' => ['setting-the-yearly-budget'],
        'stages' => ['manage'],
        'notice' => null,
        'sample_data' => false,
    ],
    'sheets' => [
        [
            'name' => 'Budget',
            'color' => 'teal',
            'frozen_rows' => 6,
            'widths' => ['A' => 300, 'B' => 130, 'C' => 130, 'D' => 130, 'E' => 120, 'F' => 110, 'G' => 120],
            'cells' => $cells,
            'allowed' => ['F8:F9' => ['Yes', 'No'], 'F12:F22' => ['Yes', 'No']],
        ],
    ],
];
