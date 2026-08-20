<?php

namespace App\Http\Controllers;

use Inertia\Inertia;
use Inertia\Response;

class PageController extends Controller
{
    public function about(): Response
    {
        return Inertia::render('About');
    }

    public function privacy(): Response
    {
        return Inertia::render('Legal/Privacy');
    }

    public function refunds(): Response
    {
        return Inertia::render('Legal/Refunds');
    }

    public function shipping(): Response
    {
        return Inertia::render('Legal/Shipping');
    }

    public function terms(): Response
    {
        return Inertia::render('Legal/Terms');
    }
}
