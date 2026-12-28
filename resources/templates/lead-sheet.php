<?php

$permissions = ['They asked us', 'Agreed to marketing', 'Customer of ours', 'Not asked yet', 'No answer', 'Said no', 'Said stop'];
$results = ['New', 'Talking', 'Price sent', 'Bought', 'Did not buy'];
$ways = ['Introduction', 'Networking', 'Referral partner', 'Google', 'Website', 'Social media', 'WhatsApp', 'Visit', 'Permission request', 'Phone call', 'Advert', 'Other'];

$summary = [
    'A1' => ['v' => '{{ company_name }}', 'x' => ['bold' => true, 'font_size' => 16]],
    'A2' => ['v' => 'Lead sheet', 'x' => ['bold' => true]],
    'A4' => ['v' => 'Where they stand', 'x' => ['bold' => true]],
    'B4' => ['v' => 'People', 'x' => ['bold' => true]],
    'A10' => 'Next steps that are late',
    'B10' => '=COUNTIF(Leads!M2:M301,"Late")',
    'A11' => 'Worth of what they bought',
    'B11' => ['v' => '=SUMIF(Leads!K2:K301,"Bought",Leads!L2:L301)', 'x' => ['number_format' => 'currency']],
    'A13' => ['v' => 'Marketing messages', 'x' => ['bold' => true]],
    'A14' => 'People you may send marketing to',
    'B14' => '=COUNTIF(Leads!H2:H301,"Yes")',
    'A15' => 'People to leave alone',
    'B15' => '=COUNTIF(Leads!H2:H301,"No")',
    'A16' => 'People you may still ask, once',
    'B16' => '=COUNTIF(Leads!H2:H301,"Ask first")',
    'A17' => 'Marketing by email, SMS or WhatsApp needs permission first. A customer who bought before may get marketing about similar products, if they can refuse each time.',
    'A19' => ['v' => 'How they found you', 'x' => ['bold' => true]],
    'B19' => ['v' => 'People', 'x' => ['bold' => true]],
    'C19' => ['v' => 'Bought', 'x' => ['bold' => true]],
    'D19' => ['v' => 'Worth', 'x' => ['bold' => true]],
];
foreach ($results as $i => $result) {
    $row = $i + 5;
    $summary["A{$row}"] = $result;
    $summary["B{$row}"] = "=COUNTIF(Leads!K2:K301,A{$row})";
}
foreach ($ways as $i => $way) {
    $row = $i + 20;
    $summary["A{$row}"] = $way;
    $summary["B{$row}"] = "=COUNTIF(Leads!D2:D301,A{$row})";
    $summary["C{$row}"] = "=COUNTIFS(Leads!D2:D301,A{$row},Leads!K2:K301,\"Bought\")";
    $summary["D{$row}"] = ['v' => "=SUMIFS(Leads!L2:L301,Leads!D2:D301,A{$row},Leads!K2:K301,\"Bought\")", 'x' => ['number_format' => 'currency']];
}

return [
    'key' => 'lead-sheet',
    'title' => 'Lead sheet',
    'group' => 'Business',
    'summary' => 'Everyone who may become a customer: how they found you, whether you may send them marketing, the next step and what came of it.',
    'words' => ['leads', 'lead', 'prospects', 'prospect', 'customers', 'sales', 'follow', 'up', 'permission', 'consent', 'stop', 'list', 'introductions', 'visits', 'networking'],
    'standard' => [
        'version' => '1.0',
        'status' => 'published',
        'owner' => 'InfoDot library',
        'reviewed_on' => '2026-12-28',
        'review_due_on' => '2027-12-28',
        'jurisdiction' => 'ZA',
        'qa_status' => 'tested',
        'processes' => ['asking-permission-to-send-marketing-messages', 'asking-customers-for-introductions', 'working-with-referral-partners', 'visiting-businesses-to-sell', 'networking-to-find-customers', 'phoning-people-who-agreed-to-a-call'],
        'stages' => ['start', 'grow'],
        'notice' => 'A starting point, not legal advice.',
        'sample_data' => false,
    ],
    'sheets' => [
        [
            'name' => 'Leads',
            'color' => 'blue',
            'frozen_rows' => 1,
            'frozen_cols' => 1,
            'table' => ['rows' => 300, 'columns' => [
                ['heading' => 'Person or business', 'width' => 210],
                ['heading' => 'Phone or email', 'width' => 190, 'format' => ['number_format' => 'text']],
                ['heading' => 'First contact', 'width' => 110, 'format' => ['number_format' => 'date']],
                ['heading' => 'How they found you', 'width' => 170, 'allowed' => $ways],
                ['heading' => 'Who sent them, or where you met', 'width' => 250],
                ['heading' => 'Permission', 'width' => 160, 'allowed' => $permissions],
                ['heading' => 'Date of their answer', 'width' => 170, 'format' => ['number_format' => 'date']],
                ['heading' => 'May you send marketing?', 'width' => 210, 'formula' => '=IF(A{r}="","",IF(OR(F{r}="Agreed to marketing",F{r}="Customer of ours"),"Yes",IF(OR(F{r}="No answer",F{r}="Said no",F{r}="Said stop"),"No","Ask first")))'],
                ['heading' => 'Next step', 'width' => 220],
                ['heading' => 'By when', 'width' => 110, 'format' => ['number_format' => 'date']],
                ['heading' => 'Where it stands', 'width' => 150, 'allowed' => $results],
                ['heading' => 'Worth', 'width' => 120, 'format' => ['number_format' => 'currency']],
                ['heading' => 'Late?', 'width' => 90, 'formula' => '=IF(OR(J{r}="",K{r}="Bought",K{r}="Did not buy",F{r}="Said stop"),"",IF(J{r}<TODAY(),"Late",""))'],
                ['heading' => 'What they need', 'width' => 260],
            ]],
            'rules' => [
                ['column' => 'H', 'operator' => '==', 'value' => 'No', 'color' => '#F7E0DA'],
                ['column' => 'M', 'operator' => '==', 'value' => 'Late', 'color' => '#FBF0BF'],
            ],
        ],
        [
            'name' => 'Summary',
            'color' => 'green',
            'widths' => ['A' => 280, 'B' => 120, 'C' => 100, 'D' => 130],
            'cells' => $summary,
        ],
    ],
];
