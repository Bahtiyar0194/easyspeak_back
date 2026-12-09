<?php
namespace App\Services;

use Twilio\Rest\Client;

class TwilioWhatsAppService
{
    protected $twilio;

    public function __construct()
    {
        $this->twilio = new Client(config('services.twilio.sid'), config('services.twilio.auth_token'));
    }

    public function sendMessage($template_name, $params, $phone, $language = 'ru')
    {
        try {
            $to = preg_replace('/[^\d+]/', '', $phone);

            return $this->twilio->messages->create(
                "whatsapp:$to", [
                    'from' => config('services.twilio.whatsapp_number'),
                    'template' => $template_name,
                    'templateLanguage' => $language, // Указываем язык шаблона
                    'templateParameters' => $params
                ]
            );
        } catch (\Twilio\Exceptions\RestException $e) {
            \Log::error('Ошибка Twilio: ' . $e->getMessage());
            return false;
        }
    }
}
?>