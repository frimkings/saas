<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\PasswordResetRequest;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;

class OfflinePasswordResetController extends Controller
{
    public function showRequestForm()
    {
        return view('auth.forgot-password');
    }

    public function findAccount(Request $request)
    {
        $request->validate(['email' => 'required|email']);

        $email = $request->email;

        // Fix H3: always perform the same work and return the same status
        // regardless of whether the email exists, to prevent user enumeration.
        $user = User::where('email', $email)->first();

        // Online: a one-time link straight to the account's inbox, no approval. "Ask my manager"
        // (for someone who can't get into their email) keeps the approval and code below.
        if (\App\Services\PasswordResetLinks::selfService() && ! $request->boolean('via_manager')) {
            $existing = $user ? PasswordResetRequest::latestFor($email) : null;
            // A manager already approved and gave a code: carry on with that.
            if ($existing && $existing->isApproved() && $existing->code_hash) {
                session(['offline_reset_email' => $email]);
                return redirect()->route('password.offline.form');
            }
            if ($user) {
                app(\App\Services\PasswordResetLinks::class)->forgot($user);
            }

            // The same answer whether or not the address has an account.
            return back()->with('request_status', 'emailed')->withInput();
        }

        if ($user) {
            $existing = PasswordResetRequest::latestFor($email);

            if ($existing && $existing->isApproved()) {
                session(['offline_reset_email' => $email]);
                return redirect()->route('password.offline.form');
            }

            if (!$existing || !$existing->isPending()) {
                PasswordResetRequest::where('email', $email)
                    ->whereIn('status', ['rejected', 'completed'])
                    ->update(['status' => 'completed']);
                $resetRequest = PasswordResetRequest::create(['email' => $email, 'status' => 'pending']);
                app(\App\Services\OwnerAlerts::class)->passwordResetRequested($resetRequest);
            }
        }

        // Always show 'submitted' — attacker learns nothing about email existence
        return back()
            ->with('request_status', 'submitted')
            ->withInput();
    }

    /** The one-time link emailed on approval: opens the new-password form without the manager's code. */
    public function openLink(string $token)
    {
        $req = PasswordResetRequest::forLink($token);
        if (! $req) {
            // Shown here, not flashed through a redirect: opened from a mail app, the SameSite=Strict
            // cookie is dropped on the redirect, the message is lost and the page looks like nothing happened.
            $errors = (new \Illuminate\Support\ViewErrorBag)->put('default', new \Illuminate\Support\MessageBag([
                'email' => 'This reset link no longer works: it was already used, is over 60 minutes old, or a newer link was sent after it. Only the newest email works. Ask for a new link below.',
            ]));

            return response()->view('auth.forgot-password', ['errors' => $errors])
                ->header('Cache-Control', 'no-store')
                ->header('Referrer-Policy', 'no-referrer');
        }

        session()->regenerate();
        session(['offline_reset_email' => $req->email, 'offline_reset_link' => $req->id]);

        // Show the form here, not via a redirect: the session cookie is SameSite=Strict, so on a
        // redirect chain that started in the mail app the browser drops it and the visitor is bounced
        // back to "Forgot password". The form's own POST is same-site, so the cookie goes with it.
        return response()->view('auth.offline-reset-password', ['email' => $req->email, 'viaLink' => $this->viaLink($req)])
            ->header('Cache-Control', 'no-store')
            ->header('Referrer-Policy', 'no-referrer');
    }

    /** Did this visitor arrive through the request's emailed link, and does it still work? */
    private function viaLink(PasswordResetRequest $req): bool
    {
        return (int) session('offline_reset_link') === (int) $req->id && $req->linkWorks();
    }

    public function showResetForm()
    {
        $email = session('offline_reset_email');

        if (!$email) {
            return redirect()->route('password.request')
                ->withErrors(['email' => 'Please enter your email address first.']);
        }

        // Re-verify approval is still valid before showing the form
        $req = PasswordResetRequest::latestFor($email);
        if (!$req || !$req->isApproved()) {
            session()->forget('offline_reset_email');
            return redirect()->route('password.request')
                ->withErrors(['email' => 'Your reset request is no longer approved. Please submit a new request.']);
        }

        return view('auth.offline-reset-password', ['email' => $email, 'viaLink' => $this->viaLink($req)]);
    }

    public function reset(Request $request)
    {
        $email = session('offline_reset_email');

        if (!$email) {
            return redirect()->route('password.request')
                ->withErrors(['email' => 'Session expired. Please start over.']);
        }

        $req = PasswordResetRequest::latestFor($email);
        if (!$req || !$req->isApproved()) {
            session()->forget('offline_reset_email');
            return redirect()->route('password.request')
                ->withErrors(['email' => 'Your reset approval has been revoked. Contact the administrator.']);
        }

        $viaLink = $this->viaLink($req);
        $request->validate([
            'code'                  => [$viaLink ? 'nullable' : 'required', 'string', 'max:12'],
            'password'              => ['required', 'confirmed', Password::defaults()],
            'password_confirmation' => 'required',
        ]);

        // The approval alone isn't enough: only the person the manager gave the code to can finish.
        // Or the emailed link proved they own the inbox.
        $problem = $viaLink ? null : $req->codeProblem();
        if (! $viaLink && ($problem !== null || !$req->acceptsCode((string) $request->code))) {
            $closed = $req->fresh()->isRejected();
            if ($closed) session()->forget('offline_reset_email');
            $message = match (true) {
                $closed => 'Too many wrong codes. This request is closed; ask for a new reset.',
                $problem === 'none' => 'Ask your manager for your reset code: they get it under Approvals → Password resets.',
                $problem === 'expired' => 'That code has expired. Ask your manager for a new one.',
                default => 'That code is not right. Check it with your manager.',
            };
            return $closed
                ? redirect()->route('password.request')->withErrors(['email' => $message])
                : back()->withErrors(['code' => $message]);
        }

        // They chose this password themselves: no change screen at the next sign-in.
        User::where('email', $email)->firstOrFail()->forceFill([
            'password' => Hash::make($request->password),
            'must_change_password' => false,
            'last_password_changed_at' => now(),
        ])->save();

        // Mark request completed so it can't be reused
        $req->update(['status' => 'completed', 'actioned_at' => now(), 'code_hash' => null, 'link_hash' => null]);
        session()->forget(['offline_reset_email', 'offline_reset_link']);

        return redirect()->route('login')
            ->with('status', 'Password reset successfully. You may now log in.');
    }
}
