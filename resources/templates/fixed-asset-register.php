<?php

$classes = ['Computers and IT', 'Office furniture and fittings', 'Office equipment', 'Motor vehicles', 'Trucks and trailers', 'Plant and machinery', 'Tools', 'Buildings and improvements', 'Other'];

$lives = [
    'A1' => ['v' => '{{ company_name }}', 'x' => ['bold' => true, 'font_size' => 16]],
    'A2' => ['v' => 'Fixed asset register', 'x' => ['bold' => true]],
    'A4' => 'Values as at',
    'B4' => ['v' => '', 'x' => ['number_format' => 'date']],
    'A6' => ['v' => 'Asset class', 'x' => ['bold' => true]],
    'B6' => ['v' => 'Useful life, years', 'x' => ['bold' => true]],
    'A17' => 'Type the useful life you use for each class. For tax, SARS publishes write-off periods in Interpretation Note 47; your accountant can confirm the right ones for you.',
    'A19' => ['v' => 'The register', 'x' => ['bold' => true]],
    'A20' => 'Cost of assets in use',
    'B20' => ['v' => '=SUMIFS(Assets!F2:F301,Assets!M2:M301,"<>Disposed")', 'x' => ['number_format' => 'currency']],
    'A21' => 'Depreciation to date',
    'B21' => ['v' => '=SUMIFS(Assets!K2:K301,Assets!M2:M301,"<>Disposed")', 'x' => ['number_format' => 'currency']],
    'A22' => ['v' => 'Carrying value', 'x' => ['bold' => true]],
    'B22' => ['v' => '=B20-B21', 'x' => ['bold' => true, 'number_format' => 'currency']],
];
foreach ($classes as $i => $class) {
    $row = $i + 7;
    $lives["A{$row}"] = $class;
    $lives["B{$row}"] = ['v' => '', 'x' => ['number_format' => 'number', 'decimals' => 0]];
}

return [
    'key' => 'fixed-asset-register',
    'title' => 'Fixed asset register',
    'group' => 'Business',
    'summary' => 'Every asset with its cost, straight-line depreciation from the useful lives you set, and its carrying value.',
    'words' => ['asset', 'assets', 'fixed', 'depreciation', 'equipment', 'vehicles', 'carrying', 'value', 'register'],
    'standard' => [
        'version' => '1.0',
        'status' => 'published',
        'owner' => 'InfoDot library',
        'reviewed_on' => '2026-12-12',
        'review_due_on' => '2027-12-12',
        'jurisdiction' => 'ZA',
        'qa_status' => 'tested',
        'processes' => ['keeping-a-fixed-asset-register'],
        'stages' => ['manage'],
        'notice' => null,
        'sample_data' => false,
    ],
    'sheets' => [
        [
            'name' => 'Assets',
            'color' => 'teal',
            'frozen_rows' => 1,
            'frozen_cols' => 1,
            'table' => ['rows' => 300, 'columns' => [
                ['heading' => 'Asset number', 'width' => 110],
                ['heading' => 'Description', 'width' => 240],
                ['heading' => 'Class', 'width' => 200, 'allowed' => $classes],
                ['heading' => 'Where it is', 'width' => 160],
                ['heading' => 'Bought', 'width' => 110, 'format' => ['number_format' => 'date']],
                ['heading' => 'Cost', 'width' => 120, 'format' => ['number_format' => 'currency']],
                ['heading' => 'Residual value', 'width' => 120, 'format' => ['number_format' => 'currency']],
                ['heading' => 'Useful life, years', 'width' => 120, 'formula' => '=IF(C{r}="","",IFERROR(VLOOKUP(C{r},Lives!$A$7:$B$15,2,FALSE),""))'],
                ['heading' => 'Depreciation a year', 'width' => 130, 'formula' => '=IF(OR(F{r}="",H{r}="",H{r}=0),"",(F{r}-G{r})/H{r})', 'format' => ['number_format' => 'currency']],
                ['heading' => 'Years in use', 'width' => 100, 'formula' => '=IF(OR(E{r}="",Lives!$B$4=""),"",MAX(0,DAYS(Lives!$B$4,E{r})/365.25))', 'format' => ['number_format' => 'number', 'decimals' => 1]],
                ['heading' => 'Depreciation to date', 'width' => 140, 'formula' => '=IF(OR(I{r}="",J{r}=""),"",MIN(F{r}-G{r},I{r}*J{r}))', 'format' => ['number_format' => 'currency']],
                ['heading' => 'Carrying value', 'width' => 130, 'formula' => '=IF(K{r}="","",F{r}-K{r})', 'format' => ['number_format' => 'currency']],
                ['heading' => 'Status', 'width' => 140, 'formula' => '=IF(F{r}="","",IF(N{r}<>"","Disposed",IF(K{r}="","In use",IF(L{r}<=G{r},"Fully depreciated","In use"))))'],
                ['heading' => 'Disposed of', 'width' => 110, 'format' => ['number_format' => 'date']],
                ['heading' => 'Sold for', 'width' => 120, 'format' => ['number_format' => 'currency']],
            ]],
        ],
        [
            'name' => 'Lives',
            'color' => 'green',
            'widths' => ['A' => 260, 'B' => 150],
            'cells' => $lives,
        ],
    ],
];
