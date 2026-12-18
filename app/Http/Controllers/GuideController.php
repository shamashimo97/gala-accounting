<?php

namespace App\Http\Controllers;

use App\Support\Guide;
use Illuminate\View\View;

/** The built-in guide: every main page explained, the month end in order, and the words the app uses. */
class GuideController extends Controller
{
    public function __invoke(): View
    {
        return view('guide.index', ['topics' => Guide::topics(), 'glossary' => Guide::glossary(), 'monthEnd' => Guide::monthEnd()]);
    }
}
