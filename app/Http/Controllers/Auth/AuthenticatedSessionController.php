<?php

namespace App\Http\Controllers\Auth;

use App\Contracts\Repositories\StationRepositoryInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Services\AuthenticationService;
use App\Services\LoginSessionService;
use App\Services\SsoReturnUrlService;
use App\Services\UserSessionService;
use App\Support\StationOptions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class AuthenticatedSessionController extends Controller
{
    public function __construct(
        private StationRepositoryInterface $stations,
        private LoginSessionService $loginSessions,
        private SsoReturnUrlService $returnUrls,
        private UserSessionService $sessions,
    ) {}

    /**
     * Display the login view.
     */
    public function create(): View
    {
        return view('auth.login', ['stationOptions' => StationOptions::from($this->stations->active())]);
    }

    /**
     * Handle an incoming authentication request.
     */
    public function store(LoginRequest $request, AuthenticationService $authentication): RedirectResponse
    {
        $request->authenticate($authentication);

        $destination = $this->loginSessions->initialize(
            $request,
            $request->filled('station_id') ? $request->integer('station_id') : null,
        );

        return redirect($destination);
    }

    /**
     * Destroy an authenticated session.
     */
    public function destroy(Request $request): RedirectResponse
    {
        $returnTo = $this->returnUrls->validated($request->session()->get('sso.return_to'));
        $this->sessions->end($request->user());
        Auth::guard('web')->logoutCurrentDevice();

        $request->session()->invalidate();

        $request->session()->regenerateToken();

        return redirect($returnTo ?? '/');
    }
}
