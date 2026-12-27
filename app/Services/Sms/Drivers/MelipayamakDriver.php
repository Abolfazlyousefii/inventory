<?php

namespace App\Services\Sms\Drivers;

use App\Contracts\SmsDriver;
use App\Exceptions\SmsDeliveryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class MelipayamakDriver implements SmsDriver {
    public function send( string $phone, string $message ): void {
        $from = (string) config('services.melipayamak.from');
        if ( $from === '' ) {
            throw new RuntimeException('Melipayamak sender number is not configured.');
        }

        if ( $this->hasApiToken() ) {
            $this->requestWithToken('simple', [ 'from' => $from, 'to' => $phone, 'text' => $message ]);
            return;
        }

        $this->request('SendSMS', [ 'to' => $phone, 'from' => $from, 'text' => $message ]);
    }

    public function sendPattern( string $phone, string $pattern, array $parameters = [] ): void {
        if ( $pattern === '' ) {
            throw new RuntimeException('Melipayamak pattern ID is not configured.');
        }

        if ( $this->hasApiToken() ) {
            $this->requestWithToken('shared', [
                'bodyId' => (int) $pattern,
                'to'     => $phone,
                'args'   => array_values($parameters),
            ]);
            return;
        }

        $this->request('BaseServiceNumber', [
            'to'     => $phone,
            'bodyId' => $pattern,
            'text'   => implode(';', $parameters),
        ]);
    }

    private function hasApiToken(): bool {
        return trim((string) config('services.melipayamak.token', '')) !== '';
    }

    private function requestWithToken( string $endpoint, array $data ): void {
        $token = trim((string) config('services.melipayamak.token'));
        if (preg_match('/\s/', $token)) throw new SmsDeliveryException('credentials');
        $startedAt = microtime(true);
        try {
            $response = Http::asJson()
                ->timeout(10)
                ->post("https://console.melipayamak.com/api/send/{$endpoint}/" . rawurlencode($token), $data);
        } catch ( ConnectionException $exception ) {
            // The exception can contain the API token in the URL. Never log it.
            Log::warning('Melipayamak API transport failure.', [
                'error_type' => $exception::class,
                'elapsed_ms' => (int) round(( microtime(true) - $startedAt ) * 1000),
            ]);
            throw $this->connectionFailure($exception);
        }

        $payload = $response->json();
        $recId = data_get($payload, 'recId');
        if (!$response->successful() || !is_numeric($recId) || (float) $recId <= 0) {
            throw $this->failure($response->status(), $payload,
                consolePattern: $endpoint === 'shared' ? $data['bodyId'] : null);
        }
    }

    private function request( string $endpoint, array $data ): void {
        $username = (string) config('services.melipayamak.username');
        $password = (string) config('services.melipayamak.password');
        if ( $username === '' || $password === '' ) {
            throw new RuntimeException('Melipayamak SMS configuration is incomplete.');
        }

        try {
            $response = Http::asForm()
                ->timeout(30)
                ->post("https://rest.payamak-panel.com/api/SendSMS/{$endpoint}", array_merge([
                    'username' => $username,
                    'password' => $password,
                ], $data));
        } catch (ConnectionException $exception) {
            throw $this->connectionFailure($exception);
        }

        $payload = $response->json();
        $result  = data_get($payload, 'Value', data_get($payload, 'value'));
        $status  = data_get($payload, 'RetStatus', data_get($payload, 'retStatus'));
        if (!$response->successful() || (int) $status !== 1 || !is_numeric($result) || (float) $result <= 0) {
            throw $this->failure($response->status(), $payload, $endpoint === 'BaseServiceNumber');
        }
    }

    private function connectionFailure(ConnectionException $error): SmsDeliveryException
    {
        // Extract just the cURL error number, never the message or token-bearing URL.
        preg_match('/cURL error (\d{1,3}):/i', $error->getMessage(), $match);
        return new SmsDeliveryException(match ((int) ($match[1] ?? 0)) {
            5, 6 => 'dns',
            28 => 'timeout',
            35, 51, 58, 60, 77 => 'tls',
            default => 'connection',
        });
    }

    // Called only on a failed console shared send. This never supplies a fallback receipt.
    private function sharedDiagnostic(array $payload, int $pattern, string $message): array
    {
        $fields = array_change_key_case($payload);
        $recId = $payload['recId'] ?? null;
        $nested = false;
        foreach ([$fields['data'] ?? null, $fields['result'] ?? null, $fields[0] ?? null] as $node) {
            if (is_array($node) && array_key_exists('recid', array_change_key_case($node))) {
                $nested = true;
            }
        }
        $receipt = match (true) {
            !array_key_exists('recId', $payload) && array_key_exists('recid', $fields) => 'other_case',
            $recId === null && $nested => 'nested',
            !array_key_exists('recId', $payload) => 'absent',
            $recId === null => 'null',
            is_string($recId) && trim($recId) === '' => 'blank',
            is_array($recId) => 'array',
            !is_numeric($recId) => 'invalid',
            (float) $recId < 0 => 'negative',
            (float) $recId > 0 => 'positive_on_http_error',
            default => 'zero',
        };
        // A provider can echo a phone, OTP, URL, or arbitrary field names. Keep none of those.
        $out = ['api' => 'console_shared', 'pattern_id' => $pattern, 'receipt' => $receipt];
        foreach (['status', 'errorcode', 'retstatus', 'code', 'recid'] as $key) {
            $value = $fields[$key] ?? null;
            if ((!is_int($value) && !is_string($value)) || !preg_match('/^-?[0-9]{1,3}$/D', (string) $value)) continue;
            if ($key === 'recid') {
                if ($receipt === 'negative') $out['negative_rec_id'] = (int) $value;
            } elseif ($key === 'status') {
                $out['status_code'] = (int) $value;
            } else {
                $out['error_code'] ??= (int) $value;
            }
        }
        $out['status_type'] = match (true) {
            !array_key_exists('status', $fields) => 'absent',
            $fields['status'] === null => 'null',
            is_string($fields['status']) && trim($fields['status']) === '' => 'blank',
            is_numeric($fields['status']) => 'numeric',
            is_string($fields['status']) => 'text',
            default => 'other',
        };
        // These are hints only. Even a success message cannot replace a receipt.
        $hint = match (true) {
            (bool) preg_match('/غیر ?فعال|فعال نیست|inactive|disabled/iu', $message) => 'inactive',
            (bool) preg_match('/منقضی|انقضا|expired/iu', $message) => 'expired',
            (bool) preg_match('/تایید نشده|تایید نگردیده|not approved/iu', $message) => 'not_approved',
            (bool) preg_match('/یافت نشد|پیدا نشد|وجود ندارد|not found/iu', $message) => 'not_found',
            (bool) preg_match('/مسدود|ممنوع|مجاز نیست|blocked|forbidden/iu', $message) => 'restricted',
            (bool) preg_match('/تکراری|duplicate/iu', $message) => 'duplicate',
            (bool) preg_match('/نامعتبر|معتبر نیست|صحیح نیست|invalid/iu', $message) => 'invalid',
            (bool) preg_match('/عملیات موفق|با موفقیت|\bsuccess(?:ful)?\b/iu', $message) => 'success_without_receipt',
            default => null,
        };
        if ($hint !== null) $out['hint'] = $hint;
        return $out;
    }

    private function failure(int $http, mixed $payload, bool $legacyPattern = false, ?int $consolePattern = null): SmsDeliveryException
    {
        if ($http === 429) return new SmsDeliveryException('rate_limit', $http);
        if ($http >= 500) return new SmsDeliveryException('service', $http);
        if (!is_array($payload)) return new SmsDeliveryException('unexpected_response', $http);

        // Only the legacy BaseServiceNumber API uses these numeric return codes.
        if ($legacyPattern) {
            $value = $payload['Value'] ?? $payload['value'] ?? null;
            $reason = match (is_numeric($value) ? (string) $value : '') {
                '-111', '-109', '-108', '-1', '10', '12' => 'access',
                '-110', '0' => 'credentials',
                '-5', '-10', '17' => 'parameters',
                '-4' => 'pattern',
                '2' => 'credit',
                '16', '18', '35' => 'recipient',
                '19' => 'rate_limit',
                default => null,
            };
            if ($reason !== null) return new SmsDeliveryException($reason, $http);
        }

        // Inspect only known message fields. Never retain their contents.
        $root = array_change_key_case($payload);
        $nodes = [$root];
        foreach (['error', 'data', 'result'] as $name) {
            if (is_array($root[$name] ?? null)) $nodes[] = array_change_key_case($root[$name]);
        }
        $message = '';
        $fields = [];
        foreach ($nodes as $node) {
            foreach (['status', 'message', 'error', 'errormessage', 'detail', 'strretstatus'] as $field) {
                if (is_string($node[$field] ?? null)) $message .= ' '.mb_substr($node[$field], 0, 512);
            }
            if (is_array($node['errors'] ?? null)) {
                foreach (array_keys($node['errors']) as $field) {
                    if (preg_match('/^(?:\$\.)?(args|bodyid|to)(?:\[\d+\])?$/iD', (string) $field, $m)) {
                        $fields[strtolower($m[1])] = true;
                    }
                }
            }
        }
        $message = strtr($message, ['ي'=>'ی', 'ك'=>'ک', '‌'=>' ', 'أ'=>'ا']);
        $diagnostic = $consolePattern === null ? null : $this->sharedDiagnostic($payload, $consolePattern, $message);
        $reason = match (true) {
            $http === 401 => 'credentials',
            $http === 403, (bool) preg_match('/دسترسی|آی\s*پی|\bip\b|مجاز به ارسال نیست|حساب.{0,16}مسدود/iu', $message) => 'access',
            (bool) preg_match('/کلید|توکن|رمز عبور|نام کاربری|api.?key|token/iu', $message) => 'credentials',
            (bool) preg_match('/اعتبار.{0,20}کافی|موجودی|شارژ|credit|balance/iu', $message) => 'credit',
            (bool) preg_match('/بیش از حد مجاز|محدودیت تعداد|rate limit|too many requests/iu', $message) => 'rate_limit',
            (bool) preg_match('/(?:کلمات|عبارت|محتوا|متن).{0,16}(?:ممنوع|غیر ?مجاز)|فیلتر شده/iu', $message) => 'content',
            isset($fields['args']), (bool) preg_match('/متغی+ر|پارامتر|جایگزین|argument|parameter/iu', $message) => 'parameters',
            isset($fields['bodyid']), (bool) preg_match('/کد متن|الگو|پترن|متن پیش ?فرض|شناسه متن|متن.{0,20}تایید نشده|bodyid|template/iu', $message) => 'pattern',
            isset($fields['to']), (bool) preg_match('/شماره گیرنده|لیست سیاه|گیرنده.{0,12}معتبر نیست|recipient/iu', $message) => 'recipient',
            $http >= 400 => 'rejected',
            in_array($diagnostic['receipt'] ?? null, ['other_case', 'nested', 'array'], true) => 'receipt_format',
            ($diagnostic['hint'] ?? null) === 'success_without_receipt' => 'receipt_format',
            default => 'missing_receipt',
        };
        return new SmsDeliveryException($reason, $http, $diagnostic);
    }
}
