<?php

namespace App\Http\Controllers;

use App\Services\AccountantQuestions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AccountantQuestionController extends Controller
{
    public function index(AccountantQuestions $questions): View
    {
        return view('accountant-questions.index', ['questions' => $questions->all()]);
    }

    public function answer(Request $request, string $key, AccountantQuestions $questions): RedirectResponse
    {
        $data = $request->validate([
            'answer' => ['required', 'string', 'max:60'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        $questions->answer($key, $data['answer'], $data['note'] ?? null, $request->user());

        return redirect()->route('accountant-questions.index')->with('status', 'Answer saved and applied. Bookings waiting on it move on at the next pro forma and conversion run.');
    }
}
