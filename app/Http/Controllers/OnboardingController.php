<?php

namespace App\Http\Controllers;

use DB;
use Illuminate\Http\Request;

/**
 * Страница «Помощь»: какие пошаговые инструкции (подсказки с подсветкой)
 * пользователь уже прошёл. Хранится в user_onboarding (ключ tour:<имя>)
 */
class OnboardingController extends Controller
{
    /** Известные инструкции — чужие ключи не сохраняем */
    const TOURS = ['create_course', 'invite_user', 'create_group', 'conference'];

    public function get()
    {
        $doneTours = DB::table('user_onboarding')
            ->where('user_id', auth()->user()->user_id)
            ->where('key', 'like', 'tour:%')
            ->pluck('key')
            ->map(fn ($k) => substr($k, 5))
            ->values();

        return response()->json(['done_tours' => $doneTours], 200);
    }

    /** Отметить инструкцию пройденной */
    public function mark(Request $request)
    {
        $tour = (string) $request->input('tour');
        if (!in_array($tour, self::TOURS, true)) {
            return response()->json(['message' => 'Unknown tour'], 422);
        }

        DB::table('user_onboarding')->insertOrIgnore([
            'user_id' => auth()->user()->user_id,
            'key' => 'tour:' . $tour,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $this->get();
    }
}
