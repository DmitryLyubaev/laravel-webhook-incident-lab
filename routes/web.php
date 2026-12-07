<?php

use App\Http\Controllers\IncidentController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/incidents/ORD-DEMO-1001');
Route::get('/incidents/{orderId}', [IncidentController::class, 'show'])->name('incidents.show');
Route::post('/incidents/{orderId}/replay', [IncidentController::class, 'replay'])->name('incidents.replay');
