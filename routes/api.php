<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\DemoController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\LocationController;
use App\Http\Controllers\MediaController;
use App\Http\Controllers\SchoolController;
use App\Http\Controllers\ConferenceController;
use App\Http\Controllers\ScheduleController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\GroupController;
use App\Http\Controllers\OperationController;
use App\Http\Controllers\CourseController;
use App\Http\Controllers\CourseManageController;
use App\Http\Controllers\DictionaryController;
use App\Http\Controllers\SentenceController;
use App\Http\Controllers\TaskController;
use App\Http\Controllers\MaterialController;
use App\Http\Controllers\SpeakingController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\AiUsageController;
use App\Http\Controllers\TranslateController;
use App\Http\Controllers\SpeechToTextController;
use App\Http\Controllers\TextToSpeechController;
use App\Http\Controllers\TelegramWebhookController;


use Laravel\Socialite\Facades\Socialite;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/

Route::group([
    'middleware' => 'api',
    'prefix' => 'v1'
], function ($router) {
    Route::group([
        'prefix' => 'demo'
    ], function ($router) {
        Route::post('/request', [DemoController::class, 'request']);
    });

    Route::group([
        'prefix' => 'auth'
    ], function ($router) {
        Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:auth-login');
        Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:auth-ip');
        Route::post('/password_recovery', [AuthController::class, 'password_recovery'])->middleware('throttle:auth-recovery');
        Route::get('/check_email_hash/{hash}', [AuthController::class, 'check_email_hash'])->middleware('throttle:auth-ip');
        Route::post('/new_password/{hash}', [AuthController::class, 'new_password'])->middleware('throttle:auth-ip');

        Route::group(['prefix' => 'google'], function () {
            Route::get('redirect', [AuthController::class, 'redirect_to_google']);
            Route::get('/callback', [AuthController::class, 'google_callback'])->middleware('throttle:auth-ip');
        });

        Route::group(['prefix' => 'telegram'], function () {
            Route::get('/redirect', [TelegramWebhookController::class, 'show_telegram_auth_hub']);
            Route::post('/callback', [AuthController::class, 'telegram_callback'])->middleware('throttle:auth-ip');
        });

        Route::post('/one_time_code', [AuthController::class, 'one_time_code'])->middleware('throttle:auth-ip');
        Route::post('/pick_school/list', [AuthController::class, 'pick_school_list'])->middleware('throttle:auth-ip');
        Route::post('/pick_school', [AuthController::class, 'pick_school'])->middleware('throttle:auth-ip');

        // Картинка аватара — без авторизации, её запрашивает <img>
        Route::get('/get_avatar/{file_name}', [AuthController::class, 'get_avatar']);

        Route::group(['middleware' => ['auth:sanctum']], function () {
            Route::get('/me', [AuthController::class, 'me']);
            Route::get('/my_schools', [AuthController::class, 'my_schools']);
            Route::post('/switch_school', [AuthController::class, 'switch_school'])->middleware('throttle:10,1');
            Route::post('/change_mode/{role_type_id}', [AuthController::class, 'change_mode']);
            Route::post('/change_language/{lang_tag}', [AuthController::class, 'change_language']);
            //Route::post('/change_theme/{theme_slug}', [AuthController::class, 'change_theme']);
            //Route::post('/change_location/{location_id}', [AuthController::class, 'change_location']);
            Route::post('/update', [AuthController::class, 'update_profile']);
            Route::post('/upload_avatar', [AuthController::class, 'upload_avatar']);
            Route::post('/delete_avatar', [AuthController::class, 'delete_avatar']);
            Route::post('/change_password', [AuthController::class, 'change_password'])->middleware('throttle:10,1');
            Route::post('/logout', [AuthController::class, 'logout']);
        });
    });

    Route::group([
        'prefix' => 'dashboard'
    ], function ($router) {
        Route::group(['middleware' => ['auth:sanctum']], function () {
            Route::get('/get', [DashboardController::class, 'get']);
            Route::post('/save_quiz_result', [DashboardController::class, 'save_quiz_result']);
        });
    });

    Route::group([
        'prefix' => 'locations'
    ], function ($router) {
        Route::get('/get', [LocationController::class, 'get']);
    });

    Route::group([
        'prefix' => 'media'
    ], function ($router) {

        Route::group(['middleware' => ['auth:sanctum']], function () {
            Route::get('/get_attributes', [MediaController::class, 'get_attributes']);
            Route::post('/get', [MediaController::class, 'get_files']);
            Route::post('/add', [MediaController::class, 'add_file'])->middleware('check_roles:17');
            Route::post('/replace/{file_id}', [MediaController::class, 'replace_file'])->middleware('check_roles:17');
            Route::post('/convert/{file_id}', [MediaController::class, 'convert_file'])->middleware('check_roles:17');

            Route::get('/get/file_info/{file_id}', [MediaController::class, 'get_file_info']);
            Route::get('/get_hls_video/{file_name}', [MediaController::class, 'get_hls_video']);
        });

        Route::get('/check_video/{file_name}', [MediaController::class, 'check_video']);

        Route::get('/get/{file_name}', [MediaController::class, 'get_file']);

        Route::get('/create_thumbnails', [MediaController::class, 'create_thumbnails']);
    });

    Route::group([
        'prefix' => 'school'
    ], function ($router) {
        Route::post('/get', [SchoolController::class, 'get_school'])->middleware('check_subdomain');
        Route::get('/get_schools_from_city/{location_id}', [SchoolController::class, 'get_schools_from_city']);
        Route::get('/get_logo/{logo_file}/{logo_variable}', [SchoolController::class, 'get_logo']);
        Route::get('/get_favicon/{school_id}/{file_name}', [SchoolController::class, 'get_favicon']);
        Route::post('/get_school_by_domain', [SchoolController::class, 'get_school_by_domain']);

        Route::group(['middleware' => ['auth:sanctum']], function () {
            Route::get('/get_attributes', [SchoolController::class, 'get_school_attributes']);
            Route::post('/set_attributes', [SchoolController::class, 'set_school_attributes']);
            Route::post('/update', [SchoolController::class, 'update']);
            Route::post('/update_domain', [SchoolController::class, 'update_domain']);
            Route::post('/upload_logo', [SchoolController::class, 'upload_logo']);
            Route::post('/delete_logo/{logo_variable}', [SchoolController::class, 'delete_logo']);
            Route::post('/upload_favicon', [SchoolController::class, 'upload_favicon']);
            Route::post('/delete_favicon', [SchoolController::class, 'delete_favicon']);
            // Скрыть курсы EasySpeak для школы
            Route::get('/platform_courses', [\App\Http\Controllers\SchoolCoursesController::class, 'get_platform_courses']);
            Route::post('/platform_courses', [\App\Http\Controllers\SchoolCoursesController::class, 'set_platform_courses']);
        });
    });

    // Уведомления в личном кабинете (колокольчик)
    Route::group([
        'prefix' => 'notifications',
        'middleware' => ['auth:sanctum'],
    ], function ($router) {
        Route::get('/get', [NotificationController::class, 'get']);
        Route::post('/read/{notification_id}', [NotificationController::class, 'read']);
        Route::post('/read_all', [NotificationController::class, 'read_all']);
    });

    Route::group([
        'prefix' => 'conferences'
    ], function ($router) {
        Route::group(['middleware' => ['auth:sanctum']], function () {
            Route::post('/create', [ConferenceController::class, 'create'])->middleware('check_roles:27');
            Route::post('/delete/{uuid}', [ConferenceController::class, 'delete']);
            Route::get('/get_attributes', [ConferenceController::class, 'get_attributes']);
            Route::get('/get_current_conferences', [ConferenceController::class, 'get_current_conferences']);
            Route::get('/live_status', [ConferenceController::class, 'live_status']);
            Route::get('/get_conference/{conference_id}', [ConferenceController::class, 'get_conference']);
            Route::get('/get_conference_tasks/{conference_id}', [ConferenceController::class, 'get_conference_tasks']);
            Route::post('/run_task/{conference_id}/{task_id}', [ConferenceController::class, 'run_task'])->middleware('course_access:view');
            // Сокет-сервер: кто подключился к уроку и может ли им управлять
            Route::get('/socket_role/{conference_id}', [ConferenceController::class, 'socket_role']);
            Route::post('/accept/{uuid}', [ConferenceController::class, 'accept']);
            Route::post('/save_settings', [ConferenceController::class, 'save_settings']);
        });
    });

    Route::group([
        'prefix' => 'schedule'
    ], function ($router) {
        Route::group(['middleware' => ['auth:sanctum']], function () {
            Route::get('/get_attributes', [ScheduleController::class, 'get_schedule_attributes']);
            Route::post('/get', [ScheduleController::class, 'get_schedule']);
            Route::post('/month_counts', [ScheduleController::class, 'get_month_counts']);
            Route::post('/update/{uuid}', [ScheduleController::class, 'update']);
        });
    });

    Route::group([
        'prefix' => 'users'
    ], function ($router) {
        Route::group(['middleware' => ['auth:sanctum']], function () {
            Route::post('/get', [UserController::class, 'get_users']);
            Route::get('/get/{user_id}', [UserController::class, 'get_user']);
            Route::get('/get_roles', [UserController::class, 'get_roles']);
            Route::get('/get_user_attributes', [UserController::class, 'get_user_attributes']);
            Route::post('/invite', [UserController::class, 'invite_user'])->middleware('check_roles:1'); 
            Route::post('/update', [UserController::class, 'update_user'])->middleware('check_roles:2');
        });
    });

    Route::group([
        'prefix' => 'groups'
    ], function ($router) {
        Route::group(['middleware' => ['auth:sanctum']], function () {
            Route::get('/get_group_attributes', [GroupController::class, 'get_group_attributes']);
            Route::post('/get', [GroupController::class, 'get_groups']);
            Route::post('/create', [GroupController::class, 'create'])->middleware('check_roles:3');
            Route::get('/get/{group_id}', [GroupController::class, 'get_group']);
            // Уроки уровня — для выбора «Начать с урока»
            Route::get('/level_lessons/{level_id}', [GroupController::class, 'level_lessons']);
            // Сводка успеваемости: строка на ученика
            Route::get('/summary/{group_id}', [\App\Http\Controllers\GroupSummaryController::class, 'get']);
            Route::post('/update/{group_id}', [GroupController::class, 'update'])->middleware('check_roles:4');
            Route::post('/save_payments', [GroupController::class, 'save_payments'])->middleware('check_roles:31');
            // Архив и удаление (роли проверяет GroupArchiveController)
            Route::post('/archive/{group_id}', [\App\Http\Controllers\GroupArchiveController::class, 'archive']);
            Route::post('/restore/{group_id}', [\App\Http\Controllers\GroupArchiveController::class, 'restore']);
            Route::post('/delete/{group_id}', [\App\Http\Controllers\GroupArchiveController::class, 'destroy']);
            // Ссылка-приглашение (роли проверяет GroupInvite::canManage)
            Route::post('/invite/{group_id}/refresh', [\App\Http\Controllers\GroupInviteController::class, 'refresh']);
            Route::post('/invite/{group_id}/disable', [\App\Http\Controllers\GroupInviteController::class, 'disable']);
            // Вошедший ученик присоединяется по ссылке
            Route::post('/invite_join/{token}', [\App\Http\Controllers\GroupInviteController::class, 'join'])->middleware('throttle:20,1');
        });

        // Без входа: что за группа в приглашении
        Route::get('/invite_info/{token}', [\App\Http\Controllers\GroupInviteController::class, 'info'])->middleware('throttle:60,1');
    });

    // Страница «Помощь»: пройденные пошаговые инструкции
    Route::group([
        'prefix' => 'onboarding',
        'middleware' => ['auth:sanctum'],
    ], function ($router) {
        Route::get('/get', [\App\Http\Controllers\OnboardingController::class, 'get']);
        Route::post('/mark', [\App\Http\Controllers\OnboardingController::class, 'mark']);
    });

    Route::group([
        'prefix' => 'operations'
    ], function ($router) {
        Route::group(['middleware' => ['auth:sanctum']], function () {
            Route::get('/get_operation_attributes', [OperationController::class, 'get_operation_attributes']);
            Route::post('/get', [OperationController::class, 'get_operations']);
            Route::get('/get/{user_operation_id}', [OperationController::class, 'get_operation']);
        });
    });

    // Урок с ИИ: бриф → план → создание черновика (AiLessonController).
    // Отдельная группа: под courses/ адреса перехватывал маршрут
    // courses/{course_slug}/{level_slug}/{section_id}
    Route::group([
        'prefix' => 'ai_lesson',
        'middleware' => ['auth:sanctum'],
    ], function ($router) {
        Route::get('/options/{section_id}', [\App\Http\Controllers\AiLessonController::class, 'options'])->middleware('course_access:edit');
        Route::get('/topics/{section_id}', [\App\Http\Controllers\AiLessonController::class, 'topics'])->middleware('course_access:edit')->middleware('throttle:20,1');
        Route::post('/plan/{section_id}',[\App\Http\Controllers\AiLessonController::class, 'plan'])->middleware('course_access:edit')->middleware('throttle:10,1');
        Route::post('/regenerate/{section_id}', [\App\Http\Controllers\AiLessonController::class, 'regenerate'])->middleware('course_access:edit')->middleware('throttle:20,1');
        Route::post('/generate/{section_id}', [\App\Http\Controllers\AiLessonController::class, 'generate'])->middleware('course_access:edit')->middleware('throttle:5,1');
        Route::get('/status/{uuid}', [\App\Http\Controllers\AiLessonController::class, 'status']);
    });

    Route::group([
        'prefix' => 'courses'
    ], function ($router) {
        Route::get('/get', [CourseController::class, 'get_courses']);
        Route::get('/get_levels_index/{course_slug}', [CourseController::class, 'get_levels']);
        Route::post('/send_request', [CourseController::class, 'send_request']);

        Route::group(['middleware' => ['auth:sanctum']], function () {
            // Создание и правка курсов и уровней (CourseManageController).
            // До общего /{course_slug}/{level_slug}/{section_id}, иначе он перехватит адреса
            // Скопировать урок / задание в свой курс (ContentCopyController)
            Route::get('/copy/targets', [\App\Http\Controllers\ContentCopyController::class, 'get_targets']);
            Route::post('/copy/lesson/{lesson_id}', [\App\Http\Controllers\ContentCopyController::class, 'copy_lesson'])->middleware('course_access:view');
            Route::post('/copy/task/{task_id}', [\App\Http\Controllers\ContentCopyController::class, 'copy_task'])->middleware('course_access:view');

            Route::get('/manage/form_attributes', [CourseManageController::class, 'get_form_attributes']);
            // Языки перевода курса для форм (по course_id / lesson_id / section_id)
            Route::get('/manage/content_langs', [CourseManageController::class, 'content_langs']);
            Route::post('/manage/create', [CourseManageController::class, 'create_course']);
            Route::get('/manage/{course_slug}', [CourseManageController::class, 'get_course_for_edit'])->middleware('course_access:edit');
            Route::post('/manage/{course_slug}/update', [CourseManageController::class, 'update_course'])->middleware('course_access:edit');
            // Перевод содержимого на новый язык курса (до /manage/{course_slug}/{level_slug})
            Route::post('/manage/{course_slug}/translate', [CourseManageController::class, 'translate_content'])->middleware('course_access:edit')->middleware('throttle:10,1');
            Route::get('/manage/{course_slug}/translate_status', [CourseManageController::class, 'translate_status'])->middleware('course_access:edit');
            Route::post('/manage/{course_slug}/add_level', [CourseManageController::class, 'add_level'])->middleware('course_access:edit');
            Route::post('/manage/{course_slug}/delete', [CourseManageController::class, 'delete_course'])->middleware('course_access:edit');
            Route::post('/manage/{course_slug}/publish', [CourseManageController::class, 'publish_course'])->middleware('course_access:edit');
            Route::post('/manage/{course_slug}/{level_slug}/delete', [CourseManageController::class, 'delete_level'])->middleware('course_access:edit');
            Route::get('/manage/{course_slug}/{level_slug}', [CourseManageController::class, 'get_level_for_edit'])->middleware('course_access:edit');
            Route::post('/manage/{course_slug}/{level_slug}/update', [CourseManageController::class, 'update_level'])->middleware('course_access:edit');
            Route::get('/get_levels/{course_slug}', [CourseController::class, 'get_levels'])->middleware('course_access:view');
            Route::get('/get_level/{course_slug}/{level_slug}', [CourseController::class, 'get_level'])->middleware('course_access:view');
            Route::get('/{course_slug}/{level_slug}/{section_id}', [CourseController::class, 'get_section'])->middleware('course_access:view');
            Route::get('/{course_slug}/{level_slug}/{section_id}/get_lesson/{lesson_id}', [CourseController::class, 'get_lesson'])->middleware('course_access:view');
            Route::get('/get_material_types', [CourseController::class, 'get_material_types']);
            Route::get('/get_lesson_types', [CourseController::class, 'get_lesson_types']);
            Route::get('/get_structure', [CourseController::class, 'get_courses_structure']);

            Route::get('/get_grade/{user_id}', [CourseController::class, 'get_grade']);
            Route::post('/get_level_grade', [CourseController::class, 'get_level_grade']);
            Route::post('/get_lesson_grade', [CourseController::class, 'get_lesson_grade']);

            Route::post('/{course_slug}/{level_slug}/add_section', [CourseController::class, 'add_section'])->middleware('check_roles:15')->middleware('course_access:edit');
            Route::post('/{course_slug}/{level_slug}/{section_id}/add_lesson', [CourseController::class, 'add_lesson'])->middleware('check_roles:7')->middleware('course_access:edit');
            Route::post('/add_material/{lesson_id}', [CourseController::class, 'add_material'])->middleware('check_roles:17')->middleware('course_access:edit');
            Route::post('/publish_lesson/{lesson_id}', [CourseController::class, 'publish_lesson'])->middleware('check_roles:7')->middleware('course_access:edit');
            Route::post('/update_lesson/{lesson_id}', [CourseController::class, 'update_lesson'])->middleware('check_roles:7')->middleware('course_access:edit');
            Route::post('/delete_lesson/{lesson_id}', [CourseController::class, 'delete_lesson'])->middleware('course_access:edit');

            Route::post('/edit_material/{lesson_id}/{lesson_material_id}', [CourseController::class, 'edit_material'])->middleware('check_roles:24')->middleware('course_access:edit');
            Route::post('/order_materials/{lesson_id}', [CourseController::class, 'order_materials'])->middleware('check_roles:20')->middleware('course_access:edit');
            Route::post('/delete_material/{lesson_id}/{lesson_material_id}', [CourseController::class, 'delete_material'])->middleware('check_roles:23')->middleware('course_access:edit');

            Route::post('/promo/find', [CourseController::class, 'find_promo_code']);
        });
    });

    Route::group([
        'prefix' => 'dictionary'
    ], function ($router) {
        Route::group(['middleware' => ['auth:sanctum']], function () {
            Route::get('/get_dictionary_attributes', [DictionaryController::class, 'get_dictionary_attributes']);
            Route::post('/get', [DictionaryController::class, 'get_words']);
            Route::get('/get/{word_id}', [DictionaryController::class, 'get_word'])->middleware('course_access:view');
            Route::post('/add', [DictionaryController::class, 'add'])->middleware('check_roles:9')->middleware('course_access:edit');
            Route::post('/update/{word_id}', [DictionaryController::class, 'update'])->middleware('check_roles:10')->middleware('course_access:edit');
            // Картинка к слову от ИИ (предпросмотр в форме слова)
            Route::post('/generate_image', [DictionaryController::class, 'generate_image'])->middleware('check_roles:9,10')->middleware('course_access:edit')->middleware('throttle:20,1');

            Route::post('/add_lesson_dictionary/{lesson_id}', [DictionaryController::class, 'add_lesson_dictionary'])->middleware('check_roles:13')->middleware('course_access:edit');
            Route::get('/get_lesson_dictionary/{lesson_id}', [DictionaryController::class, 'get_lesson_dictionary'])->middleware('course_access:view');
        });
    });

    Route::group([
        'prefix' => 'sentences'
    ], function ($router) {
        Route::group(['middleware' => ['auth:sanctum']], function () {
            Route::get('/get_sentence_attributes', [SentenceController::class, 'get_sentence_attributes']);
            Route::post('/get', [SentenceController::class, 'get_sentences']);
            Route::get('/get/{sentence_id}', [SentenceController::class, 'get_sentence'])->middleware('course_access:view');
            Route::post('/add', [SentenceController::class, 'add'])->middleware('check_roles:11')->middleware('course_access:edit');
            Route::post('/update/{sentence_id}', [SentenceController::class, 'update'])->middleware('check_roles:12')->middleware('course_access:edit');
        });
    });

    Route::group([
        'prefix' => 'tasks'
    ], function ($router) {
        Route::group(['middleware' => ['auth:sanctum']], function () {
            Route::get('/get_task_attributes', [TaskController::class, 'get_task_attributes']);
            Route::get('/get_lesson_tasks/{lesson_id}', [TaskController::class, 'get_lesson_tasks'])->middleware('course_access:view');
            Route::post('/order/{lesson_id}', [TaskController::class, 'order'])->middleware('check_roles:19')->middleware('course_access:edit');
            Route::post('/delete_task/{lesson_id}/{task_id}', [TaskController::class, 'delete_task'])->middleware('check_roles:22')->middleware('course_access:edit');
            Route::post('/save_result/{task_id}', [TaskController::class, 'save_task_result'])->middleware('check_roles:25')->middleware('course_access:view');
            Route::post('/change_result/{completed_task_id}', [TaskController::class, 'change_task_result'])->middleware('check_roles:26');
            Route::post('/check_answers/{task_id}', [TaskController::class, 'check_answers'])->middleware('check_roles:25')->middleware('course_access:view');
            Route::post('/get_task_results', [TaskController::class, 'get_task_results']);

            Route::post('/create/missing_letters/{lesson_id}', [TaskController::class, 'create_missing_letters_task'])->middleware('check_roles:13')->middleware('course_access:edit');
            Route::post('/edit/missing_letters/{task_id}', [TaskController::class, 'edit_missing_letters_task'])->middleware('check_roles:14')->middleware('course_access:edit');
            Route::get('/get/missing_letters/{task_id}', [TaskController::class, 'get_missing_letters_task'])->middleware('course_access:view');

            Route::post('/create/match_words_by_pictures/{lesson_id}', [TaskController::class, 'create_match_words_by_pictures_task'])->middleware('check_roles:13')->middleware('course_access:edit');
            Route::post('/edit/match_words_by_pictures/{task_id}', [TaskController::class, 'edit_match_words_by_pictures_task'])->middleware('check_roles:14')->middleware('course_access:edit');
            Route::get('/get/match_words_by_pictures/{task_id}', [TaskController::class, 'get_match_words_by_pictures_task'])->middleware('course_access:view');

            Route::post('/create/form_a_sentence_out_of_the_words/{lesson_id}', [TaskController::class, 'create_form_a_sentence_out_of_the_words_task'])->middleware('check_roles:13')->middleware('course_access:edit');
            Route::post('/edit/form_a_sentence_out_of_the_words/{task_id}', [TaskController::class, 'edit_form_a_sentence_out_of_the_words_task'])->middleware('check_roles:14')->middleware('course_access:edit');
            Route::get('/get/form_a_sentence_out_of_the_words/{task_id}', [TaskController::class, 'get_form_a_sentence_out_of_the_words_task'])->middleware('course_access:view');

            Route::post('/create/learning_words/{lesson_id}', [TaskController::class, 'create_learning_words_task'])->middleware('check_roles:13')->middleware('course_access:edit');
            Route::post('/edit/learning_words/{task_id}', [TaskController::class, 'edit_learning_words_task'])->middleware('check_roles:14')->middleware('course_access:edit');
            Route::get('/get/learning_words/{task_id}', [TaskController::class, 'get_learning_words_task'])->middleware('course_access:view');

            Route::post('/create/form_a_word_out_of_the_letters/{lesson_id}', [TaskController::class, 'create_form_a_word_out_of_the_letters_task'])->middleware('check_roles:13')->middleware('course_access:edit');
            Route::post('/edit/form_a_word_out_of_the_letters/{task_id}', [TaskController::class, 'edit_form_a_word_out_of_the_letters_task'])->middleware('check_roles:14')->middleware('course_access:edit');
            Route::get('/get/form_a_word_out_of_the_letters/{task_id}', [TaskController::class, 'get_form_a_word_out_of_the_letters_task'])->middleware('course_access:view');

            Route::post('/create/fill_in_the_blanks_in_the_sentence/{lesson_id}', [TaskController::class, 'create_fill_in_the_blanks_in_the_sentence_task'])->middleware('check_roles:13')->middleware('course_access:edit');
            Route::post('/edit/fill_in_the_blanks_in_the_sentence/{task_id}', [TaskController::class, 'edit_fill_in_the_blanks_in_the_sentence_task'])->middleware('check_roles:14')->middleware('course_access:edit');
            Route::get('/get/fill_in_the_blanks_in_the_sentence/{task_id}', [TaskController::class, 'get_fill_in_the_blanks_in_the_sentence_task'])->middleware('course_access:view');

            Route::post('create/match_same_words/{lesson_id}', [TaskController::class, 'create_match_same_words_task'])->middleware('check_roles:13')->middleware('course_access:edit');
            Route::post('edit/match_same_words/{task_id}', [TaskController::class, 'edit_match_same_words_task'])->middleware('check_roles:14')->middleware('course_access:edit');
            Route::get('get/match_same_words/{task_id}', [TaskController::class, 'get_match_same_words_task'])->middleware('course_access:view');

            Route::post('/create/find_an_extra_word/{lesson_id}', [TaskController::class, 'create_find_an_extra_word_task'])->middleware('check_roles:13')->middleware('course_access:edit');
            Route::post('/edit/find_an_extra_word/{task_id}', [TaskController::class, 'edit_find_an_extra_word_task'])->middleware('check_roles:14')->middleware('course_access:edit');
            Route::get('/get/find_an_extra_word/{task_id}', [TaskController::class, 'get_find_an_extra_word_task'])->middleware('course_access:view');

            Route::post('/create/right_or_wrong/{lesson_id}', [TaskController::class, 'create_right_or_wrong_task'])->middleware('check_roles:13')->middleware('course_access:edit');
            Route::post('/edit/right_or_wrong/{task_id}', [TaskController::class, 'edit_right_or_wrong_task'])->middleware('check_roles:14')->middleware('course_access:edit');
            Route::get('/get/right_or_wrong/{task_id}', [TaskController::class, 'get_right_or_wrong_task'])->middleware('course_access:view');

            Route::post('/create/match_sentences_with_materials/{lesson_id}', [TaskController::class, 'create_match_sentences_with_materials_task'])->middleware('check_roles:13')->middleware('course_access:edit');
            Route::post('/edit/match_sentences_with_materials/{task_id}', [TaskController::class, 'edit_match_sentences_with_materials_task'])->middleware('check_roles:14')->middleware('course_access:edit');
            Route::get('/get/match_sentences_with_materials/{task_id}', [TaskController::class, 'get_match_sentences_with_materials_task'])->middleware('course_access:view');

            Route::post('/create/find_the_stressed_syllable/{lesson_id}', [TaskController::class, 'create_find_the_stressed_syllable_task'])->middleware('check_roles:13')->middleware('course_access:edit');
            Route::post('/edit/find_the_stressed_syllable/{task_id}', [TaskController::class, 'edit_find_the_stressed_syllable_task'])->middleware('check_roles:14')->middleware('course_access:edit');
            Route::get('/get/find_the_stressed_syllable/{task_id}', [TaskController::class, 'get_find_the_stressed_syllable_task'])->middleware('course_access:view');

            Route::post('/create/answer_the_questions/{lesson_id}', [TaskController::class, 'create_answer_the_questions_task'])->middleware('check_roles:13')->middleware('course_access:edit');
            Route::post('/edit/answer_the_questions/{task_id}', [TaskController::class, 'edit_answer_the_questions_task'])->middleware('check_roles:14')->middleware('course_access:edit');
            Route::get('/get/answer_the_questions/{task_id}', [TaskController::class, 'get_answer_the_questions_task'])->middleware('course_access:view');

            Route::post('/create/pronunciation_check/{lesson_id}', [TaskController::class, 'create_pronunciation_check_task'])->middleware('check_roles:13')->middleware('course_access:edit');
            Route::post('/edit/pronunciation_check/{task_id}', [TaskController::class, 'edit_pronunciation_check_task'])->middleware('check_roles:14')->middleware('course_access:edit');
            Route::get('/get/pronunciation_check/{task_id}', [TaskController::class, 'get_pronunciation_check_task'])->middleware('course_access:view');

            Route::post('/create/choose_the_right_answer/{lesson_id}', [TaskController::class, 'create_choose_the_right_answer_task'])->middleware('check_roles:13')->middleware('course_access:edit');
            Route::post('/edit/choose_the_right_answer/{task_id}', [TaskController::class, 'edit_choose_the_right_answer_task'])->middleware('check_roles:14')->middleware('course_access:edit');
            Route::get('/get/choose_the_right_answer/{task_id}', [TaskController::class, 'get_choose_the_right_answer_task'])->middleware('course_access:view');

            // Route::get('/get/{sentence_id}', [SentenceController::class, 'get_sentence']);
            // Route::post('/add', [SentenceController::class, 'add'])->middleware('check_roles:11');
            // Route::post('/update/{sentence_id}', [SentenceController::class, 'update'])->middleware('check_roles:12');
        });
    });

    // Расходы на ИИ по школам и функциям (суперадмин)
    Route::group([
        'prefix' => 'ai_usage',
        'middleware' => ['auth:sanctum'],
    ], function ($router) {
        Route::get('/summary', [AiUsageController::class, 'summary']);
    });

    Route::group([
        'prefix' => 'payment'
    ], function ($router) {
        Route::group(['middleware' => ['auth:sanctum']], function () {
            Route::get('/get_attributes', [PaymentController::class, 'get_attributes']);
            Route::post('/get_payments', [PaymentController::class, 'get_payments']);
            Route::get('/get_payments_summary', [PaymentController::class, 'get_payments_summary']);
            Route::post('/school/handle', [PaymentController::class, 'school_handle']);
            Route::post('/lesson/handle', [PaymentController::class, 'lesson_handle']);
            Route::post('/course_level/handle', [PaymentController::class, 'level_handle']);
            Route::post('/accept_payment/{payment_id}', [PaymentController::class, 'accept_payment'])->middleware('check_roles:30');
        });

        Route::post('/tiptop/handle3ds', [PaymentController::class, 'tiptop_handle3ds']);
        Route::post('/tiptop/handle3ds/learner', [PaymentController::class, 'tiptop_handle3ds_learner']);
        Route::post('/tiptop/handle3ds/level', [PaymentController::class, 'tiptop_handle3ds_level']);
        Route::post('/tiptop/check', [PaymentController::class, 'tiptop_check']);
    });

    Route::group([
        'prefix' => 'material'
    ], function ($router) {
        Route::group(['middleware' => ['auth:sanctum']], function () {
            Route::get('/get_chat/{lesson_material_id}', [MaterialController::class, 'get_chat'])->middleware('course_access:view');
            Route::post('/clear_chat/{lesson_material_id}', [MaterialController::class, 'clear_chat'])->middleware('course_access:view');
            Route::post('/explain', [MaterialController::class, 'explain']);
            Route::post('/feedback/{uuid}', [MaterialController::class, 'feedback']);
        });

        Route::get('/audio_explain/{uuid}', [MaterialController::class, 'audio_explain']);
    });

    Route::group([
        'prefix' => 'speaking'
    ], function ($router) {
        Route::group(['middleware' => ['auth:sanctum']], function () {
            Route::get('/languages', [SpeakingController::class, 'languages']);
            Route::get('/get_chat', [SpeakingController::class, 'get_chat']);
            Route::post('/clear_chat', [SpeakingController::class, 'clear_chat']);
            Route::post('/explain', [SpeakingController::class, 'explain']);
            Route::post('/feedback/{uuid}', [SpeakingController::class, 'feedback']);
        });

        Route::get('/audio_explain/{uuid}', [SpeakingController::class, 'audio_explain']);
    });

    Route::group([
        'prefix' => 'openai'
    ], function ($router) {
        Route::group(['middleware' => ['auth:sanctum']], function () {
            Route::get('/translate', [TranslateController::class, 'translate']);
            Route::post('/stt', [SpeechToTextController::class, 'stt']);
        });
    });

    Route::group([
        'prefix' => 'elevenlabs'
    ], function ($router) {
        Route::group(['middleware' => ['auth:sanctum']], function () {
            Route::get('/list_voices', [TextToSpeechController::class, 'list_voices']);
            Route::get('/list_models', [TextToSpeechController::class, 'list_models']);
            Route::get('/tts', [TextToSpeechController::class, 'tts']);
        });
    });

    Route::group([
        'prefix' => 'telegram'
    ], function ($router) {
        Route::post('/webhook', [TelegramWebhookController::class, 'handle']);

        Route::group(['middleware' => ['auth:sanctum']], function () {
            Route::get('/get/{token}', [TelegramWebhookController::class, 'get_account']);
            Route::post('/connect/{token}', [TelegramWebhookController::class, 'connect']);
            Route::post('/disconnect', [TelegramWebhookController::class, 'disconnect']);
        });
    });

    // Route::group([
    //     'prefix' => 'set'
    // ], function ($router) {
    //         Route::get('/set_task_progress', [TaskController::class, 'set_task_progress']);
    //         Route::get('/set_free_lessons', [GroupController::class, 'set_free_lessons']);
    //         Route::get('/set_lesson_progress', [TaskController::class, 'set_lesson_progress']);
    // });
});