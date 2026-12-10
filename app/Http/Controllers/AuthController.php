<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Validator;
use Str;
use Illuminate\Support\Facades\Auth;
use Laravel\Socialite\Facades\Socialite;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;

use App\Models\User;
use App\Models\UserRole;
use App\Models\Language;
use App\Models\School;
use App\Models\Course;
use App\Models\SiteConfiguration;
use App\Models\TelegramToken;

use Mail;
use App\Mail\PasswordRecoveryMail;

use App\Services\GreenApiService;


class AuthController extends Controller
{
    protected $greenApiService;

    public function __construct(Request $request, GreenApiService $greenApiService)
    {
        //app()->setLocale($request->header('Accept-Language'));
        $this->greenApiService = $greenApiService;
    }

    public function register(Request $request)
    {
        $rules = [
            [
                'school_name' => 'required|string|between:2,100',
                'full_school_name' => 'required|string|between:2,100',
                'bin' => 'required|string|size:12',
                'school_email' => 'required|string|email|max:100',
                'location_id' => 'required|numeric',
                'street' => 'required|string|between:2,100',
                'house' => 'required|string|between:2,10',
                'school_domain' => 'required|string|between:2,20|regex:/^[a-z][a-z0-9]*$/|unique:schools|not_in:' . implode(',', \App\Services\SchoolDomain::RESERVED),
                'lang' => 'required'
            ],
            [
                'first_name' => 'required|string|between:2,100',
                'last_name' => 'required|string|between:2,100',
                'email' => 'required|string|email|max:100',
                'phone' => 'required|regex:/^((?!_).)*$/s',
                'password' => 'required|string|min:8',
                'password_confirmation' => 'required_with:password|same:password|min:8',
                'lang' => 'required'
            ]   
        ];


        // Репетитор регистрируется в один шаг: город и свои данные.
        // Школа — в два: данные школы, затем данные владельца
        $isTutor = $request->first_registration == 'true' && $request->account_type === 'tutor';

        if ($isTutor) {
            $stepRules = array_merge($rules[1], ['location_id' => 'required|numeric']);
        } else {
            $stepRules = $rules[$request->first_registration == 'true' ? $request->step - 1 : 1] ?? $rules[1];
        }

        $validator = Validator::make($request->all(), $stepRules);

        app()->setLocale(\App\Http\Middleware\SetLocale::normalize($request->lang ?: $request->header('Accept-Language')));

        $language = $this->language($request->lang);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        if(!$isTutor && $request->first_registration == 'true' && $request->step == 1){
            return response()->json([
                'step' => 1
            ], 200);
        }

        if ($isTutor) {
            // Название — имя репетитора; домен создаётся сам; БИН и адрес не нужны
            $tutorName = e(trim($request->first_name) . ' ' . trim($request->last_name));
            $school = new School();
            $school->school_domain = \App\Services\SchoolDomain::forTutor($request->first_name, $request->last_name);
            $school->school_name = $tutorName;
            $school->full_school_name = $tutorName;
            $school->email = e($request->email);
            $school->phone = e($request->phone);
            $school->location_id = e($request->location_id);
            $school->school_type_id = 1;
            $school->is_tutor = 1;
            // Начальный тариф — первый из тарифов репетитора
            $tutorPlan = \App\Models\SubscriptionPlanType::where('for_tutor', 1)->orderBy('subscription_plan_id')->value('subscription_plan_id');
            if ($tutorPlan) {
                $school->subscription_plan_id = $tutorPlan;
            }
            $school->subscription_expiration_at = date('Y-m-d H:i:s', strtotime('+14 days'));
            $school->save();
        } elseif ($request->first_registration == 'true') {
            $school = new School();
            $school->school_domain = str_replace(' ', '', e($request->school_domain));
            $school->school_name = e($request->school_name);
            $school->full_school_name = e($request->full_school_name);
            $school->bin = e($request->bin);
            $school->email = e($request->school_email);
            $school->location_id = e($request->location_id);
            $school->street = e($request->street);
            $school->house = e($request->house);
            $school->school_type_id = 1;
            $school->subscription_expiration_at = date('Y-m-d H:i:s', strtotime('+14 days'));
            $school->save();
        } elseif ($request->first_registration == 'false') {
            $school = School::where('school_domain', e($request->school_domain))->first();

            if (!isset($school)) {
                return response()->json(['registration_failed' => [trans('auth.school_not_found')]], 422);
            }

            $getSchoolUser = User::where('email', e($request->email))
                ->where('school_id', $school->school_id)
                ->first();

            if (isset($getSchoolUser)) {
                return response()->json(['email' => [trans('auth.user_already_exists')]], 422);
            }

            // Регистрация по ссылке-приглашению: после регистрации — сразу в группу
            if ($request->filled('invite_token')) {
                $inviteGroup = app(\App\Services\GroupInvite::class)->findByToken($request->invite_token, $school->school_id);

                if (!$inviteGroup) {
                    return response()->json(['invite' => [trans('auth.invite_invalid')], 'message' => trans('auth.invite_invalid')], 422);
                }
            }
        } else {
            return response()->json(['registration_failed' => 'First registration: true or false'], 422);
        }

        //$this->greenApiService->sendMessage($request->phone, 'Здравствуйте '.$request->first_name.'! Рады привествовать вас на сайте https://easyspeak.kz');

        $site_configuration = SiteConfiguration::find(1);

        $new_user = new User();
        $new_user->first_name = e($request->first_name);
        $new_user->last_name = e($request->last_name);
        $new_user->email = e($request->email);
        $new_user->phone = e($request->phone);
        $new_user->school_id = $school->school_id;
        $new_user->lang_id = $language->lang_id;
        $new_user->free_club_lessons_count = isset($site_configuration) ? $site_configuration->free_club_lessons_count : 3;
        $new_user->password = bcrypt($request->password);
        $new_user->status_type_id = 1;

        if ($request->first_registration == 'true') {
            $new_user->current_role_id = 2;
        } elseif ($request->first_registration == 'false') {
            $new_user->current_role_id = 5;
        }

        $new_user->save();

        if ($request->first_registration == 'true') {
            $new_user_role = new UserRole();
            $new_user_role->user_id = $new_user->user_id;
            $new_user_role->role_type_id = 2;
            $new_user_role->save();

            // Администратор — только у школы: репетитор работает один
            if (!$isTutor) {
                $new_user_role = new UserRole();
                $new_user_role->user_id = $new_user->user_id;
                $new_user_role->role_type_id = 3;
                $new_user_role->save();
            }

            $new_user_role = new UserRole();
            $new_user_role->user_id = $new_user->user_id;
            $new_user_role->role_type_id = 4;
            $new_user_role->save();

            $new_user_role = new UserRole();
            $new_user_role->user_id = $new_user->user_id;
            $new_user_role->role_type_id = 7;
            $new_user_role->save();
        }

        $new_user_role = new UserRole();
        $new_user_role->user_id = $new_user->user_id;
        $new_user_role->role_type_id = 5;
        $new_user_role->save();

        // Ученик по ссылке-приглашению — в группу. Группу перепроверяем под
        // блокировкой: её могли за это время отправить в архив или выключить ссылку
        if (isset($inviteGroup)) {
            $joined = \DB::transaction(function () use ($inviteGroup, $new_user, $school, $request) {
                \DB::table('groups')->where('group_id', $inviteGroup->group_id)->lockForUpdate()->first();

                $invites = app(\App\Services\GroupInvite::class);
                $group = $invites->findByToken($request->invite_token, $school->school_id);
                if (!$group) {
                    return null;
                }

                $invites->join($group, $new_user);
                return $group->group_name;
            });

            $school->invite_group = $joined;
        }

        return response()->json($school, 200);
    }

