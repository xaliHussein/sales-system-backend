<?php

use Illuminate\Support\Facades\Route;

it('answers a guest with 401 on every protected route, whatever he accepts', function (string $accept) {
    // مسارا get_users و add_users محميّان بوسيط Admin غير معرّف في المشروع، فلا يعملان لأحد.
    $routes = collect(Route::getRoutes())->filter(fn ($route) => str_starts_with($route->uri(), 'api/')
        && in_array('auth:api', $route->gatherMiddleware(), true)
        && ! in_array('Admin', $route->gatherMiddleware(), true));

    expect($routes->count())->toBeGreaterThan(25);

    foreach ($routes as $route) {
        $method = $route->methods()[0];
        $this->call($method, '/'.$route->uri(), server: ['HTTP_ACCEPT' => $accept])->assertStatus(401);
    }
})->with(['application/json', 'text/html', '*/*']);
