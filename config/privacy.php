<?php

/*
| How long records are kept, in days: what counts until a company chooses, and
| between which limits it can choose. The law of a country may ask for other
| limits, so the operator of the platform sets them here.
*/
return [
    'retention' => [
        'logs' => ['default' => 30, 'min' => 7, 'max' => 365],
        'messages' => ['default' => 90, 'min' => 30, 'max' => 1095],
        'positions' => ['default' => 30, 'min' => 7, 'max' => 365],
        'proofs' => ['default' => 730, 'min' => 90, 'max' => 3650],
        'tickets' => ['default' => 1095, 'min' => 90, 'max' => 3650],
        'shipments' => ['default' => 1825, 'min' => 180, 'max' => 3650],
        'audit' => ['default' => 1825, 'min' => 365, 'max' => 3650],
    ],
];
