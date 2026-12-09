<?php

namespace App\Http\Controllers;

use App\Models\Language;
use App\Models\School;
use App\Models\CourseLevel;
use App\Models\SubscriptionPlanType;
use App\Models\SubscriptionTypeLevel;
use App\Models\Payment;
use App\Models\LearnerPayment;
use App\Models\LearnerLevelPayment;
use App\Models\PaymentMethod;
use App\Models\PromoCode;

use App\Services\PaymentService;

use DB;
use Validator;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class PaymentController extends Controller
{
    protected $paymentService;

    public function __construct(Request $request, PaymentService $paymentService)
    {
        $this->paymentService = $paymentService;
    }

    /** Школа пользователя — репетитор */
    private function schoolIsTutor($user): bool
    {
        return $user && (bool) School::where('school_id', $user->school_id)->value('is_tutor');
    }

    public function get_attributes(Request $request)
    {
        $language = Language::where('lang_tag', '=', $request->header('Accept-Language'))->first();

        $plans = SubscriptionPlanType::leftJoin('types_of_subscription_plans_lang', 'types_of_subscription_plans.subscription_plan_id', '=', 'types_of_subscription_plans_lang.subscription_plan_id')
        ->select(
            'types_of_subscription_plans.subscription_plan_id',
            'types_of_subscription_plans.users_count',
            'types_of_subscription_plans.price',
            'types_of_subscription_plans.for_tutor',
            'types_of_subscription_plans_lang.subscription_plan_name'
        )
        ->where('types_of_subscription_plans_lang.lang_id', '=', $language->lang_id);

        // Школе — тарифы школ, репетитору — свои. Суперадмину (список счетов) — все
        $user = auth('sanctum')->user();
        if (!$user || !$user->hasRole('super_admin')) {
            $plans->where('types_of_subscription_plans.for_tutor', $this->schoolIsTutor($user) ? 1 : 0);
        }

        $plans = $plans->orderBy('types_of_subscription_plans.subscription_plan_id')->get();

        $methods = PaymentMethod::leftJoin('payment_methods_lang', 'payment_methods_lang.payment_method_id', '=', 'payment_methods.payment_method_id')
        ->select(
            'payment_methods.payment_method_id',
            'payment_methods_lang.payment_method_name',
        )
        ->where('payment_methods_lang.lang_id', '=', $language->lang_id)
        ->get();

        $data = [
            'plans' => $plans,
            'methods' => $methods
        ];

        return response()->json($data, 200);
    }

    // Поля, по которым можно сортировать список счетов (ключ приходит с клиента
    // и раньше подставлялся в orderBy как есть — опечатка давала ошибку 500)
    const PAYMENT_SORT_KEYS = [
        'payments.payment_id',
        'payments.sum',
        'payments.created_at',
        'payments.is_paid',
        'schools.school_name',
        'schools.full_school_name',
        'schools.bin',
        'types_of_subscription_plans_lang.subscription_plan_name',
        'payment_methods_lang.payment_method_name',
    ];

    /** Список счетов школ — только суперадминистратору */
    public function get_payments(Request $request)
    {
        if (!auth()->user()->hasRole('super_admin')) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $language = Language::where('lang_tag', '=', $request->header('Accept-Language'))->first();

        $per_page = min(max((int) ($request->per_page ?: 10), 1), 100);
        // Сортировка: только разрешённые поля; по умолчанию — новые сверху
        $sortKey = in_array($request->input('sort_key'), self::PAYMENT_SORT_KEYS, true)
            ? $request->input('sort_key')
            : 'payments.created_at';
        $sortDirection = strtolower($request->input('sort_direction')) === 'asc' ? 'asc' : 'desc';

        $payments = Payment::leftJoin('types_of_subscription_plans', 'types_of_subscription_plans.subscription_plan_id', '=', 'payments.subscription_plan_id')
        ->leftJoin('types_of_subscription_plans_lang', 'types_of_subscription_plans.subscription_plan_id', '=', 'types_of_subscription_plans_lang.subscription_plan_id')
        ->leftJoin('schools', 'schools.school_id', '=', 'payments.school_id')
        ->leftJoin('payment_methods', 'payment_methods.payment_method_id', '=', 'payments.payment_method_id')
        ->leftJoin('payment_methods_lang', 'payment_methods_lang.payment_method_id', '=', 'payment_methods.payment_method_id')
        ->leftJoin('users as iniciator', 'payments.iniciator_id', '=', 'iniciator.user_id')
        ->leftJoin('users as operator', 'payments.operator_id', '=', 'operator.user_id')
        ->select(
            'payments.payment_id',
            'payments.sum',
            'payments.is_paid',
            'payments.created_at',
            'payments.accepted_at',
            'payments.expiration_at',
            'types_of_subscription_plans.subscription_plan_id',
            'types_of_subscription_plans_lang.subscription_plan_name',
            'schools.school_name',
            'schools.full_school_name',
            'schools.bin',
            'payment_methods.payment_method_id',
            'payment_methods.payment_method_slug',
            'payment_methods_lang.payment_method_name',
            'iniciator.first_name as iniciator_first_name',
            'iniciator.last_name as iniciator_last_name',
            'operator.first_name as operator_first_name',
            'operator.last_name as operator_last_name',
        )
        ->where('types_of_subscription_plans_lang.lang_id', '=', $language->lang_id)
        ->where('payment_methods_lang.lang_id', '=', $language->lang_id)
        ->orderBy($sortKey, $sortDirection)
        ->orderBy('payments.payment_id', 'desc');


        $payment_id = ltrim($request->payment_id, '0');
        $school_name = $request->school_name;
        $full_school_name = $request->full_school_name;
        $bin = $request->bin;
        $subscription_plans_id = $request->subscription_plans;
        $payment_methods_id = $request->payment_methods;
        $created_at_from = $request->created_at_from;
        $created_at_to = $request->created_at_to;
        $is_paid = $request->is_paid;

        if (!empty($payment_id)) {
            $payments->where('payments.payment_id', '=', $payment_id);
        }

        if (!empty($school_name)) {
            $payments->where('schools.school_name', 'LIKE', '%' . $school_name . '%');
        }

        if (!empty($full_school_name)) {
            $payments->where('schools.full_school_name', 'LIKE', '%' . $full_school_name . '%');
        }

        if (!empty($bin)) {
            $payments->where('schools.bin', 'LIKE', '%' . $bin . '%');
        }

        if(!empty($subscription_plans_id)){
            $payments->whereIn('payments.subscription_plan_id', $subscription_plans_id);
        }

        if(!empty($payment_methods_id)){
            $payments->whereIn('payments.payment_method_id', $payment_methods_id);
        }

        if ($created_at_from && $created_at_to) {
            $payments->whereBetween('payments.created_at', [$created_at_from . ' 00:00:00', $created_at_to . ' 23:59:00']);
        }

        if ($created_at_from) {
            $payments->where('payments.created_at', '>=', $created_at_from . ' 00:00:00');
        }

        if ($created_at_to) {
            $payments->where('payments.created_at', '<=', $created_at_to . ' 23:59:00');
        }

        if ($is_paid != '') {
            $payments->where('payments.is_paid', '=', $is_paid);
        }

        // Быстрый фильтр по статусу: ожидает подтверждения (неоплаченный счёт),
        // оплачен, не прошла (неоплаченная оплата картой)
        $status = $request->status;
        if ($status === 'pending') {
            $payments->where('payments.is_paid', 0)->where('payment_methods.payment_method_slug', 'invoice');
        } elseif ($status === 'paid') {
            $payments->where('payments.is_paid', 1);
        } elseif ($status === 'failed') {
            $payments->where('payments.is_paid', 0)->where('payment_methods.payment_method_slug', '!=', 'invoice');
        }

        return response()->json($payments->paginate($per_page)->onEachSide(1), 200);
    }

    /**
     * Сводка для страницы счетов: сколько счетов ждут подтверждения и на какую
     * сумму, сколько оплачено в текущем месяце. Только суперадминистратору.
     */
    public function get_payments_summary(Request $request)
    {
        if (!auth()->user()->hasRole('super_admin')) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $pending = Payment::leftJoin('payment_methods', 'payment_methods.payment_method_id', '=', 'payments.payment_method_id')
            ->where('payments.is_paid', 0)
            ->where('payment_methods.payment_method_slug', 'invoice')
            ->selectRaw('COUNT(*) as total, COALESCE(SUM(payments.sum), 0) as amount')
            ->first();

        $paid = Payment::where('is_paid', 1)
            ->where('updated_at', '>=', Carbon::now()->startOfMonth())
            ->selectRaw('COUNT(*) as total, COALESCE(SUM(sum), 0) as amount')
            ->first();

        return response()->json([
            'pending_count' => (int) $pending->total,
            'pending_amount' => (float) $pending->amount,
            'paid_month_count' => (int) $paid->total,
            'paid_month_amount' => (float) $paid->amount,
        ], 200);
    }

    public function school_handle(Request $request)
    {
        $language = Language::where('lang_tag', '=', $request->lang)->first();

        $rules = [];

        if ($request->step == 1) {
            $rules = [
                'subscription_plan_id' => 'required|numeric',
                'step' => 'required|numeric',
            ];

            $validator = Validator::make($request->all(), $rules);

            if ($validator->fails()) {
                return response()->json($validator->errors(), 422);
            }

            return response()->json([
                'step' => 1
            ], 200);

        } elseif ($request->step == 2) {
            $rules = [
                'payment_method' => 'required',
                'step' => 'required|numeric',
            ];

            $validator = Validator::make($request->all(), $rules);

            if ($validator->fails()) {
                return response()->json($validator->errors(), 422);
            }

            return response()->json([
                'step' => 2
            ], 200);
            
        } elseif ($request->step == 3) {
            $rules = [
                'payment_method' => 'required',
                'subscription_plan_id' => 'required|numeric',
                'step' => 'required|numeric',
            ];

            if($request->payment_method === 'card'){
                $rules['cryptogram'] = 'required|string|min:1';
            }

            $validator = Validator::make($request->all(), $rules);

            if ($validator->fails()) {
                return response()->json($validator->errors(), 422);
            }

            $school = School::select(
                'schools.*',
            )
            ->where('school_id', '=', auth()->user()->school_id)
            ->first();

            $selectedPlan = SubscriptionPlanType::leftJoin('types_of_subscription_plans_lang', 'types_of_subscription_plans.subscription_plan_id', '=', 'types_of_subscription_plans_lang.subscription_plan_id')
            ->select(
                'types_of_subscription_plans.subscription_plan_id',
                'types_of_subscription_plans.price',
                'types_of_subscription_plans.users_count',
                'types_of_subscription_plans_lang.subscription_plan_name'
            )
            ->where('types_of_subscription_plans.subscription_plan_id', '=', $request->subscription_plan_id)
            ->where('types_of_subscription_plans_lang.lang_id', '=', $language->lang_id)
            // Тариф своего типа: школа не оплачивает тариф репетитора и наоборот
            ->where('types_of_subscription_plans.for_tutor', (int) ($school->is_tutor ?? 0))
            ->first();

            if (!$selectedPlan) {
                return response()->json(['error' => 'Subscription plan is not found'], 404);
            }

            $amount = number_format($selectedPlan->price, 2, '.', '');
            $currency = 'KZT';
            $cryptogram = $request->cryptogram;

            $payment_method = PaymentMethod::where('payment_method_slug', '=', $request->payment_method)
            ->select('*')
            ->first();

            if (!$payment_method) {
                return response()->json(['error' => 'Payment method is not found'], 404);
            }

            $now = Carbon::now()->toDateString();

            $expiration = Carbon::parse($school->subscription_expiration_at)->toDateString();

            $start_date = $now > $expiration
                ? Carbon::now()
                : Carbon::parse($school->subscription_expiration_at);

            // Добавляем нужное количество месяцев
            $end_date = $start_date->copy()->addMonths(1);

            $invoices = Payment::where('payments.school_id', '=', $school->school_id)
            ->where('payments.is_paid', '=', 0)
            ->where('payments.payment_method_id', '=', 1)
            ->delete();

            $new_payment = new Payment();
            $new_payment->description = $selectedPlan->subscription_plan_name.' - '.$school->school_name.', ('.$start_date->format('d.m.Y').' - '.$end_date->format('d.m.Y').')';
            $new_payment->sum = $amount;
            $new_payment->subscription_plan_id = $selectedPlan->subscription_plan_id;
            $new_payment->school_id = auth()->user()->school_id;
            $new_payment->payment_method_id = $payment_method->payment_method_id;
            $new_payment->iniciator_id = auth()->user()->user_id;
            $new_payment->accepted_at = $start_date;
            $new_payment->expiration_at = $end_date;
            $new_payment->save();

            if($request->payment_method === 'invoice'){
                return response()->json($new_payment, 200);
            }
            elseif($request->payment_method === 'card'){
                $apiPublicId = config('services.tiptoppay.public_id');
                $apiSecretKey = config('services.tiptoppay.secret_key');
                $apiUrl = config('services.tiptoppay.api_url');

                $response = Http::withBasicAuth($apiPublicId, $apiSecretKey)
                ->withHeaders([
                    'Content-Type' => 'application/json',
                ])->post($apiUrl, [
                    'Amount' => $amount,
                    'Currency' => $currency,
                    'CardCryptogramPacket' => $cryptogram,
                    'InvoiceId' => $new_payment->payment_id,
                    'Description' => $selectedPlan->subscription_plan_name,
                    'Email' => $school->email,
                    'JsonData' => json_encode([
                        'PaymentUrl' => $request->header('Origin'),
                    ])
                ]);

                if ($response->ok()) {
                    $result = $response->json();

                    if ($result['Success'] === true) {
                        // транзакция прошла успешно
                        $this->paymentService->savePayment($result['Model']['InvoiceId'], null);
                    }

                    return response()->json($response->json(), 200);
                }

                return response()->json(['message' => $response->json()], 500);
            }
        }                
    }

    public function lesson_handle(Request $request)
    {
        $language = Language::where('lang_tag', '=', $request->lang)->first();

        $rules = [];

        if ($request->step == 1) {
            $rules = [
                'lessons' => 'required',
                'step' => 'required|numeric',
            ];

            $validator = Validator::make($request->all(), $rules);

            if ($validator->fails()) {
                return response()->json($validator->errors(), 422);
            }

            return response()->json([
                'step' => 1
            ], 200);

        } elseif ($request->step == 2) {
            $rules = [
                'lessons' => 'required',
                'cryptogram' => 'required|string|min:1',
                'step' => 'required|numeric',
            ];

            $validator = Validator::make($request->all(), $rules);

            if ($validator->fails()) {
                return response()->json($validator->errors(), 422);
            }

            $school = School::findOrFail(auth()->user()->school_id);

            $lessons = json_decode($request->lessons);

            $amount = 0;
            $description = [];
            $lesson_ids = [];

            foreach ($lessons as $key => $lesson) {
                $amount += $lesson->current_price;
                $description[] = $lesson->lesson_name.' - '.$lesson->level_name.' ('.$lesson->course_name.')';
                array_push($lesson_ids, [
                    'lesson_id' => $lesson->lesson_id,
                    'group_id' => $lesson->group_id
                ]);
            }

            $currency = 'KZT';
            $cryptogram = $request->cryptogram;

            if(!isset($school->tiptop_public_id)){
                return response()->json(['message' => 'TipTop Public ID is required'], 500);
            }

            if(!isset($school->commission_fee) || $school->commission_fee <= 0){
                return response()->json(['message' => 'School commission fee is required'], 500);
            }

            $new_payment = new LearnerPayment();
            $new_payment->description = implode("<br>", $description);
            $new_payment->sum = $amount;
            $new_payment->payment_method_id = 2;
            $new_payment->iniciator_id = auth()->user()->user_id;
            $new_payment->operator_id = auth()->user()->user_id;
            $new_payment->school_id = auth()->user()->school_id;
            $new_payment->save();

            $apiUrl = config('services.tiptoppay.api_url');
            $apiPublicIdMarketplace = config('services.tiptoppay.public_id_marketplace');
            $apiSecretKeyMarketplace = config('services.tiptoppay.secret_key_marketplace');

            $apiPublicIdSubMerchantOne = $school->tiptop_public_id;
            $apiPublicIdSubMerchantTwo = config('services.tiptoppay.submerchant_public_id');


            info('TipTop', [
                'marketplace' => [
                    'PublicId' => $apiPublicIdMarketplace,
                    'Amount' => number_format(($amount), 2, '.', '')
                ],

                'submerchant_1' => [
                    'PublicId' => $apiPublicIdSubMerchantOne,
                    'Amount' => number_format(($amount / 100) * (100 - $school->commission_fee), 2, '.', ''),
                    'Comission' => 100 - $school->commission_fee
                ],

                'submerchant_2' => [
                    'PublicId' => $apiPublicIdSubMerchantTwo,
                    'Amount' => number_format(($amount / 100) * $school->commission_fee, 2, '.', ''),
                    'Comission' => $school->commission_fee
                ],
            ]);

            $response = Http::withBasicAuth($apiPublicIdMarketplace, $apiSecretKeyMarketplace)
            ->withHeaders([
                'Content-Type' => 'application/json',
            ])->post($apiUrl, [
                'Amount' => number_format($amount, 2, '.', ''),
                'Currency' => $currency,
                'CardCryptogramPacket' => $cryptogram,
                'InvoiceId' => $new_payment->payment_id,
                'Description' => $description,
                'Email' => auth()->user()->email,
                'Splits' => [
                    [
                        "PublicId" => $apiPublicIdSubMerchantOne,
                        "Amount" => number_format(($amount / 100) * (100 - $school->commission_fee), 2, '.', '')
                    ],
                    [
                        "PublicId" => $apiPublicIdSubMerchantTwo,
                        "Amount" => number_format(($amount / 100) * $school->commission_fee, 2, '.', '')
                    ]
                ],
                'JsonData' => json_encode([
                    'PaymentUrl' => $request->header('Origin'),
                    'LessonIds' => $lesson_ids
                ])
            ]);

            if ($response->ok()) {
                $result = $response->json();

                if ($result['Success'] === true) {
                    // транзакция прошла успешно
                    $this->paymentService->saveLearnerPayment($result['Model']['InvoiceId'], $lesson_ids);
                }

                return response()->json($response->json(), 200);
            }

            return response()->json(['error' => $response->json()], 500);
        }                
    }

    public function level_handle(Request $request)
    {
        $language = Language::where('lang_tag', '=', $request->lang)->first();

        $rules = [];

        if ($request->step == 1) {
            $rules = [
                'level_id' => 'required|numeric',
                'subscription_type_id' => 'required|numeric',
                'step' => 'required|numeric',
            ];

            $validator = Validator::make($request->all(), $rules);

            if ($validator->fails()) {
                return response()->json($validator->errors(), 422);
            }

            return response()->json([
                'step' => 1
            ], 200);
        } elseif ($request->step == 2) {
            $rules = [
                'level_id' => 'required|numeric',
                'cryptogram' => 'required|string|min:1',
                'step' => 'required|numeric',
            ];

            $validator = Validator::make($request->all(), $rules);

            if ($validator->fails()) {
                return response()->json($validator->errors(), 422);
            }

            $selectedSubscriptionType = SubscriptionTypeLevel::leftJoin('course_levels', 'types_of_subscriptions_for_level.level_id', '=', 'course_levels.level_id')
            ->leftJoin('course_levels_lang', 'course_levels.level_id', '=', 'course_levels_lang.level_id')
            ->select(
                'types_of_subscriptions_for_level.level_id',
                'types_of_subscriptions_for_level.price',
                'types_of_subscriptions_for_level.subscription_period_in_months',
                'types_of_subscriptions_for_level.conferences_count',
                'course_levels_lang.level_name'
            )
            ->where('types_of_subscriptions_for_level.subscription_type_id', $request->subscription_type_id)
            ->where('course_levels_lang.lang_id', $language->lang_id)
            ->distinct()
            ->firstOrFail();

            $basePrice = $selectedSubscriptionType->price;
            $amount = $basePrice;

            $promo_code = PromoCode::where('promo_name', $request->promo_code)
                ->where('status_type_id', 1)
                ->first();

            if (
                $promo_code &&
                $promo_code->discount_percent > 0 &&
                $promo_code->limit !== 0 &&
                (
                    !$promo_code->expiration_at ||
                    now()->lessThanOrEqualTo(Carbon::parse($promo_code->expiration_at))
                )
            ) {
                $amount = ($basePrice / 100) * $promo_code->discount_percent;
            }

            $amount = number_format($amount, 2, '.', '');

            $currency = 'KZT';
            $cryptogram = $request->cryptogram;

            // $now = Carbon::now()->toDateString();

            // $expiration = Carbon::parse($school->subscription_expiration_at)->toDateString();

            $start_date =  Carbon::now();

            // Добавляем нужное количество месяцев
            $end_date = $start_date->copy()->addMonths($selectedSubscriptionType->subscription_period_in_months);

            $new_payment = new LearnerLevelPayment();
            $new_payment->description = $selectedSubscriptionType->level_name.', ('.$start_date->format('d.m.Y').' - '.$end_date->format('d.m.Y').')';
            $new_payment->sum = $amount;
            $new_payment->level_id = $selectedSubscriptionType->level_id;
            $new_payment->payment_method_id = 2;
            $new_payment->promo_id = ($basePrice > $amount && isset($promo_code)) ? $promo_code->promo_id : null;
            $new_payment->iniciator_id = auth()->user()->user_id;
            $new_payment->subscription_expiration_at = $end_date;
            $new_payment->conferences_remain = $selectedSubscriptionType->conferences_count;
            $new_payment->save();

            $apiPublicId = config('services.tiptoppay.public_id');
            $apiSecretKey = config('services.tiptoppay.secret_key');
            $apiUrl = config('services.tiptoppay.api_url');

            $response = Http::withBasicAuth($apiPublicId, $apiSecretKey)
            ->withHeaders([
                'Content-Type' => 'application/json',
            ])->post($apiUrl, [
                'Amount' => $amount,
                'Currency' => $currency,
                'CardCryptogramPacket' => $cryptogram,
                'InvoiceId' => $new_payment->level_payment_id,
                'Description' => $new_payment->description,
                'Email' => auth()->user()->email,
                'JsonData' => json_encode([
                    'PaymentUrl' => $request->header('Origin'),
                ])
            ]);

            if ($response->ok()) {
                $result = $response->json();

                if ($result['Success'] === true) {
                    // транзакция прошла успешно
                    $this->paymentService->saveLevelPayment($result['Model']['InvoiceId']);
                }

                return response()->json($response->json(), 200);
            }

            return response()->json(['message' => $response->json()], 500);
            
        }                
    }

    public function tiptop_handle3ds(Request $request)
    {
        $apiPublicId = config('services.tiptoppay.public_id');
        $apiSecretKey = config('services.tiptoppay.secret_key');
        $api3dsUrl = config('services.tiptoppay.api_post_3ds_url');

        $md = $request->input('MD');
        $paRes = $request->input('PaRes');

        // Отправляем их обратно в платёжный шлюз для подтверждения
        $response = Http::withBasicAuth($apiPublicId, $apiSecretKey)
        ->post($api3dsUrl, [
            'TransactionId' => $md,
            'PaRes' => $paRes,
        ]);

        $result = $response->json();

        if(isset($result['Model'])){
            $jsonData = json_decode($result['Model']['JsonData'], true);
        
            $redirectUrl = $jsonData['PaymentUrl'] . '/dashboard/payment-result?success=';

            if ($result['Success'] === true) {
                // транзакция прошла успешно

                $this->paymentService->savePayment($result['Model']['InvoiceId'], null);

                return redirect()->away($redirectUrl . 'true');
            } else {
                //транзакция отклонена
                if(isset($result['Model']) && isset($result['Model']['ReasonCode'])){
                    return redirect()->away($redirectUrl . 'false&message='.$result['Model']['CardHolderMessage'].'&reason=' . ($result['Model']['ReasonCode'] ?? 'unknown'));
                }

                return redirect()->away($redirectUrl . 'false&message='.$result['Message'].'&reason=unknown');
            }
        }
    }

    public function tiptop_handle3ds_level(Request $request)
    {
        $apiPublicId = config('services.tiptoppay.public_id');
        $apiSecretKey = config('services.tiptoppay.secret_key');
        $api3dsUrl = config('services.tiptoppay.api_post_3ds_url');

        $md = $request->input('MD');
        $paRes = $request->input('PaRes');

        // Отправляем их обратно в платёжный шлюз для подтверждения
        $response = Http::withBasicAuth($apiPublicId, $apiSecretKey)
        ->post($api3dsUrl, [
            'TransactionId' => $md,
            'PaRes' => $paRes,
        ]);

        $result = $response->json();

        if(isset($result['Model'])){
            $jsonData = json_decode($result['Model']['JsonData'], true);
        
            $redirectUrl = $jsonData['PaymentUrl'] . '/dashboard/payment-result?success=';

            if ($result['Success'] === true) {
                // транзакция прошла успешно

                $this->paymentService->saveLevelPayment($result['Model']['InvoiceId']);

                return redirect()->away($redirectUrl . 'true');
            } else {
                //транзакция отклонена
                if(isset($result['Model']) && isset($result['Model']['ReasonCode'])){
                    return redirect()->away($redirectUrl . 'false&message='.$result['Model']['CardHolderMessage'].'&reason=' . ($result['Model']['ReasonCode'] ?? 'unknown'));
                }

                return redirect()->away($redirectUrl . 'false&message='.$result['Message'].'&reason=unknown');
            }
        }
    }

    public function tiptop_handle3ds_learner(Request $request)
    {
        $apiPublicIdMarketplace = config('services.tiptoppay.public_id_marketplace');
        $apiSecretKeyMarketplace = config('services.tiptoppay.secret_key_marketplace');

        $api3dsUrl = config('services.tiptoppay.api_post_3ds_url');

        $md = $request->input('MD');
        $paRes = $request->input('PaRes');

        // Отправляем их обратно в платёжный шлюз для подтверждения
        $response = Http::withBasicAuth($apiPublicIdMarketplace, $apiSecretKeyMarketplace)
        ->post($api3dsUrl, [
            'TransactionId' => $md,
            'PaRes' => $paRes,
        ]);

        $result = $response->json();

        if(isset($result['Model'])){
            $jsonData = json_decode($result['Model']['JsonData'], true);
        
            $redirectUrl = $jsonData['PaymentUrl'] . '/dashboard/payment-result?success=';

            if ($result['Success'] === true && isset($jsonData['LessonIds']) && count($jsonData['LessonIds']) > 0) {
                // транзакция прошла успешно
                $this->paymentService->saveLearnerPayment($result['Model']['InvoiceId'], $jsonData['LessonIds']);

                return redirect()->away($redirectUrl . 'true');
            } else {
                //транзакция отклонена
                if(isset($result['Model']) && isset($result['Model']['ReasonCode'])){
                    return redirect()->away($redirectUrl . 'false&message='.$result['Model']['CardHolderMessage'].'&reason=' . ($result['Model']['ReasonCode'] ?? 'unknown'));
                }

                return redirect()->away($redirectUrl . 'false&message='.$result['Message'].'&reason=unknown');
            }
        }
    }

    public function tiptop_check(Request $request)
    {
        // Data приходит как JSON-строка → сохраняем
        $data = $request['Data'];

        // Декодируем JSON в массив
        $decoded = json_decode($data, true);

        $lesson_ids = [];

        // Если LessonIds есть и это массив
        if (!empty($decoded['LessonIds']) && is_array($decoded['LessonIds'])) {
            $lesson_ids = $decoded['LessonIds'];
        }

        if (count($lesson_ids) > 0) {
            $findPayment = LearnerPayment::where('payment_id', $request['InvoiceId'])
                ->where('is_paid', 0)
                ->first();

            // Логируем красивый JSON
            info('TipTop:', $decoded);
        } else {
            $findPayment = Payment::where('payment_id', $request['InvoiceId'])
                ->where('is_paid', 0)
                ->first();
        }

        if(isset($findPayment)){
            if($findPayment->sum == $request['Amount']){
                return response()->json(['code' => 0], 200);
            }
            else{
                return response()->json(['code' => 12], 200);
            }
        }
        else{
            return response()->json(['code' => 10], 200);
        }
        
    }

    /**
     * Подтверждение оплаты по счёту. Раньше повторное подтверждение (двойной
     * клик, вторая вкладка) ещё раз продлевало подписку школы — теперь платёж
     * блокируется на время проверки и оплаченный не принимается.
     */
    public function accept_payment(Request $request)
    {
        // Подтверждать счета может только суперадминистратор. Операция 30 в
        // таблице прав открыта и владельцу / администратору школы — без этой
        // проверки они могли прямым запросом подтвердить свой неоплаченный счёт
        // и продлить подписку бесплатно
        if (!auth()->user()->hasRole('super_admin')) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $operator_id = auth()->user()->user_id;

        $result = DB::transaction(function () use ($request, $operator_id) {
            $payment = Payment::where('payment_id', $request->payment_id)->lockForUpdate()->first();

            if (!$payment) {
                return 404;
            }

            if ((int) $payment->is_paid === 1) {
                return 409;
            }

            $this->paymentService->savePayment($payment->payment_id, $operator_id);
            return 200;
        });

        if ($result === 404) {
            return response()->json(['message' => 'Payment not found'], 404);
        }

        if ($result === 409) {
            return response()->json(['message' => 'Payment already accepted'], 409);
        }

        return response()->json(['success' => true], 200);
    }
}
