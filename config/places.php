<?php

/*
| Where prospecting finds businesses.
| "overture": a local copy of Overture Maps Places (open data, no cost per search), loaded by places:import.
| "google": Google Places API (New), billed per request (config/costs.php).
| "mapbox": Mapbox geocoding; few phones and sites.
*/
return [

    'provider' => env('PLACES_PROVIDER', 'overture'),

    // SQLite file with the imported places, shared by every empresa. Replaced whole on each import.
    'database' => env('PLACES_DATABASE') ?: storage_path('app/places/places.sqlite'),

    // Disk (object storage) the file is published to and downloaded from, for hosts whose own disk
    // is wiped on each deploy. Empty: the local file only.
    'disk' => env('PLACES_DISK'),

    // false where DuckDB isn't installed: places:import runs elsewhere and publishes to the disk.
    'auto_import' => (bool) env('PLACES_AUTO_IMPORT', true),

    // ISO country and states to import ("SC,PR"); empty states = the whole country.
    'country' => strtoupper((string) env('PLACES_COUNTRY', 'BR')),
    'ufs'     => array_values(array_filter(array_map('trim', explode(',', strtoupper((string) env('PLACES_UFS', 'SC')))))),

    // Overture's own certainty that the place exists (0-1). Below this, many are closed or duplicated.
    'min_confidence' => (float) env('PLACES_MIN_CONFIDENCE', 0.4),

    // Overture release ("2026-11-18.0"); empty = the latest one. Only the last two stay available.
    'release' => env('PLACES_RELEASE'),

    // DuckDB CLI, which reads Overture's files for places:import (brew install duckdb).
    'duckdb' => env('PLACES_DUCKDB_BIN', 'duckdb'),

];
