<?php

namespace App\Services;

use App\Enums\UserRole;
use Illuminate\Http\Request;

final class LoginSessionService
{
    public function __construct(
        private ServiceDeficiencyMemoService $memos,
        private FeedbackService $feedback,
    ) {}

    public function initialize(Request $request, ?int $stationId): string
    {
        $request->session()->regenerate();
        $request->session()->put(UserSessionService::LAST_ACTIVITY_KEY, now()->getTimestamp());

        if ($stationId !== null) {
            $request->session()->put('auth.station_id', $stationId);
        } else {
            $request->session()->forget('auth.station_id');
        }

        $user = $request->user();
        logger()->info('SSO SESSION DIAGNOSTIC', [
            'user_id' => $user ? $user->id : null,
            'auth_check' => auth('web')->check(),
            'session_id' => $request->session()->getId(),
            'station_id' => $request->session()->get('auth.station_id'),
        ]);
                if ($user->hasAnyRole([UserRole::Administrator->value, UserRole::Station->value, 'station_controller', UserRole::Aft->value, UserRole::DgmAft->value])) {
            $request->session()->forget('pending_sdm_summary');
        } else {
            $request->session()->flash('pending_sdm_summary', $this->memos->pendingActionSummary($user));
        }

        $request->session()->forget('new_feedback_count');
        $newFeedbackCount = $this->feedback->newCount($user);
        if ($newFeedbackCount > 0) {
            $request->session()->flash('new_feedback_count', $newFeedbackCount);
        }

        $request->session()->forget(['url.intended', 'sso.return_to', 'sso.pending_return_to']);

        return $user->isStationController()
            ? route('sdm-memos.create', absolute: false)
            : route('dashboard', absolute: false);
    }
}
