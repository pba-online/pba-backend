<?php

return [
    'salary_cap' => (int) env('TRADE_SALARY_CAP', 120000000),
    'hard_cap' => (int) env('TRADE_HARD_CAP', 150000000),
    'roster_min' => (int) env('TRADE_ROSTER_MIN', 13),
    'roster_max' => (int) env('TRADE_ROSTER_MAX', 15),
    'salary_matching' => [
        'match_threshold' => (int) env('TRADE_MATCH_THRESHOLD', 1000000),
        'tolerance_hundreds' => (int) env('TRADE_TOLERANCE_HUNDREDS', 99999),
        'tolerance_millions' => (int) env('TRADE_TOLERANCE_MILLIONS', 100000),
    ],
];
