<?php

return [
    'today' => 'Today',
    'tomorrow' => 'Tomorrow',
    'yesterday' => 'Yesterday',
    'bot' => [
        'welcome' => 'Welcome from the EasySpeak bot! 👋',
        'connect_title' => '🔗 Connect',
        'connect_description' => 'To receive notifications and use the bot, please connect Telegram to your account 👇',
        'connect_congrat' => '👏 :name congratulations! You connected your Telegram account to our bot. To continue, press the "Menu" button 👇',
        'disconnect' => '🛑 Disconnect account from Telegram bot',
        'disconnect_confirm' => 'After disconnecting the bot, you will stop receiving notifications about lessons and important updates. If needed, you can reconnect the bot again at any time. Continue?',
        'disconnect_title' => ':name, we want to let you know that your Telegram account has been disconnected from our bot.',
        'my_progress' => '📊 My level progress',
        'my_schedule' => '📅 Lesson schedule',
        'buttons' => [
            'menu' => '☰ Menu',
            'disconnect' => [
                'confirm' => '✅ Yes, continue',
                'decline' => '❌ No, stay',
            ],
            'conference' => [
                'confirm' => '✅ Confirm',
                'decline' => '❌ I can\'t attend',
            ],
        ],
        'settings' => [
            'title' => '⚙️ Settings',
            'select_title' => '👇 Select settings',
            'language' => [
                'title' => '🌐 Change language',
                'select_title' => '👇 Select a language',
                'after_select_title' => '✅ You selected Russian',
            ],
        ],
        'conference' => [
            'link' => '🔗 Join',
            'your_link' => 'Link to join the conference',
            'reminder' => [
                'day' => [
                    'learner' => '👋 Hello :name
⏰ Tomorrow at :time you have a lesson
📘 Lesson title: :lesson
Do you confirm your attendance for the lesson?',
                    'mentor' => '👋 Hello :name
⏰ Tomorrow at :time you have a lesson
📘 Lesson title: :lesson',
                ],
                'hour' => '👋 Hello :name
⏰ Your lesson starts in exactly one hour
📘 Lesson title: :lesson
🔗 The link will be sent 5 minutes before the lesson starts.',
                'now' => '📘 :name, there are :time minutes left before the lesson starts. You can join the lesson using the link.👇',
            ],
            'accept' => [
                'moderator' => 'Hello :moderator_name! Learner :learner_name confirmed their attendance for the conference. 
⏰ Start time: :start_time
📘 Conference topic: :lesson_name
🔗 Conference participation link: :conf_url',
                'learner' => 'Hello :learner_name! You confirmed your attendance for the conference. 
⏰ Start time: :start_time
📘 Conference topic: :lesson_name
🔗 Conference participation link: :conf_url',
            ],
            'confirm' => '✅ Learner :learner_name confirms their attendance for the lesson. 
⏰ Lesson start: :time
📘 Lesson title: :lesson',
            'decline' => '🛑 Learner :learner_name reports that they cannot attend the lesson scheduled for: :time',
            'your_answer_is_accepted' => 'Your response has been accepted. Thank you! 🙏',
            'signed_up' => 'Learner registered for the conference',
            'signed_up_for_moderator' => 'Learner :name has been registered for the conference.',
            'subject' => 'Conference topic',
            'start_time' => 'Conference start date and time',
            'moderator' => 'Teacher',
        ],
        'schedule' => [
            'title' => '📅 Here is your lesson schedule for the next month:',
            'no_lessons_title' => '🕵🏻 At the moment, no lessons are scheduled for the upcoming days.',
        ],
    ],
    'quiz' => [
        'indicate' => 'Mark at least one answer as correct',
        'one' => 'One of the answer options must be incorrect',
    ],
];
