<?php

return [
    'today' => 'Bugun',
    'tomorrow' => 'Ertaga',
    'yesterday' => 'Kecha',
    'bot' => [
        'welcome' => 'Sizni EasySpeak boti kutib oladi! 👋',
        'connect_title' => '🔗 Ulash',
        'connect_description' => 'Bildirishnomalarni olish va botdan foydalanish uchun, iltimos, Telegram\'ni akkauntingizga ulang 👇',
        'connect_congrat' => '👏 :name tabriklaymiz! Siz Telegram-akkauntingizni botimizga uladingiz, davom etish uchun "Menyu" tugmasini bosing 👇',
        'disconnect' => '🛑 Akkauntni Telegram botdan uzish',
        'disconnect_confirm' => 'Bot uzilgandan keyin siz darslar va muhim yangilanishlar haqidagi bildirishnomalarni endi olmaysiz. Zarurat bo\'lsa, botni istalgan vaqtda qayta ulashingiz mumkin. Davom etilsinmi?',
        'disconnect_title' => ':name, sizga shuni ma\'lum qilamizki, Telegram-akkauntingiz bizning botimizdan uzildi.',
        'my_progress' => '📊 Daraja bo\'yicha mening progressim',
        'my_schedule' => '📅 Darslar jadvali',
        'buttons' => [
            'menu' => '☰ Menyu',
            'disconnect' => [
                'confirm' => '✅ Ha, davom etish',
                'decline' => '❌ Yo\'q, qolish',
            ],
            'conference' => [
                'confirm' => '✅ Tasdiqlayman',
                'decline' => '❌ Qatnasha olmayman',
            ],
        ],
        'settings' => [
            'title' => '⚙️ Sozlamalar',
            'select_title' => '👇 Sozlamalarni tanlang',
            'language' => [
                'title' => '🌐 Tilni almashtirish',
                'select_title' => '👇 Tilni tanlang',
                'after_select_title' => '✅ Siz rus tilini tanladingiz',
            ],
        ],
        'conference' => [
            'link' => '🔗 O\'tish',
            'your_link' => 'Konferensiyaga kirish havolasi',
            'reminder' => [
                'day' => [
                    'learner' => '👋 Salom :name
⏰ Ertaga soat :time da dars bor
📘 Dars nomi: :lesson
Darsdagi ishtirokingizni tasdiqlaysizmi?',
                    'mentor' => '👋 Salom :name
⏰ Ertaga soat :time da dars bor
📘 Dars nomi: :lesson',
                ],
                'hour' => '👋 Salom :name
⏰ Dars aynan bir soatdan keyin boshlanadi
📘 Dars nomi: :lesson
🔗 Havola dars boshlanishidan 5 daqiqa oldin yuboriladi.',
                'now' => '📘 :name, dars boshlanishiga :time daqiqa qoldi. Darsga havola orqali o\'tishingiz mumkin.👇',
            ],
            'accept' => [
                'moderator' => 'Salom :moderator_name! O\'quvchi :learner_name konferensiyadagi ishtirokini tasdiqladi. 
⏰ Boshlanish vaqti: :start_time
📘 Konferensiya mavzusi: :lesson_name
🔗 Konferensiyada qatnashish havolasi: :conf_url',
                'learner' => 'Salom :learner_name! Siz konferensiyadagi ishtirokingizni tasdiqladingiz. 
⏰ Boshlanish vaqti: :start_time
📘 Konferensiya mavzusi: :lesson_name
🔗 Konferensiyada qatnashish havolasi: :conf_url',
            ],
            'confirm' => '✅ O\'quvchi :learner_name darsdagi ishtirokini tasdiqlaydi. 
⏰ Dars boshlanishi: :time
📘 Dars nomi: :lesson',
            'decline' => '🛑 O\'quvchi :learner_name :time da bo\'lib o\'tadigan darsda qatnasha olmasligini ma\'lum qilmoqda',
            'your_answer_is_accepted' => 'Javobingiz qabul qilindi. Rahmat! 🙏',
            'signed_up' => 'O\'quvchini konferensiyaga yozish',
            'signed_up_for_moderator' => 'O\'quvchi :name konferensiyaga yozildi.',
            'subject' => 'Konferensiya mavzusi',
            'start_time' => 'Konferensiya boshlanish sanasi va vaqti',
            'moderator' => 'O\'qituvchi',
        ],
        'schedule' => [
            'title' => '📅 Mana sizga bir oy oldinga darslar jadvali:',
            'no_lessons_title' => '🕵🏻 Hozircha yaqin kunlarga hech qanday dars rejalashtirilmagan.',
        ],
    ],
    'quiz' => [
        'indicate' => 'Kamida bitta javobni to\'g\'ri deb ko\'rsating',
        'one' => 'Javob variantlaridan biri noto\'g\'ri bo\'lishi kerak',
    ],
];
