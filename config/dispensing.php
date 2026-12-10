<?php

// Must match the satellite pharmacy; never use separate per-app cache stores.
return [
    'claim_path' => env('DISPENSING_CLAIM_PATH', storage_path('framework/dispensing-claims')),
    'claim_seconds' => 120,
];
