<?php

/*
 * Изучаемые языки курсов: код ISO 639-1 => описание.
 *
 *   ru / kk        — название на языках интерфейса
 *   en             — название по-английски (для подсказок ИИ)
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
    'en' => ['ru' => 'Английский', 'kk' => 'Ағылшын тілі', 'en' => 'English',
        'transcription' => 'British IPA transcription', 'spaced' => true, 'alphabetic' => true, 'stress' => true, 'rtl' => false],
    'ru' => ['ru' => 'Русский', 'kk' => 'Орыс тілі', 'en' => 'Russian',
        'transcription' => 'IPA transcription', 'spaced' => true, 'alphabetic' => true, 'stress' => true, 'rtl' => false],
    'kk' => ['ru' => 'Казахский', 'kk' => 'Қазақ тілі', 'en' => 'Kazakh',
        'transcription' => 'IPA transcription', 'spaced' => true, 'alphabetic' => true, 'stress' => true, 'rtl' => false],
    'zh' => ['ru' => 'Китайский', 'kk' => 'Қытай тілі', 'en' => 'Chinese (Mandarin)',
        'transcription' => 'pinyin with tone marks', 'spaced' => false, 'alphabetic' => false, 'stress' => false, 'rtl' => false],
    'ko' => ['ru' => 'Корейский', 'kk' => 'Корей тілі', 'en' => 'Korean',
        'transcription' => 'Revised Romanization of Korean', 'spaced' => true, 'alphabetic' => false, 'stress' => false, 'rtl' => false],
    'ja' => ['ru' => 'Японский', 'kk' => 'Жапон тілі', 'en' => 'Japanese',
        'transcription' => 'Hepburn romaji', 'spaced' => false, 'alphabetic' => false, 'stress' => false, 'rtl' => false],
    'tr' => ['ru' => 'Турецкий', 'kk' => 'Түрік тілі', 'en' => 'Turkish',
        'transcription' => 'IPA transcription', 'spaced' => true, 'alphabetic' => true, 'stress' => true, 'rtl' => false],
    'de' => ['ru' => 'Немецкий', 'kk' => 'Неміс тілі', 'en' => 'German',
        'transcription' => 'IPA transcription', 'spaced' => true, 'alphabetic' => true, 'stress' => true, 'rtl' => false],
    'fr' => ['ru' => 'Французский', 'kk' => 'Француз тілі', 'en' => 'French',
        'transcription' => 'IPA transcription', 'spaced' => true, 'alphabetic' => true, 'stress' => true, 'rtl' => false],
    'es' => ['ru' => 'Испанский', 'kk' => 'Испан тілі', 'en' => 'Spanish',
        'transcription' => 'IPA transcription', 'spaced' => true, 'alphabetic' => true, 'stress' => true, 'rtl' => false],
    'it' => ['ru' => 'Итальянский', 'kk' => 'Итальян тілі', 'en' => 'Italian',
        'transcription' => 'IPA transcription', 'spaced' => true, 'alphabetic' => true, 'stress' => true, 'rtl' => false],
    'ar' => ['ru' => 'Арабский', 'kk' => 'Араб тілі', 'en' => 'Arabic (Modern Standard)',
        'transcription' => 'IPA transcription', 'spaced' => true, 'alphabetic' => false, 'stress' => false, 'rtl' => true],
];
