<?php

use Illuminate\Support\Facades\Route;
use Versions\VersionsController;

Route::get('/', [VersionsController::class, 'page']);
Route::get('/now', [VersionsController::class, 'now']);
Route::get('/software/{software}', [VersionsController::class, 'versions'])->where('software', '[a-z]{2,20}');
Route::get('/software/{software}/{version}', [VersionsController::class, 'builds'])->where(['software' => '[a-z]{2,20}', 'version' => '[\w.+-]{1,60}']);
Route::get('/software/{software}/{version}/{build}', [VersionsController::class, 'build'])->where(['software' => '[a-z]{2,20}', 'version' => '[\w.+-]{1,60}', 'build' => '[\w.+-]{1,60}']);
Route::post('/plan', [VersionsController::class, 'plan']);
Route::post('/changes', [VersionsController::class, 'start']);
Route::get('/back', [VersionsController::class, 'planBack']);
Route::post('/back', [VersionsController::class, 'back']);
Route::get('/kept', [VersionsController::class, 'kept']);
Route::delete('/kept', [VersionsController::class, 'deleteKept']);
Route::post('/cancel', [VersionsController::class, 'cancel']);
