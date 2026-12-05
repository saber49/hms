<?php

use App\Http\Controllers\WebOidcController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "web" middleware group. Make something great!
|
*/

Route::get('/', function () {
    return view('welcome');
});

// Public PDF share view (no auth). Token in URL is the secret.
Route::get('/share/{slug}/{token}', [\App\Http\Controllers\Api\PdfController::class, 'publicShareView'])
    ->where('token', '[a-f0-9]{64}')
    ->name('pdf.public-share');

// The edge already forwards /api/*; these routes deliberately use web sessions and CSRF.
Route::prefix('api/sso')->middleware('throttle:20,1,sso')->group(function () {
    Route::get('/start', [WebOidcController::class, 'start'])->block(30, 10);
    Route::get('/callback', [WebOidcController::class, 'callback'])->block(30, 10);
    Route::get('/continue', [WebOidcController::class, 'resume'])->block(30, 10);
    Route::post('/session', [WebOidcController::class, 'finish'])->block(30, 10);
});
