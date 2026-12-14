<?php

use App\Modules\PageJaunesIntegration\Http\Controllers\PageJaunesFilterOptionsController;
use App\Modules\PageJaunesIntegration\Http\Controllers\PageJaunesImportAllController;
use App\Modules\PageJaunesIntegration\Http\Controllers\PageJaunesImportController;
use App\Modules\PageJaunesIntegration\Http\Controllers\PageJaunesSearchController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| PageJaunes Integration API Routes
|--------------------------------------------------------------------------
| Required from routes/api.php inside the `v1` + `auth:sanctum` group
| (docs/42-parallel-execution-plan.md §42.5/§42.11).
*/

Route::get('pagejaunes/search', PageJaunesSearchController::class);
Route::get('pagejaunes/filters', PageJaunesFilterOptionsController::class);
Route::post('pagejaunes/import', PageJaunesImportController::class);
Route::post('pagejaunes/import-all', PageJaunesImportAllController::class);
