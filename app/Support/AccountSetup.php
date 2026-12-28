<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;

final class AccountSetup
{
    public static function send(User $user, string $purpose = 'password reset'): void
    {
        $token = Password::broker()->createToken($user);
        Mail::raw(
            "Gumbox {$purpose} token: {$token}\n\nUse this token with POST /api/v1/auth/password/reset and your email address. It expires in 60 minutes. If you did not request this, ignore this message.",
            fn ($message) => $message->to($user->email)->subject('Gumbox account access')
        );
    }
}
