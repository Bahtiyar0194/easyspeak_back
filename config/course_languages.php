<?php

/*
 * Изучаемые языки курсов: код ISO 639-1 => описание.
 *
 *   ru / kk / uz / ky — название на языках интерфейса (en — ниже)
 *   en             — название по-английски (для подсказок ИИ и интерфейса на английском)
 *   transcription  — какую транскрипцию делать словам и фразам
 *   spaced         — слова во фразе разделены пробелами (задания «составьте
 *                    предложение», «заполните пропуски», «лишнее слово»)
 *   alphabetic     — слово состоит из отдельных букв (задания на буквы)
 *   stress         — есть словесное ударение (задание «ударный слог»)
 *   rtl            — письмо справа налево
 *
 * Добавить язык — дописать строку здесь
 */
return [
    'en' => ['ru' => 'Английский', 'kk' => 'Ағылшын тілі', 'uz' => "Ingliz tili", 'ky' => 'Англис тили', 'en' => 'English',
        'transcription' => 'British IPA transcription', 'spaced' => true, 'alphabetic' => true, 'stress' => true, 'rtl' => false],
    'ru' => ['ru' => 'Русский', 'kk' => 'Орыс тілі', 'uz' => "Rus tili", 'ky' => 'Орус тили', 'en' => 'Russian',
        'transcription' => 'IPA transcription', 'spaced' => true, 'alphabetic' => true, 'stress' => true, 'rtl' => false],
    'kk' => ['ru' => 'Казахский', 'kk' => 'Қазақ тілі', 'uz' => "Qozoq tili", 'ky' => 'Казак тили', 'en' => 'Kazakh',
        'transcription' => 'IPA transcription', 'spaced' => true, 'alphabetic' => true, 'stress' => true, 'rtl' => false],
    'zh' => ['ru' => 'Китайский', 'kk' => 'Қытай тілі', 'uz' => "Xitoy tili", 'ky' => 'Кытай тили', 'en' => 'Chinese (Mandarin)',
        'transcription' => 'pinyin with tone marks', 'spaced' => false, 'alphabetic' => false, 'stress' => false, 'rtl' => false],
    'ko' => ['ru' => 'Корейский', 'kk' => 'Корей тілі', 'uz' => "Koreys tili", 'ky' => 'Корей тили', 'en' => 'Korean',
        'transcription' => 'Revised Romanization of Korean', 'spaced' => true, 'alphabetic' => false, 'stress' => false, 'rtl' => false],
    'ja' => ['ru' => 'Японский', 'kk' => 'Жапон тілі', 'uz' => "Yapon tili", 'ky' => 'Жапон тили', 'en' => 'Japanese',
        'transcription' => 'Hepburn romaji', 'spaced' => false, 'alphabetic' => false, 'stress' => false, 'rtl' => false],
    'tr' => ['ru' => 'Турецкий', 'kk' => 'Түрік тілі', 'uz' => "Turk tili", 'ky' => 'Түрк тили', 'en' => 'Turkish',
        'transcription' => 'IPA transcription', 'spaced' => true, 'alphabetic' => true, 'stress' => true, 'rtl' => false],
    'de' => ['ru' => 'Немецкий', 'kk' => 'Неміс тілі', 'uz' => "Nemis tili", 'ky' => 'Немис тили', 'en' => 'German',
        'transcription' => 'IPA transcription', 'spaced' => true, 'alphabetic' => true, 'stress' => true, 'rtl' => false],
    'fr' => ['ru' => 'Французский', 'kk' => 'Француз тілі', 'uz' => "Fransuz tili", 'ky' => 'Француз тили', 'en' => 'French',
        'transcription' => 'IPA transcription', 'spaced' => true, 'alphabetic' => true, 'stress' => true, 'rtl' => false],
    'es' => ['ru' => 'Испанский', 'kk' => 'Испан тілі', 'uz' => "Ispan tili", 'ky' => 'Испан тили', 'en' => 'Spanish',
        'transcription' => 'IPA transcription', 'spaced' => true, 'alphabetic' => true, 'stress' => true, 'rtl' => false],
    'it' => ['ru' => 'Итальянский', 'kk' => 'Итальян тілі', 'uz' => "Italyan tili", 'ky' => 'Италия тили', 'en' => 'Italian',
        'transcription' => 'IPA transcription', 'spaced' => true, 'alphabetic' => true, 'stress' => true, 'rtl' => false],
    'ar' => ['ru' => 'Арабский', 'kk' => 'Араб тілі', 'uz' => "Arab tili", 'ky' => 'Араб тили', 'en' => 'Arabic (Modern Standard)',
        'transcription' => 'IPA transcription', 'spaced' => true, 'alphabetic' => false, 'stress' => false, 'rtl' => true],
];
