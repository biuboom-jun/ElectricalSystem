<?php
declare(strict_types=1);

function wechat_env(string $key): string
{
    $value = getenv($key) ?: '';
    if ($value === '') { throw new RuntimeException($key . ' is not configured.'); }
    return $value;
}

function wechat_sign(string $method, string $path, string $body): string
{
    $timestamp = (string)time();
    $nonce = bin2hex(random_bytes(16));
    $message = $method . "\n" . $path . "\n" . $timestamp . "\n" . $nonce . "\n" . $body . "\n";
    $key = openssl_pkey_get_private('file://' . wechat_env('WECHAT_PRIVATE_KEY_PATH'));
    if (!$key || !openssl_sign($message, $signature, $key, OPENSSL_ALGO_SHA256)) { throw new RuntimeException('Unable to sign WeChat Pay request.'); }
    return sprintf('WECHATPAY2-SHA256-RSA2048 mchid="%s",nonce_str="%s",timestamp="%s",serial_no="%s",signature="%s"', wechat_env('WECHAT_MCH_ID'), $nonce, $timestamp, wechat_env('WECHAT_MCH_SERIAL_NO'), base64_encode($signature));
}

function wechat_native_order(string $orderNo, int $amountFen): string
{
    $path = '/v3/pay/transactions/native';
    $body = json_encode([
        'appid' => wechat_env('WECHAT_APP_ID'), 'mchid' => wechat_env('WECHAT_MCH_ID'),
        'description' => getenv('PRODUCT_DESCRIPTION') ?: '电气技术类模拟考试 5 次',
        'out_trade_no' => $orderNo, 'notify_url' => wechat_env('WECHAT_NOTIFY_URL'),
        'amount' => ['total' => $amountFen, 'currency' => 'CNY'],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $context = stream_context_create(['http' => ['method' => 'POST', 'header' => "Content-Type: application/json\r\nAuthorization: " . wechat_sign('POST', $path, $body) . "\r\nAccept: application/json\r\n", 'content' => $body, 'ignore_errors' => true, 'timeout' => 15]]);
    $response = file_get_contents('https://api.mch.weixin.qq.com' . $path, false, $context);
    $data = json_decode($response ?: '', true);
    if (!is_array($data) || empty($data['code_url'])) { throw new RuntimeException('WeChat Pay order creation failed.'); }
    return $data['code_url'];
}

function verify_wechat_notification(string $body): array
{
    $timestamp = $_SERVER['HTTP_WECHATPAY_TIMESTAMP'] ?? ''; $nonce = $_SERVER['HTTP_WECHATPAY_NONCE'] ?? ''; $signature = $_SERVER['HTTP_WECHATPAY_SIGNATURE'] ?? '';
    $serial = $_SERVER['HTTP_WECHATPAY_SERIAL'] ?? '';
    $expectedSerial = getenv('WECHAT_PLATFORM_CERT_SERIAL') ?: '';
    if ($expectedSerial !== '' && !hash_equals($expectedSerial, $serial)) { throw new RuntimeException('Unexpected WeChat Pay platform certificate serial.'); }
    $certificate = openssl_x509_read('file://' . wechat_env('WECHAT_PLATFORM_CERT_PATH'));
    $publicKey = $certificate ? openssl_pkey_get_public($certificate) : false;
    if (!$publicKey || !$timestamp || !$nonce || !$signature || openssl_verify($timestamp . "\n" . $nonce . "\n" . $body . "\n", base64_decode($signature, true) ?: '', $publicKey, OPENSSL_ALGO_SHA256) !== 1) { throw new RuntimeException('Invalid WeChat Pay notification signature.'); }
    $payload = json_decode($body, true);
    if (!is_array($payload) || ($payload['resource']['algorithm'] ?? '') !== 'AEAD_AES_256_GCM') { throw new RuntimeException('Invalid WeChat Pay notification payload.'); }
    $resource = $payload['resource']; $decoded = base64_decode((string)$resource['ciphertext'], true);
    if ($decoded === false || strlen($decoded) < 17) { throw new RuntimeException('Invalid encrypted payment resource.'); }
    $tag = substr($decoded, -16); $ciphertext = substr($decoded, 0, -16);
    $plaintext = openssl_decrypt($ciphertext, 'aes-256-gcm', wechat_env('WECHAT_API_V3_KEY'), OPENSSL_RAW_DATA, (string)$resource['nonce'], $tag, (string)($resource['associated_data'] ?? ''));
    $transaction = json_decode($plaintext ?: '', true);
    if (!is_array($transaction) || ($transaction['trade_state'] ?? '') !== 'SUCCESS') { throw new RuntimeException('Payment was not successful.'); }
    return $transaction;
}
