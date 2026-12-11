<?php
namespace Juliettes\Sender;

use modX;

class P1SmsSender implements MessageSenderInterface {
    protected $modx;
    protected $apiUrl = 'https://admin.p1sms.ru/apiSms/create';

    public function __construct(modX $modx)
    {
        $this->modx = $modx;
    }

    public function send(array $options, string $message) {
        $message = trim(preg_replace('/[\r\n]+| {2,}/', ' ', $message));

        // TODO: добавить системную настройку p1sms_api_key — API-ключ из личного кабинета P1SMS
        $apiKey = $this->modx->getOption('p1sms_api_key');
        // TODO: добавить системную настройку p1sms_sender — согласованное имя отправителя; если пусто, отправка идёт по цифровому каналу
        $sender = $this->modx->getOption('p1sms_sender');
        // TODO: используется существующая настройка smsrecipient; при необходимости можно завести отдельную p1sms_recipient
        $recipients = $this->modx->getOption('smsrecipient');

        if (empty($apiKey)) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, 'P1SMS: не задан API-ключ (системная настройка p1sms_api_key).');
            return;
        }

        $sms = [];
        foreach (array_filter(array_map('trim', explode(',', (string) $recipients))) as $phone) {
            $phone = $this->normalizePhone($phone);
            if ($phone === '') {
                continue;
            }
            $smsItem = [
				'channel' => 'char',
                'sender' => $sender,
                'text' => $message,
                'phone' => $phone,
            ];
            if ($sender) {
                $smsItem['sender'] = $sender;
            }
            $sms[] = $smsItem;
        }

        if (empty($sms)) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, 'P1SMS: не заданы корректные получатели (системная настройка smsrecipient).');
            return;
        }

        $response = $this->request([
            'apiKey' => $apiKey,
            'sms' => $sms,
        ]);

        if ($response === null) {
            return;
        }

        if (!isset($response->status) || $response->status !== 'success') {
            $error = isset($response->errorDescription) ? $response->errorDescription : json_encode($response, JSON_UNESCAPED_UNICODE);
            $this->modx->log(modX::LOG_LEVEL_ERROR, "P1SMS: ошибка при выполнении запроса. {$error}");
            return;
        }

        if (!empty($response->data) && is_array($response->data)) {
            foreach ($response->data as $smsResult) {
                $status = isset($smsResult->status) ? $smsResult->status : '';
                if ($status !== 'sent') {
                    $phone = isset($smsResult->phone) ? $smsResult->phone : '';
                    $error = isset($smsResult->errorDescription) ? $smsResult->errorDescription : $status;
                    $this->modx->log(modX::LOG_LEVEL_ERROR, "P1SMS: сообщение на номер {$phone} не отправлено. {$error}.");
                }
            }
        }
    }

    private function normalizePhone($phone) {
        $digits = preg_replace('/\D+/', '', $phone);
        if (strlen($digits) === 11 && $digits[0] === '8') {
            $digits = '7' . substr($digits, 1);
        } elseif (strlen($digits) === 10) {
            $digits = '7' . $digits;
        }
        return strlen($digits) === 11 ? $digits : '';
    }

    private function request(array $payload) {
        $curl = curl_init();
        curl_setopt($curl, CURLOPT_URL, $this->apiUrl);
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($curl, CURLOPT_POST, true);
        curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($payload, JSON_UNESCAPED_UNICODE));
        curl_setopt($curl, CURLOPT_HTTPHEADER, ['Content-Type: application/json', 'accept: application/json']);
        curl_setopt($curl, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
        curl_setopt($curl, CURLOPT_TIMEOUT, 30);

        $body = curl_exec($curl);
        if ($body === false) {
            $error = curl_error($curl);            
            $this->modx->log(modX::LOG_LEVEL_ERROR, "P1SMS: невозможно установить связь с сервером. {$error}");
            return null;
        }

        $httpCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);        

        $response = json_decode($body);
        if ($response === null && json_last_error() !== JSON_ERROR_NONE) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, "P1SMS: некорректный ответ сервера (HTTP {$httpCode}). {$body}");
            return null;
        }

        if ($httpCode < 200 || $httpCode >= 300) {
            $error = isset($response->errorDescription) ? $response->errorDescription : $body;
            $this->modx->log(modX::LOG_LEVEL_ERROR, "P1SMS: HTTP {$httpCode}. {$error}");
            return null;
        }

        return $response;
    }
}
