<?php

namespace App\Http\Controllers;

use App\Services\PosStateService;
use App\Traits\SendResponse;
use Illuminate\Http\Request;

class PosStateController extends Controller
{
    use SendResponse;

    public function show(PosStateService $state)
    {
        return $this->send_response(200, 'تم احضار إعدادات الجهاز', [], $state->get());
    }

    public function save(Request $request, PosStateService $state)
    {
        return $this->send_response(200, 'تم حفظ إعدادات الجهاز', [], $state->save($request->all()));
    }
}
