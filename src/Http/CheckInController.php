<?php

declare(strict_types=1);

namespace Digitalku\Modules\Attendance\Http;

use Digitalku\Modules\Attendance\Attendance;
use Digitalku\Modules\Attendance\CheckInException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/** Participant side: code form, QR link, check-in (rate limited by the route). */
class CheckInController extends Controller
{
    public function __construct(private readonly Attendance $attendance) {}

    public function index(Request $request): View
    {
        return view('attendance::admin.checkin', [
            'code' => (string) old('code', ''),
            'label' => null,
            'needsLocation' => (bool) $request->session()->get('dk-attendance.needs_location', false),
            'result' => $request->session()->get('dk-attendance.result'),
        ]);
    }

    /** From the QR: show which session the code opens, one tap to check in. */
    public function show(string $code): View
    {
        $code = Attendance::normalize($code);
        $label = null;
        $needsLocation = false;
        $error = null;
        try {
            $session = $this->attendance->match($code);
            $label = $this->attendance->source($session)?->label($session->subject_id);
            $needsLocation = $session->requiresLocation();
        } catch (CheckInException $e) {
            $error = $e->getMessage();
        }

        return view('attendance::admin.checkin', [
            'code' => $code, 'label' => $label, 'needsLocation' => $needsLocation, 'result' => null, 'qrError' => $error,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:20'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
        ], attributes: ['code' => __('attendance::attendance.code')]);

        $user = $request->user();
        abort_if($user === null, 403);

        try {
            $result = $this->attendance->checkIn(
                $user,
                (string) $data['code'],
                isset($data['latitude']) ? (float) $data['latitude'] : null,
                isset($data['longitude']) ? (float) $data['longitude'] : null,
                $request->ip(),
                $request->userAgent(),
            );
        } catch (CheckInException $e) {
            return redirect()->route('dk.attendance.admin.index')
                ->withInput($request->only('code'))
                ->withErrors(['code' => $e->getMessage()])
                ->with('dk-attendance.reason', $e->reason)
                ->with('dk-attendance.needs_location', in_array($e->reason, ['location_required', 'outside'], true));
        }

        return redirect()->route('dk.attendance.admin.index')->with('dk-attendance.result', [
            'label' => $result->label,
            'already' => $result->already,
            'at' => $result->checkin->checked_in_at->toIso8601String(),
        ]);
    }
}
