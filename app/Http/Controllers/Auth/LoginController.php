<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Foundation\Auth\AuthenticatesUsers;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use App\AreaDistributor;
use App\Support\OfflineLoginGrant;

class LoginController extends Controller
{
    use AuthenticatesUsers;

    protected $redirectTo = '/home';

    public function __construct()
    {
        $this->middleware('guest')->except('logout');
    }

    // public function login(Request $request)
    // {
    //     $this->validateLogin($request);

    //     if ($this->attemptLogin($request)) {
    //         $user = Auth::user();

    //         if (strtolower($user->role) !== 'admin') {
    //             Auth::logout();

    //             throw ValidationException::withMessages([
    //                 $this->username() => ['The provided credentials are incorrect.'],
    //             ]);
    //         }

    //         return $this->sendLoginResponse($request);
    //     }

    //     return $this->sendFailedLoginResponse($request);
    // }

    public function login(Request $request)
    {
        $request->validate([
            'email' => 'required',
            'password' => 'required',
        ]);

        if (!Auth::attempt($request->only('email', 'password'))) {
            return $this->errorResponse($request, 'Invalid credentials.');
        }

        $user = Auth::user();

        if ($this->isUserInactive($user)) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return $this->errorResponse($request, 'Your account is inactive. Contact your administrator.', 403, [
                'code' => 'account_inactive',
                'user_id' => $user->id,
                'offline_login' => null,
                'csrf_token' => csrf_token(),
            ]);
        }

        // role check
        if (!$this->validateSelectedRole($request, $user)) {
            Auth::logout();
            return $this->errorResponse($request, 'Invalid role selected.');
        }

        $request->session()->regenerate();

        return $this->successResponse($request, $user);
    }

    protected function validateSelectedRole($request, $user)
    {
        $selectedRole = $this->normalizeRole($request->selected_role);
        $userRole = $this->normalizeRole($user->role);

        if (!$selectedRole) {
            return true;
        }

        // Mega Dealers use the Dealer sign-in option and dealer workspace,
        // while their stored role remains mega_dealer for pricing and access.
        if ($selectedRole === 'dealer' && $userRole === 'megadealer') {
            return true;
        }

        return $selectedRole === $userRole;
    }

    protected function normalizeRole($role)
    {
        return strtolower(preg_replace('/[\s_-]+/', '', trim((string) $role)));
    }

    protected function isUserInactive($user)
    {
        if ($user->isInactive()) {
            return true;
        }

        if ($this->normalizeRole($user->role) === 'areadistributor') {
            $ad = AreaDistributor::where('user_id', $user->id)->first();

            return !$ad || $ad->deleted_at || strtolower(trim((string) $ad->status)) === 'inactive';
        }

        return false;
    }

    protected function sendFailedLoginResponse(Request $request)
    {
        throw ValidationException::withMessages([
            $this->username() => ['The provided credentials are incorrect.'],
        ]);
    }

    protected function successResponse(Request $request, $user)
    {
        $redirect = $this->redirectByRole($user);

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'redirect' => $redirect,
                'offline_login' => OfflineLoginGrant::forUser($user),
                // This is intentionally limited to non-sensitive data. The
                // browser uses it only to identify a previously authenticated
                // user while the offline pages are open.
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $user->role,
                ],
            ]);
        }

        return redirect($redirect);
    }

    protected function errorResponse(Request $request, $message, $status = 422, array $details = [])
    {
        if ($request->expectsJson()) {
            return response()->json(array_merge([
                'success' => false,
                'message' => $message
            ], $details), $status);
        }

        $response = back()->withErrors(['email' => $message]);
        if (($details['code'] ?? null) === 'account_inactive') {
            $response->with('inactive_user_id', $details['user_id']);
        }

        return $response;
    }

    protected function redirectByRole($user)
    {
        switch (strtolower($user->role)) {
            case 'admin':
                return '/';
            case 'area distributor':
                return '/ad-dashboard';
            default:
                return '/dashboard';
        }
    }
}
