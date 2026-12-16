<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\View\View;

class ForgotPasswordLinkController extends Controller
{
    public function create(): View
    {
        return view('auth.forgot-password');
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:254'],
        ]);

        if (! (app()->isProduction() && config('mail.default') === 'log')) {
            Password::sendResetLink([
                'email' => Str::lower(trim($validated['email'])),
            ]);
        }

        return back()->with('status', 'If an account exists for that email, a password reset link will be sent.');
    }
}
