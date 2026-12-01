<?php

return [
    'main_account' => [
        'email' => env('LABORATORY_MAIN_EMAIL'),
        'password' => env('LABORATORY_MAIN_PASSWORD'),
    ],
    'initial_passwords' => [
        'room1' => env('LAB_ROOM1_INITIAL_PASSWORD'),
        'room2' => env('LAB_ROOM2_INITIAL_PASSWORD'),
        'room3' => env('LAB_ROOM3_INITIAL_PASSWORD'),
        'room4' => env('LAB_ROOM4_INITIAL_PASSWORD'),
        'room6' => env('LAB_ROOM6_INITIAL_PASSWORD'),
        'crimlab1' => env('LAB_CRIMLAB1_INITIAL_PASSWORD'),
        'crimlab2' => env('LAB_CRIMLAB2_INITIAL_PASSWORD'),
        'crimlab3' => env('LAB_CRIMLAB3_INITIAL_PASSWORD'),
        'smartroom' => env('LAB_SMARTROOM_INITIAL_PASSWORD'),
        'caplab-gf' => env('LAB_CAPLAB_GF_INITIAL_PASSWORD'),
        'caplab-sea' => env('LAB_CAPLAB_SEA_INITIAL_PASSWORD'),
        'caplab-oceano' => env('LAB_CAPLAB_OCEANO_INITIAL_PASSWORD'),
        'aqualab01' => env('LAB_AQUALAB01_INITIAL_PASSWORD'),
        'aqualab02' => env('LAB_AQUALAB02_INITIAL_PASSWORD'),
    ],
    'safety_checklist' => [
        'lab_coat' => 'Lab coat',
        'safety_goggles' => 'Safety goggles',
    ],
];
