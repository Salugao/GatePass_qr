<?php

return [
    'offices' => [
        'ALUMNI' => ['label' => 'Alumni Office'],
        'DEAN' => ['label' => "Dean's Office"],
        'GUIDE' => ['label' => 'Guidance Office'],
        'OSAS' => ['label' => 'Office of Student Affairs and Services'],
        'EXEC' => ['label' => 'Office of the Executive Director'],
        'RESEARCH' => ['label' => 'Research Office'],
    ],
    'initial_passwords' => [
        'ALUMNI' => env('OFFICE_ALUMNI_INITIAL_PASSWORD'),
        'DEAN' => env('OFFICE_DEAN_INITIAL_PASSWORD'),
        'GUIDE' => env('OFFICE_GUIDANCE_INITIAL_PASSWORD'),
        'OSAS' => env('OFFICE_OSAS_INITIAL_PASSWORD'),
        'EXEC' => env('OFFICE_EXECUTIVE_DIRECTOR_INITIAL_PASSWORD'),
        'RESEARCH' => env('OFFICE_RESEARCH_INITIAL_PASSWORD'),
    ],
];
