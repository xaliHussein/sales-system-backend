<?php

use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return redirect('/ui-sales-system/');
});

Route::get('/ui-sales-system', function () {
    return response()->file(public_path('ui-sales-system/index.html'));
});

Route::get('/ui-sales-system/{any}', function () {
    return response()->file(public_path('ui-sales-system/index.html'));
})->where('any', '.*');

Route::fallback(function () {
    $path = request()->path();
    if (str_starts_with($path, 'api/') || $path === 'api') {
        abort(404);
    }

    return response()->file(public_path('ui-sales-system/index.html'));
});
