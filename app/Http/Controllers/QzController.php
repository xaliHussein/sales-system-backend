<?php

namespace App\Http\Controllers;

use App\Services\QzSigningService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class QzController extends Controller
{
    public function certificate(QzSigningService $qz): Response
    {
        return response($qz->certificate(), 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function sign(Request $request, QzSigningService $qz): Response
    {
        $payload = (string) $request->query('request', $request->input('request', ''));
        if ($payload === '') {
            return response('missing request', 400, [
                'Content-Type' => 'text/plain; charset=UTF-8',
            ]);
        }

        return response($qz->sign($payload), 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }
}