    public function login(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email',
            'password' => 'required',
            'school_domain' => 'nullable|string',
            'lang' => 'required',
        ]);

        app()->setLocale(\App\Http\Middleware\SetLocale::normalize($request->lang ?: $request->header('Accept-Language')));

        $language = $this->language($request->lang);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        // Без домена (вход с главной страницы): ищем аккаунты с этим email во всех
        // школах и оставляем те, к которым подходит пароль. Несколько — выбор школы.
        if (!$request->filled('school_domain')) {
            $matched = User::where('email', $request->email)
                ->whereNotNull('password')
                ->get()
                ->filter(fn ($user) => Hash::check($request->password, $user->password));

            if ($matched->isEmpty()) {
                return response()->json(['auth_failed' => [trans('auth.failed')]], 401);
            }

            $active = $matched->where('status_type_id', '!=', 2);

            if ($active->isEmpty()) {
                return response()->json(['auth_failed' => [trans('auth.banned')]], 401);
            }

            if ($active->count() > 1) {
                return response()->json($this->schoolChoice($active->pluck('user_id')->all()), 200);
            }

            return response()->json($this->issueLogin($active->first(), $language), 200);
        }

        $getSchool = School::where('school_domain', $request->school_domain)->first();

        if (!isset($getSchool)) {
            return response()->json(['school_domain' => [trans('auth.school_not_found')]], 422);
        }

        $getSchoolUser = User::where('email', $request->email)
            ->where('school_id', $getSchool->school_id)
            ->first();

        // Тот же ответ, что и на неверный пароль: иначе по ответу можно
        // проверить, есть ли в школе аккаунт с чужим email
        if (!isset($getSchoolUser)) {
            return response()->json(['auth_failed' => [trans('auth.failed')]], 401);
        }

        $userdata = array(
            'school_id' => $getSchoolUser->school_id,
            'email' => $request->email,
            'password' => $request->password,
        );

        if (!Auth::attempt($userdata)) {
            return response()->json(['auth_failed' => [trans('auth.failed')]], 401);
        }

        if (auth()->user()->status_type_id == 2) {
            return response()->json(['auth_failed' => [trans('auth.banned')]], 401);
        }

        return response()->json($this->issueLogin($getSchoolUser, $language), 200);
    }

    // Способы входа. Записываются в название токена: переход в другую школу
    // без пароля разрешён, только если ЭТОТ вход был через тот же Google/Telegram
    const VIA_PASSWORD = 'password';
    const VIA_GOOGLE = 'google';
    const VIA_TELEGRAM = 'telegram';

    private function issueToken(User $user, string $via): string
    {
        return $user->createToken('auth:' . $via)->plainTextToken;
    }

    // Как выполнен текущий вход. Старые токены (до этой правки) — как по паролю
    private function loginVia(Request $request): string
    {
        $token = $request->user() ? $request->user()->currentAccessToken() : null;
        $name = $token instanceof \Laravel\Sanctum\PersonalAccessToken ? (string) $token->name : '';
        $via = Str::startsWith($name, 'auth:') ? substr($name, 5) : '';

        return in_array($via, [self::VIA_GOOGLE, self::VIA_TELEGRAM], true) ? $via : self::VIA_PASSWORD;
    }

    // Одноразовый код входа (60 секунд) — после Google/Telegram и смены школы
    private function putLoginCode(int $userId, string $via): string
    {
        $code = Str::random(40);
        Cache::put('auth_code_' . $code, ['user_id' => $userId, 'via' => $via], now()->addSeconds(60));

        return $code;
    }

    // Язык из запроса; неизвестный код — русский, а не ошибка 500
    private function language($tag)
    {
        return Language::forLocale($tag);
    }

    // Токен и домен школы для входа. Домен нужен фронту, чтобы запомнить школу
    private function issueLogin(User $user, $language = null, string $via = self::VIA_PASSWORD): array
    {
        if ($language) {
            $user->lang_id = $language->lang_id;
        }
        $user->status_type_id = 1;
        $user->save();

        return [
            'token' => $this->issueToken($user, $via),
            'school_domain' => School::where('school_id', $user->school_id)->value('school_domain'),
        ];
    }

    // Список школ на выбор и одноразовый билет (10 минут) на вход в одну из них
    private function schoolChoice(array $userIds, string $via = self::VIA_PASSWORD): array
    {
        $schools = $this->accountSchools($userIds);
        $ticket = Str::random(40);
        Cache::put('auth_pick_' . $ticket, ['user_ids' => $schools->pluck('user_id')->all(), 'via' => $via], now()->addMinutes(10));

        return ['choose_school' => true, 'ticket' => $ticket, 'schools' => $schools->values()];
    }

    // Содержимое билета выбора школы: [ids, способ входа]
    private function pickTicket($ticket): array
    {
        $payload = Cache::get('auth_pick_' . $ticket);

        if (!is_array($payload) || !isset($payload['user_ids'])) {
            return [[], self::VIA_PASSWORD];
        }

        return [array_map('intval', $payload['user_ids']), $payload['via'] ?? self::VIA_PASSWORD];
    }

    private function accountSchools(array $userIds)
    {
        return User::whereIn('users.user_id', $userIds)
            ->join('schools', 'schools.school_id', '=', 'users.school_id')
            ->select('users.user_id', 'schools.school_id', 'schools.school_name', 'schools.school_domain', 'schools.is_tutor')
            ->orderBy('schools.school_name')
            ->get();
    }

    // Список школ по билету — для страницы входа после Google/Telegram
    public function pick_school_list(Request $request)
    {
        [$userIds] = $this->pickTicket($request->ticket);

        if (!$userIds) {
            return response()->json(['message' => trans('auth.pick_expired')], 401);
        }

        return response()->json(['schools' => $this->accountSchools($userIds)->values()], 200);
    }

    public function pick_school(Request $request)
    {
        $request->validate([
            'ticket' => 'required|string',
            'user_id' => 'required|integer',
            'lang' => 'required|string',
        ]);

        app()->setLocale(\App\Http\Middleware\SetLocale::normalize($request->lang ?: $request->header('Accept-Language')));

        [$userIds, $via] = $this->pickTicket($request->ticket);

        if (!$userIds || !in_array((int) $request->user_id, $userIds, true)) {
            return response()->json(['message' => trans('auth.pick_expired')], 401);
        }

        Cache::forget('auth_pick_' . $request->ticket);

        $user = User::findOrFail($request->user_id);

        if ($user->status_type_id == 2) {
            return response()->json(['message' => trans('auth.banned')], 401);
        }

        return response()->json($this->issueLogin($user, $this->language($request->lang), $via), 200);
    }

    // Аккаунты с тем же email в других школах — для пункта «Сменить школу».
    // linked: тот же Google или Telegram, переход без пароля
    public function my_schools(Request $request)
    {
        $me = $request->user();

        if (!$me->email) {
            return response()->json(['schools' => []], 200);
        }

        $others = User::where('email', $me->email)
            ->where('user_id', '!=', $me->user_id)
            ->where('status_type_id', '!=', 2)
            ->get();

        $via = $this->loginVia($request);

        $schools = $this->accountSchools($others->pluck('user_id')->all())
            ->map(function ($row) use ($others, $me, $via) {
                $row->linked = $this->sameIdentity($me, $others->firstWhere('user_id', $row->user_id), $via);
                return $row;
            });

        return response()->json(['schools' => $schools->values()], 200);
    }

    // Переход в другую школу. Email у нас не подтверждается: кто угодно может
    // зарегистрировать аккаунт на чужой email. Google при входе привязывается
    // ко всем аккаунтам с его email — в том числе к такому поддельному, пароль
    // от которого знает злоумышленник. Поэтому без пароля целевого аккаунта
    // пускаем, только если ТЕКУЩИЙ вход был через тот же Google или Telegram:
    // вошедший по паролю всегда вводит пароль целевой школы.
    // Возвращает одноразовый код: фронт откроет вход нужной школы с ?otc=
    public function switch_school(Request $request)
    {
        $me = $request->user();
        $via = $this->loginVia($request);

        $target = User::where('user_id', $request->user_id)
            ->where('user_id', '!=', $me->user_id)
            ->whereNotNull('email')
            ->where('email', $me->email)
            ->where('status_type_id', '!=', 2)
            ->first();

        if (!$target) {
            return response()->json(['message' => trans('auth.not_found')], 404);
        }

        $linked = $this->sameIdentity($me, $target, $via);

        if (!$linked) {
            if (!$target->password || !Hash::check((string) $request->password, $target->password)) {
                return response()->json(['password' => [trans('auth.wrong_password')]], 422);
            }
        }

        // Новый вход наследует способ: по паролю — как вход по паролю
        $code = $this->putLoginCode($target->user_id, $linked ? $via : self::VIA_PASSWORD);

        $token = $me->currentAccessToken();
        if ($token instanceof \Laravel\Sanctum\PersonalAccessToken) {
            $token->delete();
        }

        return response()->json([
            'code' => $code,
            'school_domain' => School::where('school_id', $target->school_id)->value('school_domain'),
        ], 200);
    }

    // Тот же Google / Telegram — и текущий вход выполнен именно через него
    private function sameIdentity(User $a, ?User $b, string $via): bool
    {
        if (!$b) {
            return false;
        }

        if ($via === self::VIA_GOOGLE) {
            return $a->google_id && (string) $a->google_id === (string) $b->google_id;
        }

        if ($via === self::VIA_TELEGRAM) {
            return $a->telegram_id && (string) $a->telegram_id === (string) $b->telegram_id;
        }

        return false;
    }

    // Код сброса пароля живёт час и только в кэше: раньше он хранился в
    // users.email_hash без срока, а запрос восстановления менял статус
    // пользователя (в том числе снимал блокировку после смены пароля)
    const PASSWORD_RESET_MINUTES = 60;

    private function passwordResetUser($hash): ?User
    {
        if (!is_string($hash) || !preg_match('/^[A-Za-z0-9]{32,64}$/', $hash)) {
            return null;
        }

        $userId = Cache::get('password_reset_' . $hash);
        $user = $userId ? User::find($userId) : null;

        // Заблокированному ссылка не помогает
        return $user && $user->status_type_id != 2 ? $user : null;
    }

    private function passwordResetUrl(Request $request, User $user): string
    {
        $hash = Str::random(48);
        Cache::put('password_reset_' . $hash, $user->user_id, now()->addMinutes(self::PASSWORD_RESET_MINUTES));

        // Адрес сайта — только наш (заголовок Origin присылает клиент: с чужим
        // Origin ссылка в настоящем письме вела бы на сайт злоумышленника)
        return \App\Services\ReturnUrl::safe($request->header('Origin')) . '/auth/change-password/' . $hash;
    }

    public function password_recovery(Request $request)
    {
        $rules = [
            'email' => 'required|email',
            'school_domain' => 'nullable|string',
            'lang' => 'required',
        ];

        $validator = Validator::make($request->all(), $rules);

        app()->setLocale(\App\Http\Middleware\SetLocale::normalize($request->lang ?: $request->header('Accept-Language')));

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        // Ответ всегда «письмо отправлено», есть такой аккаунт или нет: иначе по
        // ответу можно было бы проверить, зарегистрирован ли чужой email
        $sent = response()->json("success", 200);

        // Без домена: одно письмо, в нём своя ссылка для каждой школы с этим email.
        // Список школ показываем только в письме, а не на странице
        if (!$request->filled('school_domain')) {
            $users = User::where('email', $request->email)->where('status_type_id', '!=', 2)->get();

            if ($users->isEmpty()) {
                return $sent;
            }

            $accounts = [];
            foreach ($users as $user) {
                $accounts[] = (object) [
                    'school_name' => School::where('school_id', $user->school_id)->value('school_name'),
                    'recovery_url' => $this->passwordResetUrl($request, $user),
                ];
            }

            $mail_body = new \stdClass();
            $mail_body->subject = (count($accounts) === 1 ? $accounts[0]->school_name : 'EasySpeak') . ' | Восстановление пароля.';
            $mail_body->first_name = $users->first()->first_name;
            $mail_body->school_name = $accounts[0]->school_name;
            $mail_body->recovery_url = $accounts[0]->recovery_url;
            $mail_body->accounts = count($accounts) > 1 ? $accounts : null;

            Mail::to($request->email)->send(new PasswordRecoveryMail($mail_body));

            return $sent;
        }

        $getSchool = School::where('school_domain', $request->school_domain)->first();

        if (!isset($getSchool)) {
            return response()->json(['school_domain' => [trans('auth.school_not_found')]], 422);
        }

        $getSchoolUser = User::where('email', $request->email)
            ->where('school_id', $getSchool->school_id)
            ->where('status_type_id', '!=', 2)
            ->first();

        if (!isset($getSchoolUser)) {
            return $sent;
        }

        $mail_body = new \stdClass();
        $mail_body->subject = $getSchool->school_name.' | Восстановление пароля.';
        $mail_body->first_name = $getSchoolUser->first_name;
        $mail_body->recovery_url = $this->passwordResetUrl($request, $getSchoolUser);
        $mail_body->school_name = $getSchool->school_name;

        Mail::to($getSchoolUser->email)->send(new PasswordRecoveryMail($mail_body));

        return $sent;
    }

    public function check_email_hash(Request $request)
    {
        $user = $this->passwordResetUser($request->hash);

        if (!$user) {
            return response()->json(['invalid' => true], 422);
        }

        return response()->json(['first_name' => $user->first_name], 200);
    }

    public function new_password(Request $request){
        $validator = Validator::make($request->all(), [
            'password' => 'required|string|min:8',
            'password_confirmation' => 'required_with:password|same:password|min:8'
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $user = $this->passwordResetUser($request->hash);

        if (!$user) {
            return response()->json(['invalid' => true], 422);
        }

        Cache::forget('password_reset_' . $request->hash);

        $user->password = bcrypt($request->password);
        $user->save();

        // Пароль сбросили — все прежние сессии (в том числе чужие) закрываем
        $user->tokens()->delete();

        return response()->json("success", 200);
    }

    public function redirect_to_google(Request $request)
    {
        $request->validate([
            'return_url' => 'required|url',
            'school_id' => 'nullable',
            'lang_tag' => 'required|string'
        ]);

        // Упаковываем return_url и school_id в state
        $state_data = base64_encode(json_encode([
            'return_url' => \App\Services\ReturnUrl::safe($request->query('return_url')),
            'school_id' => $request->query('school_id'),
            'lang_tag' => $request->query('lang_tag')
        ]));

        return Socialite::driver('google')
            ->stateless()
            ->with(['state' => $state_data])
            ->redirect();
    }

    public function google_callback(Request $request)
    {
        $site_configuration = SiteConfiguration::find(1);

        $state_data = json_decode(base64_decode($request->state), true);
        
        // state приходит от браузера — адрес проверяем ещё раз
        $return_url = \App\Services\ReturnUrl::safe($state_data['return_url'] ?? null);
        $school_id = $state_data['school_id'] ?? null;
        $lang_tag = $state_data['lang_tag'] ?? 'ru';

        $language = $this->language($lang_tag);

        try {
            // Вход без передачи аргумента в user()
            $google_user = Socialite::driver('google')
            ->stateless()
            ->user();

            // Вход с главной страницы: только в существующие аккаунты, во всех школах
            if (!$school_id) {
                $users = User::where(function ($query) use ($google_user) {
                    $query->where('google_id', $google_user->getId())
                        ->orWhere('email', $google_user->getEmail());
                })->where('status_type_id', '!=', 2)->get();

                foreach ($users as $found) {
                    if (!$found->google_id) {
                        $found->update(['google_id' => $google_user->getId()]);
                    }
                }

                return $this->socialFinish($return_url, $users, self::VIA_GOOGLE);
            }

            // Поиск пользователя
            $user = User::where('school_id', $school_id)
            ->where(function ($query) use ($google_user) {
                $query->where('google_id', $google_user->getId())
                ->orWhere('email', $google_user->getEmail());
            })
            ->first();

            if ($user && $user->status_type_id == 2) {
                return redirect()->away($return_url . '/auth/login?social_error=banned');
            }

            if ($user) {
                if (!$user->google_id) {
                    $user->update([
                        'google_id' => $google_user->getId(),
                    ]);
                }

                if(!$user->avatar){
                    $user->update([
                        'avatar' => $google_user->getAvatar(),
                    ]);
                }
            } else {
                $fullName = $google_user->getName();
                $nameParts = explode(' ', $fullName, 2);

                $user = User::create([
                    'school_id'       => $school_id,
                    'first_name'      => $google_user->user['given_name'] ?? ($nameParts[0] ?? ''),
                    'last_name'       => $google_user->user['family_name'] ?? ($nameParts[1] ?? ''),
                    'email'           => $google_user->getEmail(),
                    'google_id'       => $google_user->getId(),
                    'avatar'          => $google_user->getAvatar(),
                    'lang_id'         => $language->lang_id,
                    'current_role_id' => 5,
                    'status_type_id'  => 1,
                    'free_club_lessons_count' => isset($site_configuration) ? $site_configuration->free_club_lessons_count : 3
                ]);

                $new_user_role = new UserRole();
                $new_user_role->user_id = $user->user_id;
                $new_user_role->role_type_id = 5;
                $new_user_role->save();
            }

            $one_time_code = $this->putLoginCode($user->user_id, self::VIA_GOOGLE);

            return redirect()->away($return_url . '/auth/login?otc=' . $one_time_code);

        } catch (\Throwable $e) {
            // Подробности — в лог, человеку — общее сообщение на странице входа
            \Log::warning('Google login failed: ' . $e->getMessage());
            return redirect()->away($return_url . '/auth/login?social_error=failed');
        }
    }

    public function telegram_callback(Request $request)
    {
        $request->validate([
            'school_id'  => 'nullable|numeric',
            'lang_tag'   => 'required|string',
            'return_url' => 'required',
            'id'         => 'required',
            'first_name' => 'required',
            'auth_date'  => 'required|integer',
            'hash'       => 'required|string',
        ]);

        $site_configuration = SiteConfiguration::find(1);
        
        $telegram_data = $request->only([
            'id', 'first_name', 'last_name', 'username', 'photo_url', 'auth_date'
        ]);

        // 1. Проверка HMAC SHA256 подписи
        if (!$this->check_telegram_hash($telegram_data, $request->hash)) {
            return response()->json(['message' => 'Недействительная подпись Telegram'], 403);
        }

        $school_id = $request->school_id ?? null;
        $lang_tag = $request->lang_tag ?? 'ru';
        $return_url = \App\Services\ReturnUrl::safe($request->return_url);
        $telegram_id = $request->id;

        // Подписанные данные действуют сутки: однажды перехваченные (из
        // истории браузера, логов) нельзя повторять бесконечно
        if (time() - (int) $request->auth_date > 86400) {
            return redirect()->away($return_url . '/auth/login?social_error=failed');
        }

        $language = $this->language($lang_tag);

        // Вход с главной страницы: только в существующие аккаунты, во всех школах
        if (!$school_id) {
            $users = User::where('telegram_id', $telegram_id)->where('status_type_id', '!=', 2)->get();
            return $this->socialFinish($return_url, $users, self::VIA_TELEGRAM);
        }

        try {
            // Поиск пользователя
            $user = User::where('school_id', $school_id)
            ->where('telegram_id', $telegram_id)
            ->first();

            if ($user && $user->status_type_id == 2) {
                return redirect()->away($return_url . '/auth/login?social_error=banned');
            }

            if ($user) {
                if(!$user->avatar){
                    $user->update([
                        'avatar' => $request->photo_url ?? null,
                    ]);
                }
            } else {
                $user = User::create([
                    'school_id'         => $school_id,
                    'first_name'        => $request->first_name ?? '',
                    'last_name'         => $request->last_name ?? '',
                    'telegram_id'       => $telegram_id,
                    'telegram_username' => $request->username ?? null,
                    'avatar'            => $request->photo_url ?? null,
                    'lang_id'           => $language->lang_id,
                    'current_role_id'   => 5,
                    'status_type_id'    => 1,
                    'free_club_lessons_count' => isset($site_configuration) ? $site_configuration->free_club_lessons_count : 3
                ]);

                $new_user_role = new UserRole();
                $new_user_role->user_id = $user->user_id;
                $new_user_role->role_type_id = 5;
                $new_user_role->save();
            }

            $one_time_code = $this->putLoginCode($user->user_id, self::VIA_TELEGRAM);

            return redirect()->away($return_url . '/auth/login?otc=' . $one_time_code);

        } catch (\Throwable $e) {
            \Log::warning('Telegram login failed: ' . $e->getMessage());
            return redirect()->away($return_url . '/auth/login?social_error=failed');
        }
    }

    // Итог входа через Google/Telegram без школы: нет аккаунта — сообщение,
    // один — сразу вход, несколько — выбор школы на странице входа
    private function socialFinish(string $return_url, $users, string $via)
    {
        if ($users->isEmpty()) {
            return redirect()->away($return_url . '/auth/login?social_error=not_found');
        }

        if ($users->count() > 1) {
            $choice = $this->schoolChoice($users->pluck('user_id')->all(), $via);
            return redirect()->away($return_url . '/auth/login?pick=' . $choice['ticket']);
        }

        $one_time_code = $this->putLoginCode($users->first()->user_id, $via);

        return redirect()->away($return_url . '/auth/login?otc=' . $one_time_code);
    }

    public function one_time_code(Request $request)
    {
        $request->validate([
            'code' => 'required|string',
            'lang' => 'required|string'
        ]);

        app()->setLocale(\App\Http\Middleware\SetLocale::normalize($request->lang ?: $request->header('Accept-Language')));

        // Достаем ID пользователя и СРАЗУ удаляем код из кэша (одноразовость)
        $payload = Cache::pull('auth_code_'.$request->code);

        if (!is_array($payload) || empty($payload['user_id'])) {
            return response()->json(['message' => trans('auth.wrong_google_code')], 401);
        }

        $user = User::findOrFail($payload['user_id']);

        // Заблокированный не входит и через Google / Telegram / смену школы
        if ($user->status_type_id == 2) {
            return response()->json(['message' => trans('auth.banned')], 401);
        }

        $school = School::findOrFail($user->school_id);
        $token = $this->issueToken($user, $payload['via'] ?? self::VIA_PASSWORD);

        return response()->json([
            'token' => $token,
            'school_domain' => $school->school_domain
        ]);
    }

    public function me(Request $request)
    {
        $user = auth()->user();

        $language = Language::where('lang_id', '=', $user->lang_id)->first();

        $roles = UserRole::leftJoin('types_of_user_roles', 'users_roles.role_type_id', '=', 'types_of_user_roles.role_type_id')
            ->leftJoin('types_of_user_roles_lang', 'types_of_user_roles.role_type_id', '=', 'types_of_user_roles_lang.role_type_id')
            ->where('users_roles.user_id', '=', $user->user_id)
            ->where('types_of_user_roles_lang.lang_id', '=', $language->lang_id)
            ->select(
                'users_roles.role_type_id',
                'types_of_user_roles.role_type_slug',
                'types_of_user_roles_lang.user_role_type_name'
            )
            ->orderBy('users_roles.role_type_id', 'asc')
            ->get();

        foreach ($roles as $role) {
            if ($role->role_type_id == $user->current_role_id) {
                $user->current_role_name = $role->user_role_type_name;
                break;
            }
        }

        $telegram_token = TelegramToken::where('user_id', $user->user_id)
        ->first();

        $user->telegram = $telegram_token;

        $user->roles = $roles;

        // Для профиля: «Сменить пароль» или «Задать пароль» (вход через Google / Telegram)
        $user->has_password = !empty($user->getAuthPassword());

        return response()->json($user, 200);
    }

    public function change_mode(Request $request)
    {
        $user = auth()->user();
        $role_found = false;

        $roles = UserRole::where('user_id', $user->user_id)
            ->select('role_type_id')->get();

        foreach ($roles as $value) {
            if ($value->role_type_id == $request->role_type_id) {
                $role_found = true;
                break;
            }
        }

        if ($role_found === true) {
            $change_user = User::find($user->user_id);
            $change_user->current_role_id = $request->role_type_id;
            $change_user->save();

            return response()->json('User mode change successful', 200);
        } else {
            return response()->json('Access denied', 403);
        }
    }

    public function change_language(Request $request)
    {
        $user = auth()->user();

        $language = $this->language($request->lang_tag);

        $findUser = User::find($user->user_id);
        $findUser->lang_id = $language->lang_id;
        $findUser->save();

        $telegram_token = TelegramToken::where('user_id', $user->user_id)
        ->first();

        if(isset($telegram_token)){
            $telegram_token->lang_id = $language->lang_id;
            $telegram_token->save();
        }

        return response()->json('User language change successful', 200);
    }

    public function logout()
    {
        auth()->user()->tokens()->delete();
        return response()->json('Logout successful', 200);
    }

    /**
     * Свои данные: имя, фамилия, телефон. Почту здесь не меняем — это логин
     * и адрес для восстановления пароля, её смена требует подтверждения
     */
    public function update_profile(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'first_name' => 'required|string|between:2,100',
            'last_name' => 'required|string|between:2,100',
            // Маска «+7 (###) ###-####»: незаполненные позиции — «_»
            'phone' => ['nullable', 'string', 'max:30', 'regex:/^((?!_).)*$/s'],
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $user = User::find(auth()->user()->user_id);
        $user->first_name = trim($request->first_name);
        $user->last_name = trim($request->last_name);
        $user->phone = $request->filled('phone') ? trim($request->phone) : null;
        $user->save();

        return response()->json('Profile updated', 200);
    }

    /**
     * Аватар: клиент присылает уже обрезанный квадрат; на сервере ещё раз
     * приводим к 512×512 JPEG (заодно убираем EXIF и всё лишнее из файла)
     */
    public function upload_avatar(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'avatar' => 'required|file|mimes:jpeg,jpg,png,webp|max:5120',
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $user = User::find(auth()->user()->user_id);

        $fileName = Str::random(40) . '.jpg';
        $directory = storage_path('app/public/avatars');
        if (!is_dir($directory)) {
            mkdir($directory, 0755, true);
        }

        \Intervention\Image\Facades\Image::make($request->file('avatar')->getRealPath())
            ->orientate()
            ->fit(512, 512)
            ->encode('jpg', 85)
            ->save($directory . '/' . $fileName);

        $this->deleteLocalAvatar($user->avatar);

        $user->avatar = $fileName;
        $user->save();

        return response()->json(['avatar' => $fileName], 200);
    }

    public function delete_avatar(Request $request)
    {
        $user = User::find(auth()->user()->user_id);

        $this->deleteLocalAvatar($user->avatar);

        $user->avatar = null;
        $user->save();

        return response()->json('Avatar deleted', 200);
    }

    /**
     * Картинка аватара. Без авторизации: её показывает <img>, который не
     * передаёт токен. Имя файла — только [A-Za-z0-9].jpg, иначе 404
     */
    public function get_avatar(Request $request)
    {
        $fileName = (string) $request->file_name;

        if (!preg_match('/^[A-Za-z0-9]{20,64}\.jpg$/', $fileName)) {
            return response()->json(['message' => 'Not found'], 404);
        }

        $path = storage_path('app/public/avatars/' . $fileName);

        if (!is_file($path)) {
            return response()->json(['message' => 'Not found'], 404);
        }

        return response()->file($path, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'public, max-age=31536000, immutable',
        ]);
    }

    /**
     * Смена пароля. Если пароль уже есть — нужен текущий. Вошедшие через
     * Google / Telegram пароля не имеют — им можно задать его впервые
     */
    public function change_password(Request $request)
    {
        $user = User::find(auth()->user()->user_id);
        $hasPassword = !empty($user->password);

        $rules = [
            'password' => 'required|string|min:8',
            'password_confirmation' => 'required_with:password|same:password|min:8',
        ];

        if ($hasPassword) {
            $rules['current_password'] = 'required|string';
        }

        $validator = Validator::make($request->all(), $rules);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        if ($hasPassword && !\Illuminate\Support\Facades\Hash::check($request->current_password, $user->password)) {
            return response()->json(['current_password' => [trans('auth.wrong_current_password')]], 422);
        }

        $user->password = bcrypt($request->password);
        $user->save();

        // Остальные сессии (другие устройства, возможно чужие) закрываем,
        // текущую оставляем
        $current = $request->user()->currentAccessToken();
        $user->tokens()
            ->when($current instanceof \Laravel\Sanctum\PersonalAccessToken, fn ($q) => $q->where('id', '!=', $current->id))
            ->delete();

        return response()->json('Password changed', 200);
    }

    /** Удаляет файл прежнего аватара, если он загружен к нам (не ссылка Google / Telegram) */
    private function deleteLocalAvatar($avatar): void
    {
        if (!$avatar || Str::startsWith($avatar, ['http://', 'https://'])) {
            return;
        }

        if (preg_match('/^[A-Za-z0-9]{20,64}\.jpg$/', $avatar)) {
            $path = storage_path('app/public/avatars/' . $avatar);
            if (is_file($path)) {
                @unlink($path);
            }
        }
    }

    private function check_telegram_hash(array $data, string $hash): bool
    {
        $bot_token = config('services.telegram.token');
        ksort($data);

        $data_check_arr = [];
        foreach ($data as $key => $value) {
            if ($value !== null) {
                $data_check_arr[] = $key . '=' . $value;
            }
        }

        $data_check_string = implode("\n", $data_check_arr);
        $secret_key = hash('sha256', $bot_token, true);
        $calculated_hash = hash_hmac('sha256', $data_check_string, $secret_key);

        return hash_equals($calculated_hash, $hash);
    }
}
