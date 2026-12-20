<?php

namespace App\Http\Controllers;

use App\Services\Html\PolicyPage;
use Illuminate\View\View;

class PolicyController extends Controller
{
    public function __invoke(string $policy): View
    {
        $page = PolicyPage::find($policy);

        return view('store.policy', [
            'policy' => $page,
            ...$page->render(),
        ]);
    }
}
