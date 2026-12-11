<?php

return [
    'wrong_current_password' => 'Ағымдағы құпиясөз қате',
    /*
    |--------------------------------------------------------------------------
    | Authentication Language Lines
    |--------------------------------------------------------------------------
    |
    | The following language lines are used during authentication for various
    | messages that we need to display to the user. You are free to modify
    | these language lines according to your application's requirements.
    |
    */
    'failed'   => 'E-Mail немесе құпиясөз қате енгізілді.',
    'banned' => 'Сіздің аккаунтыңыз бұғатталды.',
    'not_found' => 'Мұндай E-Mail бұл мектепте табылмады.',
    'school_not_found' => 'Мұндай домендік атаумен мектеп табылмады.',
    'already_been_invited' => 'Мұндай эл-поштасы бар қолданушы бұрын осы курсқа шақырылды',
    'wrong_recovery_code' => 'Құпиясөзді қалпына келтіру коды қате енгізілді.',
    'password_was_previously_restored' => 'Осы код бойынша құпиясөз бұрын қалпына келтірілген.',
    'user_already_exists' => 'Мұндай E-Mail бар пайдаланушы осы мектепте тіркелген.',
    'section_already_exists' => 'Мұндай аты бар бөлім бұл деңгейде тіркелген.',
    'throttle' => 'Кіру әрекеті тым көп болды. :seconds секундтан соң қайталап көріңіз.',
    'remove_at_least_one_letter_in_each_word' => 'Әр сөзден кем дегенде бір әріпті алып тастауыңыз қажет.',
    'divide_each_word_into_syllables' => 'Әр сөзді буынға бөліп шығыңыз.',
    'specify_one_of_the_syllables_as_the_stress_in_each_word' => 'Әр сөздегі бір буынға басып, оны екпінді буын ретінде белгілеңіз.',
    'you_cannot_delete_all_the_letters_in_a_word' => 'Бір сөздегі барлық әріптерді өшіруге болмайды.',
    'remove_one_word_in_each_sentence' => 'Әр сөйлемнен бір сөзді алып тастауыңыз қажет.',
    'you_must_add_two_or_more_options_of_the_missing_words_for_each_sentence' => 'Әр сөйлем үшін жетіспейтін сөздердің екі немесе одан да көп нұсқаларын қосу қажет.',
    'you_cannot_remove_a_word_with_one_letter' => 'Сөзде бір әріптен кем болмауы қажет',
    'add_materials_in_each_sentence' => 'Әр сөйлемге материал қосуыңыз қажет.',
    'you_are_not_a_member_of_group' => 'Сіз бұл топтың мүшесі емессіз. Топ әкімшісімен хабарласып, қолжетімділікті сұрауыңыз қажет.',
    'rate_the_unverified_answers' => 'Тексерілмеген жауаптарды "Дұрыс" немесе "Дұрыс емес" деп бағалауыңыз қажет.',
    'please_comment_on_all_incorrect_answers' => 'Барлық дұрыс емес жауаптарға пікір қалдыруыңыз қажет.',
    'conference_has_already_ended' => 'Конференцияның уақыты бітті.',
    'conference_has_not_started_yet' => 'Конференцияның басталуы күтілуде...',
    'date_should_be_no_earlier_or_no_later_than_two_days' => 'Екі күннен ерте немесе кеш болмауы керек.',
    'choose_a_voice' => 'Аудио файлды жасау үшін дауысты таңдаңыз.',
    'wrong_google_code' => 'Google-дан келген код жарамсыз немесе мерзімі өтіп кетті. Кіру әрекетін тағы бір рет қайталап көріңіз.',
    'telegram' => [
        'description' => 'Telegram арқылы кіру үшін төмендегі батырманы басыңыз',
        'button'      => 'Telegram арқылы кіру',
        'script_error' => 'Telegram API әлі жүктелген жоқ, кейінірек қайталап көріңіз'
    ],
    'task_type_not_for_language' => 'Бұл тапсырма түрі курстың үйренетін тіліне сәйкес келмейді.',
    'group_is_archived' => 'Топ мұрағатта. Оны өзгерту үшін алдымен топты мұрағаттан қайтарыңыз.',
    'domain_format' => 'Тек латын әріптері мен сандар, әріптен басталады.',
    'domain_taken' => 'Бұл мекенжай бос емес.',
    'pick_expired' => 'Мектепті таңдау уақыты өтіп кетті. Қайта кіріңіз.',
    'wrong_password' => 'Құпиясөз қате.',
    'email_not_found' => 'Мұндай E-Mail мекенжайы бар пайдаланушы табылмады.',
    // Топқа шақыру сілтемесі
    'invite_invalid' => 'Шақыру жарамсыз: сілтеме өшірілген немесе жаңартылған. Мектептен жаңасын сұраңыз.',
    'invite_not_learner' => 'Топқа сілтеме арқылы тек оқушы қосыла алады.',
    'invite_other_group' => 'Сіз бұл деңгейде «:group» тобында оқып жатырсыз.',
    'ai_lesson_plan_failed' => 'ЖИ сабақ жоспарын құра алмады. Қайталап көріңіз немесе тақырыпты өзгертіңіз.',
    'ai_lesson_failed' => 'Сабақты жасау мүмкін болмады. Қайталап көріңіз: жасалған бөлігі сабақ жобасында қалды.',
    'image_generation_failed' => 'Суретті салу мүмкін болмады. Қайталап көріңіз.',
    'ai_lesson_limit_reached' => 'Осы айға ЖИ сабақтарының лимиті таусылды (:total ішінен :used). Ол :date жаңарады. Көбірек сабақ жасау үшін жоғары тарифке өтіңіз.',
    'ai_daily_limit' => 'Бүгін ЖИ-ге сұраныс тым көп болды. Ертең қайталап көріңіз.',
];