<?php

namespace App\Http\Controllers;

use App\Exceptions\SsoAuthenticationException;
use App\Http\Requests\SsoLoginRequest;
use App\Services\SsoService;
use Closure;
use Symfony\Component\HttpFoundation\Response;

class SsoController extends Controller
{
    public function __construct(private SsoService $sso) {}

    public function start(): Response
    {
        return $this->respond(fn (): string => $this->sso->start());
    }

    public function login(SsoLoginRequest $request): Response
    {
        return $this->respond(fn (): string => $this->sso->login($request->validated('token')));
    }

    private function respond(Closure $destination): Response
    {
        try {
            return redirect()->to($destination());
        } catch (SsoAuthenticationException $exception) {
            if ($exception->reason === 'user_unavailable') {
                return response()->view('errors.sso-unauthorized', [], $exception->status);
            }

            return response($exception->status === 503 ? 'SSO sign-in is unavailable.' : 'SSO authentication failed.', $exception->status);
        }
    }
}
